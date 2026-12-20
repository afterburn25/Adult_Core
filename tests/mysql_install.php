<?php

declare(strict_types=1);

/**
 * Real MySQL/MariaDB installation integration test.
 * IMPORTANT: ONLY run against a disposable, initially empty database.
 * Requires AC_TEST_DB_CONFIRM=YES_THIS_IS_A_DISPOSABLE_DATABASE.
 * Example environment variables are documented in docs/TESTING.md.
 */

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Database\Connection;
use AdultCore\Release\InstalledMigrationLedger;
use AdultCore\Release\SignedCandidateDbContract;
use AdultCore\Release\SignedMigrationRegistry;
use AdultCore\Release\DisposableMigrationRehearsal;
use AdultCore\Release\MigrationActivationJournal;
use AdultCore\Release\SourceArchive;
use AdultCore\Release\SourceStage;
use AdultCore\Release\SourceTransitionJournal;
use AdultCore\Release\SourceUpdatePreflight;
use AdultCore\Release\SourceOperationLease;
use AdultCore\Release\SourceUpdateMaintenance;
use AdultCore\Release\SourceHttpRequestLock;
use AdultCore\Release\SourceMaintenanceDatabaseEvidence;
use AdultCore\Auth\AdminAccounts;
use AdultCore\Auth\StaffSchema;
use AdultCore\Auth\StaffRepository;
use AdultCore\Auth\StaffPasswordRecovery;
use AdultCore\Auth\StaffPasswordRecoverySchema;
use AdultCore\Member\ViewingHistory;
use AdultCore\Member\ViewingHistorySchema;
use AdultCore\Installer\InstallService;
use AdultCore\Installer\InstallInput;
use AdultCore\Installer\InstallationGate;
use AdultCore\Website\SiteSchema;
use AdultCore\Website\PageRepository;
use AdultCore\Website\PageRevisionSchema;
use AdultCore\Website\PageNavigationSchema;
use AdultCore\Website\PageHistorySchema;
use AdultCore\Website\SiteIdentity;
use AdultCore\Website\SiteIdentitySchema;
use AdultCore\Member\MemberSafetySchema;
use AdultCore\Member\LocalMemberSafety;
use AdultCore\Design\DesignSchema;
use AdultCore\Design\HighlightSchema;
use AdultCore\Design\DesignRepository;
use AdultCore\Design\CutoutPlacement;
use AdultCore\Member\MemberSchema;
use AdultCore\Creator\CreatorSchema;
use AdultCore\Creator\LocalCreators;
use AdultCore\Creator\CreatorReviewSchema;
use AdultCore\Creator\CreatorFeedbackSchema;
use AdultCore\Creator\CreatorFeedbackHistory;
use AdultCore\Creator\CreatorDraftReview;
use AdultCore\Creator\CreatorMediaSchema;
use AdultCore\Creator\CreatorTakedownSchema;
use AdultCore\Creator\CreatorTakedownCases;
use AdultCore\Creator\CreatorVideoSchema;
use AdultCore\Creator\CreatorVideoIntake;
use AdultCore\Creator\CreatorVideoJobSchema;
use AdultCore\Creator\CreatorVideoProcessingSchema;
use AdultCore\Creator\CreatorVideoReviewSchema;
use AdultCore\Creator\CreatorVideoRegistrationSchema;
use AdultCore\Creator\CreatorEvidenceRetentionSchema;
use AdultCore\Creator\CreatorEvidenceRetention;
use AdultCore\Creator\CreatorGalleryPresentationSchema;
use AdultCore\Creator\CreatorGalleryPresentation;
use AdultCore\Creator\CreatorTakedownAppealSchema;
use AdultCore\Creator\CreatorTakedownAppeals;
use AdultCore\Creator\CreatorVideoJobQueue;
use AdultCore\Member\MemberEmailSchema;
use AdultCore\Member\EmailConfirmations;
use AdultCore\Member\PasswordRecovery;
use AdultCore\Member\PasswordRecoverySchema;
use AdultCore\Member\MemberAccounts;
use AdultCore\Member\MemberNotificationSchema;
use AdultCore\Theme\ThemeCustomizationSchema;
use AdultCore\Theme\ThemeCustomizationMutex;
use AdultCore\Member\MemberCollectionsSchema;
use AdultCore\Membership\MembershipSchema;
use AdultCore\Membership\Entitlements;
use AdultCore\Membership\MemberLibrary;
use AdultCore\Membership\MemberSavedContent;
use AdultCore\Membership\TierCatalog;
use AdultCore\Membership\MemberSubscriptionSummary;
use AdultCore\Moderation\ModerationSchema;
use AdultCore\Moderation\MediaScanSchema;
use AdultCore\Moderation\MediaScanRegistry;
use AdultCore\Media\PrivateMedia;
use AdultCore\Media\ContentScheduleSchema;
use AdultCore\Verification\VerificationSchema;
use AdultCore\Verification\VerificationRegistry;
use AdultCore\Verification\PerformerConsentScopeSchema;
use AdultCore\Verification\PerformerConsentScope;
use AdultCore\Billing\BillingSchema;
use AdultCore\Moderation\ModerationRepository;

if (getenv('AC_TEST_DB_CONFIRM') !== 'YES_THIS_IS_A_DISPOSABLE_DATABASE') {
    fwrite(STDERR, "Refusing to run: disposable test database confirmation is missing.\n");
    exit(2);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "MySQL PDO extension required for integration test.\n");
    exit(2);
}
$host = getenv('AC_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('AC_TEST_DB_PORT') ?: '3306';
$name = getenv('AC_TEST_DB_NAME');
$user = getenv('AC_TEST_DB_USER');
$pass = getenv('AC_TEST_DB_PASSWORD');
if (!is_string($name) || !is_string($user) || !is_string($pass) || $name === '' || $user === '') {
    throw new RuntimeException('Test DB environment variables are missing.');
}
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
Schema::assertFresh($pdo); // Prevent any chance of modifying an existing Adult Core installation.
$root = sys_get_temp_dir() . '/adult-core-db-test-' . bin2hex(random_bytes(8));
mkdir($root);
mkdir($root . '/config');
mkdir($root . '/install');
mkdir($root . '/storage');
mkdir($root . '/public');
foreach (['index.php','router.php','.htaccess'] as $webFile) {
    copy(dirname(__DIR__) . '/public/' . $webFile, $root . '/public/' . $webFile);
}
mkdir($root . '/config/editions');
foreach (['lite','pro'] as $editionFile) copy(dirname(__DIR__).'/config/editions/'.$editionFile.'.json', $root.'/config/editions/'.$editionFile.'.json');
$inputs = [
    'license_key' => 'ABCD-EF12-3456-7890', 'license_domain' => '127.0.0.1',
    'db_host' => $host, 'db_port' => (int) $port, 'db_name' => $name,
    'db_user' => $user, 'db_password' => $pass,
    'site_name' => 'Disposable Integration Site',
    'admin_email' => 'owner@example.test',
    'admin_password' => 'super-secret-example-password',
];
try {
    $freshDatabaseClient = new \AdultCore\Licensing\CajunWebClient(static function (string $body): array {
        $request = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        return ['status' => 200, 'body' => ($request['product_id'] ?? null) === \AdultCore\Licensing\CajunWebClient::SKU_LITE_ONCE
            ? '{"authorized":true}' : '{"authorized":false}'];
    });
    foreach ([
        'TABLE' => 'CREATE TABLE other_app_fixture (id INT PRIMARY KEY) ENGINE=InnoDB',
        'VIEW' => 'CREATE VIEW other_app_fixture AS SELECT 73 AS id',
    ] as $type => $create) {
        $pdo->exec($create);
        try {
            if ($type === 'TABLE') {
                $pdo->exec('INSERT INTO other_app_fixture (id) VALUES (73)');
            }
            try {
                (new InstallService($root, $freshDatabaseClient))->install($inputs);
                throw new RuntimeException('Installer accepted a database containing a foreign ' . $type . '.');
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== Schema::DATABASE_NOT_EMPTY) {
                    throw $error;
                }
            }
            $objects = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            if ($objects !== ['other_app_fixture']
                || (int) $pdo->query('SELECT id FROM other_app_fixture')->fetchColumn() !== 73) {
                throw new RuntimeException('Rejected installation changed the foreign database object or added an Adult Core table.');
            }
            if (file_exists($root . '/config/database.php') || file_exists($root . '/config/app-key.php')
                || file_exists($root . '/config/license.php') || file_exists($root . '/storage/license-cache.json')
                || file_exists($root . '/storage/install-state.json')) {
                throw new RuntimeException('Rejected installation wrote private installation state.');
            }
        } finally {
            $pdo->exec('DROP ' . $type . ' other_app_fixture');
        }
        Schema::assertFresh($pdo);
    }

    // The same single-line UTF-8 name policy applies to fresh installation,
    // BEFORE transmitting any paid key or opening the installation database.
    foreach (["Bad\x00Name","Line\nBreak",'Trailing name'."\0"] as $invalidName) {
        $candidate=$inputs;
        $candidate['site_name']=$invalidName;
        try {
            InstallInput::validateForService($candidate);
            throw new RuntimeException('Invalid installer brand was accepted.');
        } catch (\InvalidArgumentException $e) {
            if ($e->getMessage()==='Invalid installer brand was accepted.') throw $e;
        }
    }
    // Separate SQL sessions must contend for the same selected schema, even
    // when no filesystem lock is shared. The actual installer uses its own PDO.
    $provisioning=\AdultCore\Database\ProvisioningLock::acquire($pdo);
    try {
        $provisioning->assertHeld();
        try {
            \AdultCore\Database\ProvisioningLock::acquire($pdo);
            throw new RuntimeException('Reentrant provisioning unexpectedly accepted.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(),'Another database provisioning operation')) throw $error;
        }
        try {
            (new InstallService($root, new \AdultCore\Licensing\CajunWebClient(
                static function(string $body):array {
                    $payload=json_decode($body,true,8,JSON_THROW_ON_ERROR);
                    return ['status'=>200,'body'=>(($payload['product_id']??'')===\AdultCore\Licensing\CajunWebClient::SKU_LITE_ONCE
                        ? '{"authorized":true}' : '{"authorized":false}')];
                }
            )))->install($inputs);
            throw new RuntimeException('Concurrent installer unexpectedly accepted.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(),'Another database provisioning operation')) throw $error;
        }
        Schema::assertFresh($pdo);
        if (file_exists($root.'/config/database.php') || file_exists($root.'/config/app-key.php')
            || file_exists($root.'/storage/install-state.json')) {
            throw new RuntimeException('Contending installer published private state.');
        }
        $provisioning->assertHeld();
    } finally {
        $provisioning->release();
    }
    $probe=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $probeLock=\AdultCore\Database\ProvisioningLock::acquire($probe);
    $probeLock->assertHeld();
    $probeLock->release();
    $probe=null;

    // Explicit rejection must occur before MySQL schema creation.
    try {
        (new InstallService($root, new \AdultCore\Licensing\CajunWebClient(
            static fn(string $body): array => ['status'=>200, 'body'=>'{"authorized":false}']
        )))->install($inputs, 'lite');
        throw new RuntimeException('Rejected vendor license was accepted before installation.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'License not authorized')) throw $error;
    }
    Schema::assertFresh($pdo); // No tables may be created for a denied license.
    // Even two valid responses from the issuer must not choose an arbitrary
    // edition or create any tables. Customer entitlements must be unambiguous.
    try {
        (new InstallService($root, new \AdultCore\Licensing\CajunWebClient(
            static function (string $body): array {
                $sku = json_decode($body, true, 8, JSON_THROW_ON_ERROR)['product_id'] ?? '';
                return ['status' => 200, 'body' => json_encode([
                    'authorized' => in_array($sku, [
                        \AdultCore\Licensing\CajunWebClient::SKU_LITE_ONCE,
                        \AdultCore\Licensing\CajunWebClient::SKU_PRO_ONCE,
                    ], true),
                ], JSON_THROW_ON_ERROR)];
            }
        )))->install($inputs, 'lite');
        throw new RuntimeException('Duplicate vendor product grants were accepted.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'multiple products')) throw $error;
    }
    Schema::assertFresh($pdo);
    if (is_file($root.'/config/license.php') || is_file($root.'/storage/install-state.json')) {
        throw new RuntimeException('Duplicate product grant wrote installation state.');
    }

    // Mixed success and temporary issuer failure must not create any schema.
    // Product uniqueness is unverified until all six SKU checks complete.
    try {
        (new InstallService($root, new \AdultCore\Licensing\CajunWebClient(
            static function (string $body): array {
                $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
                $sku = $payload['product_id'] ?? '';
                if ($sku === \AdultCore\Licensing\CajunWebClient::SKU_PRO_MONTH) {
                    return ['status' => 503, 'body' => '{}'];
                }
                return ['status' => 200, 'body' => json_encode([
                    'authorized' => $sku === \AdultCore\Licensing\CajunWebClient::SKU_LITE_ONCE,
                ], JSON_THROW_ON_ERROR)];
            }
        )))->install($inputs, 'lite');
        throw new RuntimeException('Ambiguous vendor response was accepted during installation.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'temporarily unavailable')) throw $error;
    }
    Schema::assertFresh($pdo); // No tables may be created for an inconclusive SKU.
    if (is_file($root.'/config/license.php') || is_file($root.'/storage/install-state.json')) {
        throw new RuntimeException('Ambiguous license wrote installation state.');
    }

    // A Pro key cannot silently install Lite just because the host lacks a Pro agent.
    chmod($root.'/storage',0755);
    clearstatcache(true,$root.'/storage');
    try {
        (new InstallService($root, new \AdultCore\Licensing\CajunWebClient(
            static function(string $body): array {
                $payload=json_decode($body,true,8,JSON_THROW_ON_ERROR);
                return ['status'=>200,'body'=>(($payload['product_id']??'')===\AdultCore\Licensing\CajunWebClient::SKU_PRO_ONCE)
                    ? '{"authorized":true}' : '{"authorized":false}'];
            }
        )))->install($inputs, 'lite');
        throw new RuntimeException('Pro license was allowed to downgrade to Lite.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'lacks required capabilities:')
            || !str_contains($error->getMessage(), 'pro_private_storage_permissions')) throw $error;
    }
    Schema::assertFresh($pdo); // A Pro license on Lite capabilities must leave no tables.

    if (is_file($root.'/config/license.php') || is_file($root.'/storage/install-state.json')) {
        throw new RuntimeException('Denied license wrote completion data.');
    }
    (new InstallService($root, new \AdultCore\Licensing\CajunWebClient(
        static function (string $body): array {
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            if (!in_array(($payload['product_id'] ?? null), array_keys(\AdultCore\Licensing\CajunWebClient::products()), true)
                || ($payload['license_key'] ?? null) !== 'ABCD-EF12-3456-7890'
                || ($payload['domain'] ?? null) !== '127.0.0.1') throw new RuntimeException('Test license validation contract mismatch.');
            return ['status' => 200, 'body' => (($payload['product_id'] ?? '') === \AdultCore\Licensing\CajunWebClient::SKU_LITE_ONCE ? '{"authorized":true}' : '{"authorized":false}')];
        }
    )))->install($inputs, 'lite');
    if ((new \AdultCore\Licensing\LicenseManager($root))->status('127.0.0.1') !== 'valid') {
        throw new RuntimeException('Completed installation did not persist a valid signed license.');
    }
    $gate = new InstallationGate($root);
    if ($gate->status() !== InstallationGate::CLEANUP_REQUIRED) {
        throw new RuntimeException('Gate did not enforce installer cleanup.');
    }
    $account = $pdo->query("SELECT email, password_hash, role FROM ac_users LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($account) || $account['role'] !== 'admin' || $account['email'] !== 'owner@example.test'
        || !password_verify('super-secret-example-password', $account['password_hash'])) {
        throw new RuntimeException('Administrator bootstrap did not verify.');
    }
    $edition = $pdo->query('SELECT edition FROM ac_installations WHERE id = 1')->fetchColumn();
    if ($edition !== 'lite') {
        throw new RuntimeException('Persisted edition mismatch.');
    }
    // Verify runtime authentication against actual installed schema/config.
    $auth = new AdminAccounts(Connection::open($root));
    $valid = $auth->verifyCredentials('OWNER@EXAMPLE.TEST', 'super-secret-example-password');
    if (!is_array($valid) || $valid['role'] !== 'admin' || $valid['email'] !== 'owner@example.test') {
        throw new RuntimeException('Real MySQL administrator login failed.');
    }
    if ($auth->verifyCredentials('owner@example.test', 'incorrect-password') !== null
        || $auth->verifyCredentials('missing@example.test', 'super-secret-example-password') !== null) {
        throw new RuntimeException('Incorrect/unknown credentials were accepted.');
    }
    $pdo->prepare('UPDATE ac_users SET role = ? WHERE id = ?')->execute(['member', $valid['id']]);
    if ($auth->verifyCredentials('owner@example.test', 'super-secret-example-password') !== null
        || $auth->authorizedById($valid['id']) !== null) {
        throw new RuntimeException('Revoked administrator role still grants access.');
    }
    $pdo->prepare('UPDATE ac_users SET role = ? WHERE id = ?')->execute(['admin', $valid['id']]);
    if ($auth->authorizedById($valid['id']) === null) {
        throw new RuntimeException('Restored administrator role not recognized.');
    }
    // Authenticator MFA is installed with the base schema and remains additive.
    \AdultCore\Auth\AdminMfaSchema::migrate($pdo);
    \AdultCore\Auth\AdminMfaSchema::migrate($pdo);
    $mfa = new \AdultCore\Auth\AdminMfa($pdo,$root);
    if (!$mfa->ready() || $mfa->enabledFor((int)$valid['id'])) {
        throw new RuntimeException('Fresh administrator MFA schema was not prepared correctly.');
    }
    $secret = $mfa->newSecret();
    $code = \AdultCore\Auth\Totp::code($secret,intdiv(time(),30));
    $recovery = $mfa->enable((int)$valid['id'],$secret,$code);
    if (count($recovery)!==10 || !$mfa->enabledFor((int)$valid['id']) || $mfa->remainingRecoveryCodes((int)$valid['id'])!==10) {
        throw new RuntimeException('MFA enrollment failed on real MySQL.');
    }
    if ($mfa->consume((int)$valid['id'],$code)) throw new RuntimeException('Authenticator code replay allowed.');
    if (!$mfa->consume((int)$valid['id'],$recovery[0]) || $mfa->consume((int)$valid['id'],$recovery[0])
        || $mfa->remainingRecoveryCodes((int)$valid['id'])!==9) {
        throw new RuntimeException('Recovery codes were not consumed exactly once.');
    }
    $pdo->prepare('DELETE FROM ac_admin_mfa WHERE user_id=?')->execute([(int)$valid['id']]);
    try {$mfa->enabledFor((int)$valid['id']);throw new RuntimeException('Missing enabled MFA row silently disabled protection.');}
    catch (RuntimeException $e) {if (str_contains($e->getMessage(),'silently')) throw $e;}
    // Restore a valid factor row to exercise the supported disabling path.
    $secret=$mfa->newSecret();
    $code=\AdultCore\Auth\Totp::code($secret,intdiv(time(),30));
    $mfa->enable((int)$valid['id'],$secret,$code);
    $mfa->disable((int)$valid['id']);
    if ($mfa->enabledFor((int)$valid['id']))throw new RuntimeException('MFA disable did not clear enforcement state.');
    // M6/M7 additive migrations and site/member access against actual MySQL.
    SiteSchema::migrate($pdo);
    SiteSchema::migrate($pdo);  // Repeat-safe.
    SiteIdentitySchema::migrate($pdo);
    SiteIdentitySchema::migrate($pdo);
    $identity=new SiteIdentity($pdo);
    if ($identity->current()!==['site_name'=>'Disposable Integration Site','revision'=>1]) {
        throw new RuntimeException('Local brand migration changed original installer name.');
    }
    $identity->rename('Local <Club> & More',1);
    if ($identity->current()!==['site_name'=>'Local <Club> & More','revision'=>2]) {
        throw new RuntimeException('Local brand revision was not persisted.');
    }
    foreach ([
        static fn()=> $identity->rename('Stale overwrite',1),
        static fn()=> $identity->rename("Bad\nBrand",2),
    ] as $badChange) {
        try {
            $badChange();
            throw new RuntimeException('Unsafe or stale branding change was accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Unsafe or stale branding change was accepted.') throw $e;
        }
    }
    $identity->rename('Disposable Integration Site',2);
    if ($identity->current()['revision']!==3) {
        throw new RuntimeException('Local brand repeat-edit revision failed.');
    }
    PageRevisionSchema::migrate($pdo);
    PageRevisionSchema::migrate($pdo); // Legacy and interrupted updates are repeat-safe.
    $revisionColumns=$pdo->query("SHOW COLUMNS FROM ac_pages LIKE 'revision'")->fetchAll(PDO::FETCH_ASSOC);
    if (count($revisionColumns)!==1) throw new RuntimeException('Page revision migration is not repeat-safe.');
    PageNavigationSchema::migrate($pdo);
    PageNavigationSchema::migrate($pdo);
    PageHistorySchema::migrate($pdo);
    PageHistorySchema::migrate($pdo);
    $initialHistory=(int)$pdo->query("SELECT COUNT(*) FROM ac_page_history WHERE slug='home'")->fetchColumn();
    if ($initialHistory!==1) throw new RuntimeException('Legacy homepage history backfill duplicated or vanished.');
    foreach (['show_in_menu','nav_position'] as $column) {
        $columnCheck=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_pages' AND COLUMN_NAME=?");
        $columnCheck->execute([$column]);
        if ((int)$columnCheck->fetchColumn()!==1) throw new RuntimeException('Navigation upgrade missing column.');
    }
    DesignSchema::migrate($pdo);
    DesignSchema::migrate($pdo);
    CutoutPlacement::migrate($pdo);
    CutoutPlacement::migrate($pdo); // Interrupted/previous upgrades must be restart-safe.
    HighlightSchema::migrate($pdo);
    HighlightSchema::migrate($pdo);
    // Real SQL coverage for the additive private visual draft table.
    \AdultCore\Design\VisualLayoutDrafts::migrate($pdo);
    $drafts=new \AdultCore\Design\VisualLayoutDrafts($pdo);
    $initialDraft=$drafts->load();
    if ($initialDraft['revision']!==1 || $initialDraft['layout']!==\AdultCore\Design\VisualLayout::empty()) {
        throw new RuntimeException('Private visual layout default draft missing.');
    }
    $newLayout=['version'=>1,'rows'=>[['columns'=>[['width'=>12,'elements'=>[
        ['type'=>'text','text'=>'Local website draft','size'=>24,'align'=>'left']
    ]]],'gap'=>16]]];
    $layoutJson=json_encode($newLayout,JSON_THROW_ON_ERROR);
    $drafts->save($layoutJson,1);
    \AdultCore\Design\VisualLayoutDrafts::migrate($pdo);
    if ($drafts->load()!==['revision'=>2,'layout'=>$newLayout]) {
        throw new RuntimeException('Repeated migration changed the saved visual draft.');
    }
    $refused=false;
    try {$drafts->save($layoutJson,1);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'another session');}
    if (!$refused) throw new RuntimeException('Stale layout draft was accepted.');
    $invalid=$newLayout;
    $invalid['rows'][0]['columns'][0]['elements'][]=['type'=>'image','asset_id'=>9007199254740991,'width'=>80,'alt'=>'Missing'];
    $refused=false;
    try {$drafts->save(json_encode($invalid,JSON_THROW_ON_ERROR),2);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'existing local design image');}
    if (!$refused || $drafts->load()!==['revision'=>2,'layout'=>$newLayout]) {
        throw new RuntimeException('Rejected layout changed the saved draft.');
    }

    \AdultCore\Design\PageVisualLayouts::migrate($pdo);
    $pageLayouts=new \AdultCore\Design\PageVisualLayouts($pdo);
    $homeId=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='home'")->fetchColumn();
    $refused=false;
    try {$pageLayouts->load($homeId);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'non-home');}
    if (!$refused) throw new RuntimeException('Non-home layout repository accepted homepage ID.');
    $pdo->exec("INSERT INTO ac_pages(slug,title,body,status,updated_at,created_at)
        VALUES ('layout-fixture-one','Layout fixture one','Text','draft',UTC_TIMESTAMP(),UTC_TIMESTAMP()),
               ('layout-fixture-two','Layout fixture two','Text','draft',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $pageOne=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='layout-fixture-one'")->fetchColumn();
    $pageTwo=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='layout-fixture-two'")->fetchColumn();
    if ($pageLayouts->load($pageOne)!==['revision'=>0,'layout'=>\AdultCore\Design\VisualLayout::empty()]) {
        throw new RuntimeException('New page visual draft not empty.');
    }
    $pageLayouts->save($pageOne,$layoutJson,0);
    $secondLayout=$newLayout;
    $secondLayout['rows'][0]['columns'][0]['elements'][0]['text']='Second page only';
    $pageLayouts->save($pageTwo,json_encode($secondLayout,JSON_THROW_ON_ERROR),0);
    \AdultCore\Design\PageVisualLayouts::migrate($pdo);
    if ($pageLayouts->load($pageOne)!==['revision'=>1,'layout'=>$newLayout]
        || $pageLayouts->load($pageTwo)!==['revision'=>1,'layout'=>$secondLayout]
        || $drafts->load()!==['revision'=>2,'layout'=>$newLayout]) {
        throw new RuntimeException('Page visual drafts were not isolated.');
    }
    $refused=false;
    try {$pageLayouts->save($pageOne,$layoutJson,0);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'another session');}
    if (!$refused) throw new RuntimeException('Duplicate first page draft accepted.');
    $pageLayouts->save($pageOne,$layoutJson,1);
    $refused=false;
    try {$pageLayouts->save($pageOne,$layoutJson,1);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'another session');}
    if (!$refused||$pageLayouts->load($pageOne)['revision']!==2) throw new RuntimeException('Stale page layout overwrite accepted.');

    \AdultCore\Design\PageVisualLayouts::migratePublication($pdo);
    if ($pageLayouts->snapshot($pageOne,false)!==null) throw new RuntimeException('Migration automatically published private page.');
    $pageLayouts->publish($pageOne,2);
    if ($pageLayouts->snapshot($pageOne)!==null||$pageLayouts->snapshot($pageOne,false)!==['revision'=>2,'layout'=>$newLayout]) {
        throw new RuntimeException('Draft CMS page bypassed publication gate.');
    }
    $pdo->prepare("UPDATE ac_pages SET status='published' WHERE id=?")->execute([$pageOne]);
    if ($pageLayouts->snapshot($pageOne)!==['revision'=>2,'layout'=>$newLayout]||$pageLayouts->snapshot($pageTwo)!==null) {
        throw new RuntimeException('Per-page public snapshot was not isolated.');
    }
    $pdo->prepare("INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES (?,'image/png',120,0,UTC_TIMESTAMP())")
        ->execute([bin2hex(random_bytes(20)).'.png']);
    $pageAsset=(int)$pdo->lastInsertId();
    $pageWithImage=$secondLayout;
    $pageWithImage['rows'][0]['background_hex']='#352238';
    $pageWithImage['rows'][0]['background_asset_id']=$pageAsset;
    $pageWithImage['rows'][0]['background_fit']='cover';
    $pageWithImage['rows'][0]['background_opacity']=40;
    $missingBackground=$pageWithImage;
    $missingBackground['rows'][0]['background_asset_id']=9007199254740991;
    $refused=false;
    try {$pageLayouts->save($pageOne,json_encode($missingBackground,JSON_THROW_ON_ERROR),2);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'existing local design image');}
    if (!$refused||$pageLayouts->load($pageOne)['revision']!==2) throw new RuntimeException('Missing background image accepted.');
    $pageLayouts->save($pageOne,json_encode($pageWithImage,JSON_THROW_ON_ERROR),2);
    $refused=false;
    try {$pageLayouts->publish($pageOne,3);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'not approved');}
    if (!$refused||$pageLayouts->snapshot($pageOne)!==['revision'=>2,'layout'=>$newLayout]) throw new RuntimeException('Unsafe page publication altered public snapshot.');
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=1 WHERE id=?')->execute([$pageAsset]);
    if ($pageLayouts->publicAsset($pageOne,$pageAsset)!==null) throw new RuntimeException('Unpublished draft image exposed.');
    $pageLayouts->publish($pageOne,3);
    if ($pageLayouts->publicAsset($pageOne,$pageAsset)===null||$pageLayouts->publicAsset($pageTwo,$pageAsset)!==null
        || (new DesignRepository($pdo))->publicAsset($pageAsset)!==null) throw new RuntimeException('Page asset authorization not scoped.');
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=0 WHERE id=?')->execute([$pageAsset]);
    if ($pageLayouts->publicAsset($pageOne,$pageAsset)!==null) throw new RuntimeException('Revoked page asset still public.');
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=1 WHERE id=?')->execute([$pageAsset]);
    $pdo->prepare("UPDATE ac_pages SET status='draft' WHERE id=?")->execute([$pageOne]);
    if ($pageLayouts->publicAsset($pageOne,$pageAsset)!==null||$pageLayouts->snapshot($pageOne)!==null) throw new RuntimeException('Unpublished CMS page still public.');
    $pageLayouts->unpublish($pageOne,3);
    if ($pageLayouts->snapshot($pageOne,false)!==null||$pageLayouts->load($pageOne)!==['revision'=>3,'layout'=>$pageWithImage]) throw new RuntimeException('Unpublishing page layout altered saved draft.');
    $pdo->prepare('DELETE FROM ac_design_assets WHERE id=?')->execute([$pageAsset]);


    \AdultCore\Design\VisualSectionLibrary::migrate($pdo);
    $library=new \AdultCore\Design\VisualSectionLibrary($pdo);
    $sectionId=$library->saveFromDraft($pageTwo,1,0,'Second page section');
    $homeSectionId=$library->saveFromDraft(null,2,0,'Homepage section');
    \AdultCore\Design\VisualSectionLibrary::migrate($pdo);
    $sections=$library->all();
    if (count($sections)!==2||$sections[0]!==['id'=>$homeSectionId,'name'=>'Homepage section','row'=>$newLayout['rows'][0]]
        ||$sections[1]!==['id'=>$sectionId,'name'=>'Second page section','row'=>$secondLayout['rows'][0]]) {
        throw new RuntimeException('Reusable layout library did not preserve independent section copies.');
    }
    $refused=false;
    try {$library->saveFromDraft($pageTwo,0,0,'Stale section');} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'changed');}
    if (!$refused) throw new RuntimeException('Stale section source accepted.');
    $library->rename($homeSectionId,'Homepage section','Renamed homepage section');
    $library->rename($homeSectionId,'Renamed homepage section','Renamed homepage section');
    $refused=false;
    try {$library->rename($homeSectionId,'Homepage section','Stale name');} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'name changed');}
    if (!$refused) throw new RuntimeException('Stale section rename accepted.');
    $sectionCopy=$library->duplicate($homeSectionId,'Independent section');
    $sections=$library->all();
    if ($sectionCopy===$homeSectionId||$sections[0]!==['id'=>$sectionCopy,'name'=>'Independent section','row'=>$newLayout['rows'][0]]
        ||$sections[1]!==['id'=>$homeSectionId,'name'=>'Renamed homepage section','row'=>$newLayout['rows'][0]]) throw new RuntimeException('Independent section copy failed.');
    $library->delete($sectionCopy);
    $library->delete($homeSectionId);
    $library->delete($sectionId);
    if ($library->all()!==[]||$pageLayouts->load($pageTwo)!==['revision'=>1,'layout'=>$secondLayout]) {
        throw new RuntimeException('Library deletion modified source draft.');
    }


    \AdultCore\Design\VisualNavigation::migrate($pdo);
    $customNav=new \AdultCore\Design\VisualNavigation($pdo);
    if ($customNav->publishedMenu()!==null) throw new RuntimeException('Migration changed default navigation.');
    $navItems=[['page_id'=>$pageTwo,'label'=>'Second custom'],['page_id'=>$pageOne,'label'=>'']];
    $navJson=json_encode($navItems,JSON_THROW_ON_ERROR);
    $customNav->save($navJson,1);
    if ($customNav->publishedMenu()!==null) throw new RuntimeException('Private navigation draft exposed.');
    $customNav->publish(2);
    $pdo->prepare("UPDATE ac_pages SET status='published',show_in_menu=1 WHERE id IN (?,?)")->execute([$pageOne,$pageTwo]);
    if ($customNav->publishedMenu()!==[['slug'=>'layout-fixture-two','title'=>'Second custom'],['slug'=>'layout-fixture-one','title'=>'Layout fixture one']]) throw new RuntimeException('Custom menu order or label incorrect.');
    $customNav->save('[]',2);
    if (count($customNav->publishedMenu())!==2) throw new RuntimeException('Draft save modified public menu.');
    $pdo->prepare("UPDATE ac_pages SET status='draft' WHERE id=?")->execute([$pageTwo]);
    $pdo->prepare("UPDATE ac_pages SET show_in_menu=0 WHERE id=?")->execute([$pageOne]);
    if ($customNav->publishedMenu()!==[]) throw new RuntimeException('Hidden or draft page exposed by menu.');
    $refused=false;
    try {$customNav->publish(2);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'another session');}
    if (!$refused) throw new RuntimeException('Stale menu publication accepted.');
    $customNav->reset(2);
    if ($customNav->publishedMenu()!==null||$customNav->load()['items']!==[]) throw new RuntimeException('Default navigation restore changed saved draft.');

    $pdo->prepare("UPDATE ac_pages SET status='published',show_in_menu=1 WHERE id IN (?,?)")->execute([$pageOne,$pageTwo]);
    $nestedNav=[['page_id'=>$pageOne,'label'=>'Parent'],['page_id'=>$pageTwo,'label'=>'Child','parent_id'=>$pageOne]];
    $customNav->save(json_encode($nestedNav,JSON_THROW_ON_ERROR),3);
    $customNav->publish(4);
    $expectedNav=[['slug'=>'layout-fixture-one','title'=>'Parent','children'=>[['slug'=>'layout-fixture-two','title'=>'Child']]]];
    if ($customNav->publishedMenu()!==$expectedNav) throw new RuntimeException('Nested navigation publication failed.');
    $pdo->prepare("UPDATE ac_pages SET show_in_menu=0 WHERE id=?")->execute([$pageOne]);
    if ($customNav->publishedMenu()!==[]) throw new RuntimeException('Hidden dropdown parent exposed its children.');
    $pdo->prepare("UPDATE ac_pages SET show_in_menu=1 WHERE id=?")->execute([$pageOne]);
    $pdo->prepare("UPDATE ac_pages SET status='draft' WHERE id=?")->execute([$pageTwo]);
    if ($customNav->publishedMenu()!==[['slug'=>'layout-fixture-one','title'=>'Parent']]) throw new RuntimeException('Draft dropdown child exposed.');
    $customNav->reset(4);

    $pdo->prepare('DELETE FROM ac_pages WHERE id IN (?,?)')->execute([$pageOne,$pageTwo]);
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_page_visual_layouts')->fetchColumn()!==0) throw new RuntimeException('Removed CMS page retained orphan layout.');


    \AdultCore\Design\VisualLayoutHistory::migrate($pdo);
    $history=new \AdultCore\Design\VisualLayoutHistory($pdo);
    if (array_map('intval',array_column($history->all(null),'revision'))!==[2]) throw new RuntimeException('Visual history did not backfill current draft.');
    $changedLayout=$newLayout;
    $changedLayout['rows'][0]['columns'][0]['elements'][0]['text']='History test';
    $drafts->save(json_encode($changedLayout,JSON_THROW_ON_ERROR),2);
    $history->restore(null,3,2);
    if ($drafts->load()!==['revision'=>4,'layout'=>$newLayout]||
        array_map('intval',array_column($history->all(null),'revision'))!==[4,3,2]) {
        throw new RuntimeException('Private revision restore did not create a new revision.');
    }
    $refused=false;
    try {$history->restore(null,3,2);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'another session');}
    if (!$refused||$drafts->load()['revision']!==4) throw new RuntimeException('Stale history restore succeeded.');
    // Keep existing later homepage publication fixture's expected revision,
    // testing history on isolated temporary data before resetting the fixture.
    $pdo->prepare('DELETE FROM ac_visual_layout_history WHERE page_scope=?')->execute([$homeId]);
    $pdo->prepare('UPDATE ac_visual_layout_drafts SET revision=2,layout_json=? WHERE id=1')->execute([$layoutJson]);
    \AdultCore\Design\VisualLayoutHistory::migrate($pdo);


    \AdultCore\Design\GlobalVisualLayouts::migrate($pdo);
    $global=new \AdultCore\Design\GlobalVisualLayouts($pdo);
    if ($global->snapshot('header')!==null||$global->snapshot('footer')!==null
        ||$global->load('header')!==['revision'=>1,'layout'=>\AdultCore\Design\VisualLayout::empty()]) {
        throw new RuntimeException('Global layout migration changed public site.');
    }
    $global->save('header',$layoutJson,1);
    $global->publish('header',2);
    $footerLayout=$newLayout;
    $footerLayout['rows'][0]['columns'][0]['elements'][0]['text']='Footer fixture';
    $global->save('footer',json_encode($footerLayout,JSON_THROW_ON_ERROR),1);
    \AdultCore\Design\GlobalVisualLayouts::migrate($pdo);
    if ($global->snapshot('header')!==['revision'=>2,'layout'=>$newLayout]||$global->snapshot('footer')!==null
        ||$global->load('footer')!==['revision'=>2,'layout'=>$footerLayout]) {
        throw new RuntimeException('Global region draft or publication was not isolated.');
    }
    $refused=false;
    try {$global->save('header',$layoutJson,1);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'another session');}
    if (!$refused) throw new RuntimeException('Stale global draft overwrite accepted.');
    $pdo->prepare("INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES (?,'image/png',120,0,UTC_TIMESTAMP())")
        ->execute([bin2hex(random_bytes(20)).'.png']);
    $globalAsset=(int)$pdo->lastInsertId();
    $footerLayout['rows'][0]['background_asset_id']=$globalAsset;
    $global->save('footer',json_encode($footerLayout,JSON_THROW_ON_ERROR),2);
    $refused=false;
    try {$global->publish('footer',3);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'not approved');}
    if (!$refused||$global->publicAsset('footer',$globalAsset)!==null) throw new RuntimeException('Private global image exposed.');
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=1 WHERE id=?')->execute([$globalAsset]);
    $global->publish('footer',3);
    if ($global->publicAsset('footer',$globalAsset)===null||$global->publicAsset('header',$globalAsset)!==null) {
        throw new RuntimeException('Global image authorization is not region scoped.');
    }
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=0 WHERE id=?')->execute([$globalAsset]);
    if ($global->publicAsset('footer',$globalAsset)!==null) throw new RuntimeException('Revoked global asset still exposed.');
    $global->unpublish('footer',3);
    if ($global->snapshot('footer')!==null||$global->load('footer')!==['revision'=>3,'layout'=>$footerLayout]
        ||$global->snapshot('header')!==['revision'=>2,'layout'=>$newLayout]) {
        throw new RuntimeException('Global unpublish modified draft or another region.');
    }
    \AdultCore\Design\GlobalVisualLayoutHistory::migrate($pdo);
    $globalHistory=new \AdultCore\Design\GlobalVisualLayoutHistory($pdo);
    if (array_map('intval',array_column($globalHistory->all('header'),'revision'))!==[2]
        ||array_map('intval',array_column($globalHistory->all('footer'),'revision'))!==[3]) {
        throw new RuntimeException('Shared history migration failed to backfill region drafts.');
    }
    $editedHeader=$newLayout;
    $editedHeader['rows'][0]['columns'][0]['elements'][0]['text']='Changed shared header draft';
    $global->save('header',json_encode($editedHeader,JSON_THROW_ON_ERROR),2);
    if ($global->load('header')!==['revision'=>3,'layout'=>$editedHeader]
        ||$global->snapshot('header')!==['revision'=>2,'layout'=>$newLayout]) {
        throw new RuntimeException('Shared header edit changed its published snapshot.');
    }
    $globalHistory->restore('header',3,2);
    if ($global->load('header')!==['revision'=>4,'layout'=>$newLayout]
        ||$global->snapshot('header')!==['revision'=>2,'layout'=>$newLayout]
        ||array_map('intval',array_column($globalHistory->all('header'),'revision'))!==[4,3,2]
        ||array_map('intval',array_column($globalHistory->all('footer'),'revision'))!==[3]) {
        throw new RuntimeException('Shared history restore changed another region or publication.');
    }
    $refused=false;
    try {$globalHistory->restore('header',3,2);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'another session');}
    if (!$refused||$global->load('header')['revision']!==4) throw new RuntimeException('Stale shared history restore succeeded.');
    $sectionLibrary=new \AdultCore\Design\VisualSectionLibrary($pdo);
    $globalSectionId=$sectionLibrary->saveFromDraft(null,4,0,'Shared header section','header');
    $globalSections=$sectionLibrary->all();
    if ($globalSections[0]!==['id'=>$globalSectionId,'name'=>'Shared header section','row'=>$newLayout['rows'][0]]) {
        throw new RuntimeException('Shared region section copy not preserved.');
    }
    $sectionLibrary->delete($globalSectionId);
    for ($rev=4;$rev<36;$rev++) $global->save('header',$layoutJson,$rev);
    if (array_map('intval',array_column($globalHistory->all('header'),'revision'))!==range(36,7)
        ||$global->snapshot('header')!==['revision'=>2,'layout'=>$newLayout]) {
        throw new RuntimeException('Shared history retention altered public snapshot.');
    }
    $global->unpublish('header',2);
    $pdo->prepare('DELETE FROM ac_design_assets WHERE id=?')->execute([$globalAsset]);

    $testCards=HighlightSchema::defaults();
    $testCards[0]=['title'=>'Owner-made highlight','body'=>'Site-local title and text'];
    $cardsRepo=new DesignRepository($pdo);
    $cardsRepo->save('noir-gold','#d9ae75','right','large',null,null,$testCards);
    if ($cardsRepo->current()['highlights']!==$testCards) {
        throw new RuntimeException('Owner-edited homepage info cards did not persist.');
    }
    $positionColumns = $pdo->query("SHOW COLUMNS FROM ac_design_settings LIKE 'cutout_%'")->fetchAll(PDO::FETCH_ASSOC);
    if (count($positionColumns)!==3) throw new RuntimeException('Visual positioning columns missing.');
    $design=new DesignRepository($pdo);
    if ($design->current()['theme_key']!=='noir-gold') throw new RuntimeException('Default theme not created.');
    $design->save('velvet-plum','#f19ad0','left','medium',null);
    if ($design->current()['theme_key']!=='velvet-plum' || $design->current()['image_side']!=='left')
        throw new RuntimeException('Theme selection was not persisted.');
    $design->save('velvet-plum','#f19ad0','left','medium',null,
        ['cutout_x'=>23,'cutout_y'=>68,'cutout_width'=>62]);
    $savedPlacement=$design->current();
    if ($savedPlacement['cutout_x']!==23 || $savedPlacement['cutout_y']!==68 || $savedPlacement['cutout_width']!==62)
        throw new RuntimeException('Precise cutout coordinates were not persisted.');
    $design->save('velvet-plum','#f19ad0','left','medium',null);
    $savedPlacement=$design->current();
    if ($savedPlacement['cutout_x']!==23 || $savedPlacement['cutout_y']!==68 || $savedPlacement['cutout_width']!==62)
        throw new RuntimeException('Legacy save unexpectedly reset visual coordinates.');
    // Public image access requires BOTH an admin's explicit public-safe flag and a published homepage.
    $pdo->exec("INSERT INTO ac_design_assets (filename,mime,byte_size,public_ok,created_at)
      VALUES ('" . str_repeat('f',40) . ".png','image/png',120,0,UTC_TIMESTAMP())");
    $assetId=(int)$pdo->lastInsertId();
    $design->save('velvet-plum','#f19ad0','left','medium',$assetId);
    if ($design->publicAsset($assetId)!==null) throw new RuntimeException('Unapproved image became public.');
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=1 WHERE id=?')->execute([$assetId]);
    if ($design->publicAsset($assetId)!==null) throw new RuntimeException('Draft homepage exposed public design image.');
    $pdo->exec("UPDATE ac_pages SET status='published' WHERE slug='home'");
    if ($design->publicAsset($assetId)===null) throw new RuntimeException('Approved selected image inaccessible after publication.');
    $pdo->exec("UPDATE ac_pages SET status='draft' WHERE slug='home'");
    if ($design->publicAsset($assetId)!==null) throw new RuntimeException('Draft unpublishing failed to revoke image.');

    \AdultCore\Design\VisualLayoutPublication::migrate($pdo);
    $publication=new \AdultCore\Design\VisualLayoutPublication($pdo);
    if ($publication->snapshot()!==null) throw new RuntimeException('Migration unexpectedly published private draft.');
    $publication->publish(2);
    if ($publication->snapshot()!==['revision'=>2,'layout'=>$newLayout]) throw new RuntimeException('Saved layout snapshot missing.');
    $pdo->prepare("INSERT INTO ac_design_assets (filename,mime,byte_size,public_ok,created_at) VALUES (?,'image/png',120,0,UTC_TIMESTAMP())")
        ->execute([bin2hex(random_bytes(20)).'.png']);
    $layoutImage=(int)$pdo->lastInsertId();
    $withImage=$newLayout;
    $withImage['rows'][0]['columns'][0]['elements'][]=['type'=>'container','elements'=>[
        ['type'=>'gallery','items'=>[['asset_id'=>$layoutImage,'alt'=>'Decorative test image']],'columns'=>2,'gap'=>12]
    ],'direction'=>'row','gap'=>12,'padding'=>16,'background'=>'ink'];
    $missingGallery=$withImage;
    $missingGallery['rows'][0]['columns'][0]['elements'][1]['elements'][0]['items'][]=['asset_id'=>9007199254740991,'alt'=>'Missing'];
    $refused=false;
    try {$drafts->save(json_encode($missingGallery,JSON_THROW_ON_ERROR),2);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'existing local design image');}
    if (!$refused||$drafts->load()['revision']!==2) throw new RuntimeException('Missing gallery image was accepted.');
    $drafts->save(json_encode($withImage,JSON_THROW_ON_ERROR),2);
    \AdultCore\Design\VisualLayoutPublication::migrate($pdo);
    if ($publication->snapshot()!==['revision'=>2,'layout'=>$newLayout]) throw new RuntimeException('Draft save or repeat migration changed public snapshot.');
    foreach ([2,3] as $revision) {
        $refused=false;
        try {$publication->publish($revision);} catch (RuntimeException $e) {
            $refused=str_contains($e->getMessage(),$revision===2?'another session':'not approved');
        }
        if (!$refused) throw new RuntimeException('Stale or private-image publication accepted.');
    }
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=1 WHERE id=?')->execute([$layoutImage]);
    $pdo->exec("UPDATE ac_pages SET status='published' WHERE slug='home'");
    if ($design->publicAsset($layoutImage)!==null) throw new RuntimeException('Private draft reference granted public delivery.');
    $publication->publish(3);
    if ($publication->snapshot()!==['revision'=>3,'layout'=>$withImage]||$design->publicAsset($layoutImage)===null) {
        throw new RuntimeException('Published approved decorative asset inaccessible.');
    }
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=0 WHERE id=?')->execute([$layoutImage]);
    if ($design->publicAsset($layoutImage)!==null) throw new RuntimeException('Publication bypassed revoked public flag.');
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=1 WHERE id=?')->execute([$layoutImage]);
    $pdo->exec("UPDATE ac_pages SET status='draft' WHERE slug='home'");
    if ($design->publicAsset($layoutImage)!==null) throw new RuntimeException('Unpublished homepage exposed layout image.');
    $pdo->exec("UPDATE ac_pages SET status='published' WHERE slug='home'");
    $publication->unpublish(3);
    \AdultCore\Design\GlobalColors::migrate($pdo);
    \AdultCore\Design\GlobalColors::migrate($pdo);
    $palette=new \AdultCore\Design\GlobalColors($pdo);
    $defaultColors=\AdultCore\Design\GlobalColors::defaults();
    $changedColors=$defaultColors;$changedColors['primary']='#456789';
    $palette->save($changedColors,1);
    if ($palette->published()!==$defaultColors) throw new RuntimeException('Private palette leaked.');
    $refused=false;try {$palette->publish(1);} catch (RuntimeException) {$refused=true;}
    if (!$refused) throw new RuntimeException('Stale palette publication accepted.');
    $palette->publish(2);
    $palette->save($defaultColors,2);
    if ($palette->published()!==$changedColors||$palette->load()['published_revision']!==2) throw new RuntimeException('Palette draft changed live snapshot.');
    \AdultCore\Design\GlobalTextStyles::migrate($pdo);
    \AdultCore\Design\GlobalTextStyles::migrate($pdo);
    $globalText=new \AdultCore\Design\GlobalTextStyles($pdo);
    $styleDefaults=\AdultCore\Design\GlobalTextStyles::defaults();
    $changedStyles=$styleDefaults;$changedStyles['heading']['color']='#123456';
    $globalText->save($changedStyles,1);
    if ($globalText->published()!==$styleDefaults||$globalText->load()['revision']!==2) throw new RuntimeException('Private global styles leaked.');
    $refused=false;try {$globalText->publish(1);} catch (RuntimeException) {$refused=true;}
    if (!$refused) throw new RuntimeException('Stale global style publication accepted.');
    $globalText->publish(2);
    $globalText->save($styleDefaults,2);
    if ($globalText->published()!==$changedStyles||$globalText->load()['published_revision']!==2) throw new RuntimeException('Global style draft changed live snapshot.');
    $brandStyles=new \AdultCore\Design\BrandStylePresets($pdo);
    $midnightBrand=\AdultCore\Design\BrandStylePresets::values('midnight-teal');
    $brandStyles->apply('midnight-teal',3,3);
    if ($palette->load()['revision']!==4||$palette->load()['styles']!==$midnightBrand['colors']
        ||$globalText->load()['revision']!==4||$globalText->load()['styles']!==$midnightBrand['text_styles']) {
        throw new RuntimeException('Brand style recipe did not atomically replace both private drafts.');
    }
    if ($palette->published()!==$changedColors||$globalText->published()!==$changedStyles) {
        throw new RuntimeException('Brand style recipe changed a published snapshot.');
    }
    $refused=false;try {$brandStyles->apply('rose-ivory',4,3);} catch (RuntimeException) {$refused=true;}
    if (!$refused||$palette->load()['styles']!==$midnightBrand['colors']||$globalText->load()['styles']!==$midnightBrand['text_styles']) {
        throw new RuntimeException('Stale brand style recipe changed one or both private drafts.');
    }
    \AdultCore\Design\VisualPageTemplates::migrate($pdo);
    $templates=new \AdultCore\Design\VisualPageTemplates($pdo);
    $templateId=$templates->saveFromDraft(null,null,3,'Saved home');
    if ($templates->get($templateId)!==['name'=>'Saved home','layout'=>$withImage]) throw new RuntimeException('Local template lost image reference.');
    $templates->rename($templateId,'Saved home','Renamed home');
    $templates->rename($templateId,'Renamed home','Renamed home');
    if ($templates->get($templateId)!==['name'=>'Renamed home','layout'=>$withImage]) throw new RuntimeException('Template rename modified layout.');
    $refused=false;
    try {$templates->rename($templateId,'Saved home','Stale name');} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'name changed');}
    if (!$refused||$templates->get($templateId)['name']!=='Renamed home') throw new RuntimeException('Stale template rename accepted.');
    $copyId=$templates->duplicate($templateId,'Independent copy');
    if ($copyId===$templateId||$templates->get($copyId)!==['name'=>'Independent copy','layout'=>$withImage]) throw new RuntimeException('Template duplication failed.');
    $templates->delete($copyId);
    if ($templates->get($templateId)['name']!=='Renamed home'||$drafts->load()['revision']!==3) throw new RuntimeException('Independent template management changed original or draft.');
    $portable=\AdultCore\Design\VisualPageTemplates::portable($withImage);
    $portableId=$templates->import('Portable home',json_encode($portable,JSON_THROW_ON_ERROR));
    if ($templates->get($portableId)['layout']!==$portable||\AdultCore\Design\VisualLayoutPublication::imageIds($portable)!==[]) throw new RuntimeException('Portable template retained local assets.');
    $refused=false;
    try {$templates->import('Invalid import',json_encode($withImage,JSON_THROW_ON_ERROR));} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'local image IDs');}
    if (!$refused) throw new RuntimeException('Foreign local image references accepted.');
    $refused=false;
    try {$templates->apply($portableId,null,null,2);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'another session');}
    if (!$refused||$drafts->load()['revision']!==3) throw new RuntimeException('Stale template apply accepted.');
    $templates->apply($portableId,null,null,3);
    if ($drafts->load()!==['revision'=>4,'layout'=>$portable]||$publication->snapshot()!==null) throw new RuntimeException('Template apply changed publication or failed to save draft.');
    $templates->delete($templateId);
    $templates->delete($portableId);
    if ($templates->all()!==[]||$drafts->load()['layout']!==$portable) throw new RuntimeException('Template deletion altered applied copy.');

    if ($publication->snapshot()!==null||$design->publicAsset($layoutImage)!==null||$drafts->load()!==['revision'=>4,'layout'=>$portable]) {
        throw new RuntimeException('Removing published snapshot failed to retain private draft or revoke public image.');
    }
    $bundleService=new \AdultCore\Design\SiteDesignBundle($pdo);
    $exported=$bundleService->exportPublished();
    if ($exported['colors']!==$changedColors||$exported['text_styles']!==$changedStyles) throw new RuntimeException('Bundle exported unpublished style drafts.');
    foreach ($exported['layouts'] as $entry) {
        if ($entry['scope']==='home'||\AdultCore\Design\VisualLayoutPublication::imageIds($entry['layout'])!==[]) throw new RuntimeException('Bundle exported unpublished home or local images.');
    }
    $bundle=['version'=>1,'layouts'=>[['scope'=>'home','name'=>'Imported home','layout'=>$portable]],
        'colors'=>$changedColors,'text_styles'=>$changedStyles];
    $bundleJson=\AdultCore\Design\SiteDesignBundle::encode($bundle);
    $beforeColors=$palette->load();$beforeStyles=$globalText->load();
    $refused=false;try {$bundleService->import($bundleJson,4,3);} catch (RuntimeException) {$refused=true;}
    if (!$refused||$templates->all()!==[]||$palette->load()!==$beforeColors||$globalText->load()!==$beforeStyles) throw new RuntimeException('Stale bundle import did not roll back.');
    if ($bundleService->import($bundleJson,4,4)!==1||count($templates->all())!==1
        ||$palette->load()['revision']!==5||$globalText->load()['revision']!==5
        ||$palette->published()!==$changedColors||$globalText->published()!==$changedStyles
        ||$publication->snapshot()!==null||$drafts->load()['layout']!==$portable) throw new RuntimeException('Bundle import failed or modified live state.');
    $templates->delete((int)$templates->all()[0]['id']);
    $drafts->save($layoutJson,4);
    $pdo->prepare('DELETE FROM ac_design_assets WHERE id=?')->execute([$layoutImage]);
    $pdo->exec("UPDATE ac_pages SET status='draft' WHERE slug='home'");

    MemberSchema::migrate($pdo);
    MemberSchema::migrate($pdo);
    StaffSchema::migrate($pdo);
    StaffSchema::migrate($pdo);
    $staff=new StaffRepository($pdo);
    $createdStaff=$staff->createModerator((int)$valid['id'],'  STAFF.MANAGED@example.test  ','first-unique-moderator-password');
    if ($createdStaff<1 || count($staff->recentActions((int)$valid['id']))!==1) {
        throw new RuntimeException('Manager could not create audited restricted moderator.');
    }
    $mfaStaffList=$staff->moderators((int)$valid['id']);
    if ($mfaStaffList[0]['mfa_enabled']!==0) {
        throw new RuntimeException('Staff MFA state was incorrectly claimed as enrolled.');
    }
    $managed=$auth->verifyCredentials('staff.managed@example.test','first-unique-moderator-password');
    $firstEpoch=$auth->staffSessionEpoch($createdStaff);
    if (($managed['role']??null)!=='moderator'
        || (int)($managed['id']??0)!==$createdStaff || $firstEpoch!==0) {
        throw new RuntimeException('Managed staff was not a restricted authenticated moderator.');
    }
    foreach (['STAFF.MANAGED@example.test','owner@example.test'] as $duplicate) {
        try {
            $staff->createModerator((int)$valid['id'],$duplicate,'another-strong-moderator-password');
            throw new RuntimeException('Duplicate staff email was accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Duplicate staff email was accepted.') throw $e;
        }
    }
    try {
        $staff->suspendModerator((int)$valid['id'],(int)$valid['id']);
        throw new RuntimeException('Manager suspended admin through staff endpoint.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Manager suspended admin through staff endpoint.') throw $e;
    }
    $staff->suspendModerator((int)$valid['id'],$createdStaff);
    if ($auth->authorizedById($createdStaff)!==null
        || $auth->staffSessionEpoch($createdStaff)!==$firstEpoch+1
        || $auth->verifyCredentials('staff.managed@example.test','first-unique-moderator-password')!==null) {
        throw new RuntimeException('Suspending moderator did not revoke credentials/epoch.');
    }
    try {
        $staff->suspendModerator((int)$valid['id'],$createdStaff);
        throw new RuntimeException('Repeated moderator suspension succeeded.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Repeated moderator suspension succeeded.') throw $e;
    }
    try {
        $staff->restoreModerator((int)$valid['id'],$createdStaff,'first-unique-moderator-password');
        throw new RuntimeException('Restoration permitted reuse of suspended moderator password.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Restoration permitted reuse of suspended moderator password.') throw $e;
    }
    $staff->restoreModerator((int)$valid['id'],$createdStaff,'fresh-restored-staff-password');
    if ($auth->staffSessionEpoch($createdStaff)!==$firstEpoch+2
        || $auth->verifyCredentials('staff.managed@example.test','first-unique-moderator-password')!==null
        || $auth->verifyCredentials('staff.managed@example.test','fresh-restored-staff-password')===null
        || array_column($staff->recentActions((int)$valid['id']),'action')!==['restored','suspended','created']) {
        throw new RuntimeException('Restoring moderator failed to rotate epoch/password/audit.');
    }
    try {
        $staff->changeOwnPassword($createdStaff,'incorrect-old-password','alternate-strong-password');
        throw new RuntimeException('Moderator accepted a wrong existing password.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator accepted a wrong existing password.') throw $e;
    }
    $staff->changeOwnPassword($createdStaff,'fresh-restored-staff-password','new-personal-staff-password');
    if ($auth->staffSessionEpoch($createdStaff)!==$firstEpoch+3
        || $auth->verifyCredentials('staff.managed@example.test','fresh-restored-staff-password')!==null
        || $auth->verifyCredentials('staff.managed@example.test','new-personal-staff-password')===null
        || $staff->recentActions((int)$valid['id'])[0]['action']!=='password_changed') {
        throw new RuntimeException('Moderator self-service rotation failed to revoke credentials or audit.');
    }
    $ownerEpoch=$auth->staffSessionEpoch((int)$valid['id']);
    $staff->changeOwnPassword((int)$valid['id'],'super-secret-example-password','owner-personal-rotated-password');
    if ($auth->staffSessionEpoch((int)$valid['id'])!==$ownerEpoch+1
        || $auth->verifyCredentials('owner@example.test','super-secret-example-password')!==null
        || $auth->verifyCredentials('owner@example.test','owner-personal-rotated-password')===null
        || $staff->recentActions((int)$valid['id'])[0]['action']!=='password_changed') {
        throw new RuntimeException('Owner self-service rotation failed to revoke credentials or audit.');
    }
    // Restore the disposable fixture credential for later independent tests;
    // this is a second authenticated rotation and must revoke the epoch again.
    $staff->changeOwnPassword((int)$valid['id'],'owner-personal-rotated-password','super-secret-example-password');
    if ($auth->staffSessionEpoch((int)$valid['id'])!==$ownerEpoch+2
        || $auth->verifyCredentials('owner@example.test','super-secret-example-password')===null) {
        throw new RuntimeException('Owner fixture credential restoration did not rotate the session epoch.');
    }
    try {
        $staff->createModerator($createdStaff,'unauthorized.staff@example.test','unauthorized-test-password');
        throw new RuntimeException('Restricted moderator created another staff account.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Restricted moderator created another staff account.') throw $e;
    }
    MemberEmailSchema::migrate($pdo);
    MemberEmailSchema::migrate($pdo);
    CreatorSchema::migrate($pdo);
    CreatorSchema::migrate($pdo);
    CreatorReviewSchema::migrate($pdo);
    CreatorReviewSchema::migrate($pdo);
    CreatorFeedbackSchema::migrate($pdo);
    CreatorFeedbackSchema::migrate($pdo);
    PasswordRecoverySchema::migrate($pdo);
    PasswordRecoverySchema::migrate($pdo);
    MemberSafetySchema::migrate($pdo);
    MemberSafetySchema::migrate($pdo);
    \AdultCore\Member\MemberProfileSchema::migrate($pdo);
    \AdultCore\Member\MemberProfileSchema::migrate($pdo);
    $repo = new PageRepository($pdo);
    $homepage=(array)$pdo->query("SELECT id,revision FROM ac_pages WHERE slug='home'")->fetch(PDO::FETCH_ASSOC);
    $homeId=(int)($homepage['id']??0);
    $homeRevision=(int)($homepage['revision']??0);
    if ($homeId<1 || $homeRevision<1) throw new RuntimeException('No versioned homepage to protect.');
    foreach ([
        static fn()=> $repo->save($homeId,'renamed-home','Unintended','Bad','published',$homeRevision),
        static fn()=> $repo->save(0,'home','Another homepage','Bad','published'),
        static fn()=> $repo->duplicateAsDraft($homeId,$homeRevision,'home'),
    ] as $operation) {
        try {
            $operation();
            throw new RuntimeException('Reserved homepage slug mutation was accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Reserved homepage slug mutation was accepted.') throw $e;
        }
    }
    $afterHome=$repo->byId($homeId);
    if ($afterHome===null || $afterHome['slug']!=='home'
        || (int)$afterHome['revision']!==$homeRevision) {
        throw new RuntimeException('Denied homepage rename modified protected route.');
    }
    if ($repo->published('home') !== null) {
        throw new RuntimeException('Default homepage unexpectedly public before review.');
    }
    $repo->save(0, 'about', 'About the club', "A safe welcome\nNo HTML", 'published');
    if (($repo->published('about')['title'] ?? '') !== 'About the club') {
        throw new RuntimeException('Public-page publishing failed.');
    }
    $aboutId=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='about'")->fetchColumn();
    try {
        $repo->save($aboutId,'home','Another page impersonating home','Bad','draft',1);
        throw new RuntimeException('Secondary page took the homepage slug.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Secondary page took the homepage slug.') throw $e;
    }
    $aboutRevision=(int)($repo->byId($aboutId)['revision']??0);
    if ($aboutRevision!==1) throw new RuntimeException('New pages must start at revision one.');
    $repo->save($aboutId,'about','About the club','Updated welcome','draft',$aboutRevision);
    if (($repo->byId($aboutId)['revision']??null)!=2 || $repo->published('about')!==null) {
        throw new RuntimeException('Revised page did not persist a safe draft transition.');
    }
    foreach ([
        ['stale revision',1],
        ['missing revision',null],
    ] as [$label,$revision]) {
        try {
            $repo->save($aboutId,'about','Overwritten private text','Stale attempt','published',$revision);
            throw new RuntimeException($label.' silently overwrote newer page state.');
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(),'silently overwrote')) throw $e;
        }
    }
    if (($repo->byId($aboutId)['title']??'')!=='About the club'
        || $repo->published('about')!==null) {
        throw new RuntimeException('Stale or missing page revision changed the website.');
    }
    $repo->save($aboutId,'about','About the club',"A safe welcome\nNo HTML",'published',2);
    if (($repo->byId($aboutId)['revision']??null)!=3 || $repo->published('about')===null) {
        throw new RuntimeException('Fresh revision did not restore public plain-text page.');
    }
    // Hiding a menu link never changes published/direct URL availability;
    // Design Studio edits must preserve independent navigation flags.
    $repo->save($aboutId,'about','About the club','Public but unlisted',
        'published',3,false,9);
    $nav=$repo->publishedMenu();
    if ($repo->published('about')===null
        || in_array('about',array_column($nav,'slug'),true)) {
        throw new RuntimeException('Unlisted page became private or leaked into the menu.');
    }
    $page=$repo->byId($aboutId);
    if ((int)$page['nav_position']!==9 || (int)$page['show_in_menu']!==0) {
        throw new RuntimeException('Hidden menu selection or order was not saved.');
    }
    $repo->save($aboutId,'about','About the club',"A safe welcome\nNo HTML",
        'published',4,true,2);
    if (!in_array('about',array_column($repo->publishedMenu(),'slug'),true)) {
        throw new RuntimeException('Reenabled published page missing from menu.');
    }
    // A local owner with more than 50 pages must be able to reach every
    // saved draft from the authenticated list; forged cursors fail closed.
    for ($n=0;$n<51;$n++) {
        $repo->save(0,sprintf('page-%02d',$n),'Saved test page '.$n,
            'Only safe private draft text','draft');
    }
    $searchOne=$repo->pageList(null,'Saved test page 0');
    if (count($searchOne['pages'])!==1 || $searchOne['next']!==null
        || $searchOne['pages'][0]['title']!=='Saved test page 0') {
        throw new RuntimeException('Literal owner search did not match exactly one page.');
    }
    $draftOnly=$repo->pageList(null,null,'draft');
    $publishedOnly=$repo->pageList(null,null,'published');
    if (count($draftOnly['pages'])!==50 || $draftOnly['next']===null
        || count($publishedOnly['pages'])!==1
        || $publishedOnly['pages'][0]['slug']!=='about') {
        throw new RuntimeException('Page status filter omitted drafts or included wrong public pages.');
    }
    try {
        $repo->pageList(null,null,'approved');
        throw new RuntimeException('Unsupported page approval filter accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Unsupported page approval filter accepted.') throw $e;
    }
    $searchMany=$repo->pageList(null,'Saved test page');
    $searchTail=$repo->pageList($searchMany['next'],'Saved test page');
    if (count($searchMany['pages'])!==50 || $searchMany['next']===null
        || count($searchTail['pages'])!==1 || $searchTail['next']!==null) {
        throw new RuntimeException('Owner search paging skipped matching pages.');
    }
    if ($repo->pageList(null,'%_')['pages']!==[]) {
        throw new RuntimeException('Search wildcard metacharacters were expanded.');
    }
    foreach ([str_repeat('x',81),"\0",'word'."\0"] as $unsafeSearch) {
        try {
            $repo->pageList(null,$unsafeSearch);
            throw new RuntimeException('Invalid or control-bearing page search accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Invalid or control-bearing page search accepted.') throw $e;
        }
    }
    $first=$repo->pageList();
    if (count($first['pages'])!==50 || $first['next']===null) {
        throw new RuntimeException('Page list omitted next-page navigation.');
    }
    $second=$repo->pageList($first['next']);
    $ids=array_merge(array_column($first['pages'],'id'),array_column($second['pages'],'id'));
    if (count($second['pages'])!==3 || $second['next']!==null
        || count(array_unique($ids))!==53
        || !in_array($aboutId,array_map('intval',$ids),true)) {
        throw new RuntimeException('Private page listing skipped or duplicated draft records.');
    }
    try {
        $repo->pageList(0);
        throw new RuntimeException('Invalid page cursor accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Invalid page cursor accepted.') throw $e;
    }
    // Unpublished page duplication copies only safe text and is guarded by
    // source revision; no accidental public visibility or nav menu grant.
    $copyId=$repo->duplicateAsDraft($aboutId,5,'about-private-copy');
    $copy=$repo->byId($copyId);
    if (!is_array($copy) || $copy['status']!=='draft'
        || (int)$copy['revision']!==1 || (int)$copy['show_in_menu']!==0
        || $copy['title']!=='About the club'
        || $repo->published('about-private-copy')!==null) {
        throw new RuntimeException('Page duplicate unexpectedly published or altered content.');
    }
    $detail=$repo->historyDetail($aboutId,2);
    if ($detail===null || $detail['body']!=='Updated welcome'
        || (int)$detail['revision']!==2
        || $repo->historyDetail($copyId,2)!==null
        || $repo->historyDetail($aboutId,999)!==null) {
        throw new RuntimeException('Private page history details leaked or omitted prior text.');
    }
    $historyPage=$repo->historyPage($aboutId);
    if (count($historyPage['items'])!==5 || $historyPage['next']!==null) {
        throw new RuntimeException('Short private page history unexpectedly requires pagination.');
    }
    try {
        $repo->historyPage($aboutId,0);
        throw new RuntimeException('Invalid page history cursor was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Invalid page history cursor was accepted.') throw $e;
    }
    $history=$repo->history($aboutId);
    if (count($history)!==5 || array_column($history,'revision')!==[5,4,3,2,1]
        || count($repo->history($copyId))!==1) {
        throw new RuntimeException('Versioned page saves or new private copies lost history.');
    }
    try {
        $repo->restoreTextAsDraft($aboutId,4,1);
        throw new RuntimeException('Stale page restore was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale page restore was accepted.') throw $e;
    }
    try {
        $repo->restoreTextAsDraft($aboutId,5,999);
        throw new RuntimeException('Missing historic revision restored.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Missing historic revision restored.') throw $e;
    }
    $restoredRevision=$repo->restoreTextAsDraft($aboutId,5,1);
    $restoredPage=$repo->byId($aboutId);
    if ($restoredRevision!==6 || !is_array($restoredPage)
        || (int)$restoredPage['revision']!==6
        || $restoredPage['title']!=='About the club'
        || $restoredPage['status']!=='draft'
        || (int)$restoredPage['show_in_menu']!==1
        || (int)$restoredPage['nav_position']!==2
        || $repo->published('about')!==null
        || count($repo->history($aboutId))!==6) {
        throw new RuntimeException('Restore reused published state, changed local menu or lost revision history.');
    }
    foreach ([[4,'stale-source-copy'],[5,'bad/slug']] as [$rev,$slug]) {
        try {
            $repo->duplicateAsDraft($aboutId,$rev,$slug);
            throw new RuntimeException('Unsafe page duplication was accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Unsafe page duplication was accepted.') throw $e;
        }
    }
    MembershipSchema::migrate($pdo);
    MembershipSchema::migrate($pdo);
    $pdo->prepare("UPDATE ac_users SET status='suspended' WHERE id=?")->execute([$valid['id']]);
    if ($auth->verifyCredentials('owner@example.test','super-secret-example-password')!==null
        || $auth->authorizedById((int)$valid['id'])!==null) {
        throw new RuntimeException('Suspended administrator retained login/session authorization.');
    }
    $pdo->prepare("UPDATE ac_users SET status='active' WHERE id=?")->execute([$valid['id']]);
    if ($auth->authorizedById((int)$valid['id'])===null) {
        throw new RuntimeException('Reactivated test administrator could not reauthenticate.');
    }
    $pdo->prepare("INSERT INTO ac_users (email,password_hash,role,status,created_at)
        VALUES ('moderator@example.test',?,'moderator','active',UTC_TIMESTAMP())")
        ->execute([password_hash('strong-example-moderator-password',PASSWORD_DEFAULT)]);
    $moderatorId=(int)$pdo->lastInsertId();
    if ($auth->verifyCredentials('moderator@example.test','strong-example-moderator-password')['id']!==$moderatorId
        || $auth->authorizedById($moderatorId)['role']!=='moderator') {
        throw new RuntimeException('Restricted moderator credentials were denied.');
    }
    $tiers=new TierCatalog($pdo);
    try {
        $tiers->create('Moderator cannot change paid labels',$moderatorId);
        throw new RuntimeException('Moderator changed tier labels.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator changed tier labels.') throw $e;
    }
    $newTierId=$tiers->create('Founders & <Test>',(int)$valid['id']);
    $tiers->rename($newTierId,(int)$valid['id'],'Founders & <Test>','Founders preview');
    $tierRows=$tiers->all();
    if (count($tierRows)!==1 || $tierRows[0]['id']!==$newTierId
        || $tierRows[0]['name']!=='Founders preview' || $tierRows[0]['is_active']!==0) {
        throw new RuntimeException('Private tier label catalog did not persist.');
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_memberships')->fetchColumn()!==0) {
        throw new RuntimeException('Tier label creation created a paid membership.');
    }
    try {
        $tiers->rename($newTierId,(int)$valid['id'],'Founders & <Test>','Stale overwrite');
        throw new RuntimeException('Stale tier label was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale tier label was accepted.') throw $e;
    }
    foreach (['Founders preview','FOUNDERS PREVIEW',"Trailing\x00"] as $name) {
        try {
            $tiers->create($name,(int)$valid['id']);
            throw new RuntimeException('Duplicate, case-variant or control-bearing tier was accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Duplicate, case-variant or control-bearing tier was accepted.') throw $e;
        }
    }
    if (count($tiers->all())!==1) {
        throw new RuntimeException('Rejected membership labels changed the catalog.');
    }
    ModerationSchema::migrate($pdo);
    ModerationSchema::migrate($pdo);
    CreatorMediaSchema::migrate($pdo);
    CreatorMediaSchema::migrate($pdo);
    CreatorTakedownSchema::migrate($pdo);
    CreatorTakedownSchema::migrate($pdo);
    MediaScanSchema::migrate($pdo);
    MediaScanSchema::migrate($pdo);
    CreatorVideoSchema::migrate($pdo);
    CreatorVideoSchema::migrate($pdo);
    CreatorVideoJobSchema::migrate($pdo);
    CreatorVideoJobSchema::migrate($pdo);
    CreatorVideoProcessingSchema::migrate($pdo);
    CreatorVideoProcessingSchema::migrate($pdo);
    CreatorVideoReviewSchema::migrate($pdo);
    CreatorVideoReviewSchema::migrate($pdo);
    CreatorVideoRegistrationSchema::migrate($pdo);
    CreatorVideoRegistrationSchema::migrate($pdo);
    CreatorEvidenceRetentionSchema::migrate($pdo);
    CreatorEvidenceRetentionSchema::migrate($pdo);
    CreatorGalleryPresentationSchema::migrate($pdo);
    CreatorGalleryPresentationSchema::migrate($pdo);
    CreatorTakedownAppealSchema::migrate($pdo);
    CreatorTakedownAppealSchema::migrate($pdo);
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations WHERE version='m23_creator_private_media_intake_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_creator_content'")->fetchColumn()!==1) {
        throw new RuntimeException('Private creator media ownership bridge was not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m24_creator_takedown_cases_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_creator_takedown_cases'")->fetchColumn()!==1) {
        throw new RuntimeException('Retained creator takedown case ledger was not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m25_signed_media_scan_publication_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_media_scan_receipts'")->fetchColumn()!==1) {
        throw new RuntimeException('Signed media scan ledger was not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m26_creator_private_video_intake_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_creator_video_inputs'")->fetchColumn()!==1) {
        throw new RuntimeException('Private creator video intake ledger was not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m27_creator_video_job_claims_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_creator_video_jobs'")->fetchColumn()!==1) {
        throw new RuntimeException('Private creator video job ledger was not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m28_creator_video_processing_results_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_creator_video_job_attempts'")->fetchColumn()!==1) {
        throw new RuntimeException('Private creator video processing-attempt ledger was not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m29_creator_video_scan_review_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN ('ac_creator_video_scan_receipts','ac_creator_video_reviews')")->fetchColumn()!==2) {
        throw new RuntimeException('Creator video scan and owner-review ledgers were not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m30_creator_video_delivery_registration_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_creator_video_registrations'")->fetchColumn()!==1) {
        throw new RuntimeException('Creator video delivery-registration ledger was not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m31_creator_evidence_retention_holds_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_creator_evidence_holds'")->fetchColumn()!==1) {
        throw new RuntimeException('Creator evidence-retention hold ledger was not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m32_creator_gallery_presentation_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN ('ac_creator_gallery_revisions','ac_creator_gallery_items')")->fetchColumn()!==2) {
        throw new RuntimeException('Creator gallery-presentation ledgers were not installed idempotently.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m33_creator_takedown_notice_appeal_v1'")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN ('ac_creator_takedown_notices','ac_creator_takedown_appeals')")->fetchColumn()!==2) {
        throw new RuntimeException('Creator takedown notice and appeal ledgers were not installed idempotently.');
    }
    $moderatorRepo=new ModerationRepository($pdo);
    $moderatorDraft=$moderatorRepo->createDraft('Moderator review-only draft',$moderatorId);
    $q=$pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=?');
    $q->execute([$moderatorDraft]);$modDraftState=$q->fetch(PDO::FETCH_ASSOC);
    if ($modDraftState['status']!=='draft' || $modDraftState['visibility']!=='private'
        || $modDraftState['review_status']!=='pending') {
        throw new RuntimeException('Moderator creation published private content.');
    }
    $reviewSummary=$moderatorRepo->privateDraftDetail($moderatorDraft);
    if (!is_array($reviewSummary) || $reviewSummary['content']['title']!=='Moderator review-only draft'
        || $reviewSummary['images']!==[] || $reviewSummary['performers']!==[]
        || $moderatorRepo->privateDraftDetail(99999999)!==null) {
        throw new RuntimeException('Read-only private draft review exposed unrelated content.');
    }
    VerificationSchema::migrate($pdo);
    VerificationSchema::migrate($pdo);
    PerformerConsentScopeSchema::migrate($pdo);
    PerformerConsentScopeSchema::migrate($pdo);
    if((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m34_performer_consent_media_scope_v1'")->fetchColumn()!==1
        ||(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_performer_consent_scopes'")->fetchColumn()!==1)
        throw new RuntimeException('Performer exact-media consent scope ledger was not installed idempotently.');
    BillingSchema::migrate($pdo);
    BillingSchema::migrate($pdo);
    if((int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
            WHERE version='m35_verified_billing_lifecycle_v1'")->fetchColumn()!==1
        ||(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN
            ('ac_billing_events','ac_purchase_intents','ac_payment_identities','ac_billing_subscriptions',
             'ac_billing_subscription_periods','ac_subscription_cancellation_requests','ac_cancellation_dispatch')")->fetchColumn()!==7)
        throw new RuntimeException('Verified billing lifecycle storage was not installed idempotently.');
    StaffPasswordRecoverySchema::migrate($pdo);
    StaffPasswordRecoverySchema::migrate($pdo);
    if (!StaffPasswordRecoverySchema::installed($pdo)
        || (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='ac_staff_password_resets'")->fetchColumn()!==1) {
        throw new RuntimeException('MFA-bound privileged recovery storage was not installed idempotently.');
    }
    $staffRecovery=new StaffPasswordRecovery($pdo,$root);
    if ($staffRecovery->issueForEmail('missing@example.test')!==null
        || $staffRecovery->issueForEmail('owner@example.test')!==null) {
        throw new RuntimeException('Privileged recovery disclosed or issued for an ineligible account.');
    }
    $recoverySecret=$mfa->newSecret();
    $recoveryTotp=\AdultCore\Auth\Totp::code($recoverySecret,intdiv(time(),30));
    $recoveryFactors=$mfa->enable((int)$valid['id'],$recoverySecret,$recoveryTotp);
    $expiredRecovery=$staffRecovery->issueForEmail('owner@example.test',time()-3600);
    if (!is_array($expiredRecovery)
        || $staffRecovery->reset($expiredRecovery['token'],$recoveryFactors[0],
            'expired-recovery-password','expired-recovery-password')
        || $mfa->remainingRecoveryCodes((int)$valid['id'])!==10) {
        throw new RuntimeException('Expired privileged recovery consumed a credential or MFA factor.');
    }
    $issuedRecovery=$staffRecovery->issueForEmail(' OWNER@example.test ');
    if (!is_array($issuedRecovery) || $issuedRecovery['email']!=='owner@example.test'
        || strlen($issuedRecovery['token'])!==64
        || $staffRecovery->issueForEmail('owner@example.test')!==null) {
        throw new RuntimeException('Privileged recovery issue/cooldown contract failed.');
    }
    $epochBeforeRecovery=$auth->staffSessionEpoch((int)$valid['id']);
    if ($staffRecovery->reset($issuedRecovery['token'],'000000',
            'recovered-owner-password','recovered-owner-password')
        || $mfa->remainingRecoveryCodes((int)$valid['id'])!==10
        || $auth->verifyCredentials('owner@example.test','super-secret-example-password')===null) {
        throw new RuntimeException('Invalid MFA proof changed privileged recovery state.');
    }
    if (!$staffRecovery->reset($issuedRecovery['token'],$recoveryFactors[0],
            'recovered-owner-password','recovered-owner-password')
        || $staffRecovery->reset($issuedRecovery['token'],$recoveryFactors[1],
            'another-recovered-owner-password','another-recovered-owner-password')
        || $mfa->remainingRecoveryCodes((int)$valid['id'])!==9
        || $auth->staffSessionEpoch((int)$valid['id'])!==$epochBeforeRecovery+1
        || $auth->verifyCredentials('owner@example.test','super-secret-example-password')!==null
        || $auth->verifyCredentials('owner@example.test','recovered-owner-password')===null
        || $staff->recentActions((int)$valid['id'])[0]['action']!=='password_recovered') {
        throw new RuntimeException('Atomic privileged credential recovery, audit or revocation failed.');
    }
    $staff->changeOwnPassword((int)$valid['id'],'recovered-owner-password','super-secret-example-password');
    StaffPasswordRecoverySchema::rollback($pdo);
    StaffPasswordRecoverySchema::verifyRollback($pdo);
    StaffPasswordRecoverySchema::migrate($pdo);
    StaffPasswordRecoverySchema::verifyForward($pdo);
    MemberCollectionsSchema::migrate($pdo);
    MemberCollectionsSchema::migrate($pdo);
    MemberCollectionsSchema::verifyForward($pdo);
    if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN
              ('ac_member_favorites','ac_member_collections','ac_member_collection_items')")->fetchColumn()!==3) {
        throw new RuntimeException('Member favorites and collections were not installed idempotently.');
    }
    MemberCollectionsSchema::rollback($pdo);
    MemberCollectionsSchema::verifyRollback($pdo);
    MemberCollectionsSchema::migrate($pdo);
    ViewingHistorySchema::migrate($pdo);
    ViewingHistorySchema::migrate($pdo);
    ViewingHistorySchema::verifyForward($pdo);
    MemberNotificationSchema::migrate($pdo);
    MemberNotificationSchema::migrate($pdo);
    MemberNotificationSchema::verifyForward($pdo);
    ThemeCustomizationSchema::migrate($pdo);
    ThemeCustomizationSchema::migrate($pdo);
    ThemeCustomizationSchema::verifyForward($pdo);
    // Exercise the retirement preflight against the complete installed design
    // schema, not against a simplified replacement set of tables.
    $preflight=new \AdultCore\Design\DesignImageRetirementPreflight($pdo);
    $usedReport=$preflight->inspect($assetId);
    if ($usedReport['status']!=='referenced'||!$usedReport['complete']
        ||$usedReport['counts']['hero']!==1||$pdo->inTransaction()) {
        throw new RuntimeException('Retirement preflight failed to preserve a legacy hero reference.');
    }
    $pdo->prepare("INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES (?,'image/png',120,0,UTC_TIMESTAMP())")
        ->execute([bin2hex(random_bytes(20)).'.png']);
    $unusedAsset=(int)$pdo->lastInsertId();
    $unusedBefore=(new DesignRepository($pdo))->asset($unusedAsset);
    $unusedReport=$preflight->inspect($unusedAsset);
    if ($unusedReport['status']!=='no_saved_references_observed'||!$unusedReport['complete']
        ||array_sum($unusedReport['counts'])!==0||$pdo->inTransaction()
        ||(new DesignRepository($pdo))->asset($unusedAsset)!==$unusedBefore) {
        throw new RuntimeException('Unused image preflight did not return a complete non-mutating observation.');
    }
    // The earlier result is not a ticket: a subsequent committed writer can
    // select the asset, and the next fresh check must observe that reference.
    $pdo->prepare('UPDATE ac_design_settings SET hero_asset_id=? WHERE id=1')->execute([$unusedAsset]);
    try {
        $changedReport=$preflight->inspect($unusedAsset);
        if ($changedReport['status']!=='referenced'||$changedReport['counts']['hero']!==1) {
            throw new RuntimeException('Preflight reused stale no-reference evidence.');
        }
    } finally {
        $pdo->prepare('UPDATE ac_design_settings SET hero_asset_id=? WHERE id=1')->execute([$assetId]);
    }
    $pdo->beginTransaction();
    try {
        $refused=false;
        try {$preflight->inspect($unusedAsset);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'idle');}
        if (!$refused||!$pdo->inTransaction()) throw new RuntimeException('Preflight accepted or altered a caller transaction.');
    } finally {$pdo->rollBack();}
    $refused=false;
    try {$preflight->inspect(9007199254740991);} catch (RuntimeException $e) {$refused=true;}
    if (!$refused||$pdo->inTransaction()) throw new RuntimeException('Unknown image preflight did not fail closed.');
    // A reference after the original 200-document limit must not disappear
    // from a complete inventory. Use real retained template rows and clean
    // them independently of the existing installed fixture.
    $usageName='Usage scan fixture '.bin2hex(random_bytes(8));
    $usageEmpty=json_encode(\AdultCore\Design\VisualLayout::empty(),JSON_THROW_ON_ERROR);
    $usageLayout=$pageWithImage;
    $usageLayout['rows'][0]['background_asset_id']=$unusedAsset;
    $usageWithImage=json_encode($usageLayout,JSON_THROW_ON_ERROR);
    $usageInsert=$pdo->prepare('INSERT INTO ac_visual_page_templates(name,layout_json,created_at) VALUES (?,?,UTC_TIMESTAMP())');
    try {
        $pdo->beginTransaction();
        for ($i=0;$i<240;++$i) $usageInsert->execute([$usageName,$i===239?$usageWithImage:$usageEmpty]);
        $pdo->commit();
        $largeReport=$preflight->inspect($unusedAsset);
        if (!$largeReport['complete']||$largeReport['status']!=='referenced'
            ||$largeReport['counts']['templates']!==1||$pdo->inTransaction()) {
            throw new RuntimeException('Paged retirement inventory missed a reference after 200 documents.');
        }
        $advisory=(new \AdultCore\Design\DesignImageUsage($pdo))->inspect($unusedAsset);
        if ($advisory['counts']!==$largeReport['counts']||!$advisory['complete']||$pdo->inTransaction()) {
            throw new RuntimeException('Advisory inventory did not own and release its consistent snapshot.');
        }
        $pdo->beginTransaction();
        for ($i=0;$i<4096;++$i) $usageInsert->execute([$usageName,$usageEmpty]);
        $pdo->commit();
        $limitedReport=$preflight->inspect($unusedAsset);
        if ($limitedReport['complete']||$limitedReport['status']!=='incomplete'
            ||$limitedReport['counts']['templates']!==1||$pdo->inTransaction()) {
            throw new RuntimeException('Inventory budget exhaustion failed to retain known counts or fail closed.');
        }
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->prepare('DELETE FROM ac_visual_page_templates WHERE name=?')->execute([$usageName]);
    }
    $pdo->prepare('DELETE FROM ac_design_assets WHERE id=?')->execute([$unusedAsset]);
    // Exercise the migration's empty-table rollback before creating evidence.
    $retirementMigration = \AdultCore\Design\DesignImageRetirementJournalSchema::class;
    $retirementMigration::migrate($pdo);
    $retirementMigration::migrate($pdo);
    $retirementMigration::verifyForward($pdo);
    $removeRetirementMarker = $pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');
    $removeRetirementMarker->execute([$retirementMigration::VERSION]);
    // MySQL may have committed an empty CREATE before the ledger write.
    $retirementMigration::migrate($pdo);
    $retirementMigration::verifyForward($pdo);
    $retirementMigration::rollback($pdo);
    $retirementMigration::verifyRollback($pdo);
    $retirementMigration::migrate($pdo);
    $retirementRoot=sys_get_temp_dir().'/ac-retirement-fixture-'.bin2hex(random_bytes(12));
    mkdir($retirementRoot,0700);mkdir($retirementRoot.'/storage',0700);mkdir($retirementRoot.'/storage/design-assets',0700);
    $retirementName=bin2hex(random_bytes(20)).'.png';
    $retirementPath=$retirementRoot.'/storage/design-assets/'.$retirementName;
    $retirementBytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGO4p2gOAAMXATf6OqxSAAAAAElFTkSuQmCC',true);
    file_put_contents($retirementPath,$retirementBytes);chmod($retirementPath,0600);
    $pdo->prepare("INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES (?,'image/png',?,1,'2020-01-02 03:04:05')")
        ->execute([$retirementName,strlen($retirementBytes)]);
    $retirementId=(int)$pdo->lastInsertId();
    $retirement=new \AdultCore\Design\DesignImageRetirement($pdo,$retirementRoot);
    $retirementJournal=new \AdultCore\Design\DesignImageRetirementJournal($pdo,$retirementRoot);
    try {
        $pdo->prepare('UPDATE ac_design_settings SET hero_asset_id=? WHERE id=1')->execute([$retirementId]);
        $refused=false;
        try {$retirement->retire($retirementId);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'no saved references');}
        if (!$refused||$retirementJournal->load($retirementId)!==null||$pdo->inTransaction()
            ||(int)$pdo->query('SELECT hero_asset_id FROM ac_design_settings WHERE id=1')->fetchColumn()!==$retirementId) {
            throw new RuntimeException('Candidate retirement did not preserve a referenced legacy hero.');
        }
        $pdo->prepare('UPDATE ac_design_settings SET hero_asset_id=? WHERE id=1')->execute([$assetId]);
        $retireLayout=$usageLayout;$retireLayout['rows'][0]['background_asset_id']=$retirementId;
        $usageInsert->execute([$usageName,json_encode($retireLayout,JSON_THROW_ON_ERROR)]);
        $refused=false;
        try {$retirement->retire($retirementId);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'no saved references');}
        if (!$refused||$retirementJournal->load($retirementId)!==null||$pdo->inTransaction()) {
            throw new RuntimeException('Candidate retirement did not preserve a retained template reference.');
        }
        $pdo->prepare('DELETE FROM ac_visual_page_templates WHERE name=?')->execute([$usageName]);
        $pdo->beginTransaction();
        $retirementJournal->recordObservation($retirementId);
        $pdo->commit();
        $refused=false;
        try {$retirement->retire($retirementId);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'unresolved cycle');}
        if (!$refused||$pdo->inTransaction()||$retirement->inspectRecovery($retirementId)['status']!=='active_matches_record') {
            throw new RuntimeException('Journal conflict did not preserve active asset and earlier record.');
        }
        // Fixture-only cleanup of observation to exercise a fresh retirement.
        $pdo->prepare('DELETE FROM ac_design_image_retirements WHERE asset_id=?')->execute([$retirementId]);
        $record=$retirement->retire($retirementId);
        if ($record['created_at']!=='2020-01-02 03:04:05'
            ||$retirementJournal->load($retirementId)!==$record||$pdo->inTransaction()
            ||(new DesignRepository($pdo))->asset($retirementId)!==null
            ||file_get_contents($retirementPath)!==$retirementBytes
            ||$retirement->inspectRecovery($retirementId)['status']!=='retired_bytes_retained') {
            throw new RuntimeException('Candidate logical retirement did not preserve durable metadata and bytes.');
        }
        $refused=false;
        $pdo->beginTransaction();
        try {\AdultCore\Design\DesignImageReferenceLocks::require($pdo,[$retirementId]);}
        catch (RuntimeException) {$refused=true;}
        finally {$pdo->rollBack();}
        if (!$refused) throw new RuntimeException('Retired asset remained eligible for new references.');
        file_put_contents($retirementPath,str_repeat('x',strlen($retirementBytes)));
        if ($retirement->inspectRecovery($retirementId)['status']!=='bytes_unverified') {
            throw new RuntimeException('Recovery inspection accepted modified equal-length bytes.');
        }
        $refused=false;
        try {$retirement->restore($retirementId,1);} catch (RuntimeException $e) {$refused=true;}
        if (!$refused||$pdo->inTransaction()||(new DesignRepository($pdo))->asset($retirementId)!==null
            ||$retirementJournal->load($retirementId)!==$record) {
            throw new RuntimeException('Restore accepted modified retained bytes or changed the journal.');
        }
        file_put_contents($retirementPath,$retirementBytes);
        $pdo->prepare("INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES (?,'image/png',?,0,UTC_TIMESTAMP())")
            ->execute([$retirementName,strlen($retirementBytes)]);
        $conflictId=(int)$pdo->lastInsertId();
        if ($retirement->inspectRecovery($retirementId)['status']!=='identity_conflict') {
            throw new RuntimeException('Recovery inspection missed conflicting active filename.');
        }
        $refused=false;
        try {$retirement->restore($retirementId,1);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'filename');}
        if (!$refused||$pdo->inTransaction()||(new DesignRepository($pdo))->asset($conflictId)===null) {
            throw new RuntimeException('Restore overwrote an unrelated active filename.');
        }
        $pdo->prepare('DELETE FROM ac_design_assets WHERE id=?')->execute([$conflictId]);
        // Simulate damaged persisted references while the ID is absent.
        // A restoration must not reactivate them even in private drafts.
        $usageInsert->execute([$usageName,json_encode($retireLayout,JSON_THROW_ON_ERROR)]);
        $refused=false;
        try {$retirement->restore($retirementId,1);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'no saved references');}
        if (!$refused||$pdo->inTransaction()||(new DesignRepository($pdo))->asset($retirementId)!==null
            ||$retirementJournal->load($retirementId)!==$record) {
            throw new RuntimeException('Restore reactivated a dangling retained reference or failed rollback.');
        }
        $pdo->prepare('DELETE FROM ac_visual_page_templates WHERE name=?')->execute([$usageName]);
        $restored=$retirement->restore($retirementId,1);
        $q=$pdo->prepare('SELECT id,filename,mime,byte_size,public_ok,created_at FROM ac_design_assets WHERE id=?');
        $q->execute([$retirementId]);$restoredRow=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if ($restored!==['asset_id'=>$retirementId,'status'=>'restored_private','public_ok'=>false]
            ||!is_array($restoredRow)||(int)$restoredRow['id']!==$retirementId
            ||$restoredRow['filename']!==$retirementName||$restoredRow['mime']!=='image/png'
            ||(int)$restoredRow['byte_size']!==strlen($retirementBytes)||(int)$restoredRow['public_ok']!==0
            ||$restoredRow['created_at']!=='2020-01-02 03:04:05'||$record['public_ok']!==true
            ||$retirementJournal->load($retirementId)!==$record||$pdo->inTransaction()
            ||file_get_contents($retirementPath)!==$retirementBytes
            ||$retirement->inspectRecovery($retirementId)['status']!=='active_matches_private_record') {
            throw new RuntimeException('Restore failed original identity, private approval or journal preservation.');
        }
        $refused=false;
        try {$retirement->restore($retirementId,1);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'identity');}
        if (!$refused||$pdo->inTransaction()) throw new RuntimeException('Duplicate restore accepted an active identity.');
        $pdo->beginTransaction();
        try {
            \AdultCore\Design\DesignImageReferenceLocks::require($pdo,[$retirementId]);
            $refused=false;
            try {\AdultCore\Design\DesignImageReferenceLocks::require($pdo,[$retirementId],true);}
            catch (RuntimeException) {$refused=true;}
            if (!$refused) throw new RuntimeException('Restored image regained public approval automatically.');
        } finally {$pdo->rollBack();}
        $firstCycle=$retirementJournal->latest($retirementId);
        if ($firstCycle['cycle']!==1||$firstCycle['restored_at']===null||$firstCycle['record']!==$record) {
            throw new RuntimeException('First restoration did not close its journal cycle.');
        }
        $secondRecord=$retirement->retire($retirementId);
        $secondCycle=$retirementJournal->latest($retirementId);
        if ($secondCycle['cycle']!==2||$secondCycle['restored_at']!==null||$secondRecord['public_ok']!==false
            ||(new DesignRepository($pdo))->asset($retirementId)!==null) {
            throw new RuntimeException('Second retirement did not append a distinct unresolved cycle.');
        }
        try {
            $retirementMigration::rollback($pdo);
            throw new RuntimeException('Rollback removed a populated retirement journal.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(), 'requires preservation')) throw $error;
        }
        $retirementMigration::verifyForward($pdo);
        if ($retirementJournal->latest($retirementId) !== $secondCycle) {
            throw new RuntimeException('Refused rollback changed retirement evidence.');
        }
        $removeRetirementMarker->execute([$retirementMigration::VERSION]);
        try {
            try {
                $retirementMigration::migrate($pdo);
                throw new RuntimeException('Migration adopted unregistered retirement evidence.');
            } catch (RuntimeException $error) {
                if (!str_contains($error->getMessage(), 'requires preservation')) throw $error;
            }
            if ($retirementMigration::installed($pdo) || $retirementJournal->latest($retirementId) !== $secondCycle) {
                throw new RuntimeException('Refused adoption changed retirement evidence or marked it installed.');
            }
        } finally {
            // Restore the disposable fixture ledger for the remaining lifecycle checks.
            $pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())')
                ->execute([$retirementMigration::VERSION]);
        }
        $refused=false;
        try {$retirement->restore($retirementId,1);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'stale');}
        if (!$refused||$pdo->inTransaction()||$retirementJournal->latest($retirementId)!==$secondCycle) {
            throw new RuntimeException('Stale restore request changed a later cycle.');
        }
        $retirement->restore($retirementId,2);
        $q=$pdo->prepare('SELECT cycle,record_json,restored_at FROM ac_design_image_retirements WHERE asset_id=? ORDER BY cycle');
        $q->execute([$retirementId]);$cycles=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        if (count($cycles)!==2||(int)$cycles[0]['cycle']!==1||(int)$cycles[1]['cycle']!==2
            ||json_decode($cycles[0]['record_json'],true,8,JSON_THROW_ON_ERROR)!==$record
            ||json_decode($cycles[1]['record_json'],true,8,JSON_THROW_ON_ERROR)!==$secondRecord
            ||$cycles[0]['restored_at']!==$firstCycle['restored_at']||$cycles[1]['restored_at']===null
            ||file_get_contents($retirementPath)!==$retirementBytes) {
            throw new RuntimeException('Repeated retirement/restore did not preserve both historical records and original bytes.');
        }
        // A missing active row after a completed restoration is damage,
        // not a new retirement that can be replayed.
        $pdo->prepare('DELETE FROM ac_design_assets WHERE id=?')->execute([$retirementId]);
        if ($retirement->inspectRecovery($retirementId)['status']!=='identity_conflict') {
            throw new RuntimeException('Closed cycle was misclassified as a new retirement.');
        }
        $refused=false;
        try {$retirement->restore($retirementId,2);} catch (RuntimeException $e) {$refused=true;}
        if (!$refused||$pdo->inTransaction()) throw new RuntimeException('Closed cycle was replayable.');
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->prepare('UPDATE ac_design_settings SET hero_asset_id=? WHERE id=1')->execute([$assetId]);
        $pdo->prepare('DELETE FROM ac_visual_page_templates WHERE name=?')->execute([$usageName]);
        $pdo->prepare('DELETE FROM ac_design_image_retirements WHERE asset_id=?')->execute([$retirementId]);
        $pdo->prepare('DELETE FROM ac_design_assets WHERE filename=?')->execute([$retirementName]);
        $retirementMigration::rollback($pdo);
        @unlink($retirementPath);@rmdir($retirementRoot.'/storage/design-assets');@rmdir($retirementRoot.'/storage');@rmdir($retirementRoot);
    }
    $themeMutex=ThemeCustomizationMutex::acquire($pdo,'shared-theme');
    try {
        try {
            ThemeCustomizationMutex::acquire($pdo,'shared-theme');
            throw new RuntimeException('Same-session re-entrant theme mutex was accepted.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(),'already in progress')) throw $error;
        }
        $themeContender=Connection::open($root);
        try {
            ThemeCustomizationMutex::acquire($themeContender,'shared-theme');
            throw new RuntimeException('Second-session theme mutex contention was accepted.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(),'already in progress')) throw $error;
        }
    } finally {
        $themeMutex->release();
    }
    $themeProbe=ThemeCustomizationMutex::acquire($themeContender,'shared-theme');
    $themeProbe->release();
    $themeContender=null;
    ContentScheduleSchema::migrate($pdo);
    ContentScheduleSchema::migrate($pdo);
    ContentScheduleSchema::verifyForward($pdo);
    ContentScheduleSchema::rollback($pdo);
    ContentScheduleSchema::verifyRollback($pdo);
    ContentScheduleSchema::migrate($pdo);
    ContentScheduleSchema::verifyForward($pdo);
    \AdultCore\Design\GlobalNavigationSchema::migrate($pdo);
    \AdultCore\Design\GlobalNavigationSchema::migrate($pdo);
    \AdultCore\Design\GlobalNavigationSchema::verifyForward($pdo);
    \AdultCore\Design\GlobalNavigationSchema::rollback($pdo);
    \AdultCore\Design\GlobalNavigationSchema::verifyRollback($pdo);
    \AdultCore\Design\GlobalNavigationSchema::migrate($pdo);
    \AdultCore\Design\GlobalNavigationSchema::verifyForward($pdo);
    \AdultCore\Membership\PublicMembershipSchema::migrate($pdo);
    \AdultCore\Membership\PublicMembershipSchema::migrate($pdo);
    \AdultCore\Membership\PublicMembershipSchema::verifyForward($pdo);
    \AdultCore\Website\PublicTeaserSchema::migrate($pdo);
    \AdultCore\Website\PublicTeaserSchema::migrate($pdo);
    \AdultCore\Website\PublicTeaserSchema::verifyForward($pdo);
    \AdultCore\Website\PublicCatalogSchema::migrate($pdo);
    \AdultCore\Website\PublicCatalogSchema::migrate($pdo);
    \AdultCore\Website\PublicCatalogSchema::verifyForward($pdo);
    \AdultCore\Website\PageSeoSchema::migrate($pdo);
    \AdultCore\Website\PageSeoSchema::migrate($pdo);
    \AdultCore\Website\PageSeoSchema::verifyForward($pdo);
    $retirementMigration::migrate($pdo);
    $retirementMigration::verifyForward($pdo);
    \AdultCore\Website\PageSeoSchema::rollback($pdo);
    \AdultCore\Website\PageSeoSchema::verifyRollback($pdo);
    \AdultCore\Website\PublicCatalogSchema::rollback($pdo);
    \AdultCore\Website\PublicCatalogSchema::verifyRollback($pdo);
    \AdultCore\Website\PublicTeaserSchema::rollback($pdo);
    \AdultCore\Website\PublicTeaserSchema::verifyRollback($pdo);
    \AdultCore\Website\PublicTeaserSchema::migrate($pdo);
    \AdultCore\Website\PublicTeaserSchema::verifyForward($pdo);
    \AdultCore\Membership\PublicMembershipSchema::rollback($pdo);
    \AdultCore\Membership\PublicMembershipSchema::verifyRollback($pdo);
    \AdultCore\Membership\PublicMembershipSchema::migrate($pdo);
    \AdultCore\Membership\PublicMembershipSchema::verifyForward($pdo);
    \AdultCore\Website\PublicCatalogSchema::migrate($pdo);
    \AdultCore\Website\PublicCatalogSchema::verifyForward($pdo);
    \AdultCore\Website\PageSeoSchema::migrate($pdo);
    \AdultCore\Website\PageSeoSchema::verifyForward($pdo);
    ThemeCustomizationSchema::rollback($pdo);
    ThemeCustomizationSchema::verifyRollback($pdo);
    MemberNotificationSchema::rollback($pdo);
    MemberNotificationSchema::verifyRollback($pdo);
    MemberNotificationSchema::migrate($pdo);
    MemberNotificationSchema::verifyForward($pdo);
    ViewingHistorySchema::rollback($pdo);
    ViewingHistorySchema::verifyRollback($pdo);
    ViewingHistorySchema::migrate($pdo);
    ViewingHistorySchema::verifyForward($pdo);
    ThemeCustomizationSchema::migrate($pdo);
    ThemeCustomizationSchema::verifyForward($pdo);
    $accounts = new MemberAccounts($pdo);
    $accounts->register('newmember@example.test', 'long-example-passphrase');
    $member = $accounts->verify('newmember@example.test', 'long-example-passphrase');
    $profiles=new \AdultCore\Member\MemberProfiles($pdo);
    if ($profiles->current((int)$member['id'])!==null
        || $profiles->current((int)$valid['id'])!==null) {
        throw new RuntimeException('Private member profile leaked staff or invented a name.');
    }
    $profiles->save((int)$member['id'],0,'Nickname <private>');
    if ($profiles->current((int)$member['id'])!==[
        'display_name'=>'Nickname <private>','revision'=>1]) {
        throw new RuntimeException('Local member private display name not saved.');
    }
    $profiles->save((int)$member['id'],1,'Updated <private>');
    foreach ([
        static fn()=> $profiles->save((int)$member['id'],1,'Stale nickname'),
        static fn()=> $profiles->save((int)$valid['id'],0,'Manager cannot set profile'),
        static fn()=> $profiles->save((int)$member['id'],2,'Updated <private>'),
        static fn()=> $profiles->save((int)$member['id'],2,"Bad\nDisplay"),
    ] as $invalidProfile) {
        try {
            $invalidProfile();
            throw new RuntimeException('Unsafe private profile edit accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Unsafe private profile edit accepted.') throw $e;
        }
    }
    if ($profiles->current((int)$member['id'])!==[
        'display_name'=>'Updated <private>','revision'=>2]) {
        throw new RuntimeException('Denied profile edit modified private member data.');
    }
    foreach ([
        static fn()=> $profiles->clear((int)$member['id'],1),
        static fn()=> $profiles->clear((int)$valid['id'],1),
        static fn()=> $profiles->clear((int)$member['id'],0),
    ] as $invalidClear) {
        try {
            $invalidClear();
            throw new RuntimeException('Invalid member profile clear accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Invalid member profile clear accepted.') throw $e;
        }
    }
    $profiles->clear((int)$member['id'],2);
    if ($profiles->current((int)$member['id'])!==['display_name'=>'','revision'=>3]) {
        throw new RuntimeException('Private nickname clearing failed to preserve monotonic revision.');
    }
    try {
        $profiles->clear((int)$member['id'],2);
        throw new RuntimeException('Stale duplicate clear was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale duplicate clear was accepted.') throw $e;
    }
    $profiles->save((int)$member['id'],3,'Restored private nickname');
    if ($profiles->current((int)$member['id'])!==[
        'display_name'=>'Restored private nickname','revision'=>4]) {
        throw new RuntimeException('Private nickname could not be set again after clearing.');
    }
    $safety=new LocalMemberSafety($pdo);
    $generationBefore=(new PasswordRecovery($pdo))->generation((int)$member['id']);
    if ($safety->change((int)$valid['id'],(int)$member['id'],
        'suspend','pending','Local safety suspension test note')!=='suspended'
        || $accounts->verify('newmember@example.test','long-example-passphrase')!==null
        || $accounts->byId((int)$member['id'])!==null
        || (new PasswordRecovery($pdo))->generation((int)$member['id'])!==$generationBefore+1) {
        throw new RuntimeException('Local member suspension failed to revoke account access and session epoch.');
    }
    if ($profiles->current((int)$member['id'])!==null) {
        throw new RuntimeException('Suspended member could read a private nickname.');
    }
    foreach ([
        static fn()=> $profiles->save((int)$member['id'],4,'Suspended edit denied'),
        static fn()=> $profiles->clear((int)$member['id'],4),
    ] as $blockedSuspendedProfile) {
        try {
            $blockedSuspendedProfile();
            throw new RuntimeException('Suspended member edited private profile.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Suspended member edited private profile.') throw $e;
        }
    }
    try {
        $safety->change((int)$valid['id'],(int)$member['id'],
            'suspend','pending','Stale replay should be refused');
        throw new RuntimeException('Stale member suspension was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale member suspension was accepted.') throw $e;
    }
    if ($safety->change((int)$valid['id'],(int)$member['id'],
        'restore_pending','suspended','Local member safety restoration note')!=='pending'
        || (new PasswordRecovery($pdo))->generation((int)$member['id'])!==$generationBefore+2
        || $accounts->byId((int)$member['id'])['status']!=='pending'
        || count($safety->history((int)$valid['id'],(int)$member['id']))!==2
        || count($safety->historyPage((int)$valid['id'],(int)$member['id'])['items'])!==2) {
        throw new RuntimeException('Local member restore was not pending or did not retain private audit.');
    }
    if ($profiles->current((int)$member['id'])!==[
        'display_name'=>'Restored private nickname','revision'=>4]) {
        throw new RuntimeException('Pending-only restore did not preserve private nickname.');
    }
    foreach ([
        static fn()=> $safety->historyPage((int)$valid['id'],(int)$member['id'],0),
        static fn()=> $safety->historyPage($moderatorId,(int)$member['id']),
        static fn()=> $safety->change($moderatorId,(int)$member['id'],
            'suspend','pending','Moderator cannot change accounts'),
        static fn()=> $safety->change((int)$valid['id'],(int)$valid['id'],
            'suspend','active','Cannot suspend site manager'),
        static fn()=> $safety->change((int)$valid['id'],(int)$member['id'],
            'restore_pending','pending','Cannot activate a member'),
    ] as $badMemberAction) {
        try {
            $badMemberAction();
            throw new RuntimeException('Unsafe local member safety transition accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Unsafe local member safety transition accepted.') throw $e;
        }
    }
    $directory=new \AdultCore\Member\MemberDirectory($pdo);
    $byEmail=$directory->byEmail(' NEWMEMBER@EXAMPLE.TEST ');
    if ($byEmail===null || $byEmail['id']!==(int)$member['id']
        || $byEmail['status']!=='pending'
        || $directory->byEmail('no-such-local-member@example.test')!==null
        || $directory->byEmail('owner@example.test')!==null) {
        throw new RuntimeException('Exact member email query leaked staff or returned wrong account.');
    }
    foreach (['',str_repeat('a',192),"bad\n@example.test",'not-email'] as $invalidEmail) {
        try {
            $directory->byEmail($invalidEmail);
            throw new RuntimeException('Invalid member email lookup was allowed.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Invalid member email lookup was allowed.') throw $e;
        }
    }
    $oneMember=$directory->page(null,'pending',(int)$member['id']);
    if (count($oneMember['members'])!==1
        || $oneMember['members'][0]['email']!=='newmember@example.test'
        || $oneMember['next']!==null
        || $directory->page(null,'suspended',(int)$member['id'])['members']!==[]) {
        throw new RuntimeException('Owner numeric lookup leaked another member or ignored local state.');
    }
    foreach ([
        static fn()=> $directory->page(null,null,0),
        static fn()=> $directory->page((int)$member['id'],null,(int)$member['id']),
    ] as $invalidLookup) {
        try {
            $invalidLookup();
            throw new RuntimeException('Invalid numeric member lookup was accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Invalid numeric member lookup was accepted.') throw $e;
        }
    }
    if (($member['status'] ?? '') !== 'pending'
        || $accounts->verify('newmember@example.test', 'wrong') !== null) {
        throw new RuntimeException('Member registration must remain pending and use password hashes.');
    }
    $emailConfirmations=new EmailConfirmations($pdo);
    if ($emailConfirmations->verified((int)$member['id'])) throw new RuntimeException('Member automatically email-confirmed.');
    $firstEmailToken=$emailConfirmations->issue((int)$member['id']);
    if (strlen($firstEmailToken)!==64 || preg_match('/^[a-f0-9]{64}$/D',$firstEmailToken)!==1) throw new RuntimeException('Email token format invalid.');
    if ($emailConfirmations->confirm('not-a-token') || $emailConfirmations->verified((int)$member['id'])) throw new RuntimeException('Bad email confirmation was accepted.');
    try { $emailConfirmations->issue((int)$member['id']); throw new RuntimeException('Resend cooldown was bypassed.'); }
    catch (RuntimeException $e) { if ($e->getMessage()==='Resend cooldown was bypassed.') throw $e; }
    // Explicitly expire the first token and verify it is never accepted.
    $pdo->prepare('UPDATE ac_member_email_confirmations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND),issued_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE) WHERE user_id=?')->execute([$member['id']]);
    if ($emailConfirmations->confirm($firstEmailToken)) throw new RuntimeException('Expired email token was accepted.');
    $secondEmailToken=$emailConfirmations->issue((int)$member['id']);
    if ($emailConfirmations->confirm($firstEmailToken) || !$emailConfirmations->confirm($secondEmailToken)
        || $emailConfirmations->confirm($secondEmailToken) || !$emailConfirmations->verified((int)$member['id'])) {
        throw new RuntimeException('Email token single-use confirmation failed.');
    }
    if ($accounts->byId((int)$member['id'])['status']!=='pending') throw new RuntimeException('Email confirmation activated pending member.');
    // Owner-managed local creator tools: an existing confirmed member, not
    // platform signup, may only produce private text-planning drafts.
    $creators=new LocalCreators($pdo);
    try {
        $creators->provision($moderatorId,'newmember@example.test','Moderator cannot grant creators');
        throw new RuntimeException('Moderator granted local creator permissions.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator granted local creator permissions.') throw $e;
    }
    try {
        $creators->provision((int)$valid['id'],'missing@example.test','Unknown member');
        throw new RuntimeException('Unknown member received creator permissions.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Unknown member received creator permissions.') throw $e;
    }
    $creatorId=$creators->provision((int)$valid['id'],'NEWMEMBER@example.test','Cajun <Creator>');
    $activeCreator=$creators->activeForMember((int)$member['id']);
    if ($creatorId<1 || !is_array($activeCreator) ||
        $activeCreator['display_name']!=='Cajun <Creator>' ||
        $accounts->byId((int)$member['id'])['status']!=='pending') {
        throw new RuntimeException('Local owner creator grant changed member status or failed to persist.');
    }
    try {
        $creators->provision((int)$valid['id'],'newmember@example.test','Duplicate creator');
        throw new RuntimeException('Duplicate creator grant accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Duplicate creator grant accepted.') throw $e;
    }
    $originalContentCount=(int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn();
    $draftId=$creators->saveDraft((int)$member['id'],null,null,
        'My private <draft>','A private text-only creator draft, never a public gallery.');
    $drafts=$creators->ownDrafts((int)$member['id']);
    if ($draftId<1 || count($drafts)!==1 || $drafts[0]['status']!=='private'
        || $drafts[0]['title']!=='My private <draft>'
        || (int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn()!==$originalContentCount) {
        throw new RuntimeException('Creator planning leaked into public moderation/media content.');
    }
    try {
        $creators->saveDraft((int)$member['id'],$draftId,999,'Stale draft',
            'A concurrent edit must not be accepted into the workspace.');
        throw new RuntimeException('Stale creator draft edit accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale creator draft edit accepted.') throw $e;
    }
    $creators->saveDraft((int)$member['id'],$draftId,(int)$drafts[0]['revision'],
        'Updated private draft','Updated private text planning, still unpublished.');
    $accounts->register('secondcreator@example.test','long-example-second-password');
    $secondMember=$accounts->verify('secondcreator@example.test','long-example-second-password');
    if (!is_array($secondMember)) throw new RuntimeException('Second member fixture failed.');
    try {
        $creators->provision((int)$valid['id'],'secondcreator@example.test','Unconfirmed creator');
        throw new RuntimeException('Unconfirmed email was accepted for creator access.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Unconfirmed email was accepted for creator access.') throw $e;
    }
    $secondToken=$emailConfirmations->issue((int)$secondMember['id']);
    if (!$emailConfirmations->confirm($secondToken)) throw new RuntimeException('Second member confirmation failed.');
    $secondCreatorId=$creators->provision((int)$valid['id'],'secondcreator@example.test','Second creator');
    if ($creators->ownDrafts((int)$secondMember['id'])!==[]) {
        throw new RuntimeException('One creator could read another creator\'s private drafts.');
    }
    try {
        $creators->saveDraft((int)$secondMember['id'],$draftId,1,'Cross-account edit',
            'This is an unauthorized creator draft edit attempt.');
        throw new RuntimeException('Cross-creator draft edit accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Cross-creator draft edit accepted.') throw $e;
    }
    $ownerPlans=$creators->privatePlansForOwner((int)$valid['id'],$creatorId);
    if (!is_array($ownerPlans) || count($ownerPlans['drafts'])!==1
        || $ownerPlans['drafts'][0]['title']!=='Updated private draft'
        || $creators->privatePlansForOwner((int)$valid['id'],99999999)!==null) {
        throw new RuntimeException('Local owner private draft review missing or exposed wrong content.');
    }
    try {
        $creators->privatePlansForOwner($moderatorId,$creatorId);
        throw new RuntimeException('Moderator read privileged owner draft plans.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator read privileged owner draft plans.') throw $e;
    }
    $olderManaged=$creators->managed((int)$valid['id'],$creatorId+1);
    $tooOldManaged=$creators->managed((int)$valid['id'],$creatorId);
    if (count($olderManaged)!==1 || (int)$olderManaged[0]['id']!==$creatorId
        || $tooOldManaged!==[]) {
        throw new RuntimeException('Local creator manager pagination leaked older/other records.');
    }
    $managed=$creators->managed((int)$valid['id']);
    if (count($managed)!==2 || (int)$managed[1]['id']!==$creatorId ||
        (int)$managed[1]['draft_count']!==1) {
        throw new RuntimeException('Owner local creator list and private draft counters wrong.');
    }
    try {
        $creators->managed($moderatorId);
        throw new RuntimeException('Moderator read privileged creator management table.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator read privileged creator management table.') throw $e;
    }
    $creators->setStatus((int)$valid['id'],$creatorId,1,'suspend');
    if ($creators->activeForMember((int)$member['id'])!==null ||
        $creators->ownDrafts((int)$member['id'])!==[]) {
        throw new RuntimeException('Suspension did not revoke private creator workspace.');
    }
    try {
        $creators->saveDraft((int)$member['id'],null,null,'Blocked while suspended',
            'Suspended creators must have no access to private draft writes.');
        throw new RuntimeException('Suspended creator wrote a private draft.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Suspended creator wrote a private draft.') throw $e;
    }
    try {
        $creators->setStatus((int)$valid['id'],$creatorId,1,'restore');
        throw new RuntimeException('Stale creator restoration accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale creator restoration accepted.') throw $e;
    }
    $creators->setStatus((int)$valid['id'],$creatorId,2,'restore');
    if ($creators->activeForMember((int)$member['id'])===null ||
        count($creators->ownDrafts((int)$member['id']))!==1 ||
        array_column($creators->audit((int)$valid['id']),'action')[0]!=='restored') {
        throw new RuntimeException('Local creator restoration, draft isolation or audit failed.');
    }
    try {
        $creators->rename((int)$valid['id'],$creatorId,2,'An outdated creator name');
        throw new RuntimeException('Stale creator display name overwrite accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale creator display name overwrite accepted.') throw $e;
    }
    try {
        $creators->rename($moderatorId,$creatorId,3,'Unauthorized rename');
        throw new RuntimeException('Moderator changed a creator display name.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator changed a creator display name.') throw $e;
    }
    $creators->rename((int)$valid['id'],$creatorId,3,'Renamed <Creator>');
    $renamedCreator=$creators->activeForMember((int)$member['id']);
    if ($renamedCreator['display_name']!=='Renamed <Creator>' ||
        count($creators->ownDrafts((int)$member['id']))!==1 ||
        $creators->audit((int)$valid['id'])[0]['action']!=='renamed') {
        throw new RuntimeException('Creator rename changed privileges/drafts or lacked local audit.');
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_age_verifications')->fetchColumn()!==0) {
        throw new RuntimeException('Local creator grant pretended to verify age.');
    }
    // Strictly private text review. Moderators may request changes or
    // reject; there is NO approve/publish transition or media insertion.
    $textReview=new CreatorDraftReview($pdo);
    $beforeContent=(int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn();
    if ($textReview->queue($moderatorId)!==[]) {
        throw new RuntimeException('Unsubmitted private creator plan leaked to review queue.');
    }
    try {
        $textReview->queue((int)$member['id']);
        throw new RuntimeException('Member could read moderator text-review queue.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Member could read moderator text-review queue.') throw $e;
    }
    $ready=$creators->ownDrafts((int)$member['id'])[0];
    try {
        $textReview->submit((int)$secondMember['id'],$draftId,(int)$ready['revision']);
        throw new RuntimeException('Other creator submitted another account\'s private plan.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Other creator submitted another account\'s private plan.') throw $e;
    }
    $textReview->submit((int)$member['id'],$draftId,(int)$ready['revision']);
    $submitted=$creators->ownDrafts((int)$member['id'])[0];
    $queue=$textReview->queue($moderatorId);
    if ($submitted['status']!=='submitted' || count($queue)!==1
        || (int)$queue[0]['id']!==$draftId || (int)$queue[0]['revision']!==(int)$submitted['revision']) {
        throw new RuntimeException('Submitted private text plan not locked for local review.');
    }
    try {
        $creators->saveDraft((int)$member['id'],$draftId,(int)$submitted['revision'],
            'Forbidden edit while submitted','This edit must be denied while the private plan is under review.');
        throw new RuntimeException('Creator edited submitted private text.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Creator edited submitted private text.') throw $e;
    }
    foreach (['approved','published','accepted'] as $unsafe) {
        try {
            $textReview->decide($moderatorId,$draftId,(int)$submitted['revision'],
                $unsafe,'Moderator cannot approve or publish this text-only plan.');
            throw new RuntimeException('Moderator transitioned private creator text to public/approved.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Moderator transitioned private creator text to public/approved.') throw $e;
        }
    }
    try {
        $textReview->decide((int)$member['id'],$draftId,(int)$submitted['revision'],
            'changes','Member may not review their own submitted text plan.');
        throw new RuntimeException('Member made unauthorized text-review decision.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Member made unauthorized text-review decision.') throw $e;
    }
    $textReview->decide($moderatorId,$draftId,(int)$submitted['revision'],
        'changes','Please clarify the private story and exclude all identity evidence.');
    $rework=$creators->ownDrafts((int)$member['id'])[0];
    if ($rework['status']!=='changes'
        || !str_contains((string)$rework['review_note'],'clarify')
        || $textReview->queue($moderatorId)!==[]) {
        throw new RuntimeException('Moderator private revision feedback unavailable to creator.');
    }
    try {
        $textReview->submit((int)$member['id'],$draftId,(int)$rework['revision']);
        throw new RuntimeException('Creator resubmitted requested changes without editing first.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Creator resubmitted requested changes without editing first.') throw $e;
    }
    $creators->saveDraft((int)$member['id'],$draftId,(int)$rework['revision'],
        'Revised private story','A revised private summary with no evidence, media or publication.');
    $feedbackRepo=new CreatorFeedbackHistory($pdo);
    $retained=$feedbackRepo->forMember((int)$member['id']);
    if (count($retained)!==1 || $retained[0]['decision']!=='changes'
        || !str_contains((string)$retained[0]['feedback'],'clarify')
        || $feedbackRepo->forMember((int)$secondMember['id'])!==[]) {
        throw new RuntimeException('Review history was lost on edit or leaked to unrelated member.');
    }
    try {
        $feedbackRepo->forOwner($moderatorId,$creatorId);
        throw new RuntimeException('Moderator accessed protected owner feedback history.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator accessed protected owner feedback history.') throw $e;
    }
    $revised=$creators->ownDrafts((int)$member['id'])[0];
    if ($revised['status']!=='private' || (string)$revised['review_note']!=='') {
        throw new RuntimeException('Revision failed to clear obsolete moderator feedback.');
    }
    $textReview->submit((int)$member['id'],$draftId,(int)$revised['revision']);
    $resubmitted=$creators->ownDrafts((int)$member['id'])[0];
    try {
        $textReview->decide($moderatorId,$draftId,(int)$submitted['revision'],
            'rejected','A stale moderation decision must not overwrite a newer submission.');
        throw new RuntimeException('Stale moderator review revision was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale moderator review revision was accepted.') throw $e;
    }
    $textReview->decide($moderatorId,$draftId,(int)$resubmitted['revision'],
        'rejected','Rejected because required rights and documentation are not ready.');
    $rejected=$creators->ownDrafts((int)$member['id'])[0];
    $allFeedback=$feedbackRepo->forMember((int)$member['id']);
    $ownerFeedback=$feedbackRepo->forOwner((int)$valid['id'],$creatorId);
    if (count($allFeedback)!==2 || count($ownerFeedback)!==2
        || $allFeedback[0]['decision']!=='rejected'
        || $allFeedback[1]['decision']!=='changes'
        || !str_contains((string)$allFeedback[1]['feedback'],'clarify')
        || (int)$allFeedback[0]['submitted_revision']!==(int)$resubmitted['revision']
        || (int)$ownerFeedback[0]['reviewer_id']!==$moderatorId) {
        throw new RuntimeException('Revision-bound private feedback timeline was incomplete.');
    }
    if ($rejected['status']!=='rejected' || !str_contains((string)$rejected['review_note'],'Rejected')
        || $textReview->queue($moderatorId)!==[]) {
        throw new RuntimeException('Rejected private text plan stayed in queue or lost feedback.');
    }
    try {
        $creators->saveDraft((int)$member['id'],$draftId,(int)$rejected['revision'],
            'Attempted rejected draft edit','Rejected plans may not be resubmitted by the creator.');
        throw new RuntimeException('Rejected private plan was edited without owner intervention.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Rejected private plan was edited without owner intervention.') throw $e;
    }
    $q=$pdo->prepare('SELECT action FROM ac_creator_draft_events WHERE draft_id=? ORDER BY id');
    $q->execute([$draftId]);
    if ($q->fetchAll(PDO::FETCH_COLUMN)!==['submitted','changes','submitted','rejected']
        || (int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn()!==$beforeContent
        || (int)$pdo->query('SELECT COUNT(*) FROM ac_age_verifications')->fetchColumn()!==0) {
        throw new RuntimeException('Text review mutated public content, verification or audit history.');
    }
    $ownerAfterReview=$creators->privatePlansForOwner((int)$valid['id'],$creatorId);
    if ($ownerAfterReview['drafts'][0]['status']!=='rejected'
        || !str_contains((string)$ownerAfterReview['drafts'][0]['review_note'],'Rejected')
        || count($ownerAfterReview['events'])!==4
        || $ownerAfterReview['events'][0]['action']!=='rejected') {
        throw new RuntimeException('Local owner cannot inspect retained rejected text plans.');
    }
    // A creator can withdraw only an undecided submission, preserving a
    // numeric audit event and restoring text editing without publication.
    $withdrawId=$creators->saveDraft((int)$member['id'],null,null,
        'Withdraw test plan','This private text plan should remain editable after withdrawal.');
    $textReview->submit((int)$member['id'],$withdrawId,1);
    if (count($textReview->queue($moderatorId))!==1) {
        throw new RuntimeException('Submitted withdrawal fixture was not privately queued.');
    }
    try {
        $textReview->withdraw((int)$secondMember['id'],$withdrawId,2);
        throw new RuntimeException('Another creator withdrew an unrelated text plan.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Another creator withdrew an unrelated text plan.') throw $e;
    }
    $textReview->withdraw((int)$member['id'],$withdrawId,2);
    $withdrawn=$creators->ownDrafts((int)$member['id'])[0];
    $eventQuery=$pdo->prepare('SELECT action FROM ac_creator_draft_events WHERE draft_id=? ORDER BY id');
    $eventQuery->execute([$withdrawId]);
    if ($withdrawn['status']!=='private' || (int)$withdrawn['revision']!==3
        || $eventQuery->fetchAll(PDO::FETCH_COLUMN)!==['submitted','withdrawn']
        || $textReview->queue($moderatorId)!==[]) {
        throw new RuntimeException('Withdrawing pending text failed to restore privacy or preserve audit.');
    }
    try {
        $textReview->withdraw((int)$member['id'],$withdrawId,3);
        throw new RuntimeException('Repeated withdrawal succeeded.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Repeated withdrawal succeeded.') throw $e;
    }
    try {
        $textReview->decide($moderatorId,$withdrawId,2,
            'changes','Moderator cannot review a withdrawn private plan.');
        throw new RuntimeException('Moderator reviewed a withdrawn plan.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator reviewed a withdrawn plan.') throw $e;
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn()!==$beforeContent) {
        throw new RuntimeException('Withdrawn text submission mutated public content.');
    }
    // Archiving a private, unsent plan is reversible but keeps the
    // audit and consumes a retained draft slot (never silent deletion).
    try {
        $creators->changeDraftArchive((int)$secondMember['id'],$withdrawId,3,'archive');
        throw new RuntimeException('Other creator archived a draft belonging to this account.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Other creator archived a draft belonging to this account.') throw $e;
    }
    $creators->changeDraftArchive((int)$member['id'],$withdrawId,3,'archive');
    $archived=$creators->ownDrafts((int)$member['id'])[0];
    if ($archived['status']!=='archived' || (int)$archived['revision']!==4
        || $creators->privatePlansForOwner((int)$valid['id'],$creatorId)['drafts'][0]['status']!=='archived') {
        throw new RuntimeException('Archiving an unsent private plan removed it or lost revision state.');
    }
    try {
        $textReview->submit((int)$member['id'],$withdrawId,4);
        throw new RuntimeException('Archived text plan was submitted for moderation.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Archived text plan was submitted for moderation.') throw $e;
    }
    try {
        $creators->saveDraft((int)$member['id'],$withdrawId,4,
            'Tampered with archived plan','Archived plan content must stay immutable until restoration.');
        throw new RuntimeException('Archived text plan could be edited.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Archived text plan could be edited.') throw $e;
    }
    try {
        $creators->changeDraftArchive((int)$member['id'],$withdrawId,3,'restore');
        throw new RuntimeException('Stale archive restore succeeded.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale archive restore succeeded.') throw $e;
    }
    $creators->changeDraftArchive((int)$member['id'],$withdrawId,4,'restore');
    $restoredPlan=$creators->ownDrafts((int)$member['id'])[0];
    $eventQuery->execute([$withdrawId]);
    if ($restoredPlan['status']!=='private' || (int)$restoredPlan['revision']!==5
        || $eventQuery->fetchAll(PDO::FETCH_COLUMN)!==['submitted','withdrawn','archived','restored']
        || (int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn()!==$beforeContent) {
        throw new RuntimeException('Private plan restoration lost text, event history or public isolation.');
    }
    try {
        $creators->changeDraftArchive((int)$member['id'],$draftId,7,'archive');
        throw new RuntimeException('Rejected plan could be archived to evade review.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Rejected plan could be archived to evade review.') throw $e;
    }
    // Verify m14 -> m15 upgrade preserves ONLY feedback with an actual
    // matching last review event, never inventing a reviewer for corrupt data.
    // This disposable test deliberately writes an old-style m14 decision
    // directly because the current live decision path already requires m15.
    $legacyDraftId=$creators->saveDraft((int)$secondMember['id'],null,null,
        'Pre-m15 text review','An older local plan whose current feedback must survive upgrade.');
    $textReview->submit((int)$secondMember['id'],$legacyDraftId,1);
    $pdo->prepare("UPDATE ac_creator_drafts
        SET status='changes',review_note=?,revision=revision+1,updated_at=UTC_TIMESTAMP()
        WHERE id=?")->execute(['Original m14 review feedback with verified provenance.',$legacyDraftId]);
    $pdo->prepare("INSERT INTO ac_creator_draft_events(draft_id,actor_id,action,created_at)
        VALUES (?,?,'changes',UTC_TIMESTAMP())")->execute([$legacyDraftId,$moderatorId]);
    CreatorFeedbackSchema::migrate($pdo);
    CreatorFeedbackSchema::migrate($pdo);
    $legacyFeedback=$feedbackRepo->forMember((int)$secondMember['id']);
    if (count($legacyFeedback)!==1 || (int)$legacyFeedback[0]['draft_id']!==$legacyDraftId
        || (int)$legacyFeedback[0]['submitted_revision']!==2
        || $legacyFeedback[0]['decision']!=='changes'
        || !str_contains((string)$legacyFeedback[0]['feedback'],'Original m14')
        || (int)$feedbackRepo->forOwner((int)$valid['id'],$secondCreatorId)[0]['reviewer_id']!==$moderatorId) {
        throw new RuntimeException('Repeatable m15 upgrade lost event-backed m14 current feedback.');
    }
    $unprovenDraftId=$creators->saveDraft((int)$secondMember['id'],null,null,
        'No verified reviewer','An old draft with no matching review event cannot be attributed.');
    $textReview->submit((int)$secondMember['id'],$unprovenDraftId,1);
    $pdo->prepare("UPDATE ac_creator_drafts
        SET status='changes',review_note=?,revision=revision+1,updated_at=UTC_TIMESTAMP()
        WHERE id=?")->execute(['A note without a matching reviewer event is not backfilled.',$unprovenDraftId]);
    CreatorFeedbackSchema::migrate($pdo);
    if (count($feedbackRepo->forMember((int)$secondMember['id']))!==1) {
        throw new RuntimeException('Creator migration guessed unverified historic reviewer attribution.');
    }
    // More than 50 submitted local text plans must remain reachable in
    // ordered, role-protected pages. A second creator avoids the 50-private
    // drafts-per-creator cap while testing site-wide moderation throughput.
    $queueBeforeCount=(int)$pdo->query("SELECT COUNT(*) FROM ac_creator_drafts
        WHERE status='submitted'")->fetchColumn();
    if ($queueBeforeCount!==0) throw new RuntimeException('Creator queue fixture not empty before pagination test.');
    $createdQueueIds=[];
    for ($i=1;$i<=51;$i++) {
        $creatorMember=$i%2===0?(int)$member['id']:(int)$secondMember['id'];
        $qId=$creators->saveDraft($creatorMember,null,null,
            'Review queue item '.str_pad((string)$i,3,'0',STR_PAD_LEFT),
            'Private pending text-plan pagination regression fixture '.$i.'.');
        $textReview->submit($creatorMember,$qId,1);
        $createdQueueIds[]=$qId;
    }
    $firstPage=$textReview->queuePage($moderatorId);
    if (count($firstPage['drafts'])!==50 || !is_string($firstPage['next'])
        || $firstPage['next']==='') {
        throw new RuntimeException('First local creator text-review page lacks bounded next cursor.');
    }
    $secondPage=$textReview->queuePage($moderatorId,$firstPage['next']);
    $seenIds=array_merge(
        array_map('intval',array_column($firstPage['drafts'],'id')),
        array_map('intval',array_column($secondPage['drafts'],'id'))
    );
    sort($createdQueueIds);sort($seenIds);
    if (count($secondPage['drafts'])!==1 || $secondPage['next']!==null
        || $createdQueueIds!==$seenIds) {
        throw new RuntimeException('Review queue pagination skipped, leaked or duplicated creator plans.');
    }
    foreach (['bad*cursor',rtrim(strtr(base64_encode('2026-99-99 99:99:99|1'),
             '+/','-_'),'='),str_repeat('a',101)] as $badCursor) {
        try {
            $textReview->queuePage($moderatorId,$badCursor);
            throw new RuntimeException('Malformed private review cursor accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Malformed private review cursor accepted.') throw $e;
        }
    }
    try {
        $textReview->queuePage((int)$member['id'],$firstPage['next']);
        throw new RuntimeException('Member bypassed moderation permission by supplying a cursor.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Member bypassed moderation permission by supplying a cursor.') throw $e;
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn()!==$beforeContent) {
        throw new RuntimeException('Private moderation queue paging affected public content.');
    }
    // Pro creator video review is a retained processing-input state machine,
    // separate from ac_media and all publication/delivery predicates.
    $videoDraftId=$creators->saveDraft((int)$member['id'],null,null,
        'Private video processing fixture','A retained private MP4 processing review fixture with no delivery route.');
    $textReview->submit((int)$member['id'],$videoDraftId,1);
    $pdo->exec("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Private video input content','draft','private','pending',1,0,UTC_TIMESTAMP())");
    $videoInputContent=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO ac_creator_content
        (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())')
        ->execute([$videoDraftId,$videoInputContent]);
    $addVideo=$pdo->prepare("INSERT INTO ac_creator_video_inputs
        (creator_draft_id,content_id,input_key,input_sha256,input_bytes,status,created_at)
        VALUES (?,?,?,?,?,'pending',UTC_TIMESTAMP())");
    $videoIds=[];$videoBodies=[];
    foreach (['reject','authorize','withdraw','tamper'] as $index=>$kind) {
        $videoBodies[$kind]="\0\0\0\x18ftypisom".str_repeat(chr(65+$index),11988+$index);
        $addVideo->execute([$videoDraftId,$videoInputContent,str_repeat(dechex($index+1),40),
            hash('sha256',$videoBodies[$kind]),strlen($videoBodies[$kind])]);
        $videoIds[$kind]=(int)$pdo->lastInsertId();
    }
    $videoWork=$root.'/storage/pro-video-work';
    if (!is_dir($videoWork) && !mkdir($videoWork,0700)) {
        throw new RuntimeException('Could not create disposable private video workspace.');
    }
    chmod($videoWork,0700);
    file_put_contents($videoWork.'/'.str_repeat('2',40).'.mp4',$videoBodies['authorize']);
    file_put_contents($videoWork.'/'.str_repeat('4',40).'.mp4',$videoBodies['tamper'].'changed');
    chmod($videoWork.'/'.str_repeat('2',40).'.mp4',0600);
    chmod($videoWork.'/'.str_repeat('4',40).'.mp4',0600);
    $videoIntake=new CreatorVideoIntake($pdo);
    $videoStorage=new \AdultCore\Creator\PrivateVideoIntakeStorage($root);
    try {
        $videoIntake->review($videoIds['authorize'],$moderatorId,'authorized',
            'A moderator must not authorize private video processing.',$videoStorage);
        throw new RuntimeException('Moderator authorized creator video processing.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator authorized creator video processing.') throw $e;
    }
    $videoIntake->review($videoIds['reject'],$moderatorId,'rejected',
        'Reject this retained input without deleting private evidence.',$videoStorage);
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    $videoIntake->review($videoIds['authorize'],(int)$valid['id'],'authorized',
        'Authorize only later bounded private processing; do not publish.',$videoStorage);
    $videoJobs=new CreatorVideoJobQueue($pdo);
    $queueable=$videoJobs->queueablePage()['items'];
    if(count($queueable)!==1||(int)$queueable[0]['id']!==$videoIds['authorize']
        ||($queueable[0]['job_status']??null)!==null) {
        throw new RuntimeException('Authorized creator video was not visible in the protected job queue.');
    }
    try {
        $videoJobs->queue($videoIds['authorize'],$moderatorId,$videoStorage);
        throw new RuntimeException('Moderator queued an authorized creator video.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator queued an authorized creator video.') throw $e;
    }
    $videoJobId=$videoJobs->queue($videoIds['authorize'],(int)$valid['id'],$videoStorage);
    $claim=$videoJobs->claimNext($videoStorage);
    if(!is_array($claim)||(int)$claim['job_id']!==$videoJobId
        ||(int)$claim['video_input_id']!==$videoIds['authorize']
        ||$claim['input_sha256']!==hash('sha256',$videoBodies['authorize'])) {
        throw new RuntimeException('Exact creator video worker claim was not issued.');
    }
    try {
        $videoJobs->fail($videoJobId,str_repeat('0',64),'A forged claim token must not resolve this processing job.');
        throw new RuntimeException('Forged creator video claim token resolved a job.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Forged creator video claim token resolved a job.') throw $e;
    }
    $videoJobs->fail($videoJobId,$claim['claim_token'],'Synthetic processing failure retained for bounded retry testing.');
    for($attempt=2;$attempt<=3;++$attempt){
        if($videoJobs->queue($videoIds['authorize'],(int)$valid['id'],$videoStorage)!==$videoJobId)
            throw new RuntimeException('Creator video retry replaced the retained job identity.');
        $retry=$videoJobs->claimNext($videoStorage);
        if(!is_array($retry)||$retry['claim_token']===$claim['claim_token'])
            throw new RuntimeException('Creator video retry did not issue a fresh one-time claim token.');
        $videoJobs->fail($videoJobId,$retry['claim_token'],'Synthetic bounded processing failure number '.$attempt.' retained.');
        $claim=$retry;
    }
    try {
        $videoJobs->queue($videoIds['authorize'],(int)$valid['id'],$videoStorage);
        throw new RuntimeException('Creator video retry exceeded the three-claim limit.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Creator video retry exceeded the three-claim limit.') throw $e;
    }
    $videoJob=$pdo->query("SELECT status,attempts,claim_token_sha256,failure_note
        FROM ac_creator_video_jobs WHERE id={$videoJobId}")->fetch(PDO::FETCH_ASSOC);
    if(!is_array($videoJob)||$videoJob['status']!=='failed'||(int)$videoJob['attempts']!==3
        ||!is_string($videoJob['claim_token_sha256'])||strlen($videoJob['claim_token_sha256'])!==64
        ||str_contains((string)$videoJob['failure_note'],$claim['claim_token'])
        ||(int)$pdo->query("SELECT COUNT(*) FROM ac_media WHERE content_id={$videoInputContent}")->fetchColumn()!==0) {
        throw new RuntimeException('Creator video failure lifecycle exposed a token or created delivery media.');
    }
    try {
        $videoIntake->review($videoIds['tamper'],(int)$valid['id'],'authorized',
            'Changed bytes must not receive processing authorization.',$videoStorage);
        throw new RuntimeException('Changed creator video input was authorized.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Changed creator video input was authorized.') throw $e;
    }
    $videoIntake->review($videoIds['tamper'],$moderatorId,'rejected',
        'Reject the changed retained input without processing.',$videoStorage);
    $pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");
    $videoIntake->withdraw((int)$member['id'],$videoDraftId,$videoIds['withdraw'],2);
    $states=$pdo->query("SELECT status FROM ac_creator_video_inputs
        WHERE creator_draft_id={$videoDraftId} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    if ($states!==['rejected','authorized','withdrawn','rejected']
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_media WHERE content_id={$videoInputContent}")->fetchColumn()!==0
        || $videoIntake->pendingPage()['items']!==[]) {
        throw new RuntimeException('Creator video review created delivery media or incorrect retained states.');
    }
    // Creator gallery presentation is an append-only, exact-media-set owner
    // decision. It controls display order/cover/descriptions but never review.
    $galleryDraftId=$creators->saveDraft((int)$member['id'],null,null,
        'Gallery presentation fixture','A complete creator gallery presentation revision fixture.');
    $textReview->submit((int)$member['id'],$galleryDraftId,1);
    $pdo->exec("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Creator presentation content','draft','private','pending',1,1,UTC_TIMESTAMP())");
    $galleryContentId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO ac_creator_content
        (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())')
        ->execute([$galleryDraftId,$galleryContentId]);
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/png','pending'),(?,?,'image/jpeg','approved')")->execute([
            $galleryContentId,bin2hex(random_bytes(20)),$galleryContentId,bin2hex(random_bytes(20)),
        ]);
    $galleryMedia=array_map('intval',$pdo->query("SELECT id FROM ac_media
        WHERE content_id={$galleryContentId} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN));
    $galleryPresentation=new CreatorGalleryPresentation($pdo);
    try{
        $galleryPresentation->save($galleryContentId,$moderatorId,[
            ['media_id'=>$galleryMedia[0],'position'=>1,'description'=>'First protected scene'],
            ['media_id'=>$galleryMedia[1],'position'=>2,'description'=>'Second protected scene'],
        ],$galleryMedia[0],'Moderator must not control creator presentation.');
        throw new RuntimeException('Moderator saved a creator gallery presentation.');
    }catch(RuntimeException $e){if($e->getMessage()==='Moderator saved a creator gallery presentation.')throw $e;}
    try{
        $galleryPresentation->save($galleryContentId,(int)$valid['id'],[
            ['media_id'=>$galleryMedia[0],'position'=>1,'description'=>'Incomplete protected scene'],
        ],$galleryMedia[0],'Incomplete media set must be refused.');
        throw new RuntimeException('Incomplete gallery presentation was saved.');
    }catch(RuntimeException $e){if($e->getMessage()==='Incomplete gallery presentation was saved.')throw $e;}
    $revisionOne=$galleryPresentation->save($galleryContentId,(int)$valid['id'],[
        ['media_id'=>$galleryMedia[1],'position'=>1,'description'=>'Cover <scene> & context'],
        ['media_id'=>$galleryMedia[0],'position'=>2,'description'=>'Following protected scene'],
    ],$galleryMedia[1],'Owner selected complete order, cover and accessible descriptions.');
    $current=$galleryPresentation->requireCurrent($galleryContentId,$galleryMedia);
    $revisionTwo=$galleryPresentation->save($galleryContentId,(int)$valid['id'],[
        ['media_id'=>$galleryMedia[0],'position'=>1,'description'=>'Revised opening protected scene'],
        ['media_id'=>$galleryMedia[1],'position'=>2,'description'=>'Revised cover context scene'],
    ],$galleryMedia[1],'Owner retained a second complete presentation revision.');
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/webp','pending')")->execute([$galleryContentId,bin2hex(random_bytes(20))]);
    $galleryMedia[]=(int)$pdo->lastInsertId();$staleRefused=false;
    try{$galleryPresentation->requireCurrent($galleryContentId,$galleryMedia);}
    catch(RuntimeException $e){$staleRefused=$e->getMessage()==='Creator gallery presentation is incomplete or stale.';}
    $revisionThree=$galleryPresentation->save($galleryContentId,(int)$valid['id'],[
        ['media_id'=>$galleryMedia[0],'position'=>1,'description'=>'Complete first protected scene'],
        ['media_id'=>$galleryMedia[1],'position'=>2,'description'=>'Complete selected cover scene'],
        ['media_id'=>$galleryMedia[2],'position'=>3,'description'=>'Complete final protected scene'],
    ],$galleryMedia[1],'Owner updated the presentation after the exact media set changed.');
    if($revisionOne!==1||$revisionTwo!==2||$revisionThree!==3||!$staleRefused
        ||array_column($current,'media_id')!==[$galleryMedia[1],$galleryMedia[0]]
        ||!$current[0]['is_cover']||$current[0]['description']!=='Cover <scene> & context'
        ||(int)$pdo->query("SELECT COUNT(*) FROM ac_creator_gallery_revisions WHERE content_id={$galleryContentId}")->fetchColumn()!==3
        ||(int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions WHERE content_id={$galleryContentId}
            AND action='creator_gallery_layout_saved'")->fetchColumn()!==3) {
        throw new RuntimeException('Creator gallery presentation did not preserve exact ordered revision history.');
    }
    // Creator-owned whole-content takedown is immediate and can only move
    // toward retained quarantine or irreversible rejection.
    $takedownDraftId=$creators->saveDraft((int)$member['id'],null,null,
        'Whole-content takedown fixture',
        'A private ownership-matched plan used for restrictive takedown testing.');
    $pdo->exec("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Creator takedown content','published','members','approved',1,0,UTC_TIMESTAMP())");
    $takedownContentId=(int)$pdo->lastInsertId();
    $q=$pdo->prepare('INSERT INTO ac_creator_content
        (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())');
    $q->execute([$takedownDraftId,$takedownContentId]);
    $q=$pdo->prepare("INSERT INTO ac_media
        (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,'disposable-takedown-media','image/png','pending')");
    $q->execute([$takedownContentId]);
    $takedowns=new CreatorTakedownCases($pdo);
    foreach ([
        static fn()=> $takedowns->request((int)$secondMember['id'],$takedownDraftId,1,
            'A different creator must not control this linked content.'),
        static fn()=> $takedowns->request((int)$member['id'],$takedownDraftId,99,
            'A stale plan revision must not open a takedown case.'),
    ] as $invalidTakedown) {
        try {
            $invalidTakedown();
            throw new RuntimeException('Unauthorized or stale creator takedown request accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Unauthorized or stale creator takedown request accepted.') throw $e;
        }
    }
    $caseOne=$takedowns->request((int)$member['id'],$takedownDraftId,1,
        'Remove this whole creator-owned content from every delivery path.');
    $state=$pdo->query("SELECT status,review_status FROM ac_content
        WHERE id={$takedownContentId}")->fetch(PDO::FETCH_ASSOC);
    if ($caseOne<1 || $state!==['status'=>'quarantined','review_status'=>'pending']
        || count($takedowns->forMember((int)$member['id']))<1
        || $takedowns->forMember((int)$secondMember['id'])!==[]) {
        throw new RuntimeException('Creator takedown did not immediately quarantine or isolate the retained case.');
    }
    try {
        $takedowns->request((int)$member['id'],$takedownDraftId,1,
            'A duplicate open case must be refused without changing state.');
        throw new RuntimeException('Duplicate open creator takedown case accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Duplicate open creator takedown case accepted.') throw $e;
    }
    try {
        $takedowns->resolve($caseOne,(int)$member['id'],'retained',
            'A member cannot perform the moderator disposition step.',
            'This invalid notice must not be retained for the creator.');
        throw new RuntimeException('Creator resolved their own takedown case.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Creator resolved their own takedown case.') throw $e;
    }
    $takedowns->resolve($caseOne,$moderatorId,'retained',
        'Quarantine retained while the local operator completes review.',
        'Your request was reviewed and the content remains quarantined while the operator retains the evidence.');
    $appeals=new CreatorTakedownAppeals($pdo);
    $notices=$appeals->forMember((int)$member['id']);
    if(count($notices)!==1||$notices[0]['outcome']!=='retained'
        ||str_contains((string)$notices[0]['summary'],'local operator completes review')
        ||$appeals->forMember((int)$secondMember['id'])!==[]) {
        throw new RuntimeException('Creator-visible takedown notice isolation or private-note separation failed.');
    }
    try {
        $moderatorRepo->restoreQuarantinedContent($takedownContentId,(int)$valid['id'],
            'Creator takedown content','members',
            'A retained creator takedown must keep delivery quarantined.',new PrivateMedia($root));
        throw new RuntimeException('Retained creator takedown allowed restoration.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Retained creator takedown allowed restoration.') throw $e;
        if ($e->getMessage()!=='An active or retained creator takedown blocks restoration.') {
            throw new RuntimeException('Retained creator takedown did not fail at the restoration case boundary.',0,$e);
        }
    }
    try {
        $appeals->submit((int)$secondMember['id'],(int)$notices[0]['notice_id'],
            'A different creator must not appeal another creator notice.');
        throw new RuntimeException('Foreign creator takedown appeal accepted.');
    } catch (RuntimeException $e) {
        if($e->getMessage()==='Foreign creator takedown appeal accepted.')throw $e;
    }
    $appealOne=$appeals->submit((int)$member['id'],(int)$notices[0]['notice_id'],
        'Please conduct a renewed review while the content remains unavailable.');
    try {
        $appeals->submit((int)$member['id'],(int)$notices[0]['notice_id'],
            'A duplicate appeal must remain unavailable after the first submission.');
        throw new RuntimeException('Duplicate creator takedown appeal accepted.');
    } catch (RuntimeException $e) {
        if($e->getMessage()==='Duplicate creator takedown appeal accepted.')throw $e;
    }
    try {
        $appeals->resolve($appealOne,$moderatorId,'review_granted',
            'A moderator must not remove the retained-case review block.');
        throw new RuntimeException('Moderator granted creator takedown renewed review.');
    } catch (RuntimeException $e) {
        if($e->getMessage()==='Moderator granted creator takedown renewed review.')throw $e;
    }
    $appeals->resolve($appealOne,(int)$valid['id'],'review_granted',
        'A separate renewed review may proceed; nothing is approved or restored by this response.');
    $stateAfterAppeal=$pdo->query("SELECT status,review_status FROM ac_content
        WHERE id={$takedownContentId}")->fetch(PDO::FETCH_ASSOC);
    if(CreatorTakedownAppeals::blocksCaseStatus($pdo,$caseOne)
        ||$stateAfterAppeal!==['status'=>'quarantined','review_status'=>'pending']) {
        throw new RuntimeException('Review grant changed content state or kept the retained-case block active.');
    }
    $caseTwo=$takedowns->request((int)$member['id'],$takedownDraftId,1,
        'Reject the retained content and every associated media record now.');
    $takedowns->resolve($caseTwo,(int)$valid['id'],'rejected',
        'Content and media rejected; retained case evidence remains private.',
        'Your request was resolved by rejecting the content and keeping its evidence private.');
    $notices=$appeals->forMember((int)$member['id']);
    $rejectedNotice=array_values(array_filter($notices,
        static fn(array $notice):bool=>$notice['outcome']==='rejected'))[0]??null;
    if(!is_array($rejectedNotice))throw new RuntimeException('Rejected takedown notice was not retained.');
    $appealTwo=$appeals->submit((int)$member['id'],(int)$rejectedNotice['notice_id'],
        'Please review the rejected disposition while keeping delivery unavailable.');
    try {
        $appeals->resolve($appealTwo,(int)$valid['id'],'review_granted',
            'Rejected content must not enter renewed review through this path.');
        throw new RuntimeException('Rejected creator content entered renewed appeal review.');
    } catch (RuntimeException $e) {
        if($e->getMessage()==='Rejected creator content entered renewed appeal review.')throw $e;
    }
    $appeals->resolve($appealTwo,$moderatorId,'upheld',
        'The restrictive rejection remains in place and all retained evidence stays unavailable.');
    $state=$pdo->query("SELECT status,review_status FROM ac_content
        WHERE id={$takedownContentId}")->fetch(PDO::FETCH_ASSOC);
    $mediaState=(string)$pdo->query("SELECT review_status FROM ac_media
        WHERE content_id={$takedownContentId}")->fetchColumn();
    $openPage=$takedowns->openQueuePage();
    $resolvedPage=$takedowns->resolvedQueuePage();
    try {
        $moderatorRepo->moderateContent($takedownContentId,$moderatorId,'quarantine',
            'A rejected takedown must never be restored to quarantine.');
        throw new RuntimeException('Rejected creator takedown was restored to quarantine.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Rejected creator takedown was restored to quarantine.') throw $e;
    }
    $reportCount=(int)$pdo->query("SELECT COUNT(*) FROM ac_content_reports
        WHERE content_id={$takedownContentId}")->fetchColumn();
    $moderatorRepo->submitReport((int)$member['id'],$takedownContentId,
        'A member report must not revive rejected creator takedown evidence.');
    $state=$pdo->query("SELECT status,review_status FROM ac_content
        WHERE id={$takedownContentId}")->fetch(PDO::FETCH_ASSOC);
    $mediaState=(string)$pdo->query("SELECT review_status FROM ac_media
        WHERE content_id={$takedownContentId}")->fetchColumn();
    if ($state!==['status'=>'rejected','review_status'=>'rejected']
        || $mediaState!=='rejected' || $openPage['items']!==[]
        || count($resolvedPage['items'])!==2
        || array_column($resolvedPage['items'],'status')!==['rejected','retained']
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_content_reports
            WHERE content_id={$takedownContentId}")->fetchColumn()!==$reportCount
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_creator_takedown_cases
            WHERE creator_draft_id={$takedownDraftId} AND active_token IS NULL")->fetchColumn()!==2
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_creator_takedown_notices
            WHERE content_id={$takedownContentId}")->fetchColumn()!==2
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_creator_takedown_appeals
            WHERE content_id={$takedownContentId} AND status IN ('review_granted','upheld')")->fetchColumn()!==2
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions
            WHERE content_id={$takedownContentId}
              AND action IN ('creator_takedown_requested','creator_takedown_retained','creator_takedown_rejected')")
            ->fetchColumn()!==4) {
        throw new RuntimeException('Restrictive creator takedown disposition or retained audit is incomplete.');
    }
    $retention=new CreatorEvidenceRetention($pdo);
    try {
        $retention->place($takedownContentId,$moderatorId,
            'A moderator must not control creator evidence retention.');
        throw new RuntimeException('Moderator placed a creator evidence hold.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator placed a creator evidence hold.') throw $e;
    }
    $holdId=$retention->place($takedownContentId,(int)$valid['id'],
        'Retain all evidence while external policy and jurisdiction are reviewed.');
    try {
        $retention->place($takedownContentId,(int)$valid['id'],
            'A duplicate active hold must be rejected transactionally.');
        throw new RuntimeException('Duplicate creator evidence hold accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Duplicate creator evidence hold accepted.') throw $e;
    }
    $assessment=$retention->assessment($takedownContentId);
    if ($assessment['active_holds']!==1 || $assessment['blocking_takedowns']!==0
        || $assessment['media_records']<1 || $assessment['erasure_permitted']!==false) {
        throw new RuntimeException('Creator evidence assessment omitted retained blockers or authorized erasure.');
    }
    $retention->release($holdId,(int)$valid['id'],
        'Release this local hold only; retain history and do not authorize erasure.');
    if ((int)$pdo->query("SELECT COUNT(*) FROM ac_creator_evidence_holds
            WHERE id={$holdId} AND status='released' AND active_token IS NULL
                AND release_note IS NOT NULL")->fetchColumn()!==1
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions
            WHERE content_id={$takedownContentId}
              AND action IN ('creator_evidence_hold_placed','creator_evidence_hold_released')")->fetchColumn()!==2
        || $retention->assessment($takedownContentId)['erasure_permitted']!==false) {
        throw new RuntimeException('Released creator evidence hold lost history or implied erasure permission.');
    }
    $recovery = new PasswordRecovery($pdo);
    if ($recovery->issueForEmail('unknown@example.test') !== null) throw new RuntimeException('Unknown user recovery token generated.');
    if ($recovery->issueForEmail('owner@example.test') !== null) throw new RuntimeException('Admin recovery exposed through member route.');
    $firstReset=$recovery->issueForEmail('NEWMEMBER@EXAMPLE.TEST');
    if (!is_array($firstReset) || !preg_match('/^[a-f0-9]{64}$/D',$firstReset['token'])) throw new RuntimeException('Confirmed member could not request reset.');
    if ($recovery->issueForEmail('newmember@example.test') !== null) throw new RuntimeException('Reset cooldown bypassed.');
    $pdo->prepare('UPDATE ac_member_password_resets SET issued_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE),expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE user_id=?')->execute([$member['id']]);
    if ($recovery->reset($firstReset['token'],'new-valid-test-password')) throw new RuntimeException('Expired password reset token accepted.');
    $newReset=$recovery->issueForEmail('newmember@example.test');
    if (!is_array($newReset) || $recovery->reset($firstReset['token'],'new-valid-test-password')) throw new RuntimeException('Old reset token unexpectedly reusable.');
    try { $recovery->reset($newReset['token'],'short'); throw new RuntimeException('Weak recovery password accepted.'); }
    catch (RuntimeException $e) { if ($e->getMessage()==='Weak recovery password accepted.') throw $e; }
    $beforeGeneration=$recovery->generation((int)$member['id']);
    if (!$recovery->reset($newReset['token'],'new-valid-test-password') || $recovery->reset($newReset['token'],'another-valid-passphrase')) {
        throw new RuntimeException('Reset replay or valid reset failed.');
    }
    if ($recovery->generation((int)$member['id'])!==$beforeGeneration+1) throw new RuntimeException('Existing session generation not invalidated.');
    if ($accounts->verify('newmember@example.test','long-example-passphrase')!==null
        || $accounts->verify('newmember@example.test','new-valid-test-password')===null
        || $accounts->byId((int)$member['id'])['status']!=='pending') {
        throw new RuntimeException('Password reset changed account eligibility or did not rotate password.');
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_age_verifications')->fetchColumn() !== 0) {
        throw new RuntimeException('Registration must never self-verify age.');
    }
    $pdo->exec("INSERT INTO ac_content (title,status,visibility,review_status,requires_consent,expected_performers,created_at) VALUES ('Fixture gallery','published','members','approved',1,1,UTC_TIMESTAMP())");
    $contentId=(int)$pdo->lastInsertId();
    $policy=new Entitlements($pdo);
    $library=new MemberLibrary($pdo);
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Pending account got private content.');
    if ($library->visible((int)$member['id']) !== []) {
        throw new RuntimeException('Pending member could see private library titles.');
    }
    $pdo->prepare("UPDATE ac_users SET status='active' WHERE id=?")->execute([$member['id']]);
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Unverified adult got private content.');
    $registry=new VerificationRegistry($pdo);
    $verifiedAge=['event_id'=>'ageverified0001','claim_type'=>'member_age','subject_id'=>$member['id'],
        'decision'=>'verified','reference'=>'approved-provider-ref001','occurred_at'=>time()-10];
    if (!$registry->apply('approved_test',$verifiedAge) || $registry->apply('approved_test',$verifiedAge)) {
        throw new RuntimeException('Age verification event was not idempotent.');
    }
    $conflictingAge=$verifiedAge;
    $conflictingAge['decision']='revoked';
    try {
        $registry->apply('approved_test',$conflictingAge);
        throw new RuntimeException('A conflicting provider event ID was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='A conflicting provider event ID was accepted.') throw $e;
    }
    $crossProviderStale=$verifiedAge;
    $crossProviderStale['event_id']='secondary_provider_evt001';
    $crossProviderStale['occurred_at']=$verifiedAge['occurred_at']-20;
    try {
        $registry->apply('secondary_provider',$crossProviderStale);
        throw new RuntimeException('An older other-provider age decision was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='An older other-provider age decision was accepted.') throw $e;
    }
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Missing consent unlocked private content.');
    if ($library->visible((int)$member['id']) !== []) {
        throw new RuntimeException('Missing performer consent exposed a library title.');
    }
    $pdo->prepare("INSERT INTO ac_performer_records (content_id,private_record_key,verified_at,review_status) VALUES (?,'test-fixture',UTC_TIMESTAMP(),'pending')")
        ->execute([$contentId]);
    $performerId=(int)$pdo->lastInsertId();
    $emptyScope=PerformerConsentScope::digestForContent($pdo,$contentId);
    if(!is_string($emptyScope)||!$registry->apply('approved_test',[
        'event_id'=>'consent_scope_event001','claim_type'=>'performer_consent','subject_id'=>$performerId,
        'decision'=>'verified','reference'=>'provider-evidence-record-1','occurred_at'=>time()-9,
        'content_id'=>$contentId,'media_set_sha256'=>$emptyScope]))
        throw new RuntimeException('Exact-media performer consent scope was not recorded.');
    $pdo->prepare("UPDATE ac_content SET status='published',review_status='approved' WHERE id=?")->execute([$contentId]);
    $pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")->execute([$performerId]);
    if (!$policy->canView($member['id'],$contentId)) throw new RuntimeException('Approved test fixture was denied.');

    // Synthetic registration only, no bytes or production consent supplied.
    $videoAccess=new \AdultCore\Pro\PrivateVideoAccess($pdo);
    $videoMember=(int)$member['id'];
    $videoGeneration=(new PasswordRecovery($pdo))->generation($videoMember);
    $videoKey=str_repeat('9',40);
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,?,'pending')")->execute([$contentId,$videoKey,\AdultCore\Pro\PrivateVideoAccess::MIME]);
    $videoAsset=(int)$pdo->lastInsertId();
    $authorizeVideo=static fn()=>$videoAccess->authorize($videoMember,$videoGeneration,$videoAsset);
    if($authorizeVideo()!==null)throw new RuntimeException('Pending video exposed private metadata.');
    $videoScope=PerformerConsentScope::digestForContent($pdo,$contentId);
    if(!is_string($videoScope)||!$registry->apply('approved_test',[
        'event_id'=>'consent_scope_event002','claim_type'=>'performer_consent','subject_id'=>$performerId,
        'decision'=>'verified','reference'=>'provider-evidence-record-2','occurred_at'=>time()-8,
        'content_id'=>$contentId,'media_set_sha256'=>$videoScope]))
        throw new RuntimeException('Changed media set did not require a new performer consent scope.');
    $pdo->prepare("UPDATE ac_content SET status='published',review_status='approved' WHERE id=?")->execute([$contentId]);
    $pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")->execute([$performerId]);
    $pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE id=?")->execute([$videoAsset]);
    if($authorizeVideo()!==['content_id'=>$contentId,'bundle_key'=>$videoKey]
        ||$videoAccess->authorize($videoMember,$videoGeneration+1,$videoAsset)!==null
        ||$videoAccess->authorize((int)$valid['id'],0,$videoAsset)!==null
        ||$videoAccess->authorize($videoMember,$videoGeneration,999999999)!==null)
        throw new RuntimeException('Video authorization exposed an invalid asset, role or session generation.');
    $hasVideo=static function(?array $gallery)use($videoAsset):bool{
        return is_array($gallery)&&in_array($videoAsset,array_column($gallery['media'],'id'),true);
    };
    $playerFilter=static fn(int $candidate):bool=>
        $videoAccess->authorize($videoMember,$videoGeneration,$candidate)!==null;
    if($hasVideo($library->detail($videoMember,$contentId))
        ||$hasVideo($library->detail($videoMember,$contentId,static fn(int $candidate):bool=>false))
        ||!$hasVideo($library->detail($videoMember,$contentId,$playerFilter)))
        throw new RuntimeException('HLS must be omitted from Lite/unauthorized galleries and visible only to approved Pro policy.');
    $pdo->prepare("UPDATE ac_media SET private_storage_key='unsafe-path' WHERE id=?")->execute([$videoAsset]);
    if($authorizeVideo()!==null)throw new RuntimeException('Unsafe HLS bundle key authorized.');
    $pdo->prepare("UPDATE ac_media SET private_storage_key=? WHERE id=?")->execute([$videoKey,$videoAsset]);
    $pdo->prepare("UPDATE ac_content SET requires_consent=0 WHERE id=?")->execute([$contentId]);
    if($authorizeVideo()!==null||$hasVideo($library->detail($videoMember,$contentId,$playerFilter)))
        throw new RuntimeException('Video gallery cannot appear without mandatory performer consent.');
    $pdo->prepare("UPDATE ac_content SET requires_consent=1 WHERE id=?")->execute([$contentId]);
    $pdo->prepare("UPDATE ac_performer_records SET review_status='pending' WHERE content_id=?")->execute([$contentId]);
    if($authorizeVideo()!==null)throw new RuntimeException('Unapproved performer evidence unlocked video.');
    $pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE content_id=?")->execute([$contentId]);
    $pdo->prepare("UPDATE ac_content SET visibility='private' WHERE id=?")->execute([$contentId]);
    if($authorizeVideo()!==null)throw new RuntimeException('Private draft visibility unlocked video.');
    $pdo->prepare("UPDATE ac_content SET visibility='members' WHERE id=?")->execute([$contentId]);
    $pdo->prepare("INSERT INTO ac_content_reports (content_id,reporter_id,reason,status,created_at)
        VALUES (?,?,'Synthetic authorization test','open',UTC_TIMESTAMP())")->execute([$contentId,$videoMember]);
    $videoReport=(int)$pdo->lastInsertId();
    if($authorizeVideo()!==null)throw new RuntimeException('Open complaint did not block video.');
    $pdo->prepare("DELETE FROM ac_content_reports WHERE id=?")->execute([$videoReport]);
    $pdo->exec("INSERT INTO ac_membership_tiers (name,is_active) VALUES ('Video authorization fixture',1)");
    $videoTier=(int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE ac_content SET visibility='paid',tier_id=? WHERE id=?")->execute([$videoTier,$contentId]);
    if($authorizeVideo()!==null)throw new RuntimeException('Unpaid member received video authorization.');
    $pdo->prepare("INSERT INTO ac_memberships (user_id,tier_id,status,starts_at,expires_at)
        VALUES (?,?,'active',DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))")
        ->execute([$videoMember,$videoTier]);
    $videoMembership=(int)$pdo->lastInsertId();
    if($authorizeVideo()===null)throw new RuntimeException('Authorized synthetic paid video fixture denied.');
    // Verified billing is an explicit replacement policy, never a fallback
    // to the old local membership row. Use only synthetic invoice receipts.
    $strictPolicy=new Entitlements($pdo,false,true);
    $strictLibrary=new MemberLibrary($pdo,false,true);
    $strictVideo=new \AdultCore\Pro\PrivateVideoAccess($pdo,false,true);
    $strictFilter=static fn(int $asset):bool=>$strictVideo->authorize($videoMember,$videoGeneration,$asset)!==null;
    if($strictPolicy->canView($videoMember,$contentId)||$strictLibrary->detail($videoMember,$contentId,$strictFilter)!==null
        ||$strictFilter($videoAsset))throw new RuntimeException('Unprovisioned verified billing fell back to a local membership.');
    \AdultCore\Billing\WebhookInbox::migrate($pdo);
    \AdultCore\Billing\SubscriptionLifecycle::migrate($pdo);
    try{
        $billing=new \AdultCore\Billing\SubscriptionLifecycle($pdo);
        $billing->register('sandbox','fixture-subscription',$videoMember,$videoTier,999,'USD');
        $from=gmdate('Y-m-d H:i:s',time()-3600);$until=gmdate('Y-m-d H:i:s',time()+3600);
        $billing->registerPeriod('sandbox','fixture-subscription','fixture-invoice',$from,$until);
        if($strictPolicy->canView($videoMember,$contentId)||$strictFilter($videoAsset))
            throw new RuntimeException('Pending verified period unlocked paid content.');
        $event=static fn(string $id,string $type)=>$billing->applyVerifiedPeriod('sandbox',$id,'subscription.payment.'.$type,
            hash('sha256',$id),'fixture-subscription','fixture-invoice',$from,$until,999,'USD');
        $event('fixture-confirm','confirmed');
        $history=new \AdultCore\Membership\VerifiedSubscriptionSummary($pdo,true);
        $disabledHistory=new \AdultCore\Membership\VerifiedSubscriptionSummary($pdo);
        $rows=$history->forMember($videoMember);
        if(!is_array($rows)||count($rows)!==1||$rows[0]['payment_state']!=='paid'
            ||array_key_exists('payment_ref',$rows[0])||array_key_exists('subscription_ref',$rows[0])
            ||$disabledHistory->forMember($videoMember)!==null||$history->forMember(999999999)!==[])
            throw new RuntimeException('Verified subscription history isolation failed.');
        $historyHtml=\AdultCore\Membership\VerifiedSubscriptionSummary::render($rows,null,true);
        if(!str_contains($historyHtml,'Within verified paid period')
            ||str_contains($historyHtml,'fixture-invoice')||str_contains($historyHtml,'fixture-subscription')
            ||\AdultCore\Membership\VerifiedSubscriptionSummary::render($rows)!=='')
            throw new RuntimeException('Verified subscription summary rendering exposed provider identity or enabled default.');
        $pdo->beginTransaction();
        try{if($history->forMember($videoMember)!==null)throw new RuntimeException('Stale billing snapshot disclosed history.');}
        finally{$pdo->rollBack();}

        if(!$strictPolicy->canView($videoMember,$contentId)||!$strictFilter($videoAsset)
            ||!$hasVideo($strictLibrary->detail($videoMember,$contentId,$strictFilter))
            ||!in_array($contentId,array_column($strictLibrary->visible($videoMember),'id'),true))
            throw new RuntimeException('Verified paid period did not authorize current gallery and video.');
        $pdo->prepare("UPDATE ac_membership_tiers SET is_active=0 WHERE id=?")->execute([$videoTier]);
        if($strictFilter($videoAsset))throw new RuntimeException('Disabled tier retained verified video access.');
        $pdo->prepare("UPDATE ac_membership_tiers SET is_active=1 WHERE id=?")->execute([$videoTier]);
        $pdo->prepare("UPDATE ac_performer_records SET consent_at=NULL WHERE content_id=?")->execute([$contentId]);
        if($strictPolicy->canView($videoMember,$contentId)||$strictFilter($videoAsset))
            throw new RuntimeException('Verified payment bypassed revoked consent.');
        $pdo->prepare("UPDATE ac_performer_records SET consent_at=UTC_TIMESTAMP() WHERE content_id=?")->execute([$contentId]);
        \AdultCore\Billing\SubscriptionCancellationRequests::migrate($pdo);
        $requests=new \AdultCore\Billing\SubscriptionCancellationRequests($pdo,true);
        $requestRows=$requests->forMember($videoMember);
        if(!is_array($requestRows)||count($requestRows)!==1)throw new RuntimeException('Missing cancellation contract.');
        $contract=(int)$requestRows[0]['id'];
        $csrf=str_repeat('a',64);
        $form=\AdultCore\Billing\SubscriptionCancellationRequests::render($requestRows,$csrf,true);
        if(!str_contains($form,'Request end-of-term cancellation')||!str_contains($form,$csrf)
            ||\AdultCore\Billing\SubscriptionCancellationRequests::render($requestRows,$csrf)!=='')
            throw new RuntimeException('Cancellation form boundary invalid.');
        if($requests->request(999999999,0,$contract)||$requests->request($videoMember,$videoGeneration+1,$contract)
            ||(new \AdultCore\Billing\SubscriptionCancellationRequests($pdo))->request($videoMember,$videoGeneration,$contract))
            throw new RuntimeException('Unauthorized cancellation request accepted.');
        if(!$requests->request($videoMember,$videoGeneration,$contract)||!$requests->request($videoMember,$videoGeneration,$contract)
            ||(int)$pdo->query('SELECT COUNT(*) FROM ac_subscription_cancellation_requests')->fetchColumn()!==1)
            throw new RuntimeException('Cancellation request not idempotent.');
        if(!$strictPolicy->canView($videoMember,$contentId)||$requests->forMember(999999999)!==[])
            throw new RuntimeException('Unconfirmed request changed access or leaked account records.');
        $pendingForm=\AdultCore\Billing\SubscriptionCancellationRequests::render($requests->forMember($videoMember),$csrf,true);
        if(!str_contains($pendingForm,'awaiting provider confirmation')||str_contains($pendingForm,'<form'))
            throw new RuntimeException('Pending cancellation displayed as confirmed or repeatable action.');
        \AdultCore\Billing\CancellationDispatch::migrate($pdo);
        $dispatch=new \AdultCore\Billing\CancellationDispatch($pdo,true);
        if((new \AdultCore\Billing\CancellationDispatch($pdo))->reserve($contract,'sandbox')!==null
            ||$dispatch->reserve($contract,'wrong_provider')!==null
            ||$dispatch->reserve(999999999,'sandbox')!==null)
            throw new RuntimeException('Unauthorized cancellation dispatch reserved.');
        $reservation=$dispatch->reserve($contract,'sandbox');
        if(!is_array($reservation)||$reservation['subscription_ref']!=='fixture-subscription'
            ||preg_match('/^[a-f0-9]{64}$/D',$reservation['idempotency_key'])!==1
            ||$dispatch->reserve($contract,'sandbox')!==null)
            throw new RuntimeException('Cancellation dispatch reservation not durable and unique.');
        if($dispatch->complete($contract,str_repeat('0',64),true)
            ||!$dispatch->complete($contract,$reservation['idempotency_key'],false)
            ||$dispatch->complete($contract,$reservation['idempotency_key'],true)
            ||$dispatch->reserve($contract,'sandbox')!==null)
            throw new RuntimeException('Uncertain cancellation dispatch incorrectly retried or rewritten.');
        if(!$strictPolicy->canView($videoMember,$contentId)
            ||!str_contains(\AdultCore\Billing\SubscriptionCancellationRequests::render($requests->forMember($videoMember),$csrf,true),
                'awaiting provider confirmation'))
            throw new RuntimeException('Transport outcome changed access or confirmed cancellation.');
        $reconciliation=new \AdultCore\Billing\CancellationReconciliation($pdo,true);
        $queue=$reconciliation->unresolved('sandbox');
        if(!is_array($queue)||count($queue['items'])!==1||$queue['next']!==null
            ||$queue['items'][0]['contract_id']!==$contract
            ||$queue['items'][0]['status']!=='uncertain_needs_reconciliation'
            ||array_key_exists('dispatch_key',$queue['items'][0])
            ||array_key_exists('subscription_ref',$queue['items'][0])
            ||$reconciliation->unresolved('wrong_provider')['items']!==[]
            ||$reconciliation->unresolved('sandbox',$contract)['items']!==[]
            ||$reconciliation->unresolved('sandbox',0,101)!==null
            ||(new \AdultCore\Billing\CancellationReconciliation($pdo))->unresolved('sandbox')!==null)
            throw new RuntimeException('Cancellation reconciliation queue scope invalid.');
        $operations=new \AdultCore\Billing\BillingOperationsSummary($pdo,true);
        $overview=$operations->forOwner((int)$valid['id']);
        if(!is_array($overview)||$overview['subscriptions']['open']!==1
            ||$overview['periods']['paid']!==1||$overview['requests']['uncertain']!==1
            ||$operations->forOwner($videoMember)!==null||$operations->forOwner($moderatorId)!==null
            ||(new \AdultCore\Billing\BillingOperationsSummary($pdo))->forOwner((int)$valid['id'])!==null)
            throw new RuntimeException('Billing operations counts or role scope invalid.');
        $opsHtml=\AdultCore\Billing\BillingOperationsSummary::render($overview,true);
        if(!str_contains($opsHtml,'Uncertain — reconciliation required')
            ||str_contains($opsHtml,'fixture-subscription')||str_contains($opsHtml,$reservation['idempotency_key']))
            throw new RuntimeException('Billing operations disclosed private provider identity.');
        $identity=$reconciliation->identity($contract,'sandbox');
        if(!is_array($identity)||$identity['subscription_ref']!=='fixture-subscription'
            ||$identity['dispatch_key']!==$reservation['idempotency_key']
            ||$reconciliation->identity($contract,'wrong_provider')!==null)
            throw new RuntimeException('Private reconciliation identity mismatch.');
        $confirm=static fn(string $key,string $subscription)=>$reconciliation->confirmEndOfTerm(
            $contract,'sandbox',$key,$subscription,'fixture-nonrenewing',hash('sha256','fixture-nonrenewing'),
            'fixture-invoice',$from,$until);
        foreach([[str_repeat('0',64),'fixture-subscription'],[$identity['dispatch_key'],'other-subscription']] as [$badKey,$badSubscription]){
            $refused=false;
            try{$confirm($badKey,$badSubscription);}catch(RuntimeException){$refused=true;}
            if(!$refused)throw new RuntimeException('Wrong reconciliation identity accepted.');
        }
        if(!$strictPolicy->canView($videoMember,$contentId)||count($reconciliation->unresolved('sandbox')['items'])!==1)
            throw new RuntimeException('Invalid reconciliation changed contract state.');
        if(!$confirm($identity['dispatch_key'],$identity['subscription_ref'])
            ||!$confirm($identity['dispatch_key'],$identity['subscription_ref'])
            ||$reconciliation->unresolved('sandbox')['items']!==[]
            ||$dispatch->reserve($contract,'sandbox')!==null)
            throw new RuntimeException('Verified reconciliation did not resolve durable request idempotently.');

        $confirmedForm=\AdultCore\Billing\SubscriptionCancellationRequests::render($requests->forMember($videoMember),$csrf,true);
        if(!str_contains($confirmedForm,'Nonrenewal recorded')||!$strictPolicy->canView($videoMember,$contentId))
            throw new RuntimeException('Provider confirmed nonrenewal did not preserve paid term.');
        $event('fixture-refund','refunded');
        $overview=$operations->forOwner((int)$valid['id']);
        if($overview['subscriptions']['nonrenewing']!==1||$overview['periods']['refunded']!==1
            ||$overview['requests']['uncertain']!==0)
            throw new RuntimeException('Billing operations did not reflect verified reconciliation and refund.');

        $refundHtml=\AdultCore\Membership\VerifiedSubscriptionSummary::render($history->forMember($videoMember),null,true);
        if(!str_contains($refundHtml,'Refund recorded')||str_contains($refundHtml,'Within verified paid period'))
            throw new RuntimeException('Refund status was not reflected in private billing history.');

        if($strictPolicy->canView($videoMember,$contentId)||$strictFilter($videoAsset)
            ||$strictLibrary->detail($videoMember,$contentId,$strictFilter)!==null
            ||in_array($contentId,array_column($strictLibrary->visible($videoMember),'id'),true))
            throw new RuntimeException('Refund failed to remove verified paid gallery access.');
        if($authorizeVideo()===null)throw new RuntimeException('Legacy local membership behavior changed.');
    }finally{
        $pdo->exec('DELETE FROM ac_cancellation_dispatch');
        $pdo->exec('DELETE FROM ac_subscription_cancellation_requests');
        $pdo->exec('DELETE FROM ac_billing_subscription_periods');
        $pdo->exec('DELETE FROM ac_billing_subscriptions');
        $pdo->exec('DELETE FROM ac_purchase_intents');
        $pdo->exec('DELETE FROM ac_payment_identities');
        $pdo->exec('DELETE FROM ac_billing_events');
    }
    $pdo->prepare("UPDATE ac_memberships SET status='cancelled' WHERE id=?")->execute([$videoMembership]);
    if($authorizeVideo()!==null)throw new RuntimeException('Cancelled membership retained video authorization.');
    $pdo->prepare("UPDATE ac_content SET visibility='members',tier_id=NULL WHERE id=?")->execute([$contentId]);
    $pdo->prepare("DELETE FROM ac_memberships WHERE id=?")->execute([$videoMembership]);
    $pdo->prepare("DELETE FROM ac_membership_tiers WHERE id=?")->execute([$videoTier]);
    $pdo->beginTransaction();
    try{
        $blocked=false;
        try{$authorizeVideo();}catch(RuntimeException){$blocked=true;}
        if(!$blocked)throw new RuntimeException('Stale transaction authorization was accepted.');
    }finally{$pdo->rollBack();}
    if($authorizeVideo()===null)throw new RuntimeException('Restored approved test fixture denied.');
    $pdo->prepare("DELETE FROM ac_media WHERE id=?")->execute([$videoAsset]);
    if($authorizeVideo()!==null)throw new RuntimeException('Removed video record retained access.');
    if($policy->canView($member['id'],$contentId))
        throw new RuntimeException('Removed media retained stale performer consent.');
    $reducedScope=PerformerConsentScope::digestForContent($pdo,$contentId);
    if(!is_string($reducedScope)||!$registry->apply('approved_test',[
        'event_id'=>'consent_scope_event002b','claim_type'=>'performer_consent','subject_id'=>$performerId,
        'decision'=>'verified','reference'=>'provider-evidence-record-2b','occurred_at'=>time()-7,
        'content_id'=>$contentId,'media_set_sha256'=>$reducedScope]))
        throw new RuntimeException('Reduced media set consent scope was not recorded.');
    $pdo->prepare("UPDATE ac_content SET status='published',review_status='approved' WHERE id=?")->execute([$contentId]);
    $pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")->execute([$performerId]);
    $imagePage=(new ModerationRepository($pdo))->pendingDraftImagesPage();
    if (!is_array($imagePage['items']) || $imagePage['next']!==null) {
        throw new RuntimeException('Pending image queue page structure invalid.');
    }
    try {
        (new ModerationRepository($pdo))->pendingDraftImagesPage(0);
        throw new RuntimeException('Invalid pending image cursor accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Invalid pending image cursor accepted.') throw $e;
    }
    $performerPage=(new ModerationRepository($pdo))->performerQueuePage();
    if (!is_array($performerPage['items']) || $performerPage['next']!==null) {
        throw new RuntimeException('Performer summary paging returned invalid shape.');
    }
    try {
        (new ModerationRepository($pdo))->performerQueuePage(0);
        throw new RuntimeException('Invalid performer cursor accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Invalid performer cursor accepted.') throw $e;
    }
    $moderationPage=(new ModerationRepository($pdo))->contentQueuePage();
    if (count($moderationPage['items'])<1
        || (int)$moderationPage['items'][0]['id']<1) {
        throw new RuntimeException('Private moderation queue page failed to return staged record.');
    }
    try {
        (new ModerationRepository($pdo))->contentQueuePage(0);
        throw new RuntimeException('Invalid moderation cursor was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Invalid moderation cursor was accepted.') throw $e;
    }
    $moderationQueue=(new ModerationRepository($pdo))->contentQueue();
    $moderationRow=null;
    foreach ($moderationQueue as $row) {
        if ((int)$row['id'] === $contentId) { $moderationRow=$row; break; }
    }
    if (!is_array($moderationRow) || (int)$moderationRow['recorded_performers']!==1
        || (int)$moderationRow['evidenced_performers']!==1) {
        throw new RuntimeException('Moderation queue failed to summarize documented performer evidence.');
    }
    $authorizedTitles=$library->visible((int)$member['id']);
    if (count($authorizedTitles)!==1 || $authorizedTitles[0]['id']!==$contentId
        || $authorizedTitles[0]['title']!=='Fixture gallery') {
        throw new RuntimeException('Verified member was not shown exactly their authorized gallery.');
    }
    $saved=new MemberSavedContent($pdo);
    $collectionId=$saved->createCollection((int)$member['id'],'Weekend favorites');
    if (!$saved->setFavorite((int)$member['id'],$contentId,true)
        || !$saved->setCollectionItem((int)$member['id'],$collectionId,$contentId,true)
        || $saved->setCollectionItem((int)$valid['id'],$collectionId,$contentId,true)) {
        throw new RuntimeException('Member-scoped saved-content persistence or ownership failed.');
    }
    $savedPage=$saved->page((int)$member['id']);
    if (count($savedPage['favorites'])!==1||$savedPage['favorites'][0]['title']!=='Fixture gallery'
        || count($savedPage['collections'])!==1||$savedPage['collections'][0]['name']!=='Weekend favorites'
        || count($savedPage['collections'][0]['items'])!==1
        || $saved->page((int)$valid['id'])!==['favorites'=>[],'collections'=>[]]) {
        throw new RuntimeException('Saved-content listing leaked scope or lost authorized metadata.');
    }
    $pdo->prepare("INSERT INTO ac_content_reports(content_id,reporter_id,reason,status,created_at)
        VALUES (?,?,'Saved-content revocation fixture','open',UTC_TIMESTAMP())")
        ->execute([$contentId,$member['id']]);
    $savedReport=(int)$pdo->lastInsertId();
    $revokedPage=$saved->page((int)$member['id']);
    if ($revokedPage['favorites']!==[]||$revokedPage['collections'][0]['items']!==[]
        || (int)$pdo->query('SELECT COUNT(*) FROM ac_member_favorites')->fetchColumn()!==1
        || (int)$pdo->query('SELECT COUNT(*) FROM ac_member_collection_items')->fetchColumn()!==1) {
        throw new RuntimeException('Revoked saved content leaked metadata or lost the private reference.');
    }
    $pdo->prepare('DELETE FROM ac_content_reports WHERE id=?')->execute([$savedReport]);
    if (count($saved->page((int)$member['id'])['favorites'])!==1
        || !$saved->renameCollection((int)$member['id'],$collectionId,'Later list')
        || $saved->renameCollection((int)$valid['id'],$collectionId,'Cross-member rename')) {
        throw new RuntimeException('Saved-content restoration or member-scoped rename failed.');
    }
    // A large newer set of unentitled published galleries must not crowd
    // an older currently authorized gallery out of the candidate scan.
    // This is a disposable database fixture, not public adult content.
    $noise = $pdo->prepare("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES (?,'published','members','approved',1,1,UTC_TIMESTAMP())");
    for ($i=0;$i<260;$i++) $noise->execute(['Unentitled noise '.$i]);
    $afterNoise = $library->visible((int)$member['id']);
    if (count($afterNoise)!==1 || $afterNoise[0]['id']!==$contentId) {
        throw new RuntimeException('Newer unauthorized catalog entries hid an entitled older gallery.');
    }
    $pdo->exec("DELETE FROM ac_content WHERE title LIKE 'Unentitled noise %'");
    // Authorized keyset pages must remain complete even when newer
    // unauthorized candidates fill several scan batches. These disposable
    // no-consent rows are navigation fixtures, not adult content or provider
    // acceptance evidence.
    $authorizedPage=$pdo->prepare("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES (?,'published','members','approved',0,0,UTC_TIMESTAMP())");
    for($i=0;$i<30;$i++)$authorizedPage->execute([sprintf('Authorized page fixture %02d',$i)]);
    $paginationNoise=$pdo->prepare("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES (?,'published','members','approved',1,1,UTC_TIMESTAMP())");
    for($i=0;$i<260;$i++)$paginationNoise->execute([sprintf('Pagination noise %03d',$i)]);
    $firstLibraryPage=$library->page((int)$member['id'],null,24);
    if(count($firstLibraryPage['items'])!==24||!is_int($firstLibraryPage['next'])
        ||$firstLibraryPage['next']<1
        ||$firstLibraryPage['items'][0]['title']!=='Authorized page fixture 29'
        ||array_filter(array_column($firstLibraryPage['items'],'title'),
            static fn(string $title):bool=>str_starts_with($title,'Pagination noise '))!==[]) {
        throw new RuntimeException('First authorized private-library page was incomplete or leaked candidates.');
    }
    $secondLibraryPage=$library->page((int)$member['id'],$firstLibraryPage['next'],24);
    $pagedIds=array_merge(array_column($firstLibraryPage['items'],'id'),array_column($secondLibraryPage['items'],'id'));
    if(count($secondLibraryPage['items'])!==7||$secondLibraryPage['next']!==null
        ||count(array_unique($pagedIds))!==31||!in_array($contentId,$pagedIds,true)
        ||array_filter(array_column($secondLibraryPage['items'],'title'),
            static fn(string $title):bool=>str_starts_with($title,'Pagination noise '))!==[]) {
        throw new RuntimeException('Older authorized private-library page was incomplete or leaked candidates.');
    }
    try{
        $library->page((int)$member['id'],0,24);
        throw new RuntimeException('Invalid private-library cursor accepted.');
    }catch(RuntimeException $e){
        if($e->getMessage()==='Invalid private-library cursor accepted.')throw $e;
    }
    $pdo->exec("DELETE FROM ac_content WHERE title LIKE 'Pagination noise %'");
    $pdo->exec("DELETE FROM ac_content WHERE title LIKE 'Authorized page fixture %'");
    // Private gallery details independently recheck user entitlement and
    // include only approved, allowlisted image records (never storage keys).
    if ($library->detail((int)$member['id'], $contentId)['title'] !== 'Fixture gallery'
        || $library->detail((int)$member['id'], $contentId)['media'] !== []) {
        throw new RuntimeException('Verified member gallery detail was not safely accessible.');
    }
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/jpeg','approved')")->execute([$contentId,str_repeat('c',40)]);
    $approvedMedia=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/jpeg','pending')")->execute([$contentId,str_repeat('d',40)]);
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'text/html','approved')")->execute([$contentId,str_repeat('e',40)]);
    $unsupportedMedia=(int)$pdo->lastInsertId();
    if($policy->canView($member['id'],$contentId))
        throw new RuntimeException('Changed media set retained stale performer consent.');
    $expandedScope=PerformerConsentScope::digestForContent($pdo,$contentId);
    if(!is_string($expandedScope)||!$registry->apply('approved_test',[
        'event_id'=>'consent_scope_event003','claim_type'=>'performer_consent','subject_id'=>$performerId,
        'decision'=>'verified','reference'=>'provider-evidence-record-3','occurred_at'=>time()-6,
        'content_id'=>$contentId,'media_set_sha256'=>$expandedScope]))
        throw new RuntimeException('Expanded media set consent scope was not recorded.');
    $pdo->prepare("UPDATE ac_content SET status='published',review_status='approved' WHERE id=?")->execute([$contentId]);
    $pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")->execute([$performerId]);
    $pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE id IN (?,?)")
        ->execute([$approvedMedia,$unsupportedMedia]);
    $detail=$library->detail((int)$member['id'], $contentId);
    if (!is_array($detail) || count($detail['media'])!==1
        || $detail['media'][0]['id']!==$approvedMedia
        || isset($detail['media'][0]['private_storage_key'])) {
        throw new RuntimeException('Gallery exposed pending or unsupported private media metadata.');
    }
    $galleryHtml=MemberLibrary::renderDetail($detail);
    if (!str_contains($galleryHtml,'src="/media/'.$approvedMedia.'"')
        || str_contains($galleryHtml,str_repeat('c',40))
        || !str_contains($galleryHtml,'/members/report?id='.$contentId)) {
        throw new RuntimeException('Gallery view did not use guarded media URLs or report link.');
    }
    // Missing or mismatched performer coverage always fails closed.
    $pdo->prepare('UPDATE ac_content SET expected_performers=2 WHERE id=?')->execute([$contentId]);
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Incomplete performer coverage was allowed.');
    if ($library->visible((int)$member['id']) !== []
        || $library->detail((int)$member['id'],$contentId) !== null) {
        throw new RuntimeException('Private library or detail revealed gallery with missing performer records.');
    }
    $pdo->prepare('UPDATE ac_content SET expected_performers=0 WHERE id=?')->execute([$contentId]);
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Unknown performer count was allowed.');
    $pdo->prepare('UPDATE ac_content SET expected_performers=1 WHERE id=?')->execute([$contentId]);
    if (!$policy->canView($member['id'],$contentId)) throw new RuntimeException('Expected performer coverage was denied.');

    // Asserted evidence alone does not set review_status='approved' or re-publish content.
    $performerId=(int)$pdo->query('SELECT id FROM ac_performer_records LIMIT 1')->fetchColumn();
    $revoke=['event_id'=>'evidence_revoke_001','claim_type'=>'performer_consent','subject_id'=>$performerId,
        'decision'=>'revoked','reference'=>'provider-evidence-record-1','occurred_at'=>time(),
        'content_id'=>$contentId];
    if (!$registry->apply('approved_test', $revoke) || $registry->apply('approved_test', $revoke)) throw new RuntimeException('Provider replay accepted.');
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Revoked consent remained authorized.');
    if ($library->detail((int)$member['id'],$contentId)!==null) {
        throw new RuntimeException('Gallery detail still available after verified performer consent revocation.');
    }
    $q=$pdo->prepare('SELECT consent_at,review_status FROM ac_performer_records WHERE id=?');$q->execute([$performerId]);
    $record=$q->fetch(PDO::FETCH_ASSOC);
    if ($record['consent_at'] !== null || $record['review_status'] !== 'pending') throw new RuntimeException('Revocation did not invalidate approval.');
    try {
        $registry->apply('approved_test', ['event_id'=>'older_verify_001','claim_type'=>'performer_consent',
            'subject_id'=>$performerId,'decision'=>'verified','reference'=>'provider-evidence-record-1',
            'occurred_at'=>time()-10,'content_id'=>$contentId,'media_set_sha256'=>$expandedScope]);
        throw new RuntimeException('Stale provider event overrode revocation.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale provider event overrode revocation.') throw $e;
    }


    // Safety reports must auto-quarantine even an otherwise approved fixture.
    $moderation=new ModerationRepository($pdo);
    $draft=$moderation->createDraft('Private test draft',(int)$valid['id']);
    $moderation->renameDraft($draft,(int)$valid['id'],'Private test draft','Private test draft revised');
    $q=$pdo->prepare('SELECT title,status,visibility,review_status FROM ac_content WHERE id=?');
    $q->execute([$draft]); $titleState=$q->fetch(PDO::FETCH_ASSOC);
    if ($titleState['title']!=='Private test draft revised'
        || $titleState['status']!=='draft' || $titleState['visibility']!=='private'
        || $titleState['review_status']!=='pending') {
        throw new RuntimeException('Draft rename changed visibility/review or failed to persist.');
    }
    try {
        $moderation->renameDraft($draft,(int)$valid['id'],'Private test draft','Unsafe stale rename');
        throw new RuntimeException('Stale draft rename accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale draft rename accepted.') throw $e;
    }
    $pendingKey=str_repeat('f',40);
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/png','pending')")->execute([$draft,$pendingKey]);
    $reviewMediaId=(int)$pdo->lastInsertId();
    $moderation->rejectDraftImage($reviewMediaId,(int)$valid['id'],
        'Individual pending image rejected for legal review.');
    $q=$pdo->prepare('SELECT review_status,private_storage_key FROM ac_media WHERE id=?');
    $q->execute([$reviewMediaId]); $reviewed=$q->fetch(PDO::FETCH_ASSOC);
    if ($reviewed['review_status']!=='rejected' || $reviewed['private_storage_key']!==$pendingKey) {
        throw new RuntimeException('Individual rejection did not retain private image record and evidence key.');
    }
    try { $moderation->rejectDraftImage($reviewMediaId,(int)$valid['id'],'Reject again without change.');
        throw new RuntimeException('Repeated image rejection was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Repeated image rejection was accepted.') throw $e;
    }
    $auditPage=$moderation->auditTrailPage($draft);
    if (!is_array($auditPage['items']) || $auditPage['next']!==null) {
        throw new RuntimeException('Private audit history page returned invalid shape.');
    }
    try {
        $moderation->auditTrailPage($draft,0);
        throw new RuntimeException('Invalid history cursor was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Invalid history cursor was accepted.') throw $e;
    }
    $actions=$moderation->auditTrail($draft);
    if (!in_array('image_rejected',array_column($actions,'action'),true)
        || !in_array('draft_renamed',array_column($actions,'action'),true)) {
        throw new RuntimeException('Private title and image decisions lacked audit history.');
    }
    // Tier association is staging-only. Never expose the draft or create
    // members/payment evidence when selecting a future required tier.
    $moderation->assignDraftTier($draft,(int)$valid['id'],null,$newTierId);
    $q=$pdo->prepare('SELECT tier_id,status,visibility,review_status FROM ac_content WHERE id=?');
    $q->execute([$draft]);$tierDraftState=$q->fetch(PDO::FETCH_ASSOC);
    if ((int)$tierDraftState['tier_id']!==$newTierId
        || $tierDraftState['status']!=='draft'
        || $tierDraftState['visibility']!=='private'
        || $tierDraftState['review_status']!=='pending'
        || $policy->canView((int)$member['id'],$draft)) {
        throw new RuntimeException('Assigning a future tier enabled unpublished media.');
    }
    try {
        $moderation->assignDraftTier($draft,(int)$valid['id'],null,99999999);
        throw new RuntimeException('Stale draft tier assignment accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Stale draft tier assignment accepted.') throw $e;
    }
    try {
        $moderation->assignDraftTier($draft,(int)$valid['id'],$newTierId,99999999);
        throw new RuntimeException('Unregistered tier assigned to private draft.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Unregistered tier assigned to private draft.') throw $e;
    }
    $moderation->assignDraftTier($draft,(int)$valid['id'],$newTierId,null);
    $q=$pdo->prepare('SELECT tier_id FROM ac_content WHERE id=?');
    $q->execute([$draft]);
    if ($q->fetchColumn()!==null) {
        throw new RuntimeException('Private draft tier could not be unassigned.');
    }
    $roster=$moderation->declarePerformers($draft,(int)$valid['id'],2);
    if (count($roster)!==2 || count(array_unique($roster))!==2) throw new RuntimeException('Performer roster was not declared.');
    try { $moderation->declarePerformers($draft,(int)$valid['id'],1); throw new RuntimeException('Duplicate roster unexpectedly created.'); }
    catch (RuntimeException $e) { if ($e->getMessage()==='Duplicate roster unexpectedly created.') throw $e; }

    $draftRow=$pdo->query('SELECT status,visibility,review_status FROM ac_content WHERE id='.(int)$draft)->fetch(PDO::FETCH_ASSOC);
    if ($draftRow['status']!=='draft' || $draftRow['visibility']!=='private' || $draftRow['review_status']!=='pending') {
        throw new RuntimeException('New content draft was published.');
    }

    // Signed scanner evidence is tied to exact bytes, remains separate from
    // human review, and is rechecked transactionally at first publication.
    $scanDraft=$moderation->createDraft('Controlled scanned gallery',(int)$valid['id']);
    $scanPlan=$creators->saveDraft((int)$member['id'],null,null,
        'Controlled scanned gallery plan','A submitted creator plan for exact presentation and publication testing.');
    $textReview->submit((int)$member['id'],$scanPlan,1);
    $pdo->prepare('INSERT INTO ac_creator_content
        (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())')
        ->execute([$scanPlan,$scanDraft]);
    $scanPerformers=$moderation->declarePerformers($scanDraft,(int)$valid['id'],1);
    $scanPerformer=$scanPerformers[0];
    $performerAge=['event_id'=>'scanpub_perf_age_001','claim_type'=>'performer_age',
        'subject_id'=>$scanPerformer,'decision'=>'verified','reference'=>'scanpub-performer-age-ref',
        'occurred_at'=>time()-20];
    if (!$registry->apply('approved_test',$performerAge))
        throw new RuntimeException('Independent performer age assertion was not recorded for controlled publication.');
    $privateDir=$root.'/storage/private-media';
    if (!is_dir($privateDir) && !mkdir($privateDir,0700,true)) {
        throw new RuntimeException('Could not create disposable private media directory.');
    }
    chmod($privateDir,0700);
    $scanKey=bin2hex(random_bytes(20));
    $scanPath=$privateDir.'/'.$scanKey.'.bin';
    $image=imagecreatetruecolor(2,2);
    if ($image===false) throw new RuntimeException('Could not create disposable scan image.');
    imagefill($image,0,0,imagecolorallocate($image,20,40,60));
    if (!imagepng($image,$scanPath)) throw new RuntimeException('Could not write disposable scan image.');
    imagedestroy($image);
    chmod($scanPath,0600);
    $scanBytes=(string)file_get_contents($scanPath);
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/png','pending')")->execute([$scanDraft,$scanKey]);
    $scanMedia=(int)$pdo->lastInsertId();
    $scanScope=PerformerConsentScope::digestForContent($pdo,$scanDraft);
    $performerConsent=['event_id'=>'scanpub_perf_consent_001','claim_type'=>'performer_consent',
        'subject_id'=>$scanPerformer,'decision'=>'verified','reference'=>'scanpub-performer-consent-ref',
        'occurred_at'=>time()-19,'content_id'=>$scanDraft,'media_set_sha256'=>$scanScope];
    if(!is_string($scanScope)||!$registry->apply('approved_test',$performerConsent))
        throw new RuntimeException('Exact-media performer consent was not recorded for controlled publication.');
    $scanRegistry=new MediaScanRegistry($pdo,new PrivateMedia($root));
    $cleanScan=['event_id'=>'clean_scan_event_0001','media_id'=>$scanMedia,'decision'=>'clean',
        'object_sha256'=>hash('sha256',$scanBytes),'reference'=>'scanner-job-reference-0001',
        'engine'=>'Approved Engine','engine_version'=>'1.2.3','definitions_at'=>time()-120,
        'occurred_at'=>time()-10];
    if (!$scanRegistry->apply('approved_scanner',$cleanScan)
        || $scanRegistry->apply('approved_scanner',$cleanScan)) {
        throw new RuntimeException('Signed clean scan event was not idempotent.');
    }
    $conflictingScan=array_replace($cleanScan,['decision'=>'infected']);
    try {
        $scanRegistry->apply('approved_scanner',$conflictingScan);
        throw new RuntimeException('Conflicting scanner event ID was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Conflicting scanner event ID was accepted.') throw $e;
    }
    try {
        $moderation->approveDraftImage($scanMedia,$moderatorId,
            'Moderator must not hold publication authority.',new PrivateMedia($root));
        throw new RuntimeException('Moderator approved a scanned image.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator approved a scanned image.') throw $e;
    }
    file_put_contents($scanPath,$scanBytes.'tamper');
    try {
        $moderation->approveDraftImage($scanMedia,(int)$valid['id'],
            'Exact-byte mismatch must refuse this approval.',new PrivateMedia($root));
        throw new RuntimeException('Tampered bytes passed scan-bound approval.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Tampered bytes passed scan-bound approval.') throw $e;
    }
    file_put_contents($scanPath,$scanBytes);
    chmod($scanPath,0600);
    $moderation->approveDraftImage($scanMedia,(int)$valid['id'],
        'Current exact bytes and clean scanner evidence were reviewed.',new PrivateMedia($root));
    $moderation->approvePerformerRecord($scanPerformer,(int)$valid['id'],
        'Independent age and consent assertions were reviewed together.');
    try {
        $moderation->publishDraft($scanDraft,$moderatorId,'Controlled scanned gallery','members',
            'Moderator must not publish this gallery.',new PrivateMedia($root));
        throw new RuntimeException('Moderator published controlled content.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator published controlled content.') throw $e;
    }
    $missingCreatorPresentationRefused=false;
    try {
        $moderation->publishDraft($scanDraft,(int)$valid['id'],'Controlled scanned gallery','members',
            'Creator publication must wait for its complete presentation.',new PrivateMedia($root));
    } catch (RuntimeException $e) {
        $missingCreatorPresentationRefused=$e->getMessage()==='Creator gallery presentation is incomplete or stale.';
    }
    if(!$missingCreatorPresentationRefused)
        throw new RuntimeException('Creator gallery did not fail closed on missing presentation.');
    (new CreatorGalleryPresentation($pdo))->save($scanDraft,(int)$valid['id'],[[
        'media_id'=>$scanMedia,'position'=>1,'description'=>'Controlled <cover> & protected scene',
    ]],$scanMedia,'Owner selected the exact creator gallery presentation before publication.');
    $moderation->publishDraft($scanDraft,(int)$valid['id'],'Controlled scanned gallery','members',
        'Final owner review confirmed current scans, consent, reports and takedowns.',
        new PrivateMedia($root));
    $scanState=$pdo->query("SELECT status,visibility,review_status FROM ac_content WHERE id={$scanDraft}")
        ->fetch(PDO::FETCH_ASSOC);
    if ($scanState!==['status'=>'published','visibility'=>'members','review_status'=>'approved']
        || !$policy->canView((int)$member['id'],$scanDraft)
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions
            WHERE content_id={$scanDraft} AND action IN ('image_approved','performer_approved','creator_gallery_layout_saved','content_published')")
            ->fetchColumn()!==4) {
        throw new RuntimeException('Controlled first publication did not preserve required state and audit.');
    }
    $creatorDetail=(new MemberLibrary($pdo))->detail((int)$member['id'],$scanDraft);
    $creatorHtml=is_array($creatorDetail)?MemberLibrary::renderDetail($creatorDetail):'';
    if(!is_array($creatorDetail)||$creatorDetail['media']!==[[
            'id'=>$scanMedia,'mime_type'=>'image/png',
            'description'=>'Controlled <cover> & protected scene','is_cover'=>true,
        ]]
        ||!str_contains($creatorHtml,'Controlled &lt;cover&gt; &amp; protected scene')
        ||str_contains($creatorHtml,'Controlled <cover>')) {
        throw new RuntimeException('Authorized creator gallery did not retain ordered escaped presentation metadata.');
    }

    // A scanner error closes delivery but is not irreversible. Restoration
    // requires a newer clean result, renewed owner review and a separate final
    // atomic decision; neither a callback nor a moderator can restore it.
    $errorScan=array_replace($cleanScan,[
        'event_id'=>'error_scan_event_0002','decision'=>'error',
        'reference'=>'scanner-job-reference-0002','occurred_at'=>time()-8,
    ]);
    if (!$scanRegistry->apply('approved_scanner',$errorScan)) {
        throw new RuntimeException('Later scanner error was not recorded.');
    }
    $scanState=$pdo->query("SELECT status,review_status FROM ac_content WHERE id={$scanDraft}")
        ->fetch(PDO::FETCH_ASSOC);
    $restorationQueue=$moderation->pendingRestorationImagesPage();
    if ($scanState!==['status'=>'quarantined','review_status'=>'pending']
        || $pdo->query("SELECT review_status FROM ac_media WHERE id={$scanMedia}")->fetchColumn()!=='pending'
        || $policy->canView((int)$member['id'],$scanDraft)
        || !in_array($scanMedia,array_map(static fn(array $row): int=>(int)$row['id'],
            $restorationQueue['items']),true)) {
        throw new RuntimeException('Scanner error did not create a closed restoration review state.');
    }
    try {
        $moderation->restoreQuarantinedContent($scanDraft,(int)$valid['id'],
            'Controlled scanned gallery','members','Restore must wait for new clean review.',
            new PrivateMedia($root));
        throw new RuntimeException('Quarantined content restored without a new clean approval.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Quarantined content restored without a new clean approval.') throw $e;
    }
    $renewedClean=array_replace($cleanScan,[
        'event_id'=>'clean_scan_event_0003','reference'=>'scanner-job-reference-0003',
        'definitions_at'=>time()-60,'occurred_at'=>time()-7,
    ]);
    if (!$scanRegistry->apply('approved_scanner',$renewedClean)) {
        throw new RuntimeException('New clean scanner decision was not recorded for restoration.');
    }
    try {
        $moderation->approveQuarantinedImage($scanMedia,$moderatorId,
            'Moderator must not approve restoration evidence.',new PrivateMedia($root));
        throw new RuntimeException('Moderator approved a quarantined image.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator approved a quarantined image.') throw $e;
    }
    $moderation->approveQuarantinedImage($scanMedia,(int)$valid['id'],
        'New clean exact bytes were independently reviewed for restoration.',new PrivateMedia($root));
    try {
        $moderation->restoreQuarantinedContent($scanDraft,$moderatorId,
            'Controlled scanned gallery','members','Moderator must not restore publication.',
            new PrivateMedia($root));
        throw new RuntimeException('Moderator restored quarantined content.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Moderator restored quarantined content.') throw $e;
    }
    $moderation->restoreQuarantinedContent($scanDraft,(int)$valid['id'],
        'Controlled scanned gallery','members',
        'Owner confirmed the scanner-error restoration review was complete.',new PrivateMedia($root));
    if (!$policy->canView((int)$member['id'],$scanDraft)) {
        throw new RuntimeException('Complete scanner-error restoration did not reopen authorized delivery.');
    }

    // New performer evidence invalidates both prior performer approval and all
    // media approval. Both must be renewed before a second restoration.
    $consentRevoke=['event_id'=>'scanpub_consent_revoke_002','claim_type'=>'performer_consent',
        'subject_id'=>$scanPerformer,'decision'=>'revoked','reference'=>'scanpub-consent-revoke-ref',
        'occurred_at'=>time()-6,'content_id'=>$scanDraft];
    if (!$registry->apply('approved_test',$consentRevoke)) {
        throw new RuntimeException('Performer consent revocation was not recorded for restoration review.');
    }
    try {
        $moderation->approveQuarantinedPerformerRecord($scanPerformer,(int)$valid['id'],
            'Revoked evidence must not pass human re-review.');
        throw new RuntimeException('Revoked performer evidence was approved for restoration.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Revoked performer evidence was approved for restoration.') throw $e;
    }
    $consentReverified=array_replace($consentRevoke,[
        'event_id'=>'scanpub_consent_verify_003','decision'=>'verified',
        'reference'=>'scanpub-consent-verify-ref','occurred_at'=>time()-5,
        'media_set_sha256'=>$scanScope,
    ]);
    if (!$registry->apply('approved_test',$consentReverified)) {
        throw new RuntimeException('Renewed performer consent was not recorded.');
    }
    $moderation->approveQuarantinedPerformerRecord($scanPerformer,(int)$valid['id'],
        'Renewed independent performer consent was reviewed for restoration.');
    $moderation->approveQuarantinedImage($scanMedia,(int)$valid['id'],
        'Exact clean image bytes were re-reviewed after performer evidence changed.',new PrivateMedia($root));
    $moderation->restoreQuarantinedContent($scanDraft,(int)$valid['id'],
        'Controlled scanned gallery','members',
        'Owner confirmed renewed performer and media review before restoration.',new PrivateMedia($root));
    if (!$policy->canView((int)$member['id'],$scanDraft)
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions
            WHERE content_id={$scanDraft} AND action='content_restored'")->fetchColumn()!==2) {
        throw new RuntimeException('Performer-evidence restoration was not independently audited and reopened.');
    }
    $infectedScan=array_replace($cleanScan,[
        'event_id'=>'infected_scan_event_0004','decision'=>'infected',
        'reference'=>'scanner-job-reference-0004','occurred_at'=>time()-1,
    ]);
    if (!$scanRegistry->apply('approved_scanner',$infectedScan)) {
        throw new RuntimeException('Later infected scanner decision was not recorded.');
    }
    $scanState=$pdo->query("SELECT status,review_status FROM ac_content WHERE id={$scanDraft}")
        ->fetch(PDO::FETCH_ASSOC);
    if ($scanState!==['status'=>'quarantined','review_status'=>'pending']
        || $pdo->query("SELECT review_status FROM ac_media WHERE id={$scanMedia}")->fetchColumn()!=='rejected'
        || $policy->canView((int)$member['id'],$scanDraft)) {
        throw new RuntimeException('Later infected decision failed to quarantine and revoke delivery.');
    }

    // A creator may still withdraw the submitted plan after a separately
    // controlled first publication. Delivery must close in that same
    // transaction before the plan becomes editable again.
    $publishedPlan=$creators->saveDraft((int)$member['id'],null,null,
        'Published withdrawal fixture',
        'A mapped submitted plan used to prove that withdrawal revokes live delivery first.');
    $textReview->submit((int)$member['id'],$publishedPlan,1);
    $pdo->exec("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Mapped published withdrawal','published','members','approved',1,1,UTC_TIMESTAMP())");
    $publishedWithdrawalContent=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO ac_creator_content
        (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())')
        ->execute([$publishedPlan,$publishedWithdrawalContent]);
    $pdo->prepare("INSERT INTO ac_media
        (content_id,private_storage_key,mime_type,review_status) VALUES
        (?,?,'image/png','approved'),(?,?,'image/png','rejected')")->execute([
            $publishedWithdrawalContent,bin2hex(random_bytes(20)),
            $publishedWithdrawalContent,bin2hex(random_bytes(20)),
        ]);
    $textReview->withdraw((int)$member['id'],$publishedPlan,2);
    $q=$pdo->prepare('SELECT status,revision FROM ac_creator_drafts WHERE id=?');
    $q->execute([$publishedPlan]);
    $withdrawnPublishedPlan=$q->fetch(PDO::FETCH_ASSOC);
    $withdrawnPublishedContent=$pdo->query("SELECT status,visibility,review_status
        FROM ac_content WHERE id={$publishedWithdrawalContent}")->fetch(PDO::FETCH_ASSOC);
    $withdrawnMedia=$pdo->query("SELECT review_status FROM ac_media
        WHERE content_id={$publishedWithdrawalContent} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
    if (!is_array($withdrawnPublishedPlan)
        || $withdrawnPublishedPlan['status']!=='private'
        || (int)$withdrawnPublishedPlan['revision']!==3
        || $withdrawnPublishedContent!==[
            'status'=>'quarantined','visibility'=>'members','review_status'=>'pending',
        ]
        || $withdrawnMedia!==['pending','rejected']
        || (int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions
            WHERE content_id={$publishedWithdrawalContent} AND actor_id=".(int)$member['id']."
                AND action='creator_plan_withdrawn'")->fetchColumn()!==1) {
        throw new RuntimeException('Creator plan withdrawal failed to quarantine mapped publication atomically.');
    }

    $moderation->submitReport((int)$member['id'],$contentId,'Possible consent concern requiring review.');
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Reported content still authorized.');
    $q=$pdo->prepare("SELECT status,review_status FROM ac_content WHERE id=?");
    $q->execute([$contentId]);
    $state=$q->fetch(PDO::FETCH_ASSOC);
    if ($state['status']!=='quarantined' || $state['review_status']!=='pending') throw new RuntimeException('Report did not quarantine.');
    $count=(int)$pdo->query('SELECT COUNT(*) FROM ac_content_reports')->fetchColumn();
    $moderation->submitReport((int)$member['id'],$contentId,'Duplicate report from the same member.');
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_content_reports')->fetchColumn()!==$count) throw new RuntimeException('Duplicate report accepted.');
    $reportId=(int)$pdo->query('SELECT id FROM ac_content_reports LIMIT 1')->fetchColumn();
    $moderation->resolveReport($reportId,(int)$valid['id'],'resolved','Reviewed and retained quarantine.');
    $reportPage=$moderation->reportQueuePage();
    if ($reportPage['items']===[] || $reportPage['next']!==null
        || (int)$reportPage['items'][0]['id']!==$reportId) {
        throw new RuntimeException('Bounded report queue omitted known local report.');
    }
    foreach (['0:0','3:999','1:not-a-number','1:99999999999999999999999999'] as $badReportCursor) {
        try {
            $moderation->reportQueuePage($badReportCursor);
            throw new RuntimeException('Invalid report cursor was accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Invalid report cursor was accepted.') throw $e;
        }
    }
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Closing report unlocked quarantined content.');
    $moderation->moderateContent($contentId,(int)$valid['id'],'reject','Rejected pending evidence review.');
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Rejected content is visible.');
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_moderation_actions')->fetchColumn()<4) throw new RuntimeException('Audit history missing.');
    try { $moderation->moderateContent($contentId,(int)$valid['id'],'approve','Unsafe approval attempt.');
        throw new RuntimeException('Unsupported approve was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Unsupported approve was accepted.') throw $e;
    }
    $pdo->prepare("UPDATE ac_content SET review_status='pending' WHERE id=?")->execute([$contentId]);
    if ($policy->canView($member['id'],$contentId)) throw new RuntimeException('Pending moderation unlocked media.');
    $pdo->exec("INSERT INTO ac_content (title,status,visibility,review_status,requires_consent,created_at) VALUES ('Safe test text','published','members','approved',0,UTC_TIMESTAMP())");
    $safeId=(int)$pdo->lastInsertId();
    if (!$policy->canView($member['id'],$safeId)) throw new RuntimeException('Verified fixture was denied.');
    // A published paid gallery remains hidden until an independently
    // authenticated billing adapter has created a valid active membership.
    // These rows are test fixtures, NOT simulated successful real charges.
    // A newly configured tier label begins disabled. Even an active
    // disposable membership row cannot bypass that entitlement gate.
    $pdo->prepare("INSERT INTO ac_content
        (title,status,visibility,tier_id,review_status,requires_consent,created_at)
        VALUES ('Disabled tier fixture','published','paid',?,'approved',0,UTC_TIMESTAMP())")
        ->execute([$newTierId]);
    $disabledContent=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_memberships (user_id,tier_id,status,starts_at,expires_at)
        VALUES (?,?,'active',DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),
                DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))")->execute([$member['id'],$newTierId]);
    if ($policy->canView((int)$member['id'],$disabledContent)) {
        throw new RuntimeException('Inactive staged catalog tier unlocked paid content.');
    }
    $summary=new MemberSubscriptionSummary($pdo);
    $memberRecords=$summary->forMember((int)$member['id']);
    if (count($memberRecords)!==1 || $memberRecords[0]['name']!=='Founders preview'
        || $memberRecords[0]['is_active']!==0
        || $summary->forMember(9999999)!==[]) {
        throw new RuntimeException('Read-only membership summary leaked or omitted member-scoped records.');
    }
    $statusHtml=MemberSubscriptionSummary::render($memberRecords);
    if (!str_contains($statusHtml,'Disabled for access')
        || !str_contains($statusHtml,'not proof of a completed payment')) {
        throw new RuntimeException('Member subscription view implied a verified charge.');
    }
    $pdo->exec("INSERT INTO ac_membership_tiers (name,is_active) VALUES ('Disposable Test Tier',1)");
    $paidTier=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_content (title,status,visibility,tier_id,review_status,requires_consent,created_at)
        VALUES ('Private paid fixture','published','paid',?,'approved',0,UTC_TIMESTAMP())")
        ->execute([$paidTier]);
    $paidContent=(int)$pdo->lastInsertId();
    if ($policy->canView((int)$member['id'],$paidContent)
        || $library->detail((int)$member['id'],$paidContent)!==null) {
        throw new RuntimeException('Private paid gallery was exposed without a paid membership.');
    }
    $pdo->prepare("INSERT INTO ac_memberships (user_id,tier_id,status,starts_at,expires_at)
        VALUES (?,?,'pending',DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY),
        DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY))")->execute([$member['id'],$paidTier]);
    $membershipId=(int)$pdo->lastInsertId();
    if ($library->detail((int)$member['id'],$paidContent)!==null) {
        throw new RuntimeException('Pending payment unlocked paid gallery detail.');
    }
    $pdo->prepare("UPDATE ac_memberships SET status='active' WHERE id=?")->execute([$membershipId]);
    $paidDetails=$library->detail((int)$member['id'],$paidContent);
    if (!is_array($paidDetails) || $paidDetails['id']!==$paidContent) {
        throw new RuntimeException('Active authorized test membership did not unlock paid gallery.');
    }
    $pdo->prepare("UPDATE ac_memberships SET status='cancelled' WHERE id=?")->execute([$membershipId]);
    if ($library->detail((int)$member['id'],$paidContent)!==null) {
        throw new RuntimeException('Cancelled test membership remained authorized for paid gallery.');
    }
    $pdo->prepare("UPDATE ac_memberships SET status='active',expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND)
        WHERE id=?")->execute([$membershipId]);
    if ($library->detail((int)$member['id'],$paidContent)!==null) {
        throw new RuntimeException('Expired test membership remained authorized for paid gallery.');
    }
    $pdo->prepare("UPDATE ac_memberships SET expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY)
        WHERE id=?")->execute([$membershipId]);
    if ($library->detail((int)$member['id'],$paidContent)===null) {
        throw new RuntimeException('Renewed test membership did not restore gallery entitlement.');
    }
    $revokeAge=['event_id'=>'agerevoked0001','claim_type'=>'member_age','subject_id'=>$member['id'],
        'decision'=>'revoked','reference'=>'approved-provider-ref001','occurred_at'=>time()];
    if (!$registry->apply('approved_test',$revokeAge)) throw new RuntimeException('Age revocation was not recorded.');
    if ($policy->canView($member['id'],$safeId)) throw new RuntimeException('Age revocation did not deny private access.');
    try {
        $registry->apply('approved_test', ['event_id'=>'ageolder0001','claim_type'=>'member_age','subject_id'=>$member['id'],
          'decision'=>'verified','reference'=>'approved-provider-ref001','occurred_at'=>time()-100]);
        throw new RuntimeException('Stale age event restored access.');
    } catch (RuntimeException $e) { if ($e->getMessage()==='Stale age event restored access.') throw $e; }

    rmdir($root . '/install');
    if ($gate->status() !== InstallationGate::READY) {
        throw new RuntimeException('Gate did not unlock after installer deletion.');
    }
    // Read-only release migration-ledger evidence is checked on the REAL
    // disposable MySQL/MariaDB installation, before any Lite-to-Pro changes.
    $migrationReport=InstalledMigrationLedger::inspect($root,$pdo);
    if ($migrationReport['installed_edition_matches_database']!==true
        || $migrationReport['installed_edition']!=='lite'
        || $migrationReport['innodb_adult_core_tables']<5
        || $migrationReport['candidate_schema_compatibility_verified']!==false
        || $migrationReport['database_writers_quiesced']!==false
        || $migrationReport['ready_for_activation']!==false) {
        throw new RuntimeException('Read-only migration preflight claimed a mismatched or ready database.');
    }
    $migrationDigest=$migrationReport['migration_ledger_sha256'];
    if (!is_string($migrationDigest)
        || strlen($migrationDigest)!==64
        || InstalledMigrationLedger::inspect($root,$pdo)['migration_ledger_sha256']!==$migrationDigest) {
        throw new RuntimeException('Identical database migration ledgers should hash deterministically.');
    }
    $tableDigest=$migrationReport['innodb_table_inventory_sha256'];
    if (!is_string($tableDigest) || strlen($tableDigest)!==64
        || InstalledMigrationLedger::inspect($root,$pdo)['innodb_table_inventory_sha256']!==$tableDigest) {
        throw new RuntimeException('Identical table inventories should hash deterministically.');
    }
    // An equal table count alone cannot distinguish different inventories.
    $pdo->exec('CREATE TABLE ac_ledger_fixture_a (id INT PRIMARY KEY) ENGINE=InnoDB');
    try {
        $firstInventory=InstalledMigrationLedger::inspect($root,$pdo);
        $pdo->exec('RENAME TABLE ac_ledger_fixture_a TO ac_ledger_fixture_b');
        $secondInventory=InstalledMigrationLedger::inspect($root,$pdo);
        if ($firstInventory['innodb_adult_core_tables']!==$secondInventory['innodb_adult_core_tables']
            || $firstInventory['innodb_table_inventory_sha256']===$secondInventory['innodb_table_inventory_sha256']
            || $secondInventory['migration_ledger_sha256']!==$migrationDigest) {
            throw new RuntimeException('Same-count table substitution was not distinguished.');
        }
    } finally { $pdo->exec('DROP TABLE IF EXISTS ac_ledger_fixture_a, ac_ledger_fixture_b'); }
    if (InstalledMigrationLedger::inspect($root,$pdo)['innodb_table_inventory_sha256']!==$tableDigest) {
        throw new RuntimeException('Disposable table inventory was not restored.');
    }
    // Verify the same actual installed SQL ledger under a real token-owned
    // source-maintenance marker and nonblocking exclusive local request lock.
    // This is a disposable MySQL/MariaDB fixture, NOT a customer operation.
    $maintenanceCoord=sys_get_temp_dir().'/ac-maint-db-coord-'.bin2hex(random_bytes(8));
    if(!mkdir($maintenanceCoord,0700))throw new RuntimeException('Unable to create private source-maintenance fixture.');
    $createdVersionFixture=!is_file($root.'/VERSION');
    if($createdVersionFixture && !copy(dirname(__DIR__).'/VERSION',$root.'/VERSION')){
        throw new RuntimeException('Cannot prepare signed installed VERSION fixture.');
    }
    $fixtureAutoload=$root.'/src/Support/Autoload.php';
    $createdSrcDir=!is_dir($root.'/src');
    $createdSupportDir=!is_dir($root.'/src/Support');
    $createdFixtureAutoload=!is_file($fixtureAutoload);
    if($createdFixtureAutoload){
        if(!is_dir($root.'/src/Support')&&!mkdir($root.'/src/Support',0700,true)){
            throw new RuntimeException('Cannot prepare signed installed source fixture.');
        }
        if(!copy(dirname(__DIR__).'/src/Support/Autoload.php',$fixtureAutoload)){
            throw new RuntimeException('Cannot copy installed source fixture.');
        }
    }
    chmod($root.'/storage',0700);
    $lease=null;
    $maintenanceActive=false;
    try{
        $lease=SourceOperationLease::acquire($root,$maintenanceCoord);
        $releaseToken=$lease['release_token'];
        $inspectMaint=static fn()=>SourceMaintenanceDatabaseEvidence::inspect(
            $root,$maintenanceCoord,$releaseToken,$pdo
        );
        try{
            $inspectMaint();
            throw new RuntimeException('Maintenance DB evidence accepted without a source marker.');
        }catch(RuntimeException $error){
            if($error->getMessage()==='Maintenance DB evidence accepted without a source marker.')throw $error;
        }
        SourceUpdateMaintenance::begin($root,$maintenanceCoord,$releaseToken);
        $maintenanceActive=true;
        // Different SQL connection, same selected database. Source audit
        // must refuse while another cooperating provisioning operation holds
        // the database-wide mutex and recover without leaking its local guard.
        $otherMaintPdo=Connection::open($root);
        $otherMaintLock=\AdultCore\Database\ProvisioningLock::acquire($otherMaintPdo);
        try {
            try {
                $inspectMaint();
                throw new RuntimeException('Concurrent DB maintenance unexpectedly authorized source evidence.');
            } catch (RuntimeException $error) {
                if (!str_contains($error->getMessage(),'Another database provisioning operation')) throw $error;
            }
            $otherMaintLock->assertHeld();
            $checkLocalLock=SourceHttpRequestLock::exclusive($root);
            fclose($checkLocalLock);
        } finally { $otherMaintLock->release(); }
        $maintenanceEvidence=$inspectMaint();
        $afterAuditLock=\AdultCore\Database\ProvisioningLock::acquire($otherMaintPdo);
        $afterAuditLock->release();
        if($maintenanceEvidence['signed_source_maintenance_owner_verified']!==true
            ||$maintenanceEvidence['signed_installed_edition_matches_database']!==true
            ||$maintenanceEvidence['installed_edition']!=='lite'
            ||$maintenanceEvidence['migration_ledger_sha256']!==$migrationDigest
            ||$maintenanceEvidence['innodb_table_inventory_sha256']!==$tableDigest
            ||$maintenanceEvidence['two_ledger_reads_identical_at_scan']!==true
            ||$maintenanceEvidence['cooperating_local_guard_exclusive_at_scan']!==true
            ||$maintenanceEvidence['cooperating_database_maintenance_lock_held_at_scan']!==true
            ||$maintenanceEvidence['independent_database_writers_stopped']!==false
            ||$maintenanceEvidence['database_writers_quiesced']!==false
            ||$maintenanceEvidence['external_pro_workers_quiesced']!==false
            ||$maintenanceEvidence['ready_for_activation']!==false){
            throw new RuntimeException('Operator-owned read-only DB evidence did not stay fail-closed.');
        }
        try{
            SourceMaintenanceDatabaseEvidence::inspect(
                $root,$maintenanceCoord,str_repeat('0',64),$pdo);
            throw new RuntimeException('Wrong source-lease token authorized SQL evidence.');
        }catch(RuntimeException $error){
            if($error->getMessage()==='Wrong source-lease token authorized SQL evidence.')throw $error;
        }
        $activeSqlReader=SourceHttpRequestLock::enter($root);
        try{
            try{
                $inspectMaint();
                throw new RuntimeException('Active local reader did not block exclusive SQL audit.');
            }catch(RuntimeException $error){
                if($error->getMessage()==='Active local reader did not block exclusive SQL audit.')throw $error;
            }
        }finally{fclose($activeSqlReader);}
        $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
        try{
            try{
                $inspectMaint();
                throw new RuntimeException('Mismatched DB edition passed source-maintenance SQL audit.');
            }catch(RuntimeException $error){
                if($error->getMessage()==='Mismatched DB edition passed source-maintenance SQL audit.')throw $error;
            }
        }finally{
            $pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");
        }
        // A failed audit must also release its acquired SQL maintenance lock.
        $afterFailureLock=\AdultCore\Database\ProvisioningLock::acquire($otherMaintPdo);
        $afterFailureLock->release();
        $otherMaintPdo=null;
        // CLI uses the customer's installed private DB config, but receives
        // only the operator lease token over STDIN; it prints no credentials.
        $dbCli=escapeshellarg(PHP_BINARY).' '
            .escapeshellarg(dirname(__DIR__).'/scripts/check-source-maintenance-db.php').' '
            .escapeshellarg($root).' '.escapeshellarg($maintenanceCoord);
        $runDbCli=static function(string $stdinToken)use($dbCli):array{
            $pipes=[];
            $process=proc_open($dbCli,
                [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($process))throw new RuntimeException('Cannot launch operator DB audit CLI.');
            fwrite($pipes[0],$stdinToken."\n");fclose($pipes[0]);
            $stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);
            $stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
            return [proc_close($process),$stdout,$stderr];
        };
        [$cliResult,$cliJson,$cliError]=$runDbCli($releaseToken);
        $cliEvidence=json_decode($cliJson,true,8);
        if($cliResult!==0 || !is_array($cliEvidence)
            ||($cliEvidence['migration_ledger_sha256']??null)!==$migrationDigest
            ||($cliEvidence['innodb_table_inventory_sha256']??null)!==$tableDigest
            ||($cliEvidence['cooperating_database_maintenance_lock_held_at_scan']??null)!==true
            ||($cliEvidence['ready_for_activation']??null)!==false
            ||str_contains($cliJson,$releaseToken)
            ||($pass!=='' && str_contains($cliJson,$pass))){
            throw new RuntimeException('Installed maintenance SQL CLI did not produce redacted evidence.');
        }
        [$cliWrong,$cliWrongOut]=$runDbCli(str_repeat('f',64));
        if($cliWrong===0||$cliWrongOut!==''){
            throw new RuntimeException('Wrong SQL maintenance CLI token emitted success evidence.');
        }
        if($inspectMaint()['migration_ledger_sha256']!==$migrationDigest){
            throw new RuntimeException('Read-only SQL maintenance audit modified migration records.');
        }
    }finally{
        if($maintenanceActive){
            SourceUpdateMaintenance::end($root,$maintenanceCoord,$lease['release_token']);
        }
        if($lease!==null)SourceOperationLease::release(
            $root,$maintenanceCoord,$lease['release_token']);
        rmdir($maintenanceCoord);
        if($createdVersionFixture)unlink($root.'/VERSION');
        if($createdFixtureAutoload)unlink($fixtureAutoload);
        if($createdSupportDir)rmdir($root.'/src/Support');
        if($createdSrcDir)rmdir($root.'/src');
    }
    if((new InstallationGate($root))->status()!==InstallationGate::READY
        ||InstalledMigrationLedger::inspect($root,$pdo)['migration_ledger_sha256']!==$migrationDigest){
        throw new RuntimeException('DB maintenance fixture did not restore installed site state.');
    }
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    try {
        InstalledMigrationLedger::inspect($root,$pdo);
        throw new RuntimeException('Mismatched DB edition was accepted by migration preflight.');
    } catch (RuntimeException $error) {
        if ($error->getMessage()==='Mismatched DB edition was accepted by migration preflight.') throw $error;
    }
    $pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");
    $pdo->prepare('INSERT INTO ac_schema_migrations (version,applied_at) VALUES (?,UTC_TIMESTAMP())')
        ->execute(['malformed version with spaces']);
    try {
        InstalledMigrationLedger::inspect($root,$pdo);
        throw new RuntimeException('Malformed migration version was accepted.');
    } catch (RuntimeException $error) {
        if ($error->getMessage()==='Malformed migration version was accepted.') throw $error;
    }
    $pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?')
        ->execute(['malformed version with spaces']);
    if (InstalledMigrationLedger::inspect($root,$pdo)['migration_ledger_sha256']!==$migrationDigest) {
        throw new RuntimeException('Disposable migration data was not restored after validation tests.');
    }
    $cliOutput=[];
    $cliCommand=escapeshellarg(PHP_BINARY).' '
        .escapeshellarg(dirname(__DIR__).'/scripts/check-installed-migrations.php').' '
        .escapeshellarg($root).' 2>&1';
    exec($cliCommand,$cliOutput,$cliExit);
    if ($cliExit!==0 || !str_contains(implode("\n",$cliOutput),'"ready_for_activation": false')
        || !str_contains(implode("\n",$cliOutput),'"installed_edition": "lite"')) {
        throw new RuntimeException('Offline installed schema preflight CLI did not verify Lite.');
    }
    // Independent publisher-signed candidate DB policies are now also read
    // against this disposable REAL installed MySQL/MariaDB migration ledger.
    // This proves presence of declared baseline IDs, NOT future DDL safety.
    $signedDbTmp=sys_get_temp_dir().'/ac-live-db-signed-review-'.bin2hex(random_bytes(7));
    if(!mkdir($signedDbTmp,0700))throw new RuntimeException('Cannot create isolated signed DB fixture.');
    try{
        $baselineVersion=trim((string)file_get_contents(dirname(__DIR__).'/VERSION'));
        if(!preg_match('/^(\d+)\.(\d+)\.(\d+)(?:[-+][0-9A-Za-z.-]+)?$/D',$baselineVersion,$baselineParts)){
            throw new RuntimeException('Cannot derive a newer synthetic signed candidate version.');
        }
        $incrementDecimal=static function(string $digits):string{
            $digits=ltrim($digits,'0');if($digits==='')$digits='0';
            $characters=str_split($digits);
            for($i=count($characters)-1;$i>=0;$i--){
                if($characters[$i]!=='9'){
                    $characters[$i]=chr(ord($characters[$i])+1);
                    return implode('',$characters);
                }
                $characters[$i]='0';
            }
            return '1'.implode('',$characters);
        };
        foreach([['0','1'],['0009','10'],['9223372036854775807','9223372036854775808'],
            ['999999999999999999999999','1000000000000000000000000']] as [$input,$expected]){
            if($incrementDecimal($input)!==$expected){
                throw new RuntimeException('Synthetic candidate decimal increment is not overflow safe.');
            }
        }
        $syntheticCandidateVersion=$baselineParts[1].'.'.$baselineParts[2].'.'.
            $incrementDecimal($baselineParts[3]).'-dev';
        if(!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9.-]+)?$/D',$syntheticCandidateVersion)
            ||!version_compare($syntheticCandidateVersion,$baselineVersion,'>')){
            throw new RuntimeException('Derived signed candidate version is not strictly newer than its baseline.');
        }
        file_put_contents($root.'/VERSION',$baselineVersion."\n");
        $dbPolicy=static function(int $revision,array $ids):string{
            return json_encode(['format'=>'adult-core-db-contract-v1',
                'family'=>'adult-core-mysql','revision'=>$revision,
                'declared_migrations'=>$ids],
                JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        };
        $sources=[
            'VERSION'=>$baselineVersion."\n",
            'public/index.php'=>'<?php // synthetic',
            'public/.htaccess'=>'Options -Indexes',
            'install/index.php'=>'<?php // synthetic installer',
            'config/editions/lite.json'=>'{"edition":"lite"}',
            'config/editions/pro.json'=>'{"edition":"pro"}',
            'src/Support/Autoload.php'=>(string)file_get_contents(
                dirname(__DIR__).'/src/Support/Autoload.php'
            ),
            SignedCandidateDbContract::CONTRACT_PATH=>$dbPolicy(1,[]),
        ];
        $newSource=$sources;
        $newSource['VERSION']=$syntheticCandidateVersion."\n";
        $oldZip=$signedDbTmp.'/previous.zip';
        $newZip=$signedDbTmp.'/candidate.zip';
        $pack=static function(string $archive,array $entries):void{
            $zip=new ZipArchive();
            if($zip->open($archive,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)
                throw new RuntimeException('Cannot create disposable signed schema source ZIP.');
            foreach($entries as $name=>$bytes){
                if(!$zip->addFromString($name,$bytes))throw new RuntimeException('Cannot write schema ZIP entry.');
                $zip->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100644<<16);
            }
            $zip->close();
        };
        $pack($oldZip,$sources);
        $pack($newZip,$newSource);
        $signer=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        if($signer===false)throw new RuntimeException('Cannot generate offline CI signing key.');
        $publicKey=openssl_pkey_get_details($signer)['key'];
        $signSource=static function(string $bytes)use($signer):string{
            if(!openssl_sign($bytes,$sig,$signer,OPENSSL_ALGO_SHA256))
                throw new RuntimeException('Could not sign disposable DB release.');
            return base64_encode($sig);
        };
        $oldManifest=SourceArchive::manifestJson($oldZip);
        $newManifest=SourceArchive::manifestJson($newZip);
        $liveReview=SignedCandidateDbContract::inspectInstalled(
            $root,$pdo,$oldZip,$oldManifest,$signSource($oldManifest),
            $newZip,$newManifest,$signSource($newManifest),$publicKey
        );
        if($liveReview['installed_database_edition']!=='lite'
            ||$liveReview['signed_baseline_migrations_present']!==true
            ||$liveReview['candidate_schema_compatibility_verified']!==false
            ||$liveReview['source_activation_authorized']!==false){
            throw new RuntimeException('Signed DB preflight incorrectly approved an installation.');
        }
        // Exercise the OPTIONAL live-SQL mode of the SAME signed source
        // preflight, not merely two independent read-only reports.
        // The source fixture is reconstructed with exact existing runtime
        // bytes. No application PHP or SQL migration is executed.
        if(!mkdir($root.'/src/Support',0700,true)
            ||!mkdir($root.'/src/Database',0700)){
            throw new RuntimeException('Cannot prepare private signed runtime test fixture.');
        }
        $runtimeOld=$sources;
        foreach(['public/index.php','public/router.php','public/.htaccess',
            'config/editions/lite.json','config/editions/pro.json'] as $path){
            $contents=file_get_contents($root.'/'.$path);
            if(!is_string($contents))throw new RuntimeException('Signed runtime fixture file unreadable.');
            $runtimeOld[$path]=$contents;
        }
        $runtimeOld['src/Support/Autoload.php']=
            (string)file_get_contents(dirname(__DIR__).'/src/Support/Autoload.php');
        if(file_put_contents($root.'/src/Support/Autoload.php',
                $runtimeOld['src/Support/Autoload.php'])===false
            ||file_put_contents($root.'/src/Database/release-schema-contract.json',
                $runtimeOld[SignedCandidateDbContract::CONTRACT_PATH])===false){
            throw new RuntimeException('Cannot prepare installed signed source fixture.');
        }
        $runtimeNew=$runtimeOld;
        $runtimeNew['VERSION']=$syntheticCandidateVersion."\n";
        $pack($oldZip,$runtimeOld);
        $pack($newZip,$runtimeNew);
        $runtimeOldManifest=SourceArchive::manifestJson($oldZip);
        $runtimeNewManifest=SourceArchive::manifestJson($newZip);
        $runtimeOldSig=$signSource($runtimeOldManifest);
        $runtimeNewSig=$signSource($runtimeNewManifest);
        $stage=$signedDbTmp.'/verified-candidate-stage';
        SourceStage::prepare($root,$newZip,$runtimeNewManifest,
            $runtimeNewSig,$publicKey,$stage);
        $withoutDb=SourceUpdatePreflight::inspect(
            $root,$stage,$oldZip,$runtimeOldManifest,$runtimeOldSig,
            $newZip,$runtimeNewManifest,$runtimeNewSig,$publicKey
        );
        $withDb=static fn()=>SourceUpdatePreflight::inspect(
            $root,$stage,$oldZip,$runtimeOldManifest,$runtimeOldSig,
            $newZip,$runtimeNewManifest,$runtimeNewSig,$publicKey,$pdo
        );
        $joined=$withDb();
        if($withoutDb['installed_database_migrations_checked']!==false
            ||$withoutDb['signed_baseline_migrations_present']!==false
            ||$joined['installed_database_migrations_checked']!==true
            ||$joined['signed_baseline_migrations_present']!==true
            ||$joined['installed_database_edition']!=='lite'
            ||$joined['installed_migration_ledger_sha256']!==$migrationDigest
            ||$joined['source_integrity_verified']!==true
            ||$joined['candidate_stage_verified']!==true
            ||$joined['migration_compatibility_checked']!==false
            ||$joined['database_writers_quiesced']!==false
            ||$joined['ready_for_activation']!==false){
            throw new RuntimeException('Integrated signed source/installed SQL preflight is not fail-closed.');
        }
        foreach([
            'old.manifest.json'=>$runtimeOldManifest,
            'old.manifest.sig'=>$runtimeOldSig,
            'next.manifest.json'=>$runtimeNewManifest,
            'next.manifest.sig'=>$runtimeNewSig,
            'publisher.pem'=>$publicKey,
        ] as $filename=>$bytes){
            if(file_put_contents($signedDbTmp.'/'.$filename,$bytes)===false)
                throw new RuntimeException('Cannot write synthetic CLI verification input.');
        }
        $combinedCommand=escapeshellarg(PHP_BINARY).' '
            .escapeshellarg(dirname(__DIR__).'/scripts/preflight-source-transition.php').' '
            .implode(' ',array_map('escapeshellarg',[
                $root,$stage,$oldZip,$signedDbTmp.'/old.manifest.json',
                $signedDbTmp.'/old.manifest.sig',$newZip,
                $signedDbTmp.'/next.manifest.json',$signedDbTmp.'/next.manifest.sig',
                $signedDbTmp.'/publisher.pem'
            ]));
        $combinedOutput=[];
        exec($combinedCommand.' --verify-installed-db 2>&1',$combinedOutput,$combinedExit);
        if($combinedExit!==0
            ||!str_contains(implode("\n",$combinedOutput),'"installed_database_migrations_checked": true')
            ||!str_contains(implode("\n",$combinedOutput),'"ready_for_activation": false')){
            throw new RuntimeException('Opt-in installed database CLI check failed.');
        }
        $joinedCoord=$signedDbTmp.'/coordination';
        if(!mkdir($joinedCoord,0700)||!chmod($root.'/storage',0700))
            throw new RuntimeException('Cannot prepare joined maintenance fixture.');
        $joinedLease=SourceOperationLease::acquire($root,$joinedCoord);
        $joinedToken=$joinedLease['release_token'];
        $maintenanceReview=static fn(string $token)=>SourceUpdatePreflight::inspectDuringMaintenance(
            $root,$joinedCoord,$token,$stage,$oldZip,$runtimeOldManifest,$runtimeOldSig,
            $newZip,$runtimeNewManifest,$runtimeNewSig,$publicKey,$pdo
        );
        $denyMaintenance=static function(callable $fn):void{
            try{$fn();}catch(RuntimeException){return;}
            throw new RuntimeException('Invalid joined maintenance preflight was accepted.');
        };
        try{
            $denyMaintenance(static fn()=>$maintenanceReview($joinedToken));
            SourceUpdateMaintenance::begin($root,$joinedCoord,$joinedToken);
            try{
                $denyMaintenance(static fn()=>$maintenanceReview(str_repeat('0',64)));
                $other=Connection::open($root);
                $busy=\AdultCore\Database\ProvisioningLock::acquire($other);
                try{
                    $denyMaintenance(static fn()=>$maintenanceReview($joinedToken));
                    $busy->assertHeld();
                }finally{$busy->release();}
                $report=$maintenanceReview($joinedToken);
                if($report['signed_source_maintenance_owner_verified']!==true
                    ||$report['cooperating_local_guard_exclusive_at_scan']!==true
                    ||$report['cooperating_database_lock_held_at_scan']!==true
                    ||$report['transition_plan_sha256']!==$joined['transition_plan_sha256']
                    ||$report['installed_migration_ledger_sha256']!==$migrationDigest
                    ||$report['ready_for_activation']!==false
                    ||$report['production_ready']!==false
                    ||$report['database_writers_quiesced']!==false)
                    throw new RuntimeException('Joined maintenance report is inconsistent.');
                $tokenPath=$signedDbTmp.'/lease-token';
                file_put_contents($tokenPath,$joinedToken."\n");
                chmod($tokenPath,0600);
                $combinedOutput=[];
                exec($combinedCommand.' --verify-maintenance-db '.escapeshellarg($joinedCoord)
                    .' < '.escapeshellarg($tokenPath).' 2>&1',$combinedOutput,$combinedExit);
                unlink($tokenPath);
                if($combinedExit!==0||!str_contains(implode("\n",$combinedOutput),
                    '"cooperating_database_lock_held_at_scan": true'))
                    throw new RuntimeException('Joined maintenance CLI failed.');
                $available=\AdultCore\Database\ProvisioningLock::acquire($other);
                $available->release();
            }finally{SourceUpdateMaintenance::end($root,$joinedCoord,$joinedToken);}
        }finally{SourceOperationLease::release($root,$joinedCoord,$joinedToken);}
        // A valid signed source cannot mask an inconsistent actual database.
        $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
        try{
            try{
                $withDb();
                throw new RuntimeException('Integrated preflight accepted a mismatched DB edition.');
            }catch(RuntimeException $e){
                if($e->getMessage()==='Integrated preflight accepted a mismatched DB edition.')throw $e;
            }
            $combinedOutput=[];
            exec($combinedCommand.' --verify-installed-db 2>&1',$combinedOutput,$combinedExit);
            if($combinedExit===0)throw new RuntimeException('Integrated CLI accepted mismatched DB edition.');
        }finally{
            $pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");
        }
        if($withDb()['installed_migration_ledger_sha256']!==$migrationDigest){
            throw new RuntimeException('Read-only joined source/SQL test altered the DB ledger.');
        }
        // Independently signed previous source now declares an earlier
        // migration which is NOT in the real installed SQL ledger.
        $historicalMigration="<?php\n\ndeclare(strict_types=1);\nnamespace AdultCore\\Fixture;\nfinal class MissingBaseMigration { public static function migrate(\\PDO \$pdo): void {} }\n";
        $plannedMigration=<<<'PHP'
<?php

declare(strict_types=1);

namespace AdultCore\Fixture;

final class PlannedNextMigration
{
    public static function migrate(\PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new \RuntimeException('Synthetic migration requires an idle connection.');
        }
        $scope=(string)ini_get('open_basedir');
        $scopeRoot=realpath($scope);
        $classRoot=realpath(__DIR__);
        $ffiUsable=false;
        if (class_exists('FFI',false)) {
            try {
                \FFI::cdef('int getpid(void);');
                $ffiUsable=true;
            } catch (\Throwable) {
            }
        }
        if ($scope==='' || !is_string($scopeRoot) || !is_string($classRoot)
            || !str_starts_with($classRoot,$scopeRoot.DIRECTORY_SEPARATOR)
            || @file_get_contents('/etc/passwd')!==false
            || function_exists('proc_open') || function_exists('exec')
            || function_exists('file_put_contents') || function_exists('chmod')
            || filter_var(ini_get('allow_url_fopen'),FILTER_VALIDATE_BOOL)
            || $ffiUsable || is_writable(__DIR__)) {
            throw new \RuntimeException('Synthetic migration worker confinement is incomplete.');
        }
        $pdo->exec("CREATE TABLE ac_signed_migration_rehearsal_fixture (
            id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            note VARCHAR(64) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $insert=$pdo->prepare(
            'INSERT INTO ac_signed_migration_rehearsal_fixture(id,note) VALUES (1,?)'
        );
        $insert->execute([PlannedMigrationDependency::note()]);
        $statement=$pdo->prepare(
            'INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())'
        );
        $statement->execute(['planned_next_id']);
        $control=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='ac_migration_journal_test_control'")->fetchColumn();
        $delay=$control===1?(int)$pdo->query("SELECT delay_seconds
            FROM ac_migration_journal_test_control WHERE phase='forward'")
            ->fetchColumn():0;
        if ($delay<0 || $delay>5) {
            throw new \RuntimeException('Synthetic forward delay is unsafe.');
        }
        if ($delay>0) {
            $pdo->query('SELECT SLEEP('.$delay.')')->fetchColumn();
        }
    }

    public static function verifyForward(\PDO $pdo): void
    {
        $table=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_signed_migration_rehearsal_fixture'")
            ->fetchColumn();
        $rowStatement=$pdo->prepare("SELECT COUNT(*) FROM ac_signed_migration_rehearsal_fixture
            WHERE id=1 AND note=?");
        $rowStatement->execute([PlannedMigrationDependency::note()]);
        $row=(int)$rowStatement->fetchColumn();
        $statement=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $statement->execute(['planned_next_id']);
        if ($table!==1 || $row!==1 || (int)$statement->fetchColumn()!==1) {
            throw new \RuntimeException('Synthetic forward verification failed.');
        }
    }

    public static function rollback(\PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS ac_signed_migration_rehearsal_fixture');
        $statement=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');
        $statement->execute(['planned_next_id']);
        $control=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='ac_migration_journal_test_control'")->fetchColumn();
        $delay=$control===1?(int)$pdo->query("SELECT delay_seconds
            FROM ac_migration_journal_test_control WHERE phase='rollback'")
            ->fetchColumn():0;
        if ($delay<0 || $delay>5) {
            throw new \RuntimeException('Synthetic rollback delay is unsafe.');
        }
        if ($delay>0) {
            $pdo->query('SELECT SLEEP('.$delay.')')->fetchColumn();
        }
    }

    public static function verifyRollback(\PDO $pdo): void
    {
        $table=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_signed_migration_rehearsal_fixture'")
            ->fetchColumn();
        $statement=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $statement->execute(['planned_next_id']);
        if ($table!==0 || (int)$statement->fetchColumn()!==0) {
            throw new \RuntimeException('Synthetic rollback verification failed.');
        }
    }
}
PHP;
        $plannedMigration.="\n";
        $plannedDependency=<<<'PHP'
<?php

declare(strict_types=1);

namespace AdultCore\Fixture;

final class PlannedMigrationDependency
{
    public static function note(): string
    {
        return 'candidate-stage-dependency';
    }
}
PHP;
        $plannedDependency.="\n";
        $sources[SignedCandidateDbContract::CONTRACT_PATH]=$dbPolicy(2,['missing_base_id']);
        $newSource[SignedCandidateDbContract::CONTRACT_PATH]=$dbPolicy(3,['missing_base_id','planned_next_id']);
        $sources['src/Fixture/MissingBaseMigration.php']=$historicalMigration;
        $newSource['src/Fixture/MissingBaseMigration.php']=$historicalMigration;
        $newSource['src/Fixture/PlannedNextMigration.php']=$plannedMigration;
        $newSource['src/Fixture/PlannedMigrationDependency.php']=$plannedDependency;
        $newSource[SignedMigrationRegistry::REGISTRY_PATH]=json_encode([
            'format'=>'adult-core-migration-registry-v1',
            'migrations'=>[
                [
                    'id'=>'missing_base_id','path'=>'src/Fixture/MissingBaseMigration.php',
                    'class'=>'AdultCore\\Fixture\\MissingBaseMigration',
                    'sha256'=>hash('sha256',$historicalMigration),'forward'=>'migrate',
                    'verify_forward'=>null,'rollback'=>null,'verify_rollback'=>null,
                ],
                [
                    'id'=>'planned_next_id','path'=>'src/Fixture/PlannedNextMigration.php',
                    'class'=>'AdultCore\\Fixture\\PlannedNextMigration',
                    'sha256'=>hash('sha256',str_replace("\r\n","\n",$plannedMigration)),
                    'forward'=>'migrate',
                    'verify_forward'=>'verifyForward','rollback'=>'rollback',
                    'verify_rollback'=>'verifyRollback',
                ],
            ],
        ],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        $pack($oldZip,$sources);
        $pack($newZip,$newSource);
        $oldManifest=SourceArchive::manifestJson($oldZip);
        $newManifest=SourceArchive::manifestJson($newZip);
        $signedOld=$signSource($oldManifest);
        $signedNew=$signSource($newManifest);
        try{
            SignedCandidateDbContract::inspectInstalled(
                $root,$pdo,$oldZip,$oldManifest,$signedOld,
                $newZip,$newManifest,$signedNew,$publicKey);
            throw new RuntimeException('Missing signed baseline migration was accepted.');
        }catch(RuntimeException $e){
            if($e->getMessage()==='Missing signed baseline migration was accepted.')throw $e;
        }
        $pdo->prepare('INSERT INTO ac_schema_migrations (version,applied_at) VALUES (?,UTC_TIMESTAMP())')
            ->execute(['missing_base_id']);
        $review=SignedCandidateDbContract::inspectInstalled(
            $root,$pdo,$oldZip,$oldManifest,$signedOld,
            $newZip,$newManifest,$signedNew,$publicKey
        );
        if($review['new_declared_migrations']!==['planned_next_id']
            ||$review['migration_registry_authenticated']!==true
            ||$review['migration_registry_bootstrapped']!==true
            ||$review['candidate_migration_methods_verified']!==true
            ||$review['candidate_migration_rollback_declared']!==true
            ||$review['migration_execution_ready']!==false
            ||$review['manual_database_compatibility_review_required']!==true
            ||$review['signed_baseline_migrations_present']!==true
            ||$review['candidate_only_migrations_absent']!==true
            ||$review['migration_ledger_stable_during_review']!==true
            ||$review['migrations_executed']!==false){
            throw new RuntimeException('Signed DB preflight failed to identify unapplied candidate migration.');
        }

        // Bind the exact signed migration plan to the existing source lease,
        // maintenance marker, source transition receipt and clean live ledger
        // before any candidate method can ever be eligible to run.
        $journalBaseline=$runtimeOld;
        $sourceRoot=dirname(__DIR__).'/src';
        $sourceIterator=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceRoot,FilesystemIterator::SKIP_DOTS)
        );
        foreach($sourceIterator as $sourceFile){
            if(!$sourceFile->isFile()||$sourceFile->isLink())continue;
            $relative='src/'.str_replace('\\','/',substr(
                $sourceFile->getPathname(),strlen($sourceRoot)+1
            ));
            if(in_array($relative,[
                SignedCandidateDbContract::CONTRACT_PATH,
                SignedMigrationRegistry::REGISTRY_PATH,
            ],true))continue;
            $bytes=file_get_contents($sourceFile->getPathname());
            if(!is_string($bytes)){
                throw new RuntimeException('Cannot stage baseline recovery implementation source.');
            }
            $journalBaseline[$relative]=$bytes;
        }
        foreach([
            'scripts/source-migration-journal.php',
            'scripts/internal/run-disposable-migration-protocol.php',
        ] as $recoveryScript){
            $bytes=file_get_contents(dirname(__DIR__).'/'.$recoveryScript);
            if(!is_string($bytes)){
                throw new RuntimeException('Cannot stage baseline recovery CLI source.');
            }
            $journalBaseline[$recoveryScript]=$bytes;
        }
        $journalBaseline[SignedCandidateDbContract::CONTRACT_PATH]=
            $dbPolicy(2,['missing_base_id']);
        $journalBaseline['src/Fixture/MissingBaseMigration.php']=$historicalMigration;
        foreach($journalBaseline as $relative=>$bytes){
            if(!str_starts_with($relative,'src/'))continue;
            $destination=$root.'/'.$relative;
            if(!is_dir(dirname($destination))
                &&!mkdir(dirname($destination),0755,true)){
                throw new RuntimeException('Cannot create installed recovery source directory.');
            }
            if(file_put_contents($destination,$bytes)===false
                ||!chmod($destination,0644)){
                throw new RuntimeException('Cannot materialize installed recovery source.');
            }
        }
        $journalCandidate=$journalBaseline;
        $journalCandidate['VERSION']=$syntheticCandidateVersion."\n";
        $journalCandidate[SignedCandidateDbContract::CONTRACT_PATH]=
            $dbPolicy(3,['missing_base_id','planned_next_id']);
        $journalCandidate['src/Fixture/PlannedNextMigration.php']=$plannedMigration;
        $journalCandidate['src/Fixture/PlannedMigrationDependency.php']=$plannedDependency;
        $journalCandidate[SignedMigrationRegistry::REGISTRY_PATH]=
            $newSource[SignedMigrationRegistry::REGISTRY_PATH];
        $pack($oldZip,$journalBaseline);
        $pack($newZip,$journalCandidate);
        $oldManifest=SourceArchive::manifestJson($oldZip);
        $newManifest=SourceArchive::manifestJson($newZip);
        $signedOld=$signSource($oldManifest);
        $signedNew=$signSource($newManifest);
        if(!is_dir($root.'/src/Fixture')&&!mkdir($root.'/src/Fixture',0755,true)){
            throw new RuntimeException('Cannot create installed migration fixture source directory.');
        }
        if(file_put_contents($root.'/src/Fixture/MissingBaseMigration.php',$historicalMigration)===false
            ||file_put_contents($root.'/src/Database/release-schema-contract.json',
                $journalBaseline[SignedCandidateDbContract::CONTRACT_PATH])===false){
            throw new RuntimeException('Cannot materialize signed migration journal baseline.');
        }
        $pdo->exec('DROP TABLE IF EXISTS ac_migration_journal_test_control');
        $pdo->exec("CREATE TABLE ac_migration_journal_test_control (
            phase VARCHAR(16) NOT NULL PRIMARY KEY,
            delay_seconds INT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("INSERT INTO ac_migration_journal_test_control(phase,delay_seconds)
            VALUES ('none',0)");
        $journalPreviousStage=$signedDbTmp.'/journal-previous-stage';
        $journalCandidateStage=$signedDbTmp.'/journal-candidate-stage';
        SourceStage::prepare($root,$oldZip,$oldManifest,$signedOld,$publicKey,$journalPreviousStage);
        SourceStage::prepare($root,$newZip,$newManifest,$signedNew,$publicKey,$journalCandidateStage);
        $journalCoordination=$signedDbTmp.'/journal-coordination';
        if(!mkdir($journalCoordination,0700)){
            throw new RuntimeException('Cannot prepare migration journal coordination fixture.');
        }
        $journalLease=SourceOperationLease::acquire($root,$journalCoordination);
        $journalToken=$journalLease['release_token'];
        $journal=static fn(string $action,string $token)=>MigrationActivationJournal::manage(
            $action,$root,$journalCoordination,$token,$pdo,
            $journalPreviousStage,$journalCandidateStage,
            $oldZip,$oldManifest,$signedOld,$newZip,$newManifest,$signedNew,$publicKey
        );
        $advanceJournal=static fn(string $action,bool $sourceStopped=true,bool $writersStopped=true)
            =>MigrationActivationJournal::advance(
                $action,$root,$journalCoordination,$journalToken,$pdo,
                $journalPreviousStage,$journalCandidateStage,
                $oldZip,$oldManifest,$signedOld,$newZip,$newManifest,$signedNew,$publicKey,
                $sourceStopped,$writersStopped
            );
        $rejectJournal=static function(callable $operation,string $message):void{
            try{$operation();}catch(RuntimeException){return;}
            throw new RuntimeException($message);
        };
        try{
            SourceUpdateMaintenance::begin($root,$journalCoordination,$journalToken);
            try{
                SourceTransitionJournal::review(
                    'prepare',$root,$journalCoordination,$journalToken,
                    $journalPreviousStage,$journalCandidateStage,
                    $oldZip,$oldManifest,$signedOld,$newZip,$newManifest,$signedNew,$publicKey
                );
                $other=Connection::open($root);
                $busy=\AdultCore\Database\ProvisioningLock::acquire($other);
                try{
                    $rejectJournal(static fn()=>$journal('prepare',$journalToken),
                        'Migration intent ignored cooperating database-lock contention.');
                    $busy->assertHeld();
                }finally{$busy->release();$other=null;}
                $prepared=$journal('prepare',$journalToken);
                if($prepared['state']!=='prepared_no_database_writes'
                    ||$prepared['migration_ids']!==['planned_next_id']
                    ||$prepared['source_transition_journal_authenticated']!==true
                    ||$prepared['signed_migration_plan_authenticated']!==true
                    ||$prepared['owned_source_maintenance_verified']!==true
                    ||$prepared['cooperating_database_lock_held']!==true
                    ||$prepared['migration_intent_durably_recorded']!==true
                    ||$prepared['database_migrations_executed']!==false
                    ||$prepared['database_execution_authorized']!==false
                    ||$prepared['source_activation_authorized']!==false
                    ||$prepared['power_loss_recovery_verified']!==false
                    ||$prepared['production_ready']!==false
                    ||!is_file($root.'/storage/.source-migration-journal')
                    ||(fileperms($root.'/storage/.source-migration-journal')&0777)!==0600){
                    throw new RuntimeException('Durable signed migration intent evidence is invalid.');
                }
                $rejectJournal(static fn()=>$journal('inspect',str_repeat('0',64)),
                    'Wrong lease token inspected a migration intent.');
                $inspected=$journal('inspect',$journalToken);
                if($inspected['migration_plan_sha256']!==$prepared['migration_plan_sha256']
                    ||$inspected['source_transition_journal_sha256']!==
                        $prepared['source_transition_journal_sha256']
                    ||$inspected['baseline_migration_ledger_sha256']!==
                        $prepared['baseline_migration_ledger_sha256']){
                    throw new RuntimeException('Migration journal durable readback changed its signed plan.');
                }
                foreach([
                    'old.manifest.json'=>$oldManifest,'old.manifest.sig'=>$signedOld,
                    'next.manifest.json'=>$newManifest,'next.manifest.sig'=>$signedNew,
                    'publisher.pem'=>$publicKey,'journal-token'=>$journalToken."\n",
                ] as $filename=>$bytes){
                    $path=$signedDbTmp.'/'.$filename;
                    if(file_put_contents($path,$bytes)===false||!chmod($path,0600)){
                        throw new RuntimeException('Cannot create migration journal CLI input.');
                    }
                }
                $journalCliInputs=[
                    $root,$journalCoordination,$journalPreviousStage,$journalCandidateStage,
                    $oldZip,$signedDbTmp.'/old.manifest.json',$signedDbTmp.'/old.manifest.sig',
                    $newZip,$signedDbTmp.'/next.manifest.json',$signedDbTmp.'/next.manifest.sig',
                    $signedDbTmp.'/publisher.pem',
                ];
                $journalCliArray=static function(string $action,bool $advancement=false)
                    use($journalCliInputs):array{
                    $command=array_merge([
                        PHP_BINARY,dirname(__DIR__).'/scripts/source-migration-journal.php',$action,
                    ],$journalCliInputs);
                    if($advancement){
                        $command[]='I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED';
                        $command[]='I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED';
                    }
                    return $command;
                };
                $sourceJournalCliArray=static function(
                    string $action,bool $mutating=false,
                    bool $sourceStopped=true,bool $writersStopped=true,
                    bool $proStopped=true,bool $finalizationConfirmed=true
                ) use($journalCliInputs,$journalPreviousStage):array{
                    $command=array_merge([
                        PHP_BINARY,
                        $journalPreviousStage.'/scripts/source-migration-journal.php',
                        $action,
                    ],$journalCliInputs);
                    if($mutating){
                        $command[]=$sourceStopped
                            ?'I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED':'NOT_STOPPED';
                        $command[]=$writersStopped
                            ?'I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED':'NOT_STOPPED';
                        $command[]=$proStopped
                            ?'I_ACKNOWLEDGE_PRO_WORKERS_STOPPED':'NOT_STOPPED';
                        if(in_array($action,[
                            'begin-candidate-finalization',
                            'release-candidate-source-receipt',
                            'finalize-candidate',
                        ],true)){
                            $command[]=$finalizationConfirmed
                                ?'I_CONFIRM_EXACT_CANDIDATE_FINALIZATION':'NOT_CONFIRMED';
                        }
                    }
                    return $command;
                };
                $runSourceJournalCli=static function(
                    string $action,bool $mutating=false,
                    bool $sourceStopped=true,bool $writersStopped=true,
                    bool $proStopped=true,bool $finalizationConfirmed=true
                ) use($sourceJournalCliArray,$journalToken):array{
                    $process=proc_open($sourceJournalCliArray(
                        $action,$mutating,$sourceStopped,$writersStopped,$proStopped,
                        $finalizationConfirmed
                    ),[
                        0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w'],
                    ],$pipes,null,null,['bypass_shell'=>true]);
                    if(!is_resource($process)||!isset($pipes[0],$pipes[1],$pipes[2])){
                        throw new RuntimeException('Cannot launch coordinated source journal CLI action.');
                    }
                    try{
                        if(fwrite($pipes[0],$journalToken."\n")!==65){
                            throw new RuntimeException('Cannot authorize coordinated source journal action.');
                        }
                        fclose($pipes[0]);unset($pipes[0]);
                        $stdout=stream_get_contents($pipes[1]);
                        $stderr=stream_get_contents($pipes[2]);
                        fclose($pipes[1]);fclose($pipes[2]);
                        $exit=proc_close($process);$process=null;
                    }finally{
                        foreach($pipes??[] as $pipe){if(is_resource($pipe))fclose($pipe);}
                        if(is_resource($process)){proc_terminate($process,9);proc_close($process);}
                    }
                    if($exit!==0||!is_string($stdout)){
                        throw new RuntimeException(
                            'Coordinated source journal CLI action failed: '.trim((string)$stderr)
                        );
                    }
                    $report=json_decode($stdout,true,32,JSON_THROW_ON_ERROR);
                    if(!is_array($report)||array_is_list($report)){
                        throw new RuntimeException(
                            'Coordinated source journal CLI action returned invalid evidence.'
                        );
                    }
                    return $report;
                };
                $journalCli=implode(' ',array_map('escapeshellarg',$journalCliArray('inspect')))
                    .' < '.escapeshellarg($signedDbTmp.'/journal-token').' 2>&1';
                $journalCliOutput=[];
                exec($journalCli,$journalCliOutput,$journalCliExit);
                if($journalCliExit!==0
                    ||!str_contains(implode("\n",$journalCliOutput),
                        '"migration_intent_durably_recorded": true')
                    ||!str_contains(implode("\n",$journalCliOutput),
                        '"database_execution_authorized": false')){
                    throw new RuntimeException('Migration journal CLI did not authenticate durable intent.');
                }
                $rejectJournal(static fn()=>$runSourceJournalCli('inspect-source'),
                    'Source coordination was admitted before all migrations were verified.');
                $rejectJournal(
                    static fn()=>$advanceJournal('forward-one',false,true),
                    'Journaled migration executed without stopped source-serving acknowledgment.'
                );
                $rejectJournal(
                    static fn()=>$advanceJournal('forward-one',true,false),
                    'Journaled migration executed without stopped database-writer acknowledgment.'
                );
                $forward=$advanceJournal('forward-one');
                if($forward['state']!=='all_forward_verified'
                    ||$forward['next_migration_index']!==1
                    ||$forward['migration_id']!=='planned_next_id'
                    ||$forward['fresh_isolated_verifier_completed']!==true
                    ||$forward['candidate_stage_read_only']!==true
                    ||$forward['database_migrations_executed']!==true
                    ||$forward['database_execution_authorized']!==true
                    ||$forward['source_activation_authorized']!==false
                    ||(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
                        WHERE TABLE_SCHEMA=DATABASE()
                        AND TABLE_NAME='ac_signed_migration_rehearsal_fixture'")->fetchColumn()!==1){
                    throw new RuntimeException('Durable forward migration advancement evidence is invalid.');
                }
                $forwardInspected=$journal('inspect',$journalToken);
                if($forwardInspected['state']!=='all_forward_verified'
                    ||$forwardInspected['next_migration_index']!==1
                    ||$forwardInspected['database_execution_authorized']!==true){
                    throw new RuntimeException('Durable forward migration state could not be reauthenticated.');
                }

                // Only the independently verified baseline-stage tool may
                // move source after every signed migration is verified. Each
                // operation is an fsync-backed observable plan prefix; both
                // receipts and maintenance remain in force at both endpoints.
                $sourceInspected=$runSourceJournalCli('inspect-source');
                if($sourceInspected['state']!=='all_forward_verified'
                    ||$sourceInspected['observed_source_state']!=='baseline'
                    ||$sourceInspected['baseline_source_verified']!==true
                    ||$sourceInspected['candidate_source_verified']!==false
                    ||$sourceInspected['database_rollback_permitted']!==true
                    ||$sourceInspected['source_activation_authorized_under_maintenance']!==true
                    ||$sourceInspected['source_activation_authorized']!==false
                    ||$sourceInspected['migration_journal_retained']!==true
                    ||$sourceInspected['source_transition_journal_retained']!==true
                    ||$sourceInspected['maintenance_retained']!==true
                    ||$sourceInspected['baseline_stage_read_only']!==false
                    ||$sourceInspected['candidate_stage_read_only']!==false
                    ||$sourceInspected['production_ready']!==false){
                    throw new RuntimeException('Baseline coordinated source evidence is invalid.');
                }
                $rejectJournal(static fn()=>MigrationActivationJournal::coordinateSource(
                    'inspect-source',$root,$journalCoordination,$journalToken,$pdo,
                    $journalPreviousStage,$journalCandidateStage,
                    $oldZip,$oldManifest,$signedOld,$newZip,$newManifest,$signedNew,$publicKey,
                    false,false,false
                ),'Installed source code bypassed baseline-stage coordinator custody.');
                $rejectJournal(
                    static fn()=>$runSourceJournalCli(
                        'forward-source-one',true,true,true,false
                    ),
                    'Coordinated source activation ignored stopped Pro-worker acknowledgment.'
                );
                do{
                    $sourceForward=$runSourceJournalCli('forward-source-one',true);
                    if($sourceForward['source_operation_executed_this_action']!==true
                        ||!is_string($sourceForward['source_path_changed'])
                        ||$sourceForward['fresh_database_forward_verifiers_completed']!==true
                        ||$sourceForward['baseline_stage_read_only']!==true
                        ||$sourceForward['candidate_stage_read_only']!==true
                        ||$sourceForward['source_transition_fsync_barriers_completed']!==true
                        ||$sourceForward['external_source_serving_stop_verified']!==false
                        ||$sourceForward['independent_database_writers_quiesced']!==false
                        ||$sourceForward['external_pro_workers_quiesced']!==false
                        ||$sourceForward['source_filesystem_writers_quiesced']!==false){
                        throw new RuntimeException('Coordinated source forward step evidence is invalid.');
                    }
                }while($sourceForward['candidate_source_verified']!==true);
                if($sourceForward['observed_source_state']!=='candidate'
                    ||$sourceForward['candidate_activated_under_maintenance']!==true
                    ||$sourceForward['database_rollback_permitted']!==false
                    ||trim((string)file_get_contents($root.'/VERSION'))!==$syntheticCandidateVersion){
                    throw new RuntimeException('Exact candidate source was not verified under maintenance.');
                }
                $candidateRetry=$runSourceJournalCli('forward-source-one',true);
                if($candidateRetry['source_operation_executed_this_action']!==false
                    ||$candidateRetry['source_path_changed']!==null
                    ||$candidateRetry['fresh_database_forward_verifiers_completed']!==true
                    ||$candidateRetry['candidate_source_verified']!==true
                    ||$candidateRetry['candidate_activated_under_maintenance']!==true){
                    throw new RuntimeException('Candidate source endpoint retry was not idempotent.');
                }
                $rejectJournal(static fn()=>$advanceJournal('rollback-one'),
                    'Database rollback began before exact baseline source restoration.');
                $candidateSourceInspected=$runSourceJournalCli('inspect-source');
                if($candidateSourceInspected['observed_source_state']!=='candidate'
                    ||$candidateSourceInspected['candidate_source_verified']!==true
                    ||$candidateSourceInspected['candidate_activated_under_maintenance']!==false
                    ||$candidateSourceInspected['fresh_database_forward_verifiers_completed']!==false){
                    throw new RuntimeException('Candidate source endpoint could not be reauthenticated.');
                }
                do{
                    $sourceRollback=$runSourceJournalCli('rollback-source-one',true);
                    if($sourceRollback['source_operation_executed_this_action']!==true
                        ||!is_string($sourceRollback['source_path_changed'])
                        ||$sourceRollback['fresh_database_forward_verifiers_completed']!==true
                        ||$sourceRollback['source_transition_fsync_barriers_completed']!==true){
                        throw new RuntimeException('Coordinated source rollback step evidence is invalid.');
                    }
                }while($sourceRollback['baseline_source_verified']!==true);
                if($sourceRollback['observed_source_state']!=='baseline'
                    ||$sourceRollback['database_rollback_permitted']!==true
                    ||trim((string)file_get_contents($root.'/VERSION'))!==$baselineVersion
                    ||!is_file($root.'/storage/.source-transition-journal')
                    ||!is_file($root.'/storage/.source-migration-journal')){
                    throw new RuntimeException('Exact baseline source was not restored before database rollback.');
                }
                $baselineRetry=$runSourceJournalCli('rollback-source-one',true);
                if($baselineRetry['source_operation_executed_this_action']!==false
                    ||$baselineRetry['source_path_changed']!==null
                    ||$baselineRetry['fresh_database_forward_verifiers_completed']!==true
                    ||$baselineRetry['baseline_source_verified']!==true
                    ||$baselineRetry['database_rollback_permitted']!==true){
                    throw new RuntimeException('Baseline source endpoint retry was not idempotent.');
                }
                $rolledBack=$advanceJournal('rollback-one');
                if($rolledBack['state']!=='restored_baseline'
                    ||$rolledBack['next_migration_index']!==0
                    ||$rolledBack['database_rollback_verified']!==true
                    ||$rolledBack['fresh_isolated_verifier_completed']!==true
                    ||$rolledBack['database_execution_authorized']!==false
                    ||(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
                        WHERE TABLE_SCHEMA=DATABASE()
                        AND TABLE_NAME='ac_signed_migration_rehearsal_fixture'")->fetchColumn()!==0){
                    throw new RuntimeException('Durable rollback migration advancement evidence is invalid.');
                }

                // Persist intent in one PHP process and classify/continue it
                // in another invocation. A clean baseline/applied verifier is
                // required before the method may be attempted.
                $runJournalCli=static function(string $action) use(
                    $journalCliArray,$journalToken
                ):array{
                    $process=proc_open($journalCliArray($action,true),[
                        0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w'],
                    ],$pipes,null,null,['bypass_shell'=>true]);
                    if(!is_resource($process)||!isset($pipes[0],$pipes[1],$pipes[2])){
                        throw new RuntimeException('Cannot launch migration journal CLI action.');
                    }
                    try{
                        if(fwrite($pipes[0],$journalToken."\n")!==65){
                            throw new RuntimeException('Cannot authorize migration journal CLI action.');
                        }
                        fclose($pipes[0]);unset($pipes[0]);
                        $stdout=stream_get_contents($pipes[1]);
                        $stderr=stream_get_contents($pipes[2]);
                        fclose($pipes[1]);fclose($pipes[2]);
                        $exit=proc_close($process);$process=null;
                    }finally{
                        foreach($pipes??[] as $pipe){if(is_resource($pipe))fclose($pipe);}
                        if(is_resource($process)){proc_terminate($process,9);proc_close($process);}
                    }
                    if($exit!==0||!is_string($stdout)){
                        throw new RuntimeException('Migration journal CLI action failed: '.trim((string)$stderr));
                    }
                    $report=json_decode($stdout,true,32,JSON_THROW_ON_ERROR);
                    if(!is_array($report)||array_is_list($report)){
                        throw new RuntimeException('Migration journal CLI action returned invalid evidence.');
                    }
                    return $report;
                };
                $begunForward=$runJournalCli('begin-forward');
                if($begunForward['state']!=='forward_intent_recorded'
                    ||$begunForward['migration_method_executed_this_action']!==false
                    ||$begunForward['fresh_isolated_verifier_completed']!==false
                    ||$begunForward['database_migrations_executed']!==false){
                    throw new RuntimeException('Separate-process forward intent evidence is invalid.');
                }
                $continuedForward=$advanceJournal('recover-forward');
                if($continuedForward['state']!=='all_forward_verified'
                    ||$continuedForward['migration_method_executed_this_action']!==true
                    ||$continuedForward['fresh_isolated_verifier_completed']!==true
                    ||$continuedForward['orphan_worker_request_recovered']!==false){
                    throw new RuntimeException('Separate-process clean forward continuation failed.');
                }
                $begunRollback=$runJournalCli('begin-rollback');
                if($begunRollback['state']!=='rollback_intent_recorded'
                    ||$begunRollback['migration_method_executed_this_action']!==false
                    ||$begunRollback['fresh_isolated_verifier_completed']!==false){
                    throw new RuntimeException('Separate-process rollback intent evidence is invalid.');
                }
                $continuedRollback=$advanceJournal('recover-rollback');
                if($continuedRollback['state']!=='restored_baseline'
                    ||$continuedRollback['migration_method_executed_this_action']!==true
                    ||$continuedRollback['fresh_isolated_verifier_completed']!==true
                    ||$continuedRollback['orphan_worker_request_recovered']!==false){
                    throw new RuntimeException('Separate-process clean rollback continuation failed.');
                }

                // Kill only the parent CLI after the independently locked
                // child has auto-committed its SQL and entered a bounded
                // sleep. Recovery must refuse until that child connection
                // releases the worker mutex, then authenticate and remove the
                // fixed orphan request before classifying the durable intent.
                $killParentAfterSql=static function(
                    string $action,string $intentState,int $ledgerCount
                ) use($journalCliArray,$journalToken,$root,$pdo):void{
                    $process=proc_open($journalCliArray($action,true),[
                        0=>['pipe','r'],
                        1=>['file','/dev/null','ab'],
                        2=>['file','/dev/null','ab'],
                    ],$pipes,null,null,['bypass_shell'=>true]);
                    if(!is_resource($process)||!isset($pipes[0])||!is_resource($pipes[0])){
                        throw new RuntimeException('Cannot launch kill-boundary migration parent.');
                    }
                    try{
                        if(fwrite($pipes[0],$journalToken."\n")!==65){
                            throw new RuntimeException('Cannot authorize kill-boundary migration parent.');
                        }
                        fclose($pipes[0]);unset($pipes[0]);
                        $deadline=microtime(true)+12;
                        $reached=false;
                        do{
                            $status=proc_get_status($process);
                            $journalRaw=@file_get_contents(
                                $root.'/storage/.source-migration-journal'
                            );
                            $journalData=is_string($journalRaw)
                                ?json_decode($journalRaw,true):null;
                            $ledger=$pdo->prepare(
                                'SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?'
                            );
                            $ledger->execute(['planned_next_id']);
                            $observed=(int)$ledger->fetchColumn();
                            if(is_array($journalData)
                                &&($journalData['state']??null)===$intentState
                                &&$observed===$ledgerCount){
                                $reached=true;break;
                            }
                            if(!is_array($status)||!$status['running'])break;
                            usleep(25000);
                        }while(microtime(true)<$deadline);
                        if(!$reached){
                            throw new RuntimeException(
                                'Migration child did not reach the committed SQL kill boundary.'
                            );
                        }
                        if(!proc_terminate($process,9)){
                            throw new RuntimeException('Cannot kill migration parent at SQL boundary.');
                        }
                        proc_close($process);$process=null;
                    }finally{
                        if(isset($pipes[0])&&is_resource($pipes[0]))fclose($pipes[0]);
                        if(is_resource($process)){proc_terminate($process,9);proc_close($process);}
                    }
                    if(!is_file($root.'/storage/.source-migration-worker-request')){
                        throw new RuntimeException('Killed migration parent left no fixed recovery request.');
                    }
                    $database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
                    $provisioningName=hash(
                        'sha256',"adult-core-db-provisioning-v1\n".strtolower($database)
                    );
                    $deadline=microtime(true)+2;
                    do{
                        $owner=$pdo->prepare('SELECT IS_USED_LOCK(?)');
                        $owner->execute([$provisioningName]);
                        $connection=$owner->fetchColumn();
                        if($connection===false||$connection===null)return;
                        usleep(10000);
                    }while(microtime(true)<$deadline);
                    throw new RuntimeException('Killed migration parent retained its provisioning mutex.');
                };
                $waitForWorkerExit=static function() use($pdo):void{
                    $deadline=microtime(true)+12;
                    do{
                        $owner=$pdo->query(
                            "SELECT IS_USED_LOCK('adult_core_journaled_migration_worker_v1')"
                        )->fetchColumn();
                        if($owner===false||$owner===null)return;
                        usleep(25000);
                    }while(microtime(true)<$deadline);
                    throw new RuntimeException('Orphan migration worker did not release its mutex.');
                };
                $rejectActiveWorker=static function(callable $operation):void{
                    try{$operation();}catch(RuntimeException $error){
                        if($error->getMessage()===
                            'Journaled migration worker is still active; retain recovery state.')return;
                        throw new RuntimeException(
                            'Recovery refused for the wrong parent-loss reason: '.$error->getMessage()
                        );
                    }
                    throw new RuntimeException('Recovery overlapped an independently active orphan worker.');
                };
                $pdo->exec("UPDATE ac_migration_journal_test_control
                    SET phase='forward',delay_seconds=3 WHERE phase='none'");
                $killParentAfterSql('forward-one','forward_intent_recorded',1);
                $rejectActiveWorker(static fn()=>$advanceJournal('recover-forward'));
                if(!is_file($root.'/storage/.source-migration-worker-request')){
                    throw new RuntimeException('Active-worker refusal removed its recovery request.');
                }
                $waitForWorkerExit();
                $recoveredForward=$advanceJournal('recover-forward');
                if($recoveredForward['state']!=='all_forward_verified'
                    ||$recoveredForward['orphan_worker_request_recovered']!==true
                    ||$recoveredForward['migration_method_executed_this_action']!==false
                    ||$recoveredForward['fresh_isolated_verifier_completed']!==true
                    ||file_exists($root.'/storage/.source-migration-worker-request')){
                    throw new RuntimeException('Killed-parent forward recovery evidence is invalid.');
                }
                $pdo->exec("UPDATE ac_migration_journal_test_control
                    SET phase='rollback',delay_seconds=3 WHERE phase='forward'");
                $killParentAfterSql('rollback-one','rollback_intent_recorded',0);
                $rejectActiveWorker(static fn()=>$advanceJournal('recover-rollback'));
                if(!is_file($root.'/storage/.source-migration-worker-request')){
                    throw new RuntimeException('Active rollback-worker refusal removed its recovery request.');
                }
                $waitForWorkerExit();
                $recoveredRollback=$advanceJournal('recover-rollback');
                if($recoveredRollback['state']!=='restored_baseline'
                    ||$recoveredRollback['orphan_worker_request_recovered']!==true
                    ||$recoveredRollback['migration_method_executed_this_action']!==false
                    ||$recoveredRollback['fresh_isolated_verifier_completed']!==true
                    ||file_exists($root.'/storage/.source-migration-worker-request')){
                    throw new RuntimeException('Killed-parent rollback recovery evidence is invalid.');
                }
                $pdo->exec("UPDATE ac_migration_journal_test_control
                    SET phase='none',delay_seconds=0 WHERE phase='rollback'");

                // Model genuinely partial auto-committed DDL after durable
                // intent: the table exists, but neither its signed forward
                // postcondition nor signed rollback postcondition is true.
                // Recovery must durably quarantine the exact boundary without
                // rerunning either migration method. After an out-of-band
                // reviewed repair restores a signed postcondition, the only
                // supported reclassification path runs both verifiers and no
                // mutation method.
                $partialIntent=$advanceJournal('begin-forward');
                if($partialIntent['state']!=='forward_intent_recorded'){
                    throw new RuntimeException('Partial-DDL fixture did not persist forward intent.');
                }
                $pdo->exec("CREATE TABLE ac_signed_migration_rehearsal_fixture (
                    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                    note VARCHAR(64) NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $quarantined=$advanceJournal('recover-forward');
                if($quarantined['state']!=='forward_ambiguous_partial_ddl'
                    ||$quarantined['ambiguous_partial_ddl_quarantined']!==true
                    ||$quarantined['ambiguous_partial_ddl_detected_this_action']!==true
                    ||$quarantined['automatic_migration_execution_permitted']!==false
                    ||$quarantined['manual_database_repair_authorized']!==false
                    ||$quarantined['migration_method_executed_this_action']!==false
                    ||$quarantined['fresh_isolated_verifier_completed']!==true
                    ||(int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
                        WHERE version='planned_next_id'")->fetchColumn()!==0){
                    throw new RuntimeException('Partial DDL was not durably quarantined.');
                }
                $quarantineInspection=$journal('inspect',$journalToken);
                if($quarantineInspection['state']!=='forward_ambiguous_partial_ddl'
                    ||$quarantineInspection['ambiguous_partial_ddl_quarantined']!==true
                    ||$quarantineInspection['source_activation_authorized']!==false){
                    throw new RuntimeException('Partial-DDL quarantine was not reauthenticated.');
                }
                $rejectJournal(static fn()=>$advanceJournal('recover-forward'),
                    'Quarantined partial DDL remained eligible for automatic forward recovery.');
                $stillQuarantined=$advanceJournal('reclassify-ambiguity');
                if($stillQuarantined['state']!=='forward_ambiguous_partial_ddl'
                    ||$stillQuarantined['ambiguous_partial_ddl_quarantined']!==true
                    ||$stillQuarantined['ambiguity_resolved_by_signed_verifier']!==false
                    ||$stillQuarantined['migration_method_executed_this_action']!==false){
                    throw new RuntimeException('Neither-verifier reclassification escaped quarantine.');
                }
                $pdo->exec('DROP TABLE ac_signed_migration_rehearsal_fixture');
                $reclassified=$advanceJournal('reclassify-ambiguity');
                if($reclassified['state']!=='restored_baseline'
                    ||$reclassified['ambiguity_resolved_by_signed_verifier']!==true
                    ||$reclassified['ambiguous_partial_ddl_quarantined']!==false
                    ||$reclassified['migration_method_executed_this_action']!==false
                    ||$reclassified['fresh_isolated_verifier_completed']!==true
                    ||$reclassified['database_rollback_verified']!==true){
                    throw new RuntimeException('Reviewed partial-DDL repair was not verifier-only reclassified.');
                }

                $appliedForPartialRollback=$advanceJournal('forward-one');
                if($appliedForPartialRollback['state']!=='all_forward_verified'){
                    throw new RuntimeException('Rollback partial-DDL fixture was not applied.');
                }
                $rollbackIntent=$advanceJournal('begin-rollback');
                if($rollbackIntent['state']!=='rollback_intent_recorded'){
                    throw new RuntimeException('Partial-DDL fixture did not persist rollback intent.');
                }
                $pdo->exec('DELETE FROM ac_signed_migration_rehearsal_fixture WHERE id=1');
                $rollbackQuarantined=$advanceJournal('recover-rollback');
                if($rollbackQuarantined['state']!=='rollback_ambiguous_partial_ddl'
                    ||$rollbackQuarantined['ambiguous_partial_ddl_quarantined']!==true
                    ||$rollbackQuarantined['ambiguous_partial_ddl_detected_this_action']!==true
                    ||$rollbackQuarantined['migration_method_executed_this_action']!==false
                    ||(int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
                        WHERE version='planned_next_id'")->fetchColumn()!==1){
                    throw new RuntimeException('Partial rollback DDL was not durably quarantined.');
                }
                $rejectJournal(static fn()=>$advanceJournal('recover-rollback'),
                    'Quarantined partial rollback remained eligible for automatic recovery.');
                $pdo->exec("INSERT INTO ac_signed_migration_rehearsal_fixture(id,note)
                    VALUES (1,'candidate-stage-dependency')");
                $rollbackReclassified=$advanceJournal('reclassify-ambiguity');
                if($rollbackReclassified['state']!=='all_forward_verified'
                    ||$rollbackReclassified['ambiguity_resolved_by_signed_verifier']!==true
                    ||$rollbackReclassified['migration_method_executed_this_action']!==false
                    ||$rollbackReclassified['fresh_isolated_verifier_completed']!==true){
                    throw new RuntimeException('Reviewed partial rollback repair was not reclassified.');
                }
                $finalRollback=$advanceJournal('rollback-one');
                if($finalRollback['state']!=='restored_baseline'
                    ||$finalRollback['database_rollback_verified']!==true){
                    throw new RuntimeException('Reclassified rollback fixture did not restore baseline.');
                }
                $cancelled=$journal('cancel',$journalToken);
                if($cancelled['state']!=='cancelled_after_verified_rollback'
                    ||$cancelled['migration_journal_removed']!==true
                    ||file_exists($root.'/storage/.source-migration-journal')){
                    throw new RuntimeException('Verified migration rollback cancellation failed.');
                }
                SourceTransitionJournal::review(
                    'cancel',$root,$journalCoordination,$journalToken,
                    $journalPreviousStage,$journalCandidateStage,
                    $oldZip,$oldManifest,$signedOld,$newZip,$newManifest,$signedNew,$publicKey
                );
                // Any unexplained journal-shaped object remains a global
                // fail-closed maintenance blocker, even without valid JSON.
                foreach(['.source-migration-journal',
                    '.source-migration-worker-request',
                    '.source-candidate-finalized'] as $recoveryMarker){
                    $recoveryPath=$root.'/storage/'.$recoveryMarker;
                    file_put_contents($recoveryPath,"incomplete\n");
                    chmod($recoveryPath,0600);
                    $rejectJournal(
                        static fn()=>SourceUpdateMaintenance::end(
                            $root,$journalCoordination,$journalToken
                        ),
                        'Source maintenance reopened over '.$recoveryMarker.'.'
                    );
                    $rejectJournal(
                        static fn()=>SourceOperationLease::release(
                            $root,$journalCoordination,$journalToken
                        ),
                        'Source lease released over '.$recoveryMarker.'.'
                    );
                    unlink($recoveryPath);
                }

                // Exercise the successful candidate path separately from the
                // rollback-heavy recovery cases above. Finalization must
                // durably retire the source receipt before the migration
                // receipt, keep HTTP maintenance and the lease, and permit a
                // distinct explicitly reviewed maintenance exit.
                SourceTransitionJournal::review(
                    'prepare',$root,$journalCoordination,$journalToken,
                    $journalPreviousStage,$journalCandidateStage,
                    $oldZip,$oldManifest,$signedOld,$newZip,$newManifest,$signedNew,$publicKey
                );
                $journal('prepare',$journalToken);
                $finalizationForward=$advanceJournal('forward-one');
                if($finalizationForward['state']!=='all_forward_verified'){
                    throw new RuntimeException('Candidate finalization database was not verified.');
                }
                do{
                    $finalizationSource=$runSourceJournalCli('forward-source-one',true);
                }while($finalizationSource['candidate_source_verified']!==true);
                $rejectJournal(
                    static fn()=>$runSourceJournalCli(
                        'begin-candidate-finalization',true,true,true,true,false
                    ),
                    'Candidate finalization ignored explicit finalization confirmation.'
                );
                $begunFinalization=$runSourceJournalCli(
                    'begin-candidate-finalization',true
                );
                if($begunFinalization['state']!=='candidate_finalization_intent'
                    ||$begunFinalization['candidate_finalization_intent_durably_recorded']!==true
                    ||$begunFinalization['candidate_completion_receipt_retained']!==true
                    ||$begunFinalization['source_transition_journal_removed']!==false
                    ||$begunFinalization['migration_journal_removed']!==false
                    ||$begunFinalization['candidate_finalized_under_maintenance']!==false
                    ||!is_file($root.'/storage/.source-transition-journal')
                    ||!is_file($root.'/storage/.source-migration-journal')
                    ||!is_file($root.'/storage/.source-candidate-finalized')){
                    throw new RuntimeException('Candidate finalization intent boundary is invalid.');
                }
                $releasedSourceReceipt=$runSourceJournalCli(
                    'release-candidate-source-receipt',true
                );
                if($releasedSourceReceipt['state']!=='candidate_source_receipt_released'
                    ||$releasedSourceReceipt['source_transition_journal_removed']!==true
                    ||$releasedSourceReceipt['migration_journal_removed']!==false
                    ||$releasedSourceReceipt['ready_for_explicit_maintenance_exit_review']!==false
                    ||file_exists($root.'/storage/.source-transition-journal')
                    ||!is_file($root.'/storage/.source-migration-journal')
                    ||!is_file($root.'/storage/.source-candidate-finalized')){
                    throw new RuntimeException('Candidate source-receipt release boundary is invalid.');
                }
                $finalized=$runSourceJournalCli('finalize-candidate',true);
                if($finalized['state']!=='candidate_finalized_under_maintenance'
                    ||$finalized['candidate_source_verified']!==true
                    ||$finalized['fresh_database_forward_verifiers_completed']!==true
                    ||$finalized['candidate_finalization_intent_durably_recorded']!==true
                    ||$finalized['candidate_completion_receipt_retained']!==true
                    ||$finalized['source_transition_journal_removed']!==true
                    ||$finalized['migration_journal_removed']!==true
                    ||$finalized['candidate_finalized_under_maintenance']!==true
                    ||$finalized['maintenance_retained']!==true
                    ||$finalized['lease_retained']!==true
                    ||$finalized['ready_for_explicit_maintenance_exit_review']!==true
                    ||$finalized['external_source_serving_stop_verified']!==false
                    ||$finalized['independent_database_writers_quiesced']!==false
                    ||$finalized['external_pro_workers_quiesced']!==false
                    ||$finalized['source_activation_authorized']!==false
                    ||$finalized['owner_authorized']!==false
                    ||$finalized['publication_authorized']!==false
                    ||$finalized['production_ready']!==false
                    ||file_exists($root.'/storage/.source-transition-journal')
                    ||file_exists($root.'/storage/.source-migration-journal')
                    ||!is_file($root.'/storage/.source-candidate-finalized')
                    ||(new InstallationGate($root))->status()!==
                        InstallationGate::SOURCE_UPDATE_MAINTENANCE){
                    throw new RuntimeException('Candidate finalization evidence is invalid.');
                }
                if(!unlink($root.'/storage/.source-update-maintenance')
                    ||(new InstallationGate($root))->status()!==
                        InstallationGate::SOURCE_UPDATE_MAINTENANCE){
                    throw new RuntimeException(
                        'Completion receipt did not preserve maintenance after marker loss.'
                    );
                }
                $markerLossStatus=SourceUpdateMaintenance::status(
                    $root,$journalCoordination
                );
                if($markerLossStatus['status']!==
                        'candidate_finalization_exit_recovery_required'
                    ||$markerLossStatus['site_http_front_controller_blocked']!==true
                    ||$markerLossStatus['ready_for_activation']!==false){
                    throw new RuntimeException(
                        'Completion-only maintenance status was not fail-closed.'
                    );
                }
                $rejectJournal(
                    static fn()=>SourceOperationLease::release(
                        $root,$journalCoordination,$journalToken
                    ),
                    'Source lease released before completion-receipt recovery.'
                );
                SourceUpdateMaintenance::end(
                    $root,$journalCoordination,$journalToken
                );
                if((new InstallationGate($root))->status()!==InstallationGate::READY
                    ||file_exists($root.'/storage/.source-candidate-finalized')){
                    throw new RuntimeException('Explicit post-finalization maintenance exit failed.');
                }

                // Disposable-fixture cleanup only. Product rollback after a
                // finalized reopen requires a new authenticated transition;
                // the test directly restores its synthetic DB and source so
                // later independent rehearsal assertions retain their known
                // baseline.
                $cleanupOld=SourceArchive::verifiedInventory(
                    $oldZip,$oldManifest,$signedOld,$publicKey
                );
                $cleanupNew=SourceArchive::verifiedInventory(
                    $newZip,$newManifest,$signedNew,$publicKey
                );
                do{
                    $cleanupObserved=SourceUpdatePreflight::inspectInterrupted(
                        $root,$journalCandidateStage,
                        $oldZip,$oldManifest,$signedOld,
                        $newZip,$newManifest,$signedNew,$publicKey
                    );
                    if($cleanupObserved['applied_operations_observed']>0){
                        \AdultCore\Release\ExecutableSourceRollback::reverseOne(
                            $root,$journalPreviousStage,
                            $cleanupOld['files'],$cleanupNew['files'],$cleanupObserved
                        );
                    }
                }while($cleanupObserved['applied_operations_observed']>0);
                $pdo->exec('DROP TABLE ac_signed_migration_rehearsal_fixture');
                $pdo->exec("DELETE FROM ac_schema_migrations
                    WHERE version='planned_next_id'");
                $pdo->exec('DROP TABLE ac_migration_journal_test_control');
                if(trim((string)file_get_contents($root.'/VERSION'))!==$baselineVersion
                    ||(int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
                        WHERE version='planned_next_id'")->fetchColumn()!==0){
                    throw new RuntimeException('Finalization fixture cleanup did not restore baseline.');
                }
            }finally{
                if(file_exists($root.'/storage/.source-migration-worker-request')){
                    unlink($root.'/storage/.source-migration-worker-request');
                }
                if(file_exists($root.'/storage/.source-migration-journal')){
                    unlink($root.'/storage/.source-migration-journal');
                }
                if(file_exists($root.'/storage/.source-transition-journal')){
                    SourceTransitionJournal::review(
                        'cancel',$root,$journalCoordination,$journalToken,
                        $journalPreviousStage,$journalCandidateStage,
                        $oldZip,$oldManifest,$signedOld,$newZip,$newManifest,$signedNew,$publicKey
                    );
                }
                $pdo->exec('DROP TABLE IF EXISTS ac_migration_journal_test_control');
                if(file_exists($root.'/storage/.source-update-maintenance')
                    ||is_link($root.'/storage/.source-update-maintenance')
                    ||file_exists($root.'/storage/.source-candidate-finalized')
                    ||is_link($root.'/storage/.source-candidate-finalized')){
                    SourceUpdateMaintenance::end($root,$journalCoordination,$journalToken);
                }
            }
        }finally{SourceOperationLease::release($root,$journalCoordination,$journalToken);}

        try{
            DisposableMigrationRehearsal::rehearse(
                $root,$pdo,'WRONG_CONFIRMATION',$oldZip,$oldManifest,$signedOld,
                $newZip,$newManifest,$signedNew,$publicKey
            );
            throw new RuntimeException('Disposable migration rehearsal accepted a wrong confirmation.');
        }catch(RuntimeException $e){
            if($e->getMessage()==='Disposable migration rehearsal accepted a wrong confirmation.')throw $e;
        }
        $rehearsalDatabase=$pdo->query('SELECT DATABASE()')->fetchColumn();
        if(!is_string($rehearsalDatabase)||$rehearsalDatabase===''){
            throw new RuntimeException('Disposable rehearsal connection has no selected database.');
        }
        $rehearsalContender=new PDO(
            "mysql:host={$host};port={$port};dbname={$rehearsalDatabase};charset=utf8mb4",$user,$pass,
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
        );
        $rehearsalBusy=\AdultCore\Database\ProvisioningLock::acquire($rehearsalContender);
        try{
            try{
                DisposableMigrationRehearsal::rehearse(
                    $root,$pdo,(string)getenv('AC_TEST_DB_CONFIRM'),$oldZip,$oldManifest,$signedOld,
                    $newZip,$newManifest,$signedNew,$publicKey
                );
                throw new RuntimeException('Disposable migration rehearsal ignored database lock contention.');
            }catch(RuntimeException $e){
                if($e->getMessage()==='Disposable migration rehearsal ignored database lock contention.')throw $e;
            }
            $rehearsalBusy->assertHeld();
        }finally{
            $rehearsalBusy->release();
            $rehearsalContender=null;
        }
        $rehearsal=DisposableMigrationRehearsal::rehearse(
            $root,$pdo,(string)getenv('AC_TEST_DB_CONFIRM'),$oldZip,$oldManifest,$signedOld,
            $newZip,$newManifest,$signedNew,$publicKey
        );
        if($rehearsal['migration_ids']!==['planned_next_id']
            ||$rehearsal['signed_release_plan_authenticated']!==true
            ||$rehearsal['installed_baseline_ledger_verified']!==true
            ||$rehearsal['authenticated_candidate_sources_loaded']!==true
            ||$rehearsal['candidate_source_stage_verified_before_and_after']!==true
            ||$rehearsal['forward_methods_executed']!==1
            ||$rehearsal['forward_verification_methods_executed']!==1
            ||$rehearsal['rollback_methods_executed']!==1
            ||$rehearsal['rollback_verification_methods_executed']!==1
            ||$rehearsal['exact_database_state_restored']!==true
            ||$rehearsal['baseline_database_state_sha256']!==$rehearsal['restored_database_state_sha256']
            ||$rehearsal['baseline_database_state_sha256']===$rehearsal['forward_database_state_sha256']
            ||$rehearsal['baseline_database_state_sha256']===$rehearsal['interrupted_forward_database_state_sha256']
            ||$rehearsal['baseline_database_state_sha256']!==$rehearsal['post_interruption_restored_state_sha256']
            ||$rehearsal['worker_process_interruption_recovery_verified']!==true
            ||$rehearsal['fresh_forward_verification_worker_after_interruption']!==true
            ||$rehearsal['rollback_worker_process_interruption_recovery_verified']!==true
            ||$rehearsal['fresh_rollback_verification_worker_after_interruption']!==true
            ||$rehearsal['disposable_migrations_executed']!==true
            ||$rehearsal['candidate_dependency_process_isolated']!==true
            ||$rehearsal['candidate_linux_execution_profile_verified']!==true
            ||$rehearsal['candidate_non_root_execution_verified']!==true
            ||$rehearsal['candidate_no_new_privileges_verified']!==true
            ||$rehearsal['candidate_linux_active_capability_sets_empty']!==true
            ||$rehearsal['candidate_linux_bounding_set_eliminated']!==false
            ||$rehearsal['candidate_process_and_file_write_primitives_disabled']!==true
            ||$rehearsal['candidate_url_wrappers_disabled']!==true
            ||$rehearsal['candidate_filesystem_scope_restricted_to_signed_stage']!==true
            ||$rehearsal['candidate_source_stage_read_only']!==true
            ||$rehearsal['candidate_os_sandbox_verified']!==false
            ||$rehearsal['power_loss_recovery_verified']!==false
            ||$rehearsal['crash_recovery_verified']!==false
            ||$rehearsal['independent_database_writers_quiesced']!==false
            ||$rehearsal['source_activation_authorized']!==false
            ||$rehearsal['production_ready']!==false
            ||(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_signed_migration_rehearsal_fixture'")
                ->fetchColumn()!==0
            ||(int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations
                WHERE version='planned_next_id'")->fetchColumn()!==0
            ||class_exists('AdultCore\\Fixture\\PlannedNextMigration',false)
            ||class_exists('AdultCore\\Fixture\\PlannedMigrationDependency',false)){
            throw new RuntimeException('Authenticated disposable migration rehearsal evidence is invalid.');
        }
        // A candidate-only migration appearing in the live ledger before
        // source transition must never be accepted as a clean baseline.
        $pdo->prepare('INSERT INTO ac_schema_migrations (version,applied_at) VALUES (?,UTC_TIMESTAMP())')
            ->execute(['planned_next_id']);
        try{
            try{
                SignedCandidateDbContract::inspectInstalled(
                    $root,$pdo,$oldZip,$oldManifest,$signedOld,
                    $newZip,$newManifest,$signedNew,$publicKey);
                throw new RuntimeException('Pre-applied candidate-only migration was accepted.');
            }catch(RuntimeException $e){
                if($e->getMessage()==='Pre-applied candidate-only migration was accepted.')throw $e;
            }
        }finally{
            $pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?')
                ->execute(['planned_next_id']);
        }
        if(SignedCandidateDbContract::inspectInstalled(
            $root,$pdo,$oldZip,$oldManifest,$signedOld,
            $newZip,$newManifest,$signedNew,$publicKey
        )['candidate_only_migrations_absent']!==true){
            throw new RuntimeException('Clean candidate migration ledger cannot recover after negative test.');
        }
        $pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?')
            ->execute(['missing_base_id']);
        if(InstalledMigrationLedger::inspect($root,$pdo)['migration_ledger_sha256']!==$migrationDigest){
            throw new RuntimeException('Disposable signed DB policy audit did not restore original ledger.');
        }
    }finally{
        // Clean only synthetic source and private stage entries owned by this test.
        if(is_file($root.'/VERSION'))unlink($root.'/VERSION');
        $removeSignedFixture=static function(string $path)use(&$removeSignedFixture):void{
            if(is_link($path)||is_file($path)){@chmod($path,0600);unlink($path);return;}
            if(!is_dir($path))return;
            @chmod($path,0700);
            foreach(scandir($path)?:[] as $item){
                if($item!=='.'&&$item!=='..')$removeSignedFixture($path.'/'.$item);
            }
            rmdir($path);
        };
        // Candidate rehearsal may stage any registry-declared migration source,
        // including newly appended files. This temporary install root owns the
        // complete synthetic src tree, so remove it recursively instead of
        // maintaining a stale per-migration cleanup list.
        $removeSignedFixture($root.'/src');
        $removeSignedFixture($signedDbTmp);
    }

    // Upgrade the original installation in place, preserving real MySQL content,
    // themes, members and moderation history, with fault-injected rollback first.
    $proKey='PRO-YEAR-2026-TEST';
    $proCalls=0;
    $proClient=new \AdultCore\Licensing\CajunWebClient(
        static function(string $request)use($proKey, &$proCalls):array{
            ++$proCalls;
            $payload=json_decode($request,true,8,JSON_THROW_ON_ERROR);
            $allowed=($payload['license_key']??null)===$proKey
                &&($payload['domain']??null)==='127.0.0.1'
                &&($payload['product_id']??null)===\AdultCore\Licensing\CajunWebClient::SKU_PRO_YEAR;
            return ['status'=>200,'body'=>json_encode(['authorized'=>$allowed],JSON_THROW_ON_ERROR)];
        }
    );
    // The real CI host is intentionally Lite-only; this injected capability
    // list represents a verified Pro host strictly for this disposable test.
    $capabilities=(new \AdultCore\Edition\EditionSelector($root.'/config/editions'))
        ->manifest('pro')['required_capabilities'];
    $capabilityProbe=static fn():array=>$capabilities;
    $normalUpgrade=new \AdultCore\Licensing\EditionUpgrade($root,$proClient,$capabilityProbe);
    $priorUpgradeState=file_get_contents($root.'/storage/install-state.json');
    chmod($root.'/storage',0755);
    try {
        if(!in_array('pro_private_storage_permissions',$normalUpgrade->prerequisites(),true))
            throw new RuntimeException('Unsafe Pro upgrade storage prerequisite missing.');
        try {
            $normalUpgrade->upgrade($proKey,'127.0.0.1');
            throw new RuntimeException('Unsafe storage allowed Pro upgrade.');
        } catch (RuntimeException $error) {
            if(!str_contains($error->getMessage(),'pro_private_storage_permissions'))throw $error;
        }
        if($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='lite'
            ||file_get_contents($root.'/storage/install-state.json')!==$priorUpgradeState
            ||file_exists($root.'/storage/.edition-upgrade-pending')
            ||file_exists($root.'/storage/.edition-upgrade-backup'))
            throw new RuntimeException('Refused unsafe-storage upgrade altered installed state.');
    } finally {
        chmod($root.'/storage',0700);
        clearstatcache(true,$root.'/storage');
    }

    $editionCache=$root.'/storage/license-cache.json';
    $editionCacheAlias=$root.'/storage/edition-cache-alias';
    $priorUpgradeCache=file_get_contents($editionCache);
    if (!link($editionCache,$editionCacheAlias)) throw new RuntimeException('Could not create disposable upgrade cache alias.');
    $callsBeforeUnsafeUpgrade=$proCalls;
    try {
        try {
            $normalUpgrade->upgrade($proKey,'127.0.0.1');
            throw new RuntimeException('Unsafe private cache allowed a Pro upgrade.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(),'Secure configuration target unavailable')) throw $error;
        }
        if ($proCalls!==$callsBeforeUnsafeUpgrade
            || $pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='lite'
            || file_get_contents($editionCache)!==$priorUpgradeCache
            || file_get_contents($root.'/storage/install-state.json')!==$priorUpgradeState
            || file_exists($root.'/storage/.edition-upgrade-pending')
            || file_exists($root.'/storage/.edition-upgrade-backup')) {
            throw new RuntimeException('Unsafe edition destination preflight contacted the issuer or modified the installation.');
        }
    } finally {
        unlink($editionCacheAlias);
    }

    $beforeCount=(int)$pdo->query('SELECT COUNT(*) FROM ac_users')->fetchColumn();
    $beforeTitle=(string)$pdo->query("SELECT title FROM ac_pages WHERE slug='about'")->fetchColumn();
    $beforeTheme=(string)$pdo->query('SELECT theme_key FROM ac_design_settings WHERE id=1')->fetchColumn();
    $beforeContent=(int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn();
    $beforeInstalledAt=json_decode((string)file_get_contents($root.'/storage/install-state.json'),true)['installed_at'];
    try { $normalUpgrade->preflight('ABCD-EF12-3456-7890','127.0.0.1');
        throw new RuntimeException('Lite key was accepted for Pro upgrade.');
    } catch (RuntimeException $e) { if ($e->getMessage()==='Lite key was accepted for Pro upgrade.') throw $e; }
    try { $normalUpgrade->preflight($proKey,'other.example');
        throw new RuntimeException('Cross-domain Pro upgrade was accepted.');
    } catch (RuntimeException $e) { if ($e->getMessage()==='Cross-domain Pro upgrade was accepted.') throw $e; }
    $dbBusy=\AdultCore\Database\ProvisioningLock::acquire($pdo);
    $beforeBusyState=file_get_contents($root.'/storage/install-state.json');
    try{
        try{
            $normalUpgrade->upgrade($proKey,'127.0.0.1');
            throw new RuntimeException('Competing database maintenance allowed an edition upgrade.');
        }catch(RuntimeException $error){
            if(!str_contains($error->getMessage(),'Another database provisioning operation'))throw $error;
        }
        if($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='lite'
            ||file_get_contents($root.'/storage/install-state.json')!==$beforeBusyState
            ||file_exists($root.'/storage/.edition-upgrade-pending')
            ||file_exists($root.'/storage/.edition-upgrade-backup')){
            throw new RuntimeException('Refused concurrent edition upgrade altered private or database state.');
        }
        $dbBusy->assertHeld();
    }finally{$dbBusy->release();}
    $noAgent=new \AdultCore\Licensing\EditionUpgrade($root,$proClient,static fn():array=>['php_83']);
    try {$noAgent->upgrade($proKey,'127.0.0.1');
        throw new RuntimeException('Pro upgrade allowed on Lite-only host.');
    } catch (RuntimeException $e) { if ($e->getMessage()==='Pro upgrade allowed on Lite-only host.') throw $e; }
    $fault=new \AdultCore\Licensing\EditionUpgrade($root,$proClient,$capabilityProbe,
        static function():void{throw new RuntimeException('Synthetic interruption after committed edition change.');});
    try { $fault->upgrade($proKey,'127.0.0.1');
        throw new RuntimeException('Injected Pro upgrade failure was ignored.');
    } catch (RuntimeException $e) { if ($e->getMessage()==='Injected Pro upgrade failure was ignored.') throw $e; }
    if ($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='lite'
        || (new \AdultCore\Licensing\LicenseManager($root))->config()['edition']!=='lite'
        || (new InstallationGate($root))->status()!==InstallationGate::READY
        || is_dir($root.'/storage/.edition-upgrade-backup')
        || is_file($root.'/storage/.edition-upgrade-pending')) {
        throw new RuntimeException('Failed Pro upgrade did not atomically recover Lite metadata and gate.');
    }
    // Exit a real upgrade process after DB commit, before private state publication.
    $interruptEdition = <<<'PHP'
require $argv[1];
$root = $argv[2];
$mode = $argv[3];
$proKey = 'PRO-YEAR-2026-TEST';
$client = new \AdultCore\Licensing\CajunWebClient(static function (string $request) use ($proKey, $mode): array {
    if ($mode === 'no-sync') exit(77);
    $payload = json_decode($request, true, 8, JSON_THROW_ON_ERROR);
    $allowed = $payload['license_key'] === $proKey
        && $payload['domain'] === '127.0.0.1'
        && $payload['product_id'] === \AdultCore\Licensing\CajunWebClient::SKU_PRO_YEAR;
    return ['status'=>200, 'body'=>json_encode(['authorized'=>$allowed], JSON_THROW_ON_ERROR)];
});
$capabilityProbe = static fn(): array => (new \AdultCore\Edition\EditionSelector($root.'/config/editions'))
    ->manifest('pro')['required_capabilities'];
$upgrade = new \AdultCore\Licensing\EditionUpgrade($root, $client, $capabilityProbe,
    static function (): never { exit(79); });
try {
    $upgrade->upgrade($proKey, '127.0.0.1');
} catch (RuntimeException $error) {
    if ($mode === 'no-sync' && $error->getMessage() === 'Native filesystem synchronization is unavailable.') exit(78);
    throw $error;
}
exit(80);
PHP;
    $runEditionWorker = static function (string $mode, array $options = []) use ($interruptEdition,$root): int {
        $worker = proc_open([PHP_BINARY,...$options,'-r',$interruptEdition,'--',
            dirname(__DIR__).'/src/Support/Autoload.php',$root,$mode],
            [0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);
        if (!is_resource($worker)) throw new RuntimeException('Could not start disposable edition upgrade worker.');
        fclose($pipes[0]);
        return proc_close($worker);
    };
    if ($runEditionWorker('no-sync',['-d','disable_functions=fsync'])!==78
        || $pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='lite'
        || (new InstallationGate($root))->status()!==InstallationGate::READY
        || file_exists($root.'/storage/.edition-upgrade-pending')) {
        throw new RuntimeException('Unavailable synchronization contacted the issuer or changed the installation.');
    }
    if ($runEditionWorker('interrupt')!==79
        || $pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='pro'
        || (new InstallationGate($root))->status()!==InstallationGate::EDITION_UPGRADE_PENDING
        || file_exists($root.'/storage/.edition-upgrade-backup')) {
        throw new RuntimeException('Interrupted upgrade did not retain an integrated recovery snapshot and gate.');
    }
    $pendingEdition=$root.'/storage/.edition-upgrade-pending';
    $beforeRollbackMarker=file_get_contents($pendingEdition);
    $beforeRollbackConfig=file_get_contents($root.'/config/license.php');
    $beforeRollbackState=file_get_contents($root.'/storage/install-state.json');
    $invalidSnapshot = json_decode($beforeRollbackMarker,true,8,JSON_THROW_ON_ERROR);
    $invalidSnapshot['mac'][0] = $invalidSnapshot['mac'][0] === '0' ? '1' : '0';
    $invalidBytes = json_encode($invalidSnapshot,JSON_THROW_ON_ERROR);
    \AdultCore\Installer\AtomicFile::replace($pendingEdition,$invalidBytes);
    try {
        try {
            $normalUpgrade->rollback();
            throw new RuntimeException('A corrupt authenticated edition snapshot was accepted.');
        } catch (RuntimeException $error) {
            if ($error->getMessage()!=='Edition recovery snapshot failed authentication.') throw $error;
        }
        if ($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='pro'
            || file_get_contents($pendingEdition)!==$invalidBytes
            || file_get_contents($root.'/config/license.php')!==$beforeRollbackConfig
            || file_get_contents($root.'/storage/install-state.json')!==$beforeRollbackState) {
            throw new RuntimeException('Refused edition journal authentication changed SQL or private state.');
        }
    } finally {
        \AdultCore\Installer\AtomicFile::replace($pendingEdition,$beforeRollbackMarker);
    }
    $assertEditionRecoveryUnchanged=static function()use(
        $pdo,$root,$pendingEdition,$beforeRollbackMarker,$beforeRollbackConfig,$beforeRollbackState
    ):void {
        if($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='pro'
            ||file_get_contents($pendingEdition)!==$beforeRollbackMarker
            ||file_get_contents($root.'/config/license.php')!==$beforeRollbackConfig
            ||file_get_contents($root.'/storage/install-state.json')!==$beforeRollbackState){
            throw new RuntimeException('Refused console edition recovery changed SQL or private state.');
        }
    };
    $rejectEditionRecovery=static function()use($normalUpgrade,$assertEditionRecoveryUnchanged):void{
        try{
            $normalUpgrade->rollback();
            throw new RuntimeException('Conflicting console edition recovery was accepted.');
        }catch(RuntimeException $error){
            if($error->getMessage()==='Conflicting console edition recovery was accepted.')throw $error;
        }
        $assertEditionRecoveryUnchanged();
    };
    $reader=SourceHttpRequestLock::enter($root);
    try{$rejectEditionRecovery();}finally{fclose($reader);}
    $operator=SourceHttpRequestLock::exclusive($root);
    try{$rejectEditionRecovery();}finally{fclose($operator);}
    foreach(['.license-update-pending','.backup-restore-pending',
        '.backup-maintenance','.source-update-maintenance','.source-transition-journal',
        '.source-migration-journal','.source-migration-worker-request',
        '.source-candidate-finalized'] as $otherMarker){
        $other=$root.'/storage/'.$otherMarker;
        \AdultCore\Installer\AtomicFile::write($other,'disposable overlapping recovery');
        try{$rejectEditionRecovery();}finally{unlink($other);}
    }
    $dbBusy=\AdultCore\Database\ProvisioningLock::acquire($pdo);
    try{$rejectEditionRecovery();$dbBusy->assertHeld();}finally{$dbBusy->release();}
    if (!link($editionCache,$editionCacheAlias)) throw new RuntimeException('Could not create disposable recovery cache alias.');
    try {
        $rejectEditionRecovery();
        if (file_get_contents($editionCache)!==$priorUpgradeCache) {
            throw new RuntimeException('Refused recovery changed the previous edition cache.');
        }
    } finally {
        unlink($editionCacheAlias);
    }
    // Recovery recreates a missing private file from the authenticated snapshot.
    if (!unlink($root.'/storage/install-state.json')) throw new RuntimeException('Could not prepare missing edition state fixture.');
    $normalUpgrade->rollback();
    if ((new InstallationGate($root))->status()!==InstallationGate::READY
        || $pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='lite'
        || (new \AdultCore\Licensing\LicenseManager($root))->config()['edition']!=='lite'
        || file_get_contents($editionCache)!==$priorUpgradeCache
        || file_get_contents($root.'/storage/install-state.json')!==$beforeRollbackState) {
        throw new RuntimeException('CLI recovery failed to restore Lite after a simulated hard crash.');
    }
    // The previous release stored a fixed sentinel and a separate signed backup.
    $legacyBackup = $root.'/storage/.edition-upgrade-backup';
    if (!mkdir($legacyBackup,0700)) throw new RuntimeException('Could not create disposable legacy upgrade backup.');
    $legacyFiles = [
        'license.php' => $root.'/config/license.php',
        'license-cache.json' => $editionCache,
        'install-state.json' => $root.'/storage/install-state.json',
    ];
    $legacyHashes = [];
    foreach ($legacyFiles as $name => $path) {
        $data = file_get_contents($path);
        \AdultCore\Installer\AtomicFile::write($legacyBackup.'/'.$name,$data);
        $legacyHashes[$name] = hash('sha256',$data);
    }
    $legacyManifest = json_encode(['edition'=>'lite','hashes'=>$legacyHashes],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $appKey = require $root.'/config/app-key.php';
    \AdultCore\Installer\AtomicFile::write($legacyBackup.'/manifest.json',json_encode([
        'data'=>$legacyManifest,'mac'=>hash_hmac('sha256',$legacyManifest,hex2bin($appKey)),
    ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    \AdultCore\Installer\AtomicFile::write($pendingEdition,"Upgrade in progress; do not remove this file manually.\n");
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1 AND edition='lite'");
    $normalUpgrade->rollback();
    if ($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='lite'
        || (new InstallationGate($root))->status()!==InstallationGate::READY
        || file_exists($legacyBackup) || file_exists($pendingEdition)) {
        throw new RuntimeException('The previous edition recovery format did not restore Lite.');
    }
    foreach ($legacyFiles as $name => $path) {
        if (hash_file('sha256',$path)!==$legacyHashes[$name]) {
            throw new RuntimeException('Legacy edition recovery altered a private original.');
        }
    }
    $normalUpgrade->upgrade($proKey,'127.0.0.1');
    $newLicense=(new \AdultCore\Licensing\LicenseManager($root))->config();
    if ($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='pro'
        || ($newLicense['edition']??null)!=='pro'
        || ($newLicense['term']??null)!=='year'
        || (new InstallationGate($root))->status()!==InstallationGate::READY
        || is_file($root.'/storage/.edition-upgrade-pending')
        || is_dir($root.'/storage/.edition-upgrade-backup')) {
        throw new RuntimeException('Pro upgrade did not persist and verify complete edition transition.');
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM ac_users')->fetchColumn()!==$beforeCount
        || (string)$pdo->query("SELECT title FROM ac_pages WHERE slug='about'")->fetchColumn()!==$beforeTitle
        || (string)$pdo->query('SELECT theme_key FROM ac_design_settings WHERE id=1')->fetchColumn()!==$beforeTheme
        || (int)$pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn()!==$beforeContent
        || json_decode((string)file_get_contents($root.'/storage/install-state.json'),true)['installed_at']!==$beforeInstalledAt) {
        throw new RuntimeException('Pro upgrade modified existing content, members, theme or install timestamp.');
    }
    try { $normalUpgrade->upgrade($proKey,'127.0.0.1');
        throw new RuntimeException('Second upgrade wrongly accepted on installed Pro edition.');
    } catch (RuntimeException $e) { if ($e->getMessage()==='Second upgrade wrongly accepted on installed Pro edition.') throw $e; }
    // A member can rotate their own credentials without changing account
    // status, membership entitlements, identity evidence or site licensing.
    $rotation=new \AdultCore\Member\MemberPasswordChange($pdo);
    $rotatingId=$accounts->register('rotation@example.test','long-original-rotation-password');
    $oldGeneration=(new PasswordRecovery($pdo))->generation($rotatingId);
    foreach ([
        static fn()=> $rotation->change($rotatingId,'bad-current-password',
            'new-rotation-password','new-rotation-password'),
        static fn()=> $rotation->change($rotatingId,'long-original-rotation-password',
            'new-rotation-password','wrong-confirmation'),
        static fn()=> $rotation->change((int)$valid['id'],'super-secret-example-password',
            'new-rotation-password','new-rotation-password'),
    ] as $invalidRotation) {
        try {
            $invalidRotation();
            throw new RuntimeException('Unsafe member credential update was accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Unsafe member credential update was accepted.') throw $e;
        }
    }
    $rotation->change($rotatingId,'long-original-rotation-password',
        'new-rotation-password','new-rotation-password');
    if ($accounts->verify('rotation@example.test','long-original-rotation-password')!==null
        || $accounts->verify('rotation@example.test','new-rotation-password')===null
        || (new PasswordRecovery($pdo))->generation($rotatingId)!==$oldGeneration+1
        || $accounts->byId($rotatingId)['status']!=='pending') {
        throw new RuntimeException('Member password change failed to revoke old credentials/sessions.');
    }
    $devices=new \AdultCore\Member\MemberSessionRevocation($pdo);
    $beforeAllDevices=(new PasswordRecovery($pdo))->generation($rotatingId);
    foreach ([
        static fn()=> $devices->revokeAll($rotatingId,$beforeAllDevices,'wrong-password'),
        static fn()=> $devices->revokeAll((int)$valid['id'],0,
            'super-secret-example-password'),
        static fn()=> $devices->revokeAll($rotatingId,$beforeAllDevices+1,
            'new-rotation-password'),
    ] as $deniedDeviceRevoke) {
        try {
            $deniedDeviceRevoke();
            throw new RuntimeException('Unsafe member device revocation accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()==='Unsafe member device revocation accepted.') throw $e;
        }
    }
    if ((new PasswordRecovery($pdo))->generation($rotatingId)!==$beforeAllDevices) {
        throw new RuntimeException('Denied device revocation changed current member sessions.');
    }
    $devices->revokeAll($rotatingId,$beforeAllDevices,'new-rotation-password');
    if ((new PasswordRecovery($pdo))->generation($rotatingId)!==$beforeAllDevices+1
        || $accounts->verify('rotation@example.test','new-rotation-password')===null
        || $accounts->byId($rotatingId)['status']!=='pending') {
        throw new RuntimeException('Member device revocation changed credentials or failed session invalidation.');
    }
    try {
        $devices->revokeAll($rotatingId,$beforeAllDevices,'new-rotation-password');
        throw new RuntimeException('Previously authorized device session could revoke again.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Previously authorized device session could revoke again.') throw $e;
    }
    try {
        $rotation->change($rotatingId,'new-rotation-password',
            'new-rotation-password','new-rotation-password');
        throw new RuntimeException('Unchanged member password rotation accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='Unchanged member password rotation accepted.') throw $e;
    }
    $work=(new \AdultCore\Support\OwnerWorkSummary($pdo))->read();
    $expectedWork=[
        'pending_members'=>(int)$pdo->query("SELECT COUNT(*) FROM ac_users WHERE role='member' AND status='pending'")->fetchColumn(),
        'draft_pages'=>(int)$pdo->query("SELECT COUNT(*) FROM ac_pages WHERE status='draft'")->fetchColumn(),
        'open_reports'=>(int)$pdo->query("SELECT COUNT(*) FROM ac_content_reports WHERE status='open'")->fetchColumn(),
        'submitted_plans'=>(int)$pdo->query("SELECT COUNT(*) FROM ac_creator_drafts WHERE status='submitted'")->fetchColumn(),
    ];
    if ($work!==$expectedWork) {
        throw new RuntimeException('Owner local work summary did not reflect actual private DB counts.');
    }
    echo "Passed real MySQL installation, administrator login/role revocation, signed marker, cleanup and Lite-to-Pro upgrade/rollback tests.\n";
} finally {
    // Only touch tables created by this test. The database is explicitly disposable.
    $pdo->exec('DROP TABLE IF EXISTS ac_design_image_retirements');
    $pdo->exec('DROP TABLE IF EXISTS ac_page_seo');
    $pdo->exec('DROP TABLE IF EXISTS ac_public_catalogs');
    $pdo->exec('DROP TABLE IF EXISTS ac_public_teasers');
    $pdo->exec('DROP TABLE IF EXISTS ac_public_membership');
    $pdo->exec('DROP TABLE IF EXISTS ac_content_schedules');
    $pdo->exec('DROP TABLE IF EXISTS ac_theme_customization_history');
    $pdo->exec('DROP TABLE IF EXISTS ac_theme_customizations');
    $pdo->exec('DROP TABLE IF EXISTS ac_member_notification_preferences');
    $pdo->exec('DROP TABLE IF EXISTS ac_member_content_events');
    $pdo->exec('DROP TABLE IF EXISTS ac_member_viewing_history');
    $pdo->exec('DROP TABLE IF EXISTS ac_member_viewing_preferences');
    $pdo->exec('DROP TABLE IF EXISTS ac_visual_navigation_history');
    foreach (['ac_member_collection_items','ac_member_collections','ac_member_favorites','ac_staff_password_resets','ac_cancellation_dispatch','ac_subscription_cancellation_requests','ac_billing_subscription_periods','ac_billing_subscriptions','ac_purchase_intents','ac_payment_identities','ac_billing_events','ac_global_colors','ac_global_text_styles','ac_visual_page_templates','ac_visual_navigation','ac_global_visual_history','ac_global_visual_layouts','ac_visual_layout_history','ac_visual_sections','ac_page_visual_layouts','ac_visual_layout_drafts','ac_member_profiles','ac_member_status_actions','ac_page_history','ac_creator_gallery_items','ac_creator_gallery_revisions','ac_creator_evidence_holds','ac_creator_video_registrations','ac_creator_video_reviews','ac_creator_video_scan_receipts','ac_creator_video_job_attempts','ac_creator_video_jobs','ac_creator_video_inputs','ac_media_scan_receipts','ac_creator_takedown_appeals','ac_creator_takedown_notices','ac_creator_takedown_cases','ac_creator_content','ac_creator_feedback_history','ac_creator_draft_events','ac_creator_actions','ac_creator_drafts','ac_creator_profiles','ac_staff_actions','ac_admin_mfa','ac_design_settings','ac_design_assets','ac_performer_consent_scopes','ac_verification_receipts', 'ac_moderation_actions', 'ac_media', 'ac_content_reports', 'ac_performer_records', 'ac_memberships', 'ac_content', 'ac_membership_tiers', 'ac_age_verifications', 'ac_member_password_resets', 'ac_member_email_confirmations', 'ac_pages', 'ac_installations', 'ac_settings', 'ac_users', 'ac_schema_migrations'] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS {$table}");
    }
    foreach (['lite','pro'] as $ed) @unlink($root.'/config/editions/'.$ed.'.json');
    @rmdir($root.'/config/editions');
    if (isset($scanPath) && is_string($scanPath)) @unlink($scanPath);
    if (isset($privateDir) && is_string($privateDir)) @rmdir($privateDir);
    if (isset($videoWork) && is_string($videoWork) && is_dir($videoWork)) {
        foreach (glob($videoWork.'/*') ?: [] as $videoFile) {
            if (is_file($videoFile) && !is_link($videoFile)) @unlink($videoFile);
        }
        @rmdir($videoWork);
    }
    foreach (['index.php','router.php','.htaccess'] as $webFile) {
        @unlink($root . '/public/' . $webFile);
    }
    @rmdir($root.'/public');
    foreach (['storage', 'config'] as $directory) {
        foreach (glob($root . '/' . $directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($root . '/' . $directory . '/.*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root . '/' . $directory);
    }
    if (is_dir($root . '/install')) {
        rmdir($root . '/install');
    }
    rmdir($root);
}
