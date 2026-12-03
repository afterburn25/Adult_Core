<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoJobQueue;
use AdultCore\Creator\CreatorVideoJobSchema;
use AdultCore\Creator\CreatorVideoProcessingSchema;
use AdultCore\Creator\CreatorVideoProcessor;
use AdultCore\Creator\CreatorVideoWorkerMonitor;
use AdultCore\Creator\CreatorVideoWorkerTelemetry;
use AdultCore\Creator\CreatorVideoReview;
use AdultCore\Creator\CreatorVideoReviewSchema;
use AdultCore\Creator\CreatorVideoRegistration;
use AdultCore\Creator\CreatorVideoRegistrationSchema;
use AdultCore\Creator\CreatorVideoModeration;
use AdultCore\Creator\CreatorEvidenceRetentionSchema;
use AdultCore\Creator\CreatorGalleryPresentationSchema;
use AdultCore\Creator\CreatorGalleryPresentation;
use AdultCore\Pro\VideoAssetBinding;
use AdultCore\Creator\PrivateVideoIntakeStorage;
use AdultCore\Database\Schema;
use AdultCore\Installer\InstallationState;
use AdultCore\Moderation\ModerationRepository;
use AdultCore\Media\PrivateMedia;
use AdultCore\Verification\PerformerConsentScope;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE')
    throw new RuntimeException('Disposable database confirmation required.');
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=getenv('AC_TEST_DB_PORT')?:'3306';
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user==='')
    throw new RuntimeException('Disposable database credentials required.');
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
Schema::assertFresh($pdo);
$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;};
$remove=static function(string $p)use(&$remove):void{
    if(is_link($p)||is_file($p)){unlink($p);return;}if(!is_dir($p))return;
    foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $e)$remove($e->getPathname());rmdir($p);
};
$root=sys_get_temp_dir().'/ac-creator-video-processing-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
    mkdir($root.'/storage',0700);mkdir($root.'/storage/pro-video-work',0700);mkdir($root.'/config',0700);
    $appKey=bin2hex(random_bytes(32));
    file_put_contents($root.'/config/app-key.php','<?php return '.var_export($appKey,true).';');
    file_put_contents($root.'/config/database.php','<?php return '.var_export([
        'driver'=>'mysql','host'=>$host,'port'=>(int)$port,'database'=>$name,'username'=>$user,'password'=>$pass],true).';');
    file_put_contents($root.'/storage/install-state.json',InstallationState::encode('pro',$appKey));
    chmod($root.'/config/app-key.php',0600);chmod($root.'/config/database.php',0600);
    chmod($root.'/storage/install-state.json',0600);

    $pdo->exec("CREATE TABLE ac_schema_migrations (version VARCHAR(100) PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_installations (id TINYINT UNSIGNED PRIMARY KEY,edition VARCHAR(8) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_users (id BIGINT UNSIGNED PRIMARY KEY,role VARCHAR(20) NOT NULL,status VARCHAR(20) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_creator_drafts (id BIGINT UNSIGNED PRIMARY KEY,title VARCHAR(190) NOT NULL,status VARCHAR(20) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_content (id BIGINT UNSIGNED PRIMARY KEY,title VARCHAR(190) NOT NULL,
        status VARCHAR(20) NOT NULL,visibility VARCHAR(20) NOT NULL,review_status VARCHAR(20) NOT NULL,
        tier_id BIGINT UNSIGNED NULL,requires_consent TINYINT NOT NULL,expected_performers SMALLINT UNSIGNED NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_creator_content (creator_draft_id BIGINT UNSIGNED NOT NULL,content_id BIGINT UNSIGNED NOT NULL,UNIQUE KEY creator_content (creator_draft_id,content_id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_creator_takedown_cases (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        creator_draft_id BIGINT UNSIGNED NOT NULL,content_id BIGINT UNSIGNED NOT NULL,
        status VARCHAR(20) NOT NULL,active_token TINYINT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_creator_takedown_appeals (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        case_id BIGINT UNSIGNED NOT NULL,status VARCHAR(24) NOT NULL,
        UNIQUE KEY creator_takedown_case_appeal (case_id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_content_reports (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        content_id BIGINT UNSIGNED NOT NULL,status VARCHAR(20) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_performer_records (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        content_id BIGINT UNSIGNED NOT NULL,review_status VARCHAR(20) NOT NULL,
        verified_at DATETIME NULL,consent_at DATETIME NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_verification_receipts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        provider VARCHAR(40) NOT NULL,event_id VARCHAR(120) NOT NULL,claim_type VARCHAR(32) NOT NULL,
        subject_id BIGINT UNSIGNED NOT NULL,decision VARCHAR(16) NOT NULL,reference_sha256 CHAR(64) NOT NULL,
        occurred_at DATETIME NOT NULL,received_at DATETIME NOT NULL,UNIQUE KEY provider_event(provider,event_id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_performer_consent_scopes (receipt_id BIGINT UNSIGNED PRIMARY KEY,
        performer_id BIGINT UNSIGNED NOT NULL,content_id BIGINT UNSIGNED NOT NULL,
        media_set_sha256 CHAR(64) NULL,created_at DATETIME NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_creator_video_inputs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        creator_draft_id BIGINT UNSIGNED NOT NULL,content_id BIGINT UNSIGNED NOT NULL,input_key CHAR(40) NOT NULL,
        input_sha256 CHAR(64) NOT NULL,input_bytes BIGINT UNSIGNED NOT NULL,status VARCHAR(20) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_moderation_actions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        content_id BIGINT UNSIGNED NOT NULL,report_id BIGINT UNSIGNED NULL,actor_id BIGINT UNSIGNED NOT NULL,
        action VARCHAR(80) NOT NULL,note VARCHAR(500) NOT NULL,created_at DATETIME NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_media (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,content_id BIGINT UNSIGNED NOT NULL,
        private_storage_key VARCHAR(190) NOT NULL UNIQUE,mime_type VARCHAR(120) NOT NULL,
        review_status VARCHAR(24) NOT NULL DEFAULT 'pending') ENGINE=InnoDB");
    $pdo->exec("INSERT INTO ac_installations VALUES (1,'pro')");
    $pdo->exec("INSERT INTO ac_users VALUES (7,'owner','active')");
    $pdo->exec("INSERT INTO ac_creator_drafts VALUES (11,'Synthetic processor fixture','submitted')");
    $pdo->exec("INSERT INTO ac_content VALUES (21,'Synthetic processor fixture','draft','private','pending',NULL,1,1)");
    $pdo->exec("INSERT INTO ac_creator_content VALUES (11,21)");
    $pdo->exec("INSERT INTO ac_schema_migrations VALUES ('m26_creator_private_video_intake_v1',UTC_TIMESTAMP())");
    $pdo->exec("INSERT INTO ac_schema_migrations VALUES ('m34_performer_consent_media_scope_v1',UTC_TIMESTAMP())");
    CreatorVideoJobSchema::migrate($pdo);CreatorVideoProcessingSchema::migrate($pdo);
    CreatorVideoReviewSchema::migrate($pdo);CreatorVideoReviewSchema::migrate($pdo);
    CreatorVideoRegistrationSchema::migrate($pdo);CreatorVideoRegistrationSchema::migrate($pdo);
    CreatorEvidenceRetentionSchema::migrate($pdo);CreatorEvidenceRetentionSchema::migrate($pdo);
    CreatorGalleryPresentationSchema::migrate($pdo);CreatorGalleryPresentationSchema::migrate($pdo);

    $inputKey=str_repeat('a',40);$source=$root.'/storage/pro-video-work/'.$inputKey.'.mp4';
    $mask=umask(0077);
    try{
        $proc=proc_open(['/usr/bin/ffmpeg','-v','error','-nostdin','-f','lavfi','-i','testsrc2=size=320x240:rate=10',
            '-f','lavfi','-i','sine=frequency=440:sample_rate=48000','-t','4.2','-c:v','mpeg4','-threads','1','-c:a','aac',$source],
            [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
        if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Cannot generate synthetic creator MP4.');
    }finally{umask($mask);}
    chmod($source,0600);$bytes=filesize($source);$sha=hash_file('sha256',$source);
    if(!is_int($bytes)||!is_string($sha))throw new RuntimeException('Synthetic creator MP4 identity unavailable.');
    $pdo->prepare("INSERT INTO ac_creator_video_inputs
        (creator_draft_id,content_id,input_key,input_sha256,input_bytes,status) VALUES (11,21,?,?,?,'authorized')")
        ->execute([$inputKey,$sha,$bytes]);$inputId=(int)$pdo->lastInsertId();
    $queue=new CreatorVideoJobQueue($pdo);$storage=new PrivateVideoIntakeStorage($root);
    $jobId=$queue->queue($inputId,7,$storage);
    $result=(new CreatorVideoProcessor($root,$pdo,$queue))->processNext();
    $check($result===['job_id'=>$jobId,'attempt'=>1,'status'=>'pending_scan'],
        'Real claimed creator input reaches pending scan through FFmpeg orchestration');
    $telemetry=CreatorVideoWorkerTelemetry::inspect($root);
    $monitor=(new CreatorVideoWorkerMonitor($root,$pdo))->report();
    $check(is_array($telemetry)&&$telemetry['state']==='idle'&&$telemetry['last_outcome']==='processed'
        &&$telemetry['consecutive_failures']===0
        &&$monitor['diagnostic_state']==='idle_recent'&&!$monitor['manual_attention_required']
        &&$monitor['recent_local_invocation']&&$monitor['processing_jobs']===1
        &&$monitor['pending_scan_attempts']===1&&$monitor['queued_jobs']===0
        &&$monitor['stale_processing_jobs']===0&&!$monitor['supervisor_verified']
        &&!$monitor['production_ready'],
        'Authenticated heartbeat and bounded queue diagnostics expose local progress without certifying supervision');
    $attempt=$pdo->query("SELECT * FROM ac_creator_video_job_attempts WHERE job_id={$jobId}")->fetch(PDO::FETCH_ASSOC);
    $job=$pdo->query("SELECT status,attempts FROM ac_creator_video_jobs WHERE id={$jobId}")->fetch(PDO::FETCH_ASSOC);
    $check(is_array($attempt)&&$attempt['status']==='pending_scan'&&is_string($attempt['manifest_json'])
        &&hash_equals((string)$attempt['manifest_sha256'],hash('sha256',(string)$attempt['manifest_json']))
        &&is_array($job)&&$job['status']==='processing'&&(int)$job['attempts']===1,
        'Pending scan is retained without falsely completing the claimed job');
    $manifest=json_decode((string)$attempt['manifest_json'],true,12,JSON_THROW_ON_ERROR);
    $check($manifest['schema']==='adult-core-creator-video-processing-manifest-v1'
        &&$manifest['input']['sha256']===$sha&&$manifest['input']['bytes']===$bytes
        &&hash_file('sha256',$root.'/storage/pro-video-work/'.$manifest['normalized']['key'].'.mp4')===$manifest['normalized']['sha256']
        &&hash_file('sha256',$root.'/storage/pro-video-work/'.$manifest['thumbnail']['key'].'.jpg')===$manifest['thumbnail']['sha256']
        &&hash_file('sha256',$root.'/storage/pro-video-work/'.$manifest['hls']['bundle_key'].'.hls/integrity.json')===$manifest['hls']['manifest_sha256'],
        'Retained manifest binds exact raw, normalized, thumbnail and HLS identities');
    $check((int)$pdo->query('SELECT COUNT(*) FROM ac_media')->fetchColumn()===0
        &&(int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions WHERE action='creator_video_outputs_staged'")->fetchColumn()===1,
        'Processing creates no delivery media and records the pending-review boundary');
    $review=new CreatorVideoReview($root,$pdo);$now=time();
    $scan=['event_id'=>'real-video-scan-0001','job_id'=>$jobId,'attempt'=>1,'decision'=>'clean',
        'manifest_sha256'=>(string)$attempt['manifest_sha256'],'reference'=>'real-scanner-reference-0001',
        'engine'=>'Synthetic CI scanner','engine_version'=>'1.0.0','definitions_at'=>$now-30,'occurred_at'=>$now-10];
    $check($review->applyScan('synthetic_ci',$scan)===true&&$review->applyScan('synthetic_ci',$scan)===false
        &&$pdo->query("SELECT status FROM ac_creator_video_job_attempts WHERE job_id={$jobId}")->fetchColumn()==='pending_review'
        &&$pdo->query("SELECT status FROM ac_creator_video_jobs WHERE id={$jobId}")->fetchColumn()==='processing',
        'Exact clean scan is idempotent and advances only to separate owner review');
    $review->review($jobId,7,'approved','Owner inspected the retained exact processing result for this synthetic fixture.');
    $terminal=$pdo->query("SELECT j.status AS job_status,a.status AS attempt_status
        FROM ac_creator_video_jobs j JOIN ac_creator_video_job_attempts a ON a.job_id=j.id WHERE j.id={$jobId}")->fetch(PDO::FETCH_ASSOC);
    $check($terminal===['job_status'=>'approved','attempt_status'=>'approved']
        &&(int)$pdo->query('SELECT COUNT(*) FROM ac_creator_video_scan_receipts')->fetchColumn()===1
        &&(int)$pdo->query('SELECT COUNT(*) FROM ac_creator_video_reviews')->fetchColumn()===1
        &&(int)$pdo->query('SELECT COUNT(*) FROM ac_media')->fetchColumn()===0,
        'Only clean scan plus separate owner review creates terminal approved result, never delivery media');
    $registered=(new CreatorVideoRegistration($root,$pdo))->register($jobId,7);
    $registeredAgain=(new CreatorVideoRegistration($root,$pdo))->register($jobId,7);
    $media=$pdo->query("SELECT content_id,private_storage_key,mime_type,review_status FROM ac_media WHERE id=".$registered['media_id'])
        ->fetch(PDO::FETCH_ASSOC);
    $check($registered['status']==='registered'&&$registeredAgain===$registered&&is_array($media)
        &&(int)$media['content_id']===21&&$media['private_storage_key']===$manifest['hls']['bundle_key']
        &&$media['mime_type']==='application/vnd.apple.mpegurl'&&$media['review_status']==='pending'
        &&(int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions WHERE action='creator_video_registered_pending'")->fetchColumn()===1,
        'Approved exact result registers idempotent authenticated pending private media without approval or publication');
    $videoModeration=new CreatorVideoModeration($root,$pdo);
    $pendingMedia=$videoModeration->pendingPage();
    $check(count($pendingMedia['items'])===1&&(int)$pendingMedia['items'][0]['media_id']===$registered['media_id'],
        'Registered pending video appears in the distinct protected media-moderation queue');
    $videoModeration->review($registered['media_id'],7,'approved',
        'Owner separately reviewed the registered exact private video media for the synthetic fixture.');
    $approvedMedia=$pdo->query("SELECT m.review_status,c.status,c.visibility,c.review_status AS content_review
        FROM ac_media m JOIN ac_content c ON c.id=m.content_id WHERE m.id=".$registered['media_id'])->fetch(PDO::FETCH_ASSOC);
    $check(is_array($approvedMedia)&&$approvedMedia===['review_status'=>'approved','status'=>'draft',
            'visibility'=>'private','content_review'=>'pending']
        &&(new VideoAssetBinding($root,$pdo))->hasApprovedBinding($registered['media_id'])
        &&(int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions WHERE action='creator_video_media_approved'")->fetchColumn()===1,
        'Separate video-media approval authenticates the binding but leaves parent content private and unpublished');

    $inputKey3=str_repeat('f',40);copy($source,$root.'/storage/pro-video-work/'.$inputKey3.'.mp4');
    chmod($root.'/storage/pro-video-work/'.$inputKey3.'.mp4',0600);
    $pdo->prepare("INSERT INTO ac_creator_video_inputs
        (creator_draft_id,content_id,input_key,input_sha256,input_bytes,status) VALUES (11,21,?,?,?,'authorized')")
        ->execute([$inputKey3,$sha,$bytes]);$inputId3=(int)$pdo->lastInsertId();
    $jobId3=$queue->queue($inputId3,7,$storage);(new CreatorVideoProcessor($root,$pdo,$queue))->processNext();
    $attempt3=$pdo->query("SELECT manifest_sha256,status FROM ac_creator_video_job_attempts WHERE job_id={$jobId3}")->fetch(PDO::FETCH_ASSOC);
    if(!is_array($attempt3))throw new RuntimeException('Infected result fixture unavailable.');
    $infected=array_replace($scan,['event_id'=>'real-video-scan-0002','job_id'=>$jobId3,'decision'=>'infected',
        'manifest_sha256'=>(string)$attempt3['manifest_sha256'],'reference'=>'real-scanner-reference-0002','occurred_at'=>$now-9]);
    $review->applyScan('synthetic_ci',$infected);$approvalRefused=false;
    try{$review->review($jobId3,7,'approved','Owner must not approve an infected exact processing result.');}
    catch(RuntimeException $e){$approvalRefused=str_contains($e->getMessage(),'clean scan');}
    $review->review($jobId3,7,'rejected','Owner separately rejected the infected exact processing result and retained evidence.');
    $infectedRegistrationRefused=false;
    try{(new CreatorVideoRegistration($root,$pdo))->register($jobId3,7);}
    catch(RuntimeException $e){$infectedRegistrationRefused=str_contains($e->getMessage(),'Clean owner-approved');}
    $check($approvalRefused
        &&$infectedRegistrationRefused
        &&$pdo->query("SELECT status FROM ac_creator_video_jobs WHERE id={$jobId3}")->fetchColumn()==='rejected'
        &&$pdo->query("SELECT status FROM ac_creator_video_job_attempts WHERE job_id={$jobId3}")->fetchColumn()==='rejected',
        'Infected scan cannot approve and becomes terminal only after separate owner rejection');

    // A locally abandoned second claim can be recovered only after its lock
    // is free and its retained claim time is outside the bounded interval.
    $inputKey2=str_repeat('b',40);copy($source,$root.'/storage/pro-video-work/'.$inputKey2.'.mp4');
    chmod($root.'/storage/pro-video-work/'.$inputKey2.'.mp4',0600);
    $pdo->prepare("INSERT INTO ac_creator_video_inputs
        (creator_draft_id,content_id,input_key,input_sha256,input_bytes,status) VALUES (11,21,?,?,?,'authorized')")
        ->execute([$inputKey2,$sha,$bytes]);$inputId2=(int)$pdo->lastInsertId();
    $jobId2=$queue->queue($inputId2,7,$storage);$claim2=$queue->claimNext($storage);
    if(!is_array($claim2)||$claim2['job_id']!==$jobId2)throw new RuntimeException('Second synthetic claim unavailable.');
    $keys=[str_repeat('c',40),str_repeat('d',40),str_repeat('e',40)];
    $pdo->prepare("INSERT INTO ac_creator_video_job_attempts
        (job_id,attempt_number,input_sha256,input_bytes,normalized_key,thumbnail_key,hls_bundle_key,status,started_at)
        VALUES (?,?,?,?,?,?,?,'processing',UTC_TIMESTAMP()-INTERVAL 31 MINUTE)")
        ->execute([$jobId2,1,$sha,$bytes,...$keys]);
    $pdo->exec("UPDATE ac_creator_video_jobs SET claimed_at=UTC_TIMESTAMP()-INTERVAL 31 MINUTE WHERE id={$jobId2}");
    $staleMonitor=(new CreatorVideoWorkerMonitor($root,$pdo))->report();
    $check($staleMonitor['stale_processing_jobs']===1&&$staleMonitor['manual_attention_required'],
        'Only an old actively processing attempt is flagged as a stale worker claim');
    $partial=$root.'/storage/pro-video-work/'.$keys[0].'.mp4';file_put_contents($partial,'retained-partial');chmod($partial,0600);
    (new CreatorVideoProcessor($root,$pdo,$queue))->recoverStale($jobId2,7);
    $stale=$pdo->query("SELECT j.status AS job_status,a.status AS attempt_status
        FROM ac_creator_video_jobs j JOIN ac_creator_video_job_attempts a ON a.job_id=j.id WHERE j.id={$jobId2}")->fetch(PDO::FETCH_ASSOC);
    $check(is_array($stale)&&$stale===['job_status'=>'failed','attempt_status'=>'failed']&&is_file($partial),
        'Explicit stale recovery fails the claim but retains unregistered partial evidence');
    $pdo->exec("INSERT INTO ac_performer_records (content_id,review_status,verified_at,consent_at)
        VALUES (21,'approved',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $performerId=(int)$pdo->lastInsertId();
    $consentScope=PerformerConsentScope::digestForContent($pdo,21);
    if(!is_string($consentScope))throw new RuntimeException('Synthetic video consent scope unavailable.');
    $pdo->prepare("INSERT INTO ac_verification_receipts
        (provider,event_id,claim_type,subject_id,decision,reference_sha256,occurred_at,received_at)
        VALUES ('synthetic','video_scope_0001','performer_consent',?,'verified',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        ->execute([$performerId,hash('sha256','synthetic-video-consent')]);
    $receiptId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_performer_consent_scopes
        (receipt_id,performer_id,content_id,media_set_sha256,created_at)
        VALUES (?,?,21,?,UTC_TIMESTAMP())")->execute([$receiptId,$performerId,$consentScope]);
    $missingPresentationRefused=false;
    try{(new ModerationRepository($pdo))->publishDraft(21,7,'Synthetic processor fixture','members',
        'Publication must wait for an exact retained gallery presentation.',new PrivateMedia($root),
        static fn(int $mediaId):bool=>$videoModeration->publicationEligible($mediaId));}
    catch(RuntimeException $e){$missingPresentationRefused=$e->getMessage()==='Creator gallery presentation is incomplete or stale.';}
    $presentation=(new CreatorGalleryPresentation($pdo))->save(21,7,[[
        'media_id'=>$registered['media_id'],'position'=>1,
        'description'=>'Synthetic protected video presentation',
    ]],$registered['media_id'],'Owner selected the complete presentation before final publication.');
    $check($missingPresentationRefused&&$presentation===1,
        'Creator publication refuses missing presentation and accepts one complete retained owner revision');
    (new ModerationRepository($pdo))->publishDraft(21,7,'Synthetic processor fixture','members',
        'Owner completed the final transactional synthetic video publication review.',new PrivateMedia($root),
        static fn(int $mediaId):bool=>$videoModeration->publicationEligible($mediaId));
    $published=$pdo->query('SELECT status,visibility,review_status FROM ac_content WHERE id=21')->fetch(PDO::FETCH_ASSOC);
    $check($published===['status'=>'published','visibility'=>'members','review_status'=>'approved']
        &&(int)$pdo->query("SELECT COUNT(*) FROM ac_media WHERE review_status='approved'")->fetchColumn()===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions WHERE action='content_published'")->fetchColumn()===1,
        'Final transaction publishes only the approved bound video after current evidence and performer rechecks');
    $moderation=new ModerationRepository($pdo);
    $moderation->moderateContent(21,7,'quarantine',
        'Owner quarantined the synthetic publication for a complete renewed safety review.');
    $quarantined=$pdo->query('SELECT c.status,c.visibility,c.review_status,m.review_status AS media_review
        FROM ac_content c JOIN ac_media m ON m.content_id=c.id WHERE c.id=21')->fetch(PDO::FETCH_ASSOC);
    $restorationPage=$videoModeration->pendingRestorationPage();
    $prematureRestorationRefused=false;
    try{$moderation->restoreQuarantinedContent(21,7,'Synthetic processor fixture','members',
        'Owner must not restore before the distinct renewed video media decision.',new PrivateMedia($root),
        static fn(int $mediaId):bool=>$videoModeration->restorationEligible($mediaId));}
    catch(RuntimeException $e){$prematureRestorationRefused=str_contains($e->getMessage(),'renewed approval');}
    $check($quarantined===['status'=>'quarantined','visibility'=>'members','review_status'=>'pending','media_review'=>'pending']
        &&count($restorationPage['items'])===1
        &&(int)$restorationPage['items'][0]['media_id']===$registered['media_id']
        &&$prematureRestorationRefused
        &&!(new VideoAssetBinding($root,$pdo))->hasApprovedBinding($registered['media_id'])
        &&(new VideoAssetBinding($root,$pdo))->hasPendingBinding($registered['media_id']),
        'Quarantine immediately closes approved binding reads and exposes only the protected renewed-review queue');
    $pdo->exec("INSERT INTO ac_creator_takedown_cases
        (creator_draft_id,content_id,status,active_token) VALUES (11,21,'retained',NULL)");
    $retainedRefused=false;
    try{$videoModeration->approveQuarantined($registered['media_id'],7,
        'Owner must not renew video approval while retained creator takedown evidence exists.');}
    catch(RuntimeException $e){$retainedRefused=str_contains($e->getMessage(),'retained creator takedown');}
    $pdo->exec("DELETE FROM ac_creator_takedown_cases WHERE creator_draft_id=11 AND status='retained'");
    $videoModeration->approveQuarantined($registered['media_id'],7,
        'Owner renewed the exact registered video approval while its parent remained quarantined.');
    $renewed=$pdo->query('SELECT c.status,c.review_status,m.review_status AS media_review
        FROM ac_content c JOIN ac_media m ON m.content_id=c.id WHERE c.id=21')->fetch(PDO::FETCH_ASSOC);
    $check($retainedRefused
        &&$renewed===['status'=>'quarantined','review_status'=>'pending','media_review'=>'approved']
        &&$videoModeration->restorationEligible($registered['media_id'])
        &&(int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions WHERE action='quarantined_creator_video_approved'")->fetchColumn()===1,
        'Renewed exact-video approval is distinct, blocks retained takedowns and cannot restore content');
    $moderation->restoreQuarantinedContent(21,7,'Synthetic processor fixture','members',
        'Owner completed the final independent synthetic video restoration decision.',new PrivateMedia($root),
        static fn(int $mediaId):bool=>$videoModeration->restorationEligible($mediaId));
    $restored=$pdo->query('SELECT c.status,c.visibility,c.review_status,m.review_status AS media_review
        FROM ac_content c JOIN ac_media m ON m.content_id=c.id WHERE c.id=21')->fetch(PDO::FETCH_ASSOC);
    $check($restored===['status'=>'published','visibility'=>'members','review_status'=>'approved','media_review'=>'approved']
        &&(new VideoAssetBinding($root,$pdo))->hasApprovedBinding($registered['media_id'])
        &&(int)$pdo->query("SELECT COUNT(*) FROM ac_moderation_actions WHERE action='content_restored'")->fetchColumn()===1,
        'Final restoration transaction rechecks the same video evidence and alone reopens published delivery');
    echo "Passed {$checks} real MySQL creator video processing checks.\n";
}finally{
    foreach(['ac_creator_gallery_items','ac_creator_gallery_revisions','ac_creator_evidence_holds','ac_creator_video_registrations','ac_creator_video_reviews','ac_creator_video_scan_receipts','ac_creator_video_job_attempts','ac_creator_video_jobs','ac_creator_video_inputs','ac_moderation_actions',
        'ac_performer_consent_scopes','ac_verification_receipts',
        'ac_creator_takedown_appeals','ac_creator_takedown_cases','ac_creator_content','ac_content_reports','ac_performer_records','ac_media','ac_content','ac_creator_drafts','ac_users','ac_installations','ac_schema_migrations'] as $table)
        try{$pdo->exec("DROP TABLE IF EXISTS {$table}");}catch(Throwable){}
    $remove($root);
}
