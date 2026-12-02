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
use AdultCore\Verification\PerformerConsentScope;
use AdultCore\Verification\VerificationRegistry;

$root=dirname(__DIR__);
if(PHP_SAPI!=='cli'||getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'
    ||getenv('AC_TEST_DB_HOST')!=='127.0.0.1'||getenv('AC_TEST_DB_NAME')!=='adultcore_ci'
    ||dirname(dirname($root))!==realpath(sys_get_temp_dir())
    ||!str_starts_with(basename(dirname($root)),'ac-gate8-pro-')||basename($root)!=='site'
    ||!in_array($argv[1]??'', ['stage','revoke','tier-init','tier-active','tier-expired','tier-disabled','tier-canceled','tier-renewed','purchase-init','purchase-confirm','purchase-refund','purchase-retry','purchase-chargeback','purchase-reset'],true))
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
// Only the guarded, disposable installed-site fixture can provision these
// synthetic purchases. No production API or verified processor is simulated
// as trusted commercial evidence.
if(str_starts_with($argv[1],'purchase-')){
    $q=$pdo->prepare("SELECT id FROM ac_content WHERE title=? AND status='published' AND review_status='approved'");
    $q->execute([$title]);$content=(int)$q->fetchColumn();
    if($content<1||$q->fetch())throw new RuntimeException('Expected one generated fixture gallery.');
    $purchases=new \AdultCore\Billing\PurchaseLifecycle($pdo);
    $action=$argv[1];
    if($action==='purchase-init'){
        \AdultCore\Billing\WebhookInbox::migrate($pdo);
        \AdultCore\Billing\PurchaseLifecycle::migrate($pdo);
        $pdo->prepare("UPDATE ac_content SET visibility='purchase',tier_id=NULL WHERE id=?")->execute([$content]);
        $purchases->register('sandbox','ci-order-1','ci-payment-1',$member,$content,1299,'USD');
    }elseif($action==='purchase-reset'){
        $pdo->prepare("UPDATE ac_content SET visibility='members',tier_id=NULL WHERE id=?")->execute([$content]);
    }elseif($action==='purchase-retry'){
        $purchases->register('sandbox','ci-order-2','ci-payment-2',$member,$content,1299,'USD');
        $purchases->applyVerified('sandbox','ci-confirm-2','payment.confirmed',hash('sha256','ci-confirm-2'),
            'ci-order-2','ci-payment-2',1299,'USD');
    }else{
        [$event,$type,$attempt]=match($action){
            'purchase-confirm'=>['ci-confirm-1','payment.confirmed',1],
            'purchase-refund'=>['ci-refund-1','payment.refunded',1],
            'purchase-chargeback'=>['ci-chargeback-2','payment.chargeback',2],
            default=>throw new RuntimeException('Invalid fixture purchase action.'),
        };
        $purchases->applyVerified('sandbox',$event,$type,hash('sha256',$event),
            'ci-order-'.$attempt,'ci-payment-'.$attempt,1299,'USD');
    }
    exit;
}

if(str_starts_with($argv[1],'tier-')){
    // Local synthetic membership rows only. No provider callback, payment
    // confirmation or real customer subscription is represented here.
    $q=$pdo->prepare("SELECT id,tier_id FROM ac_content WHERE title=? AND status='published' AND review_status='approved'");
    $q->execute([$title]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||$q->fetch())throw new RuntimeException('Expected exactly one generated fixture gallery.');
    $content=(int)$row['id'];$tier=(int)$row['tier_id'];
    $pdo->beginTransaction();
    try{
        if($argv[1]==='tier-init'){
            if($tier!==0)throw new RuntimeException('Fixture tier already exists.');
            $pdo->exec("INSERT INTO ac_membership_tiers (name,is_active) VALUES ('CI synthetic paid access',1)");
            $tier=(int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE ac_content SET visibility='paid',tier_id=? WHERE id=?")->execute([$tier,$content]);
        }else{
            $q=$pdo->prepare("SELECT id FROM ac_membership_tiers WHERE id=? AND name='CI synthetic paid access'");
            $q->execute([$tier]);
            if(!$q->fetchColumn())throw new RuntimeException('Fixture tier missing.');
            if($argv[1]==='tier-active'){
                $pdo->prepare("INSERT INTO ac_memberships (user_id,tier_id,status,starts_at,expires_at)
                    VALUES (?,?,'active',DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR))")
                    ->execute([$member,$tier]);
            }else{
                $q=$pdo->prepare("SELECT id FROM ac_memberships WHERE user_id=? AND tier_id=?");
                $q->execute([$member,$tier]);$id=(int)$q->fetchColumn();
                if($id<1||$q->fetch())throw new RuntimeException('Expected exactly one fixture membership.');
                if($argv[1]==='tier-expired'){
                    $pdo->prepare("UPDATE ac_memberships SET starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 HOUR),expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=?")->execute([$id]);
                }elseif($argv[1]==='tier-disabled'){
                    $pdo->prepare("UPDATE ac_memberships SET status='active',starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=?")->execute([$id]);
                    $pdo->prepare("UPDATE ac_membership_tiers SET is_active=0 WHERE id=?")->execute([$tier]);
                }elseif($argv[1]==='tier-canceled'){
                    $pdo->prepare("UPDATE ac_membership_tiers SET is_active=1 WHERE id=?")->execute([$tier]);
                    $pdo->prepare("UPDATE ac_memberships SET status='canceled' WHERE id=?")->execute([$id]);
                }elseif($argv[1]==='tier-renewed'){
                    $pdo->prepare("UPDATE ac_membership_tiers SET is_active=1 WHERE id=?")->execute([$tier]);
                    $pdo->prepare("UPDATE ac_memberships SET status='active',starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=?")->execute([$id]);
                }else throw new RuntimeException('Unknown synthetic tier transition.');
            }
        }
        $pdo->commit();
    }catch(Throwable $e){$pdo->rollBack();throw $e;}
    exit;
}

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
    $pdo->prepare("INSERT INTO ac_performer_records (content_id,private_record_key,verified_at,review_status)
        VALUES (?,'disposable-pattern-fixture',UTC_TIMESTAMP(),'pending')")->execute([$content]);
    $performer=(int)$pdo->lastInsertId();
    $pdo->commit();
}catch(Throwable $e){$pdo->rollBack();throw $e;}
$scope=PerformerConsentScope::digestForContent($pdo,$content);
if(!is_string($scope)||!(new VerificationRegistry($pdo))->apply('gate8_fixture',[
    'event_id'=>'gate8_consent_scope_0001','claim_type'=>'performer_consent','subject_id'=>$performer,
    'decision'=>'verified','reference'=>'gate8-generated-pattern-consent','occurred_at'=>time(),
    'content_id'=>$content,'media_set_sha256'=>$scope]))
    throw new RuntimeException('Generated fixture consent scope failed.');
$pdo->beginTransaction();
try{
    $pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")->execute([$performer]);
    $pdo->prepare("UPDATE ac_content SET status='published',review_status='approved' WHERE id=?")->execute([$content]);
    $pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE id=?")->execute([$asset]);
    $pdo->commit();
}catch(Throwable $e){$pdo->rollBack();throw $e;}
echo json_encode(['content'=>$content,'asset'=>$asset],JSON_THROW_ON_ERROR);
