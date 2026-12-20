<?php

declare(strict_types=1);

/** Dedicated test-only disposable DB setup/teardown for real HTTP admin tests. */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Design\DesignImageRetirement;
use AdultCore\Installer\AtomicFile;
use AdultCore\Installer\InstallService;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Licensing\LicenseState;
use AdultCore\Member\EmailConfirmations;
use AdultCore\Member\MemberNotifications;
use AdultCore\Member\PasswordRecovery;
use AdultCore\Verification\PerformerConsentScope;
use AdultCore\Verification\VerificationRegistry;

if (getenv('AC_TEST_DB_CONFIRM') !== 'YES_THIS_IS_A_DISPOSABLE_DATABASE') {
    fwrite(STDERR, "Refusing fixture: explicit disposable database confirmation is required.\n");
    exit(2);
}
$action = $argv[1] ?? '';
if (!in_array($action, ['setup', 'setup-pro', 'cleanup', 'issue-email', 'issue-recovery',
    'stage-gallery', 'stage-notification', 'stage-library-pagination', 'clear-library-pagination', 'replace-gallery-bytes', 'restore-gallery-bytes', 'stage-lite-hls',
    'revoke-gallery', 'draft-media-id', 'suspend-owner', 'reactivate-owner', 'seed-moderator',
    'seed-pages', 'seed-members', 'seed-content-queue', 'seed-reports', 'seed-performers',
    'age-license-cache', 'seed-images', 'seed-design-recovery', 'seed-audit', 'seed-page-history', 'seed-member-safety-audit',
    'billing-fixture-ids','billing-state','viewing-history-state','make-content-schedule-due',
    'set-design-public-ok','seed-public-membership','set-public-membership-active',
    'public-membership-state','public-teaser-state','public-catalog-state'], true)) {
    throw new RuntimeException('Expected setup or cleanup action.');
}
if ($action === 'age-license-cache') {
    $root = dirname(__DIR__);
    $saved = (new LicenseManager($root))->config();
    $appKey = require $root . '/config/app-key.php';
    if ($saved === null || !is_string($appKey)) {
        throw new RuntimeException('Disposable installed license required.');
    }
    $checkedAt = time() - LicenseManager::REFRESH_SECONDS - 60;
    $receipt = LicenseState::encode($saved['license_key'], $saved['domain'], $appKey,
        'valid', $checkedAt, $checkedAt, $saved['sku']);
    if (file_put_contents($root . '/storage/license-cache.json', $receipt) !== strlen($receipt)) {
        throw new RuntimeException('Could not age disposable license receipt.');
    }
    exit;
}
$host = getenv('AC_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('AC_TEST_DB_PORT') ?: 3306);
$name = getenv('AC_TEST_DB_NAME');
$user = getenv('AC_TEST_DB_USER');
$pass = getenv('AC_TEST_DB_PASSWORD');
if (!is_string($name) || !is_string($user) || !is_string($pass)
    || !preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $name)) {
    throw new RuntimeException('Missing or unsafe disposable test database configuration.');
}
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($action === 'public-catalog-state') {
    $section=$argv[2]??'';
    if(!in_array($section,\AdultCore\Website\PublicCatalogs::SECTIONS,true)
        ||!\AdultCore\Website\PublicCatalogSchema::installed($pdo)
        ||!\AdultCore\Website\PageSeoSchema::installed($pdo)){
        throw new RuntimeException('Disposable public catalog state is unavailable.');
    }
    $q=$pdo->prepare('SELECT revision,draft_json,published_revision,published_json,updated_at,published_at FROM ac_public_catalogs WHERE section_key=?');
    $q->execute([$section]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row))throw new RuntimeException('Disposable public catalog record is unavailable.');
    echo json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;
}
if ($action === 'public-teaser-state') {
    $section=$argv[2]??'';
    if(!in_array($section,\AdultCore\Website\PublicTeasers::SECTIONS,true)
        ||!\AdultCore\Website\PublicTeaserSchema::installed($pdo)){
        throw new RuntimeException('Disposable public teaser state is unavailable.');
    }
    $q=$pdo->prepare('SELECT revision,draft_json,published_revision,published_json,updated_at,published_at FROM ac_public_teasers WHERE section_key=?');
    $q->execute([$section]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row))throw new RuntimeException('Disposable public teaser record is unavailable.');
    echo json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;
}
if ($action === 'public-membership-state') {
    if (!\AdultCore\Membership\PublicMembershipSchema::installed($pdo)) {
        throw new RuntimeException('Disposable public membership schema is unavailable.');
    }
    $row=$pdo->query('SELECT revision,draft_json,published_revision,published_json,updated_at,published_at FROM ac_public_membership WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row))throw new RuntimeException('Disposable public membership record is unavailable.');
    echo json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;
}
if ($action === 'seed-public-membership') {
    if (!\AdultCore\Membership\PublicMembershipSchema::installed($pdo)) {
        throw new RuntimeException('Disposable public membership schema is unavailable.');
    }
    $insert=$pdo->prepare('INSERT INTO ac_membership_tiers(name,is_active) VALUES (?,?)');
    $ids=[];
    foreach([['Founders <Circle>',1],['Night Pass',1],['Private Draft 999',0]] as [$label,$active]){
        $insert->execute([$label,$active]);$ids[$label]=(int)$pdo->lastInsertId();
    }
    echo json_encode($ids,JSON_THROW_ON_ERROR);exit;
}
if ($action === 'set-public-membership-active') {
    $id=$argv[2]??null;$value=$argv[3]??null;
    if(!is_string($id)||preg_match('/^[1-9][0-9]{0,17}$/D',$id)!==1
        ||!is_string($value)||!in_array($value,['0','1'],true)){
        throw new RuntimeException('Disposable public membership state is invalid.');
    }
    $q=$pdo->prepare("UPDATE ac_membership_tiers SET is_active=? WHERE id=? AND name IN ('Founders <Circle>','Night Pass')");
    $q->execute([(int)$value,(int)$id]);
    if($q->rowCount()!==1)throw new RuntimeException('Disposable public membership tier unavailable.');
    echo 'Disposable public membership eligibility updated.';exit;
}
if ($action === 'set-design-public-ok') {
    $id=$argv[2]??null;$value=$argv[3]??null;
    if (!is_string($id)||preg_match('/^[1-9][0-9]{0,17}$/D',$id)!==1
        ||!is_string($value)||!in_array($value,['0','1'],true)) {
        throw new RuntimeException('Disposable design publication fixture is invalid.');
    }
    $q=$pdo->prepare('UPDATE ac_design_assets SET public_ok=? WHERE id=?');
    $q->execute([(int)$value,(int)$id]);
    $verify=$pdo->prepare('SELECT public_ok FROM ac_design_assets WHERE id=?');$verify->execute([(int)$id]);
    if ((string)$verify->fetchColumn()!==$value) throw new RuntimeException('Disposable design asset unavailable.');
    echo 'Disposable design publication state updated.';exit;
}
if($action==='make-content-schedule-due'){
    $q=$pdo->prepare("UPDATE ac_content_schedules s JOIN ac_content c ON c.id=s.content_id
        SET s.scheduled_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)
        WHERE c.title='Bulk moderation 00' AND c.status='draft' AND c.visibility='private' AND s.status='scheduled'");
    $q->execute();if($q->rowCount()!==1)throw new RuntimeException('Disposable scheduled content fixture unavailable.');
    echo 'Disposable content schedule is due.';exit;
}
if ($action === 'viewing-history-state') {
    $userId=(int)$pdo->query("SELECT id FROM ac_users WHERE email='member@test.example' AND role='member' LIMIT 1")->fetchColumn();
    if($userId<1||!\AdultCore\Member\ViewingHistorySchema::installed($pdo))throw new RuntimeException('Viewing history fixture unavailable.');
    $preference=$pdo->prepare('SELECT history_enabled FROM ac_member_viewing_preferences WHERE user_id=?');$preference->execute([$userId]);
    $count=$pdo->prepare('SELECT COUNT(*) FROM ac_member_viewing_history WHERE user_id=?');$count->execute([$userId]);
    echo json_encode(['enabled'=>(int)$preference->fetchColumn()===1,'count'=>(int)$count->fetchColumn()],JSON_THROW_ON_ERROR);
    exit;
}
if ($action === 'billing-fixture-ids') {
    if (!\AdultCore\Billing\BillingSchema::installed($pdo)) {
        throw new RuntimeException('Disposable billing fixture requires installed billing schema.');
    }
    $hash=password_hash('disposable-billing-member-password',PASSWORD_DEFAULT);
    $q=$pdo->prepare("INSERT INTO ac_users(email,password_hash,role,status,created_at)
        VALUES ('billing-member@example.test',?,'member','pending',UTC_TIMESTAMP())");
    $q->execute([$hash]);$member=(int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO ac_content(title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Disposable billing adapter content','draft','private','pending',1,0,UTC_TIMESTAMP())");
    $content=(int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO ac_membership_tiers(name,is_active) VALUES ('Disposable billing adapter tier',0)");
    $tier=(int)$pdo->lastInsertId();
    if($member<1||$content<1||$tier<1)throw new RuntimeException('Disposable billing fixture IDs unavailable.');
    echo json_encode(['member_id'=>$member,'content_id'=>$content,'tier_id'=>$tier],JSON_THROW_ON_ERROR);
    exit;
}
if ($action === 'billing-state') {
    $q=$pdo->prepare('SELECT state FROM ac_purchase_intents WHERE provider=? AND order_ref=?');
    $q->execute(['approved_processor','http-order-1']);$state=$q->fetchColumn();
    $events=(int)$pdo->query("SELECT COUNT(*) FROM ac_billing_events WHERE provider='approved_processor'")->fetchColumn();
    echo json_encode(['state'=>$state===false?null:$state,'events'=>$events],JSON_THROW_ON_ERROR);
    exit;
}
if ($action === 'suspend-owner' || $action === 'reactivate-owner') {
    // Disposable-only admin security regression; never parameterize user IDs.
    $state=$action==='suspend-owner'?'suspended':'active';
    $q=$pdo->prepare("UPDATE ac_users SET status=? WHERE email='owner@example.test' AND role='admin'");
    $q->execute([$state]);
    if ($q->rowCount()!==1) throw new RuntimeException('Disposable administrator fixture not found.');
    echo 'Disposable administrator status updated.';
    exit;
}
if ($action === 'seed-moderator') {
    // Test-only role account, AFTER the additive member/status migration.
    $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_users' AND COLUMN_NAME='status'");
    $q->execute();
    if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Moderator test requires account migration.');
    $q=$pdo->prepare("INSERT INTO ac_users (email,password_hash,role,status,created_at)
        VALUES ('moderator@example.test',?,'moderator','active',UTC_TIMESTAMP())");
    $q->execute([password_hash('strong-example-moderator-password',PASSWORD_DEFAULT)]);
    echo 'Disposable moderator provisioned.';
    exit;
}
if ($action === 'seed-pages') {
    // Strictly disposable test-only site pages; never a production mutation
    // API, and never creates published/unverified membership content.
    foreach ([
        \AdultCore\Website\SiteSchema::VERSION,
        \AdultCore\Website\PageRevisionSchema::VERSION,
        \AdultCore\Website\PageNavigationSchema::VERSION,
        \AdultCore\Website\PageHistorySchema::VERSION,
    ] as $version) {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([$version]);
        if ((int)$q->fetchColumn()!==1) {
            throw new RuntimeException('Bulk page fixture requires complete site setup.');
        }
    }
    $pages=new \AdultCore\Website\PageRepository($pdo);
    for ($i=0;$i<51;$i++) {
        $pages->save(0,sprintf('bulk-fixture-%02d',$i),
            'Bulk fixture page '.sprintf('%02d',$i),'Nonpublic synthetic page list test','draft');
    }
    echo 'Disposable private page fixtures prepared.';
    exit;
}
if ($action === 'seed-members') {
    // Disposable test-only accounts. Never grants age approval, billing,
    // content publication or access. No production mutation route exists.
    $check=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
    $check->execute([\AdultCore\Member\MemberSchema::VERSION]);
    if ((int)$check->fetchColumn()!==1) throw new RuntimeException('Member fixture requires site setup.');
    $q=$pdo->prepare("INSERT INTO ac_users
        (email,password_hash,role,status,created_at)
        VALUES (?,?,'member',?,UTC_TIMESTAMP())");
    $hash=password_hash('disposable-fixture-long-password',PASSWORD_DEFAULT);
    for ($n=0;$n<51;$n++) {
        $q->execute([sprintf('bulk-member-%02d@example.test',$n),$hash,
            $n%2===0?'pending':'suspended']);
    }
    echo 'Disposable unverified member accounts prepared.';
    exit;
}
if ($action === 'seed-content-queue') {
    // Disposable-only pending PRIVATE synthetic content. This cannot be
    // accessed by members, certified, approved, paid for, or published.
    $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
    $q->execute([\AdultCore\Moderation\ModerationSchema::VERSION]);
    if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Moderation fixture requires setup.');
    $q=$pdo->prepare("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES (?,'draft','private','pending',1,0,UTC_TIMESTAMP())");
    for ($n=0;$n<51;$n++) $q->execute([sprintf('Bulk moderation %02d',$n)]);
    echo 'Disposable private moderation queue prepared.';
    exit;
}
if ($action === 'seed-reports') {
    // Disposable-only reports about a synthetic private draft; no real
    // member data, publication, performer evidence or billing changes.
    $reporter=(int)$pdo->query("SELECT id FROM ac_users WHERE email='member@test.example'
        AND role='member' LIMIT 1")->fetchColumn();
    $content=(int)$pdo->query("SELECT id FROM ac_content
        WHERE title='Bulk moderation 50' AND status='draft'
          AND visibility='private' LIMIT 1")->fetchColumn();
    if ($reporter<1 || $content<1) throw new RuntimeException('Disposable moderation prerequisites missing.');
    $q=$pdo->prepare("INSERT INTO ac_content_reports
        (content_id,reporter_id,reason,status,created_at)
        VALUES (?,?,?,'open',UTC_TIMESTAMP())");
    for ($n=0;$n<51;$n++) {
        $q->execute([$content,$reporter,sprintf('Disposable open report %02d',$n)]);
    }
    $q=$pdo->prepare("INSERT INTO ac_content_reports
        (content_id,reporter_id,reason,status,created_at)
        VALUES (?,?,?,'resolved',UTC_TIMESTAMP())");
    $q->execute([$content,$reporter,'Disposable resolved report']);
    echo 'Disposable pending private report queue prepared.';
    exit;
}
if ($action === 'seed-performers') {
    // Fixture has at most one entirely unverified pending roster entry for
    // each of 51 synthetic PRIVATE drafts; it never asserts age or consent.
    $drafts=$pdo->query("SELECT id FROM ac_content
        WHERE title LIKE 'Bulk moderation %' AND status='draft'
            AND visibility='private' ORDER BY id ASC LIMIT 51")->fetchAll(PDO::FETCH_COLUMN);
    if (count($drafts)!==51) throw new RuntimeException('Disposable private performer drafts missing.');
    $update=$pdo->prepare('UPDATE ac_content SET expected_performers=1 WHERE id=?');
    $insert=$pdo->prepare("INSERT INTO ac_performer_records
        (content_id,private_record_key,review_status)
        VALUES (?,?,'pending')");
    foreach ($drafts as $id) {
        $update->execute([(int)$id]);
        $insert->execute([(int)$id,'disposable-unverified-'.(int)$id]);
    }
    echo 'Unverified private performer summaries prepared.';
    exit;
}
if ($action === 'seed-design-recovery') {
    $root = dirname(__DIR__);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGO4p2gOAAMXATf6OqxSAAAAAElFTkSuQmCC', true);
    if (!is_string($png)) throw new RuntimeException('Missing disposable Design Image bytes.');
    $directory = $root . '/storage/design-assets';
    if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
        throw new RuntimeException('Disposable Design Image directory unavailable.');
    }
    $retirement = new DesignImageRetirement($pdo, $root);
    $insert = $pdo->prepare("INSERT INTO ac_design_assets (filename,mime,byte_size,public_ok,created_at)
        VALUES (?,'image/png',?,0,UTC_TIMESTAMP())");
    $images = [];
    for ($i = 0; $i < 26; ++$i) {
        $filename = bin2hex(random_bytes(20)) . '.png';
        AtomicFile::write($directory . '/' . $filename, $png);
        $insert->execute([$filename, strlen($png)]);
        $id = (int) $pdo->lastInsertId();
        $retirement->retire($id);
        $images[] = ['id' => $id, 'filename' => $filename];
    }
    echo json_encode(['images' => $images, 'sha256' => hash('sha256', $png)], JSON_THROW_ON_ERROR);
    exit;
}
if ($action === 'seed-images') {
    // A metadata-free 1px PNG is copied only into the disposable site's
    // protected storage. Every synthetic image remains pending and belongs
    // to one PRIVATE, unapproved test draft; never publish or certify it.
    $drafts=$pdo->query("SELECT id FROM ac_content
        WHERE title LIKE 'Bulk moderation %' AND status='draft'
          AND visibility='private' AND review_status='pending'
        ORDER BY id ASC LIMIT 51")->fetchAll(PDO::FETCH_COLUMN);
    if (count($drafts)!==51) throw new RuntimeException('Disposable pending image drafts missing.');
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGO4p2gOAAMXATf6OqxSAAAAAElFTkSuQmCC',true);
    if (!is_string($png) || strlen($png)<40) throw new RuntimeException('Missing disposable PNG bytes.');
    $dir=dirname(__DIR__).'/storage/private-media';
    if (!is_dir($dir) && !mkdir($dir,0700,true)) {
        throw new RuntimeException('Disposable private media directory unavailable.');
    }
    $add=$pdo->prepare("INSERT INTO ac_media
        (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/png','pending')");
    $first=0;$last=0;
    foreach ($drafts as $draft) {
        $key=bin2hex(random_bytes(20));
        $file=$dir.'/'.$key.'.bin';
        if (file_put_contents($file,$png,LOCK_EX)!==strlen($png)) {
            throw new RuntimeException('Disposable private image storage failed.');
        }
        chmod($file,0600);
        $add->execute([(int)$draft,$key]);
        $last=(int)$pdo->lastInsertId();
        if ($first===0) $first=$last;
    }
    echo $first.':'.$last;
    exit;
}
if ($action === 'seed-audit') {
    // Disposable synthetic append-only notes on a PRIVATE, unapproved draft.
    // No provider assertion, media disclosure or report decision is created.
    $owner=(int)$pdo->query("SELECT id FROM ac_users
        WHERE email='owner@example.test' AND role='admin' LIMIT 1")->fetchColumn();
    $content=(int)$pdo->query("SELECT id FROM ac_content
        WHERE title='Bulk moderation 50' AND status='draft'
            AND visibility='private' LIMIT 1")->fetchColumn();
    if ($owner<1 || $content<1) throw new RuntimeException('Synthetic moderation audit prerequisite missing.');
    $q=$pdo->prepare("INSERT INTO ac_moderation_actions
        (content_id,report_id,actor_id,action,note,created_at)
        VALUES (?,NULL,?,'fixture_note',?,UTC_TIMESTAMP())");
    for ($n=0;$n<51;$n++) {
        $q->execute([$content,$owner,sprintf('Disposable moderator audit %02d',$n)]);
    }
    echo $content;
    exit;
}
if ($action === 'seed-page-history') {
    // Test-only: 23 saved PRIVATE plain-text revisions, no publication or
    // user media. Exercise history pages older than the former 20-row limit.
    $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
    $q->execute([\AdultCore\Website\PageHistorySchema::VERSION]);
    if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Page history fixture requires m19.');
    $repo=new \AdultCore\Website\PageRepository($pdo);
    $repo->save(0,'long-history-fixture','History version 1','Original private saved text','draft');
    $id=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='long-history-fixture'")->fetchColumn();
    if ($id<1) throw new RuntimeException('Private test page not created.');
    for ($rev=1;$rev<=22;$rev++) {
        $repo->save($id,'long-history-fixture','History version '.($rev+1),
            'Private saved revision '.($rev+1),'draft',$rev);
    }
    echo $id;
    exit;
}
if ($action === 'seed-member-safety-audit') {
    // Disposable-only actual local safety transitions. The final state is
    // pending, with no age/consent/payment/creator-media authorization.
    $owner=(int)$pdo->query("SELECT id FROM ac_users
        WHERE email='owner@example.test' AND role='admin' LIMIT 1")->fetchColumn();
    $member=(int)$pdo->query("SELECT id FROM ac_users
        WHERE email='bulk-member-50@example.test' AND role='member'
        AND status='pending' LIMIT 1")->fetchColumn();
    if ($owner<1 || $member<1) throw new RuntimeException('Local safety audit fixture member not pending.');
    $safety=new \AdultCore\Member\LocalMemberSafety($pdo);
    for ($i=0;$i<11;$i++) {
        $safety->change($owner,$member,'suspend','pending',
            sprintf('Disposable security review %02d suspended',$i));
        $safety->change($owner,$member,'restore_pending','suspended',
            sprintf('Disposable security review %02d restored to pending',$i));
    }
    echo $member;
    exit;
}
if ($action === 'issue-email') {
    // Disposable CLI test helper only. This token MUST NEVER be emitted by production routes.
    $q=$pdo->prepare("SELECT id FROM ac_users WHERE email='member@test.example' AND role='member' LIMIT 1");
    $q->execute();
    $id=$q->fetchColumn();
    if ($id===false) throw new RuntimeException('Disposable test member missing.');
    echo (new EmailConfirmations($pdo))->issue((int)$id);
    exit;
}
if ($action === 'issue-recovery') {
    // Disposable test only, never expose generated tokens in an HTTP endpoint.
    $issued = (new PasswordRecovery($pdo))->issueForEmail('member@test.example');
    if (!is_array($issued)) throw new RuntimeException('Disposable member must be confirmed before recovery.');
    echo $issued['token'];
    exit;
}
if ($action === 'draft-media-id') {
    // Read-only test fixture probe. Returns a numeric media ID, never a key.
    $draft=$argv[2]??null;
    if (!is_string($draft) || preg_match('/^[1-9][0-9]{0,17}$/D',$draft)!==1) {
        throw new RuntimeException('Invalid disposable draft identifier.');
    }
    $q=$pdo->prepare("SELECT m.id FROM ac_media m JOIN ac_content c ON c.id=m.content_id
        WHERE c.id=? AND c.status='draft'
          AND c.visibility='private' AND m.review_status='pending'
        ORDER BY m.id DESC LIMIT 1");
    $q->execute([(int)$draft]);
    $mediaId=$q->fetchColumn();
    if ($mediaId===false) throw new RuntimeException('Disposable pending draft image missing.');
    echo (int)$mediaId;
    exit;
}
if ($action === 'stage-gallery') {
    // Test fixture only: deliberately bypasses real provider authorization in
    // this expressly confirmed, disposable MySQL database. This MUST NOT be
    // reused as an administrator action or a production verification adapter.
    $q=$pdo->query("SELECT id FROM ac_users WHERE email='member@test.example' AND role='member' LIMIT 1");
    $member=(int)$q->fetchColumn();
    if ($member<1 || !(new EmailConfirmations($pdo))->verified($member)) {
        throw new RuntimeException('Disposable member must confirm email before the gallery test.');
    }
    $pdo->prepare("UPDATE ac_users SET status='active' WHERE id=?")->execute([$member]);
    $pdo->prepare("INSERT INTO ac_age_verifications
        (user_id,provider,verification_ref_hash,verified_at,expires_at)
        VALUES (?,'disposable_fixture',?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))")
        ->execute([$member,hash('sha256','temporary-http-verification')]);
    $pdo->exec("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Approved local fixture album','published','members','approved',1,1,UTC_TIMESTAMP())");
    $contentId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_performer_records
        (content_id,private_record_key,verified_at,review_status)
        VALUES (?,'disposable-performer-record',UTC_TIMESTAMP(),'pending')")
        ->execute([$contentId]);
    $performerId=(int)$pdo->lastInsertId();
    $key=bin2hex(random_bytes(20));
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGO4p2gOAAMXATf6OqxSAAAAAElFTkSuQmCC',true);
    if (!is_string($png) || strlen($png)<10) throw new RuntimeException('Invalid disposable PNG.');
    $mediaDirectory=dirname(__DIR__).'/storage/private-media';
    if (!is_dir($mediaDirectory) && !mkdir($mediaDirectory,0700,true)) {
        throw new RuntimeException('Disposable media directory unavailable.');
    }
    $mediaFile=$mediaDirectory.'/'.$key.'.bin';
    if (file_put_contents($mediaFile,$png,LOCK_EX)!==strlen($png)) {
        throw new RuntimeException('Disposable PNG could not be staged.');
    }
    chmod($mediaFile,0600);
    $pdo->prepare("INSERT INTO ac_media
        (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/png','approved')")->execute([$contentId,$key]);
    $mediaId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_media_scan_receipts
        (media_id,provider,event_id,decision,object_sha256,reference_sha256,
         engine,engine_version,definitions_at,occurred_at,received_at)
        VALUES (?,'http_fixture','http_fixture_scan_0001','clean',?,?,
            'Fixture Engine','1.0',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        ->execute([$mediaId,hash('sha256',$png),hash('sha256','http-fixture-scan-reference')]);
    $scope=PerformerConsentScope::digestForContent($pdo,$contentId);
    if(!is_string($scope)||(new VerificationRegistry($pdo))->apply('http_fixture',[
        'event_id'=>'http_fixture_consent_0001','claim_type'=>'performer_consent',
        'subject_id'=>$performerId,'decision'=>'verified','reference'=>'http-fixture-consent-reference',
        'occurred_at'=>time(),'content_id'=>$contentId,'media_set_sha256'=>$scope])!==true)
        throw new RuntimeException('Disposable exact-media consent scope failed.');
    $pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")
        ->execute([$performerId]);
    $pdo->prepare("UPDATE ac_content SET status='published',review_status='approved' WHERE id=?")
        ->execute([$contentId]);
    $pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE id=?")->execute([$mediaId]);
    // Separate synthetic, inactive tier and active record: dashboard can
    // display the locally stored status, but entitlement remains denied.
    $pdo->exec("INSERT INTO ac_membership_tiers (name,is_active) VALUES ('Staged fixture membership',0)");
    $fixtureTier=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_memberships (user_id,tier_id,status,starts_at,expires_at)
        VALUES (?,?,'active',DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),
                    DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))")->execute([$member,$fixtureTier]);
    echo $contentId.':'.$mediaId;
    exit;
}
if ($action === 'stage-library-pagination') {
    // Disposable navigation fixture only. Published no-consent rows exercise
    // member-page traversal after the existing synthetic member has email and
    // age fixture state; unauthorized noise must never enter the HTTP output.
    $member=(int)$pdo->query("SELECT id FROM ac_users WHERE email='member@test.example'
        AND role='member' AND status='active' LIMIT 1")->fetchColumn();
    $age=$pdo->prepare('SELECT 1 FROM ac_age_verifications WHERE user_id=? AND verified_at IS NOT NULL LIMIT 1');
    $age->execute([$member]);
    if($member<1||!$age->fetchColumn())throw new RuntimeException('Disposable library member is not ready.');
    $authorized=$pdo->prepare("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES (?,'published','members','approved',0,0,UTC_TIMESTAMP())");
    for($i=0;$i<30;$i++)$authorized->execute([sprintf('HTTP authorized page %02d',$i)]);
    $noise=$pdo->prepare("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES (?,'published','members','approved',1,1,UTC_TIMESTAMP())");
    for($i=0;$i<260;$i++)$noise->execute([sprintf('HTTP unauthorized noise %03d',$i)]);
    echo 'Disposable private-library pages prepared.';
    exit;
}
if ($action === 'clear-library-pagination') {
    $pdo->exec("DELETE FROM ac_content WHERE title LIKE 'HTTP unauthorized noise %'");
    $pdo->exec("DELETE FROM ac_content WHERE title LIKE 'HTTP authorized page %'");
    echo 'Disposable private-library pages removed.';
    exit;
}
if ($action === 'stage-lite-hls') {
    // Metadata-only negative fixture, not a playable/bound asset.
    if ($host!=='127.0.0.1'||$name!=='adultcore_ci'
        ||$pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='lite')
        throw new RuntimeException('Disposable Lite SQL required.');
    $q=$pdo->query("SELECT id FROM ac_content WHERE title='Approved local fixture album' AND status='published'");
    $id=(int)$q->fetchColumn();
    if($id<1||$q->fetch())throw new RuntimeException('Expected one fixture gallery.');
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'application/vnd.apple.mpegurl','approved')")->execute([$id,bin2hex(random_bytes(20))]);
    $videoId=(int)$pdo->lastInsertId();
    $q=$pdo->prepare('SELECT id FROM ac_performer_records WHERE content_id=? LIMIT 2');
    $q->execute([$id]);$performers=$q->fetchAll(PDO::FETCH_COLUMN);
    if(count($performers)!==1)throw new RuntimeException('Expected one fixture performer.');
    $scope=PerformerConsentScope::digestForContent($pdo,$id);
    if(!is_string($scope)||(new VerificationRegistry($pdo))->apply('http_fixture',[
        'event_id'=>'http_fixture_consent_0002','claim_type'=>'performer_consent',
        'subject_id'=>(int)$performers[0],'decision'=>'verified','reference'=>'http-fixture-consent-reference-2',
        'occurred_at'=>time()+1,'content_id'=>$id,'media_set_sha256'=>$scope])!==true)
        throw new RuntimeException('Disposable expanded media consent scope failed.');
    $pdo->prepare("UPDATE ac_content SET status='published',review_status='approved' WHERE id=?")->execute([$id]);
    $pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")->execute([(int)$performers[0]]);
    $pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE content_id=?")->execute([$id]);
    echo $videoId;
    exit;
}
if ($action === 'replace-gallery-bytes' || $action === 'restore-gallery-bytes') {
    $q=$pdo->query("SELECT m.id,m.private_storage_key FROM ac_media m
        JOIN ac_content c ON c.id=m.content_id
        WHERE c.title='Approved local fixture album' AND m.mime_type='image/png'
        ORDER BY m.id ASC LIMIT 1");
    $media=$q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($media)) throw new RuntimeException('Disposable gallery image missing.');
    $path=dirname(__DIR__).'/storage/private-media/'.$media['private_storage_key'].'.bin';
    if ($action==='replace-gallery-bytes') {
        $image=imagecreatetruecolor(1,1);
        if ($image===false) throw new RuntimeException('Disposable replacement image failed.');
        imagefill($image,0,0,imagecolorallocate($image,220,20,40));
        if (!imagepng($image,$path)) throw new RuntimeException('Disposable replacement image failed.');
        imagedestroy($image);
    } else {
        $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGO4p2gOAAMXATf6OqxSAAAAAElFTkSuQmCC',true);
        if (!is_string($png) || file_put_contents($path,$png,LOCK_EX)!==strlen($png)) {
            throw new RuntimeException('Disposable gallery restoration failed.');
        }
    }
    chmod($path,0600);
    echo (int)$media['id'];
    exit;
}
if ($action === 'revoke-gallery') {
    $contentId=$argv[2]??null;
    if (!is_string($contentId) || preg_match('/^[1-9][0-9]{0,17}$/D',$contentId)!==1) {
        throw new RuntimeException('Disposable fixture gallery ID invalid.');
    }
    $q=$pdo->prepare("SELECT id FROM ac_content WHERE id=? AND title='Approved local fixture album'");
    $q->execute([(int)$contentId]);
    if (!$q->fetchColumn()) throw new RuntimeException('Disposable fixture gallery missing.');
    $pdo->prepare("UPDATE ac_performer_records SET consent_at=NULL,review_status='pending' WHERE content_id=?")
        ->execute([(int)$contentId]);
    $pdo->prepare("UPDATE ac_content SET status='quarantined',review_status='pending' WHERE id=?")
        ->execute([(int)$contentId]);
    $pdo->prepare("UPDATE ac_media SET review_status='pending' WHERE content_id=?")
        ->execute([(int)$contentId]);
    echo "Disposable performer consent revoked and gallery quarantined.";
    exit;
}
if ($action === 'stage-notification') {
    $member=(int)$pdo->query("SELECT id FROM ac_users WHERE email='member@test.example'
        AND role='member' AND status='active' LIMIT 1")->fetchColumn();
    $age=$pdo->prepare('SELECT 1 FROM ac_age_verifications WHERE user_id=?
        AND verified_at IS NOT NULL AND (expires_at IS NULL OR expires_at>UTC_TIMESTAMP()) LIMIT 1');
    $age->execute([$member]);
    if ($member<1 || !$age->fetchColumn()) {
        throw new RuntimeException('Disposable notification member is not ready.');
    }
    $pdo->exec("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Fresh <notification> fixture','published','members','approved',0,0,UTC_TIMESTAMP())");
    $contentId=(int)$pdo->lastInsertId();
    MemberNotifications::recordContentEvent($pdo,$contentId,'published');
    echo $contentId;
    exit;
}
if ($action === 'cleanup') {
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
    echo "Disposable HTTP test database cleared.\n";
    exit;
}
Schema::assertFresh($pdo);
$root = dirname(__DIR__);
$proFixture=$action==='setup-pro';
if ($proFixture && ($host!=='127.0.0.1'||$name!=='adultcore_ci'
    ||!in_array($port,[3306,3307],true))) {
    throw new RuntimeException('Pro browser fixture requires local disposable CI database.');
}
$sku=$proFixture?\AdultCore\Licensing\CajunWebClient::SKU_PRO_ONCE:\AdultCore\Licensing\CajunWebClient::SKU_LITE_YEAR;
(new InstallService($root, new \AdultCore\Licensing\CajunWebClient(
        static function (string $body) use ($sku): array {
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            if (!in_array(($payload['product_id'] ?? null), array_keys(\AdultCore\Licensing\CajunWebClient::products()), true)
                || ($payload['license_key'] ?? null) !== 'ABCD-EF12-3456-7890'
                || ($payload['domain'] ?? null) !== '127.0.0.1') throw new RuntimeException('Test license validation contract mismatch.');
            return ['status' => 200, 'body' => (($payload['product_id'] ?? '') === $sku ? '{"authorized":true}' : '{"authorized":false}')];
        }
    )))->install([
    'license_key' => 'ABCD-EF12-3456-7890', 'license_domain' => '127.0.0.1',
    'db_host' => $host, 'db_port' => $port, 'db_name' => $name,
    'db_user' => $user, 'db_password' => $pass, 'site_name' => 'HTTP Fixture <script>alert(1)</script>',
    'admin_email' => 'owner@example.test', 'admin_password' => 'strong-example-admin-password',
], 'lite'); // Intentionally misleading legacy hint: the licensed SKU must select Pro.
if ((string)$pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!==($proFixture?'pro':'lite')) {
    throw new RuntimeException('Fixture did not install the licensed edition.');
}
if (!is_dir($root . '/install') || !is_file($root . '/install/index.php')) {
    throw new RuntimeException('Installer fixture missing.');
}
unlink($root . '/install/index.php');
rmdir($root . '/install');
echo "Disposable HTTP admin fixture created.\n";
