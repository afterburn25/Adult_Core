<?php
declare(strict_types=1);

/** Disposable CI only: generated geometric test-pattern media, never real performer data. */
require dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallationGate;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Member\EmailConfirmations;
use AdultCore\Pro\PrivateHlsIntegrity;
use AdultCore\Pro\VideoAssetBinding;

$root=dirname(__DIR__);
if(PHP_SAPI!=='cli'||getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'
    ||getenv('AC_TEST_DB_HOST')!=='127.0.0.1'||getenv('AC_TEST_DB_NAME')!=='adultcore_ci'
    ||dirname(dirname($root))!==realpath(sys_get_temp_dir())
    ||!str_starts_with(basename(dirname($root)),'ac-gate8-pro-')||basename($root)!=='site'
    ||!in_array($argv[1]??'', ['stage','revoke'],true))
    throw new RuntimeException('Only the isolated Pro CI fixture may run.');
$pdo=Connection::open($root);
$config=(new LicenseManager($root))->config();
if(($config['edition']??null)!=='pro'||($config['domain']??null)!=='127.0.0.1'
    ||($config['license_key']??null)!=='ABCD-EF12-3456-7890'
    ||(new InstallationGate($root))->status()!==InstallationGate::READY)
    throw new RuntimeException('Synthetic installed Pro identity required.');
$member=(int)$pdo->query("SELECT id FROM ac_users WHERE email='member@test.example' AND role='member'")->fetchColumn();
if($member<1||!(new EmailConfirmations($pdo))->verified($member))
    throw new RuntimeException('Fixture must confirm email first.');
$title='CI geometric test pattern';
if($argv[1]==='revoke'){
    $q=$pdo->prepare("UPDATE ac_performer_records SET consent_at=NULL,review_status='pending'
        WHERE content_id IN (SELECT id FROM ac_content WHERE title=?)");
    $q->execute([$title]);
    if($q->rowCount()!==1)throw new RuntimeException('Fixture revocation missing.');
    exit;
}
if($pdo->query('SELECT COUNT(*) FROM ac_content')->fetchColumn()!=0)
    throw new RuntimeException('Expected empty synthetic catalog.');
$bundle=$argv[2]??'';$download=$argv[3]??'';
if(!preg_match('/^[a-f0-9]{40}$/D',$bundle)||!preg_match('/^[a-f0-9]{40}$/D',$download))
    throw new RuntimeException('Invalid synthetic fixture object identifiers.');
$stage=$root.'/storage/pro-video-work/'.$bundle.'.hls';
$mp4=$root.'/storage/pro-video-work/'.$download.'.mp4';
$key=require $root.'/config/app-key.php';
PrivateHlsIntegrity::seal($stage,$bundle,$key,4);
$pdo->prepare("INSERT INTO ac_content
    (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
    VALUES (?,'draft','members','pending',1,1,UTC_TIMESTAMP())")->execute([$title]);
$content=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
    VALUES (?,?,'application/vnd.apple.mpegurl','pending')")->execute([$content,$bundle]);
$asset=(int)$pdo->lastInsertId();
(new VideoAssetBinding($root,$pdo))->register($asset,'local',$download,filesize($mp4),
    hash_file('sha256',$mp4),filesize($stage.'/integrity.json'));
// Synthetic, disposable database only. No real verification or publication authority.
$pdo->beginTransaction();
try{
    $pdo->prepare("UPDATE ac_users SET status='active' WHERE id=?")->execute([$member]);
    $pdo->prepare("INSERT INTO ac_age_verifications (user_id,provider,verification_ref_hash,verified_at,expires_at)
        VALUES (?,'disposable_fixture',?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))")
        ->execute([$member,hash('sha256','gate8-generated-pattern-fixture')]);
    $pdo->prepare("INSERT INTO ac_performer_records (content_id,private_record_key,verified_at,consent_at,review_status)
        VALUES (?,'disposable-pattern-fixture',UTC_TIMESTAMP(),UTC_TIMESTAMP(),'approved')")->execute([$content]);
    $pdo->prepare("UPDATE ac_content SET status='published',review_status='approved' WHERE id=?")->execute([$content]);
    $pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE id=?")->execute([$asset]);
    $pdo->commit();
}catch(Throwable $e){$pdo->rollBack();throw $e;}
echo json_encode(['content'=>$content,'asset'=>$asset],JSON_THROW_ON_ERROR);
