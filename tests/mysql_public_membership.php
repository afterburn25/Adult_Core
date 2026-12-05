<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Membership\MembershipSchema;
use AdultCore\Membership\PublicMembership;
use AdultCore\Membership\PublicMembershipSchema;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'){
    fwrite(STDERR,"Refusing public membership test without disposable database confirmation.\n");exit(2);
}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user===''||$port<1||$port>65535){
    throw new RuntimeException('Disposable public membership database configuration incomplete.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('MySQL public membership test failed: '.$label);++$checks;
};
$tables=['ac_public_membership','ac_membership_tiers','ac_users','ac_installations','ac_settings','ac_schema_migrations'];
try{
    $pdo->exec("CREATE TABLE ac_schema_migrations(version VARCHAR(80) NOT NULL PRIMARY KEY,applied_at DATETIME NOT NULL)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_installations(id BIGINT UNSIGNED NOT NULL PRIMARY KEY,edition VARCHAR(12) NOT NULL)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO ac_installations(id,edition) VALUES (1,'lite')");
    $pdo->exec("CREATE TABLE ac_settings(setting_key VARCHAR(190) NOT NULL PRIMARY KEY,setting_value TEXT NOT NULL)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_users(id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,role VARCHAR(24) NOT NULL,status VARCHAR(24) NOT NULL,created_at DATETIME NOT NULL)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_membership_tiers(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,name VARCHAR(120) NOT NULL,
        is_active TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $marker=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
    $marker->execute([MembershipSchema::VERSION]);$marker->execute(['m42_global_navigation_builder_v1']);
    $userInsert=$pdo->prepare("INSERT INTO ac_users(email,password_hash,role,status,created_at) VALUES (?,?,?,'active',UTC_TIMESTAMP())");
    $userInsert->execute(['owner@example.test',password_hash('test-password',PASSWORD_DEFAULT),'owner']);$owner=(int)$pdo->lastInsertId();
    $userInsert->execute(['moderator@example.test',password_hash('test-password',PASSWORD_DEFAULT),'moderator']);$moderator=(int)$pdo->lastInsertId();
    $tier=$pdo->prepare('INSERT INTO ac_membership_tiers(name,is_active) VALUES (?,?)');
    $tier->execute(['Founders <Circle>',1]);$founders=(int)$pdo->lastInsertId();
    $tier->execute(['Night Pass',1]);$night=(int)$pdo->lastInsertId();
    $tier->execute(['Private Draft 999',0]);$inactive=(int)$pdo->lastInsertId();
    $tier->execute([str_repeat('é',61),1]);$overlong=(int)$pdo->lastInsertId();

    PublicMembershipSchema::migrate($pdo);PublicMembershipSchema::migrate($pdo);PublicMembershipSchema::verifyForward($pdo);
    $check(PublicMembershipSchema::installed($pdo)
        &&(int)$pdo->query('SELECT COUNT(*) FROM ac_public_membership')->fetchColumn()===1,
        'm43 applies idempotently to an existing Lite membership catalog');
    try{
        $pdo->exec("UPDATE ac_public_membership SET published_json='[{\"id\":1,\"name\":\"Unsafe\"}]' WHERE id=1");
        throw new RuntimeException('accepted');
    }catch(PDOException){$check(true,'database constraint rejects a partial public publication tuple');}
    $check($pdo->query('SELECT published_json FROM ac_public_membership WHERE id=1')->fetchColumn()===null,
        'rejected malformed publication leaves the truthful empty tuple intact');
    $publication=new PublicMembership($pdo);
    try{$publication->saveDraft($moderator,0,[$founders]);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','restricted moderator cannot manage public membership');}
    try{$publication->saveDraft($owner,0,[$inactive]);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','inactive tier cannot enter the private public draft');}
    try{$publication->saveDraft($owner,0,[$overlong]);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','over-byte-limit tier text cannot enter the public snapshot');}
    $revision=$publication->saveDraft($owner,0,[$night,$founders]);
    $check($revision===1&&$publication->publishedNames()===[],'private ordered draft does not publish names');
    try{$publication->saveDraft($owner,0,[$founders]);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','stale private draft save is refused');}
    try{$publication->publish($owner,1,'publish');throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','publication requires exact typed confirmation');}
    $publication->publish($owner,1,PublicMembership::PUBLISH_CONFIRMATION);
    $check($publication->publishedNames()===['Night Pass','Founders <Circle>']
        &&$publication->state($owner)['published_revision']===2,
        'explicit publication persists exact names and order with a new optimistic revision');
    try{$publication->publish($owner,1,PublicMembership::PUBLISH_CONFIRMATION);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','stale publication revision cannot replay');}
    $fresh=new PublicMembership(new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]));
    $check($fresh->publishedNames()===['Night Pass','Founders <Circle>'],
        'published snapshot survives a fresh installed database connection');
    $pdo->prepare('UPDATE ac_membership_tiers SET name=? WHERE id=?')->execute(['Renamed Night',$night]);
    $check($publication->publishedNames()===['Night Pass','Founders <Circle>'],
        'private rename cannot silently rewrite immutable public text');
    $pdo->prepare('UPDATE ac_membership_tiers SET is_active=0 WHERE id=?')->execute([$night]);
    $check($publication->publishedNames()===['Founders <Circle>'],
        'tier deactivation immediately suppresses its published name');
    $pdo->prepare('UPDATE ac_membership_tiers SET is_active=0 WHERE id=?')->execute([$founders]);
    $check($publication->publishedNames()===[],'all deactivated tiers produce the truthful public empty state');
    $pdo->prepare('UPDATE ac_membership_tiers SET is_active=1 WHERE id IN (?,?)')->execute([$night,$founders]);
    $publication->publish($owner,2,PublicMembership::PUBLISH_CONFIRMATION);
    $check($publication->publishedNames()===['Renamed Night','Founders <Circle>'],
        'fresh typed republication is required to expose a renamed label');
    try{$publication->unpublish($owner,2,PublicMembership::UNPUBLISH_CONFIRMATION);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','stale public snapshot removal cannot remove a later republication');}
    $publication->unpublish($owner,3,PublicMembership::UNPUBLISH_CONFIRMATION);
    $check($publication->publishedNames()===[]&&$publication->state($owner)['draft_ids']===[$night,$founders],
        'typed unpublish removes only public snapshot and preserves private draft');
    try{PublicMembershipSchema::rollback($pdo);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','rollback refuses to destroy retained private draft history');}
    $pdo->exec("UPDATE ac_public_membership SET revision=0,draft_json='[]',published_revision=NULL,published_json=NULL,published_at=NULL");
    PublicMembershipSchema::rollback($pdo);PublicMembershipSchema::verifyRollback($pdo);
    $check(!PublicMembershipSchema::installed($pdo)
        &&(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_membership'")->fetchColumn()===0,
        'm43 rollback verifies exact table and marker removal');
    echo "Passed {$checks} disposable MySQL/MariaDB public membership checks.\n";
}finally{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach($tables as $table)$pdo->exec('DROP TABLE IF EXISTS '.$table);$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
