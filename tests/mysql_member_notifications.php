<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Member\MemberNotificationSchema;
use AdultCore\Member\MemberNotifications;

if (getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE') {
    fwrite(STDERR,"Refusing member notification test without disposable database confirmation.\n");
    exit(2);
}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';
$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');
$user=getenv('AC_TEST_DB_USER');
$pass=getenv('AC_TEST_DB_PASSWORD');
if (!is_string($name) || !is_string($user) || !is_string($pass)
    || $name==='' || $user==='' || $port<1 || $port>65535) {
    throw new RuntimeException('Disposable MySQL notification test configuration incomplete.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);
$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void {
    if (!$ok) throw new RuntimeException('MySQL member notification test failed: '.$label);
    ++$checks;
};
$tables=[
    'ac_member_notification_preferences','ac_member_content_events','ac_memberships',
    'ac_membership_tiers','ac_age_verifications','ac_member_email_confirmations',
    'ac_content_reports','ac_content','ac_users','ac_schema_migrations',
];
try {
    $pdo->exec('CREATE TABLE ac_schema_migrations (version VARCHAR(80) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("CREATE TABLE ac_users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(190) NOT NULL UNIQUE,password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(32) NOT NULL,status VARCHAR(16) NOT NULL DEFAULT 'pending',
        session_generation INT UNSIGNED NOT NULL DEFAULT 0,created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec('CREATE TABLE ac_membership_tiers (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,name VARCHAR(120) NOT NULL,is_active TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('CREATE TABLE ac_memberships (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,tier_id BIGINT UNSIGNED NOT NULL,status VARCHAR(20) NOT NULL,starts_at DATETIME NOT NULL,expires_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("CREATE TABLE ac_content (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,title VARCHAR(190) NOT NULL,
        status VARCHAR(24) NOT NULL,visibility VARCHAR(16) NOT NULL,tier_id BIGINT UNSIGNED NULL,
        review_status VARCHAR(20) NOT NULL,requires_consent TINYINT NOT NULL DEFAULT 0,
        expected_performers SMALLINT UNSIGNED NOT NULL DEFAULT 0,created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_content_reports (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,content_id BIGINT UNSIGNED NOT NULL,
        reporter_id BIGINT UNSIGNED NOT NULL,reason TEXT NOT NULL,status VARCHAR(20) NOT NULL,created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec('CREATE TABLE ac_member_email_confirmations (user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,token_sha256 CHAR(64) NULL,issued_at DATETIME NULL,expires_at DATETIME NULL,confirmed_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('CREATE TABLE ac_age_verifications (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,verified_at DATETIME NOT NULL,expires_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $marker=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
    $marker->execute(['m22_private_member_profiles_v1']);
    $marker->execute(['m37_member_favorites_collections_v1']);
    $marker->execute(['m38_member_viewing_history_v1']);
    MemberNotificationSchema::migrate($pdo);
    MemberNotificationSchema::migrate($pdo);
    MemberNotificationSchema::verifyForward($pdo);
    $check(MemberNotificationSchema::installed($pdo),'notification schema migrates idempotently and verifies');

    $userInsert=$pdo->prepare("INSERT INTO ac_users(email,password_hash,role,status,created_at)
        VALUES (?,?,'member','active',UTC_TIMESTAMP())");
    $userInsert->execute(['notices@example.test',password_hash('fixture-password',PASSWORD_DEFAULT)]);
    $member=(int)$pdo->lastInsertId();
    $userInsert->execute(['other@example.test',password_hash('fixture-password',PASSWORD_DEFAULT)]);
    $other=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_users(email,password_hash,role,status,created_at)
        VALUES ('owner@example.test',?,'owner','active',UTC_TIMESTAMP())")
        ->execute([password_hash('fixture-password',PASSWORD_DEFAULT)]);
    $owner=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO ac_member_email_confirmations(user_id,confirmed_at) VALUES (?,UTC_TIMESTAMP())')->execute([$member]);
    $pdo->prepare('INSERT INTO ac_age_verifications(user_id,verified_at,expires_at) VALUES (?,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))')->execute([$member]);

    $content=$pdo->prepare("INSERT INTO ac_content(title,status,visibility,tier_id,review_status,requires_consent,created_at)
        VALUES (?,'published',?,?,'approved',0,UTC_TIMESTAMP())");
    $content->execute(['Existing authorized content','members',null]);
    $existing=(int)$pdo->lastInsertId();
    MemberNotifications::recordContentEvent($pdo,$existing,'published');
    $notices=new MemberNotifications($pdo);
    $check($notices->preference($member)===['enabled'=>false,'last_seen_event_id'=>0,'revision'=>0],
        'notification preference starts disabled without a database write');
    $saved=$notices->save($member,0,true);
    $check($saved['enabled'] && $saved['revision']===1 && $saved['last_seen_event_id']===1
        && $notices->unread($member)===[],
        'enabling notices starts after existing publication events');

    $content->execute(['Private <new> & authorized','members',null]);
    $authorized=(int)$pdo->lastInsertId();
    MemberNotifications::recordContentEvent($pdo,$authorized,'published');
    $pdo->exec("INSERT INTO ac_membership_tiers(name,is_active) VALUES ('Unavailable tier',1)");
    $tier=(int)$pdo->lastInsertId();
    $content->execute(['Unentitled private title','paid',$tier]);
    $unentitled=(int)$pdo->lastInsertId();
    MemberNotifications::recordContentEvent($pdo,$unentitled,'published');
    $items=$notices->unread($member);
    $check(count($items)===1 && $items[0]['content_id']===$authorized
        && $items[0]['title']==='Private <new> & authorized'
        && !str_contains(json_encode($items,JSON_THROW_ON_ERROR),'Unentitled private title'),
        'unread feed exposes only currently entitled metadata');
    $check($notices->unread($other)===[],
        'another member with default-off preference receives no titles or event counts');
    $html=MemberNotifications::render($saved,$items,str_repeat('b',64));
    $check(str_contains($html,'Private &lt;new&gt; &amp; authorized')
        && !str_contains($html,'Private <new>') && !str_contains($html,'Unentitled private title'),
        'rendered notification feed escapes the authorized title and leaks no denied title');

    $pdo->prepare("INSERT INTO ac_content_reports(content_id,reporter_id,reason,status,created_at)
        VALUES (?,?,'Fixture safety report','open',UTC_TIMESTAMP())")->execute([$authorized,$member]);
    $check($notices->unread($member)===[],
        'an open safety report immediately removes a previously visible notice');
    $pdo->exec("UPDATE ac_content_reports SET status='closed'");
    $check(count($notices->unread($member))===1,
        'fresh entitlement re-evaluation restores the notice only after the report is closed');

    $read=$notices->markAllRead($member,1);
    $check($read['revision']===2 && $read['last_seen_event_id']===3 && $notices->unread($member)===[],
        'mark-all-read persists a private event cursor without deleting retained events');
    try {
        $notices->markAllRead($member,1);
        throw new RuntimeException('Stale notification cursor accepted.');
    } catch (RuntimeException $error) {
        $check($error->getMessage()!=='Stale notification cursor accepted.',
            'stale notification revision is refused');
    }
    $disabled=$notices->save($member,2,false);
    $content->execute(['Published while disabled','members',null]);
    $whileDisabled=(int)$pdo->lastInsertId();
    MemberNotifications::recordContentEvent($pdo,$whileDisabled,'published');
    $enabledAgain=$notices->save($member,$disabled['revision'],true);
    $check($enabledAgain['last_seen_event_id']===4 && $notices->unread($member)===[],
        're-enabling notices starts after content published while preference was off');
    try {
        $notices->save($owner,0,true);
        throw new RuntimeException('Privileged non-member notification preference accepted.');
    } catch (RuntimeException $error) {
        $check($error->getMessage()!=='Privileged non-member notification preference accepted.',
            'non-member account cannot create a member notification preference');
    }
    try {
        MemberNotifications::recordContentEvent($pdo,$authorized,'emailed');
        throw new RuntimeException('Unsupported external notification event accepted.');
    } catch (RuntimeException $error) {
        $check($error->getMessage()!=='Unsupported external notification event accepted.',
            'only controlled on-site publication event types are accepted');
    }

    MemberNotificationSchema::rollback($pdo);
    MemberNotificationSchema::verifyRollback($pdo);
    $check(!MemberNotificationSchema::installed($pdo),'migration rollback removes only notification state');
    echo "Passed {$checks} disposable MySQL member notification checks.\n";
} finally {
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($tables as $table) $pdo->exec('DROP TABLE IF EXISTS '.$table);
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
