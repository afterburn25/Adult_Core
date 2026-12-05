<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoReviewSchema;
use AdultCore\Creator\SignedCreatorVideoScan;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException($label);++$checks;
};
$reject=static function(callable $fn,string $label)use($check):void{
    try{$fn();}catch(RuntimeException){$check(true,$label);return;}$check(false,$label);
};
$now=time();$secret=bin2hex(random_bytes(32));
$claim=['event_id'=>'video-scan-event-001','job_id'=>9,'attempt'=>1,'decision'=>'clean',
    'manifest_sha256'=>str_repeat('a',64),'reference'=>'scanner-reference-001','engine'=>'Fixture AV',
    'engine_version'=>'1.2.3','definitions_at'=>$now-30,'occurred_at'=>$now-10];
$body=json_encode($claim,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);$timestamp=(string)$now;
$signature='sha256='.hash_hmac('sha256',$timestamp.'.'.$body,hex2bin($secret));
$check(SignedCreatorVideoScan::verify($body,$timestamp,$signature,$secret,$now)===$claim,
    'Exact signed creator-video scan assertion accepted');
$reordered=['decision'=>'clean','event_id'=>'video-scan-event-002','job_id'=>9,'attempt'=>1,
    'manifest_sha256'=>str_repeat('a',64),'reference'=>'scanner-reference-002','engine'=>'Fixture AV',
    'engine_version'=>'1.2.3','definitions_at'=>$now-30,'occurred_at'=>$now-9];
$reorderedBody=json_encode($reordered,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
$reorderedSig='sha256='.hash_hmac('sha256',$timestamp.'.'.$reorderedBody,hex2bin($secret));
$check(SignedCreatorVideoScan::verify($reorderedBody,$timestamp,$reorderedSig,$secret,$now)===$reordered,
    'Signed assertion field order has no authority');
$reject(static fn()=>SignedCreatorVideoScan::verify($body,$timestamp,'sha256='.str_repeat('0',64),$secret,$now),
    'Changed signature rejected');
$bad=array_replace($claim,['decision'=>'approved']);$badBody=json_encode($bad,JSON_THROW_ON_ERROR);
$badSig='sha256='.hash_hmac('sha256',$timestamp.'.'.$badBody,hex2bin($secret));
$reject(static fn()=>SignedCreatorVideoScan::verify($badBody,$timestamp,$badSig,$secret,$now),
    'Scanner cannot assert approval');

$schema=(string)file_get_contents($root.'/src/Creator/CreatorVideoReviewSchema.php');
$review=(string)file_get_contents($root.'/src/Creator/CreatorVideoReview.php');
$webhook=(string)file_get_contents($root.'/src/Http/CreatorVideoScanWebhookController.php');
$moderation=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);
$check(CreatorVideoReviewSchema::VERSION==='m29_creator_video_scan_review_v1'
    &&str_contains($schema,'CreatorVideoProcessingSchema::VERSION')
    &&str_contains($schema,'ac_creator_video_scan_receipts')
    &&str_contains($schema,'ac_creator_video_reviews')
    &&str_contains($schema,"'pending_review','approved','rejected'")
    &&str_contains($schema,"'queued','processing','approved','rejected','failed'"),
    'm29 adds ordered receipt/review evidence and explicit terminal states');
$check(str_contains($setup,'CreatorVideoReviewSchema::migrate($pdo)')
    &&str_contains($health,'CreatorVideoReviewSchema::VERSION')
    &&($contract['revision']??null)===17
    &&($contract['declared_migrations'][6]??null)===CreatorVideoReviewSchema::VERSION,
    'Setup, health and signed database contract include m29');
$check(str_contains($review,"\$claim['decision']==='error'?'pending_scan':'pending_review'")
    &&str_contains($review,"attempt_status']!=='pending_review'")
    &&str_contains($review,'A current signed clean scan for the exact video manifest is required.')
    &&str_contains($review,'CreatorVideoManifestVerifier')
    &&!str_contains($review,'INSERT INTO ac_media')
    &&!str_contains($review,"status='published'"),
    'Scan and human-review boundaries fail closed without media registration or publication');
$check(str_contains($webhook,'InstallInput::secureRequest')
    &&str_contains($webhook,"config/creator-video-scan.php")
    &&str_contains($webhook,'SignedCreatorVideoScan::verify')
    &&str_contains($moderation,"action==='review_creator_video_result'")
    &&str_contains($moderation,'RolePolicy::allows($this->currentRole,\'content.publish\')'),
    'HTTPS signed callback and owner-only review UI are wired separately');
$check(!file_exists($root.'/config/creator-video-scan.php')
    &&file_exists($root.'/config/creator-video-scan.example.php')
    &&str_contains((string)file_get_contents($root.'/.gitignore'),'/config/creator-video-scan.php'),
    'Creator video scanner is disabled by default and its private secret is ignored');

echo "Creator video review tests passed: {$checks}\n";
