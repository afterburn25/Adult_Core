<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorMediaSchema;
use AdultCore\Creator\CreatorTakedownSchema;
use AdultCore\Moderation\MediaScanSchema;
use AdultCore\Creator\CreatorVideoSchema;

$checks=0;
$ok=static function (bool $truth,string $description) use (&$checks): void {
    if (!$truth) throw new RuntimeException('Creator takedown test: '.$description);
    ++$checks;
};

$root=dirname(__DIR__);
$schema=(string)file_get_contents($root.'/src/Creator/CreatorTakedownSchema.php');
$service=(string)file_get_contents($root.'/src/Creator/CreatorTakedownCases.php');
$member=(string)file_get_contents($root.'/src/Http/MemberController.php');
$moderation=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$moderationRepo=(string)file_get_contents($root.'/src/Moderation/ModerationRepository.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$contract=json_decode((string)file_get_contents(
    $root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);

$ok(CreatorTakedownSchema::VERSION==='m24_creator_takedown_cases_v1'
    && str_contains($schema,'CreatorMediaSchema::VERSION')
    && str_contains($schema,'creator_open_case (creator_draft_id,active_token)')
    && str_contains($schema,'CONSTRAINT creator_takedown_state CHECK')
    && str_contains($schema,'FOREIGN KEY (requester_id) REFERENCES ac_users(id)')
    && str_contains($schema,'FOREIGN KEY (resolver_id) REFERENCES ac_users(id)'),
    'm24 is additive after m23 and retains one ownership-bound open case');

$request=strstr($service,'public function request');
$request=is_string($request)?strstr($request,'public function forMember',true):false;
$ok(is_string($request)
    && str_contains($request,"p.status='enabled'")
    && str_contains($request,'expectedRevision')
    && str_contains($request,'FOR UPDATE')
    && str_contains($request,"SET status='quarantined',review_status='pending'")
    && str_contains($request,"'creator_takedown_requested'")
    && !str_contains($request,"status='published'")
    && !str_contains($request,'DELETE FROM'),
    'creator request rechecks ownership and immediately restricts content without deletion');

$resolve=strstr($service,'public function resolve');
$resolve=is_string($resolve)?strstr($resolve,'private function requireModerator',true):false;
$ok(is_string($resolve)
    && str_contains($resolve,"['retained','rejected']")
    && str_contains($resolve,"SET status='quarantined',review_status='pending'")
    && str_contains($resolve,"SET status='rejected',review_status='rejected'")
    && str_contains($resolve,"UPDATE ac_media SET review_status='rejected'")
    && str_contains($resolve,'Rejected creator content cannot return to quarantine.')
    && !str_contains($resolve,"status='published'")
    && !str_contains($resolve,'DELETE FROM'),
    'moderator disposition has only quarantine-retention and rejection transitions');

$ok(str_contains($service,'LIMIT 200')
    && str_contains($service,'ORDER BY t.id DESC LIMIT 51')
    && str_contains($service,'public function resolvedQueuePage')
    && str_contains($service,"t.status IN ('retained','rejected')")
    && str_contains($service,"RolePolicy::allows((string)\$q->fetchColumn(),'content.moderate')"),
    'member history and moderator queue are bounded and permission rechecked');

$ok(str_contains($member,'name="action" value="request_takedown"')
    && str_contains($member,'MemberSession::csrfValid')
    && str_contains($member,'Request immediate whole-content takedown')
    && str_contains($member,'does not delete files, publish content, or complete')
    && str_contains($member,'takedown_requested'),
    'creator UI binds CSRF and revision while stating retention and legal limits');

$ok(str_contains($moderation,"\$action==='resolve_creator_takedown'")
    && str_contains($moderation,'Retain quarantine')
    && str_contains($moderation,'Reject content and media')
    && str_contains($moderation,'cannot restore, publish, or delete evidence')
    && str_contains($moderation,'Resolved creator takedowns')
    && str_contains($moderation,'Rejected; cannot return to quarantine.'),
    'moderator UI exposes no permissive disposition');

$ok(str_contains($moderationRepo,"\$current==='rejected' && \$decision==='quarantine'")
    && str_contains($moderationRepo,'Rejected content cannot return to quarantine.')
    && str_contains($moderationRepo,"\$current===false || \$current==='rejected'"),
    'general moderation and member reports cannot reverse a rejected takedown');

$ok(str_contains($setup,'CreatorTakedownSchema::migrate($pdo)')
    && str_contains($setup,'Retained creator takedown cases')
    && str_contains($health,'CreatorTakedownSchema::VERSION'),
    'setup and site health track the new migration');

$ok(($contract['revision']??null)===26
    && ($contract['declared_migrations']??null)===[
        CreatorMediaSchema::VERSION,CreatorTakedownSchema::VERSION,MediaScanSchema::VERSION,
        CreatorVideoSchema::VERSION,'m27_creator_video_job_claims_v1','m28_creator_video_processing_results_v1',
        'm29_creator_video_scan_review_v1','m30_creator_video_delivery_registration_v1',
        'm31_creator_evidence_retention_holds_v1','m32_creator_gallery_presentation_v1',
        'm33_creator_takedown_notice_appeal_v1','m34_performer_consent_media_scope_v1',
        'm35_verified_billing_lifecycle_v1','m36_staff_mfa_password_recovery_v1',
        'm37_member_favorites_collections_v1','m38_member_viewing_history_v1',
        'm39_member_onsite_notifications_v1','m40_theme_customization_persistence_v1','m41_content_scheduled_publication_v1','m42_global_navigation_builder_v1','m43_public_membership_snapshot_v1','m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1'],
    'signed schema declaration appends m24 without rewriting m23');

echo "Passed {$checks} restrictive creator takedown boundary checks.\n";
