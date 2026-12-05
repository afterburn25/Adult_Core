<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Media\ContentScheduleSchema;
use AdultCore\Media\ContentSchedules;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'){fwrite(STDERR,"Refusing schedule test without disposable database confirmation.\n");exit(2);}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user===''||$port<1||$port>65535)throw new RuntimeException('Disposable schedule database configuration incomplete.');
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('MySQL scheduled publication test failed: '.$label);++$checks;};
$tables=['ac_content_schedules','ac_moderation_actions','ac_content_reports','ac_content','ac_membership_tiers','ac_users','ac_schema_migrations'];
try{
    $pdo->exec('CREATE TABLE ac_schema_migrations(version VARCHAR(80) NOT NULL PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("CREATE TABLE ac_users(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) NOT NULL UNIQUE,password_hash VARCHAR(255) NOT NULL,role VARCHAR(32) NOT NULL,status VARCHAR(16) NOT NULL,created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_membership_tiers(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,name VARCHAR(120) NOT NULL,is_active TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_content(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,title VARCHAR(190) NOT NULL,status VARCHAR(24) NOT NULL,visibility VARCHAR(16) NOT NULL,tier_id BIGINT UNSIGNED NULL,review_status VARCHAR(20) NOT NULL,requires_consent TINYINT NOT NULL DEFAULT 0,expected_performers SMALLINT UNSIGNED NOT NULL DEFAULT 0,created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_content_reports(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,content_id BIGINT UNSIGNED NOT NULL,reporter_id BIGINT UNSIGNED NOT NULL,reason TEXT NOT NULL,status VARCHAR(20) NOT NULL,created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_moderation_actions(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,content_id BIGINT UNSIGNED NOT NULL,report_id BIGINT UNSIGNED NULL,actor_id BIGINT UNSIGNED NOT NULL,action VARCHAR(32) NOT NULL,note VARCHAR(500) NOT NULL,created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())')->execute(['m40_theme_customization_persistence_v1']);
    ContentScheduleSchema::migrate($pdo);ContentScheduleSchema::migrate($pdo);ContentScheduleSchema::verifyForward($pdo);
    $check(ContentScheduleSchema::installed($pdo),'m41 migrates idempotently and verifies');
    $pdo->prepare("INSERT INTO ac_users(email,password_hash,role,status,created_at) VALUES ('owner@example.test',?,'owner','active',UTC_TIMESTAMP()),('moderator@example.test',?,'moderator','active',UTC_TIMESTAMP())")
        ->execute([password_hash('fixture-password',PASSWORD_DEFAULT),password_hash('fixture-password',PASSWORD_DEFAULT)]);
    $owner=(int)$pdo->query("SELECT id FROM ac_users WHERE role='owner'")->fetchColumn();$moderator=(int)$pdo->query("SELECT id FROM ac_users WHERE role='moderator'")->fetchColumn();
    $pdo->exec("INSERT INTO ac_content(title,status,visibility,review_status,requires_consent,expected_performers,created_at) VALUES ('Scheduled private draft','draft','private','pending',0,0,UTC_TIMESTAMP())");$content=(int)$pdo->lastInsertId();
    $now=new DateTimeImmutable('2030-01-01 00:00:00',new DateTimeZone('UTC'));$schedules=new ContentSchedules($pdo,static fn():DateTimeImmutable=>$now);
    $check(ContentSchedules::parseScheduledAt('2030-01-01T00:05',$now)==='2030-01-01 00:05:00','UTC boundary parser is canonical');
    $revision=$schedules->schedule($content,$owner,0,'Scheduled private draft','members','Disposable schedule acceptance note.','2030-01-01 00:05:00');
    $check($revision===1&&(int)$pdo->query('SELECT COUNT(*) FROM ac_content_schedules')->fetchColumn()===1,'owner stores private schedule intent');
    try{$schedules->schedule($content,$owner,0,'Scheduled private draft','members','Disposable stale schedule note.','2030-01-01 00:06:00');throw new RuntimeException('stale accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='stale accepted','stale schedule revision fails closed');}
    try{$schedules->cancel($content,$moderator,1);throw new RuntimeException('moderator accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='moderator accepted','moderator cannot mutate schedule');}
    $schedules->cancel($content,$owner,1);$check($pdo->query("SELECT status FROM ac_content_schedules WHERE content_id={$content}")->fetchColumn()==='cancelled','owner cancellation keeps content private');
    $revision=$schedules->schedule($content,$owner,2,'Scheduled private draft','members','Disposable due publication note.','2030-01-01 00:05:00');
    $pdo->exec("UPDATE ac_content_schedules SET scheduled_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE content_id={$content}");
    $result=$schedules->runDue(function(array $job,string $title)use($pdo,$content):void{$pdo->exec("UPDATE ac_content SET status='published',visibility='members',review_status='approved' WHERE id={$content}");},1);
    $check($result===['claimed'=>1,'published'=>1,'failed'=>0,'reconciled'=>0]&&$pdo->query("SELECT status FROM ac_content_schedules WHERE content_id={$content}")->fetchColumn()==='published','bounded due runner completes only after publisher commits');
    ContentScheduleSchema::rollback($pdo);ContentScheduleSchema::verifyRollback($pdo);$check(!ContentScheduleSchema::installed($pdo),'m41 rollback removes only schedule state and marker');
    echo "Passed {$checks} disposable MySQL/MariaDB scheduled publication checks.\n";
}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach($tables as $table)$pdo->exec('DROP TABLE IF EXISTS '.$table);$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
