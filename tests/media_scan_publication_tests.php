<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Auth\RolePolicy;
use AdultCore\Moderation\MediaScanRegistry;
use AdultCore\Moderation\MediaScanSchema;
use AdultCore\Moderation\SignedMediaScan;

$checks=0;
$ok=static function(bool $condition,string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    ++$checks;
};
$reject=static function(callable $call,string $message) use ($ok): void {
    try { $call(); }
    catch (RuntimeException) { $ok(true,$message);return; }
    throw new RuntimeException('FAIL: '.$message);
};
$root=dirname(__DIR__);
$now=time();
$secret=bin2hex(random_bytes(32));
$claim=[
    'event_id'=>'scan_event_0001',
    'media_id'=>42,
    'decision'=>'clean',
    'object_sha256'=>hash('sha256','exact-private-bytes'),
    'reference'=>'scanner-reference-0001',
    'engine'=>'Approved Engine',
    'engine_version'=>'1.2.3',
    'definitions_at'=>$now-60,
    'occurred_at'=>$now,
];
$body=json_encode($claim,JSON_THROW_ON_ERROR);
$signature='sha256='.hash_hmac('sha256',(string)$now.'.'.$body,hex2bin($secret));
$ok(SignedMediaScan::verify($body,(string)$now,$signature,$secret,$now)===$claim,
    'Valid signed exact-byte scan accepted');
$reject(fn()=>SignedMediaScan::verify($body.' ',(string)$now,$signature,$secret,$now),
    'Mutated scan body rejected');
$reject(function() use ($claim,$now,$secret): void {
    $bad=array_replace($claim,['decision'=>'approved']);
    $json=json_encode($bad,JSON_THROW_ON_ERROR);
    $sig='sha256='.hash_hmac('sha256',(string)$now.'.'.$json,hex2bin($secret));
    SignedMediaScan::verify($json,(string)$now,$sig,$secret,$now);
},'Scanner cannot issue a publication approval');
$reject(function() use ($claim,$now,$secret): void {
    $bad=array_replace($claim,['definitions_at'=>$now-8*86400]);
    $json=json_encode($bad,JSON_THROW_ON_ERROR);
    $sig='sha256='.hash_hmac('sha256',(string)$now.'.'.$json,hex2bin($secret));
    SignedMediaScan::verify($json,(string)$now,$sig,$secret,$now);
},'Stale malware definitions rejected');
$reject(function() use ($claim,$now,$secret): void {
    $bad=array_replace($claim,['object_sha256'=>str_repeat('A',64)]);
    $json=json_encode($bad,JSON_THROW_ON_ERROR);
    $sig='sha256='.hash_hmac('sha256',(string)$now.'.'.$json,hex2bin($secret));
    SignedMediaScan::verify($json,(string)$now,$sig,$secret,$now);
},'Noncanonical object digest rejected');
$ok(MediaScanRegistry::receiptFresh([
    'decision'=>'clean','definitions_at'=>gmdate('Y-m-d H:i:s',$now-60),
    'occurred_at'=>gmdate('Y-m-d H:i:s',$now-30),
],$now),'Recent clean receipt and definitions remain eligible');
$ok(!MediaScanRegistry::receiptFresh([
    'decision'=>'clean','definitions_at'=>gmdate('Y-m-d H:i:s',$now-8*86400),
    'occurred_at'=>gmdate('Y-m-d H:i:s',$now-30),
],$now),'A clean decision cannot outlive stale malware definitions');

$schema=(string)file_get_contents($root.'/src/Moderation/MediaScanSchema.php');
$registry=(string)file_get_contents($root.'/src/Moderation/MediaScanRegistry.php');
$repo=(string)file_get_contents($root.'/src/Moderation/ModerationRepository.php');
$controller=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$webhook=(string)file_get_contents($root.'/src/Http/MediaScanWebhookController.php');
$delivery=(string)file_get_contents($root.'/src/Http/PrivateMediaController.php');
$public=(string)file_get_contents($root.'/public/index.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,16,JSON_THROW_ON_ERROR);

$ok(MediaScanSchema::VERSION==='m25_signed_media_scan_publication_v1'
    && str_contains($schema,'CreatorTakedownSchema::VERSION')
    && str_contains($schema,'UNIQUE KEY provider_scan_event')
    && str_contains($schema,"decision IN ('clean','infected','error')"),
    'm25 is additive, ordered, immutable and decision constrained');
$ok(str_contains($registry,'self::receiptFresh($latest)')
    && str_contains($registry,'MAX_RECEIPT_AGE_SECONDS')
    && str_contains($registry,"UPDATE ac_media SET review_status='pending'")
    && !str_contains($registry,"SET review_status='approved'"),
    'Scanner evidence never auto-approves media and latest decision governs');
$ok(str_contains($repo,'function approveDraftImage')
    && str_contains($repo,'function approvePerformerRecord')
    && str_contains($repo,'function publishDraft')
    && str_contains($repo,'function approveQuarantinedImage')
    && str_contains($repo,'function approveQuarantinedPerformerRecord')
    && str_contains($repo,'function restoreQuarantinedContent')
    && str_contains($repo,"content.publish")
    && str_contains($repo,"status='draft'")
    && str_contains($repo,'currentlyClean')
    && str_contains($repo,"status='active' LIMIT 1 FOR UPDATE")
    && str_contains($repo,'Open safety reports block publication.')
    && str_contains($repo,'An open creator takedown blocks publication.')
    && !str_contains($repo,"status IN ('draft','quarantined') AND visibility='private'"),
    'First publication is owner/admin-only and rechecks exact safety state');
$ok(str_contains($repo,"status='quarantined'")
    && str_contains($repo,"visibility IN ('members','paid')")
    && str_contains($repo,"t.status='open'")
    && str_contains($repo,"a.status<>'review_granted'")
    && str_contains($repo,'Every quarantined image requires current scan and renewed human approval.')
    && str_contains($repo,'Every declared performer requires renewed verified, consented human approval.')
    && str_contains($repo,"'content_restored'")
    && !str_contains($repo,"status IN ('quarantined','rejected')"),
    'Restoration is limited to re-reviewed prior publications and excludes rejected content');
$ok(RolePolicy::allows('owner','content.publish')
    && RolePolicy::allows('admin','content.publish')
    && !RolePolicy::allows('moderator','content.publish')
    && !RolePolicy::allows('member','content.publish'),
    'Publication permission excludes moderators and members');
$ok(str_contains($controller,"approve_draft_image")
    && str_contains($controller,"approve_performer")
    && str_contains($controller,'value="publish_draft"')
    && str_contains($controller,'value="approve_quarantined_image"')
    && str_contains($controller,"approve_quarantined_performer")
    && str_contains($controller,'value="restore_quarantined_content"')
    && str_contains($controller,'MediaScanSchema::installed')
    && str_contains($controller,'Cache-Control: private, no-store'),
    'No-store moderation UI exposes explicit gated actions only after m25');
$ok(str_contains($webhook,"config/media-scan.php")
    && str_contains($webhook,'InstallInput::secureRequest')
    && str_contains($webhook,'SignedMediaScan::verify')
    && str_contains($public,"'/webhooks/media-scan'"),
    'Media scanner callback requires TLS, private config and signature verification');
$ok(str_contains($delivery,'scan_decision') && str_contains($delivery,'scan_sha256')
    && str_contains($delivery,'MediaScanRegistry::receiptFresh')
    && str_contains($delivery,"hash_file('sha256',\$file['path'])"),
    'Every protected image response rechecks receipt freshness and the latest clean digest');
$ok(!file_exists($root.'/config/media-scan.php')
    && str_contains((string)file_get_contents($root.'/.gitignore'),'/config/media-scan.php'),
    'Scanner integration is disabled by default and secrets are ignored');
$ok(str_contains($setup,'MediaScanSchema::migrate($pdo)')
    && str_contains($health,'MediaScanSchema::VERSION')
    && ($contract['revision']??null)===26
    && ($contract['declared_migrations']??[])=== [
        'm23_creator_private_media_intake_v1',
        'm24_creator_takedown_cases_v1',
        'm25_signed_media_scan_publication_v1',
        'm26_creator_private_video_intake_v1',
        'm27_creator_video_job_claims_v1',
        'm28_creator_video_processing_results_v1',
        'm29_creator_video_scan_review_v1',
        'm30_creator_video_delivery_registration_v1',
        'm31_creator_evidence_retention_holds_v1',
        'm32_creator_gallery_presentation_v1',
        'm33_creator_takedown_notice_appeal_v1',
        'm34_performer_consent_media_scope_v1',
        'm35_verified_billing_lifecycle_v1',
        'm36_staff_mfa_password_recovery_v1',
        'm37_member_favorites_collections_v1',
        'm38_member_viewing_history_v1',
        'm39_member_onsite_notifications_v1',
        'm40_theme_customization_persistence_v1','m41_content_scheduled_publication_v1','m42_global_navigation_builder_v1','m43_public_membership_snapshot_v1','m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1',
    ],'Setup, health and signed schema contract append m25');

echo "Passed {$checks} signed media scan and controlled publication checks.\n";
