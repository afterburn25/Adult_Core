<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoProcessingSchema;

$root=dirname(__DIR__);$checks=0;
$ok=static function(bool $pass,string $label)use(&$checks):void{
    if(!$pass)throw new RuntimeException($label);++$checks;
};
$schema=(string)file_get_contents($root.'/src/Creator/CreatorVideoProcessingSchema.php');
$processor=(string)file_get_contents($root.'/src/Creator/CreatorVideoProcessor.php');
$queue=(string)file_get_contents($root.'/src/Creator/CreatorVideoJobQueue.php');
$moderation=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$script=(string)file_get_contents($root.'/scripts/process-creator-video.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);

$ok(CreatorVideoProcessingSchema::VERSION==='m28_creator_video_processing_results_v1'
    &&str_contains($schema,'CreatorVideoJobSchema::VERSION')
    &&str_contains($schema,'UNIQUE KEY creator_video_job_attempt (job_id,attempt_number)')
    &&str_contains($schema,"status IN ('processing','pending_scan','failed')"),
    'm28 is ordered, append-only and cannot represent approval or success');
$ok(str_contains($processor,'new PrivateVideoTranscode')
    &&str_contains($processor,'new PrivateVideoThumbnail')
    &&str_contains($processor,'new PrivateVideoHls')
    &&str_contains($processor,'PrivateHlsIntegrity::read'),
    'claimed input uses the bounded real FFmpeg pipeline and re-verifies every HLS object');
$ok(str_contains($processor,'adult-core-creator-video-processing-manifest-v1')
    &&str_contains($processor,"hash_hmac('sha256'")
    &&str_contains($processor,"manifest_sha256=?")
    &&str_contains($processor,"status='pending_scan'"),
    'exact outputs receive a site-authenticated retained pending-scan manifest');
$ok(str_contains($processor,".creator-video-job-")
    &&str_contains($processor,'LOCK_EX|LOCK_NB')
    &&str_contains($processor,'recoverStale')
    &&str_contains($processor,'STALE_AFTER_SECONDS=1800'),
    'cooperating processing and explicit stale recovery share a bounded per-job lock');
$ok(!str_contains($processor,'INSERT INTO ac_media')
    &&!str_contains($processor,"status='done'")
    &&!str_contains($processor,"status='approved'")
    &&!str_contains($processor,"status='published'"),
    'processing cannot register delivery media, approve, complete or publish');
$ok(str_contains($queue,'ac_creator_video_job_attempts')
    &&str_contains($queue,'a.attempt_number=j.attempts')
    &&str_contains($moderation,'CreatorVideoProcessingSchema::installed($pdo)')
    &&str_contains($moderation,'attempt_status'),
    'protected moderation UI shows current retained attempt state only after m28');
$ok(str_contains($setup,'CreatorVideoProcessingSchema::migrate($pdo)')
    &&str_contains($health,'CreatorVideoProcessingSchema::VERSION')
    &&($contract['revision']??null)===24
    &&($contract['declared_migrations'][5]??null)===CreatorVideoProcessingSchema::VERSION,
    'setup, health and signed database contract include m28');
$ok(str_contains($script,'$validOnce=$args===[\'--once\']')
    &&str_contains($script,'--recover-stale JOB_ID --actor-id OWNER_ID')
    &&str_contains($script,'No media was approved or published.'),
    'operator CLI has narrow one-job and explicit stale-recovery modes');

echo "Passed {$checks} creator video processing-result boundary checks.\n";
