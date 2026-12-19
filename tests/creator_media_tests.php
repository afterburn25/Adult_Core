<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorMediaSchema;
use AdultCore\Creator\CreatorTakedownSchema;
use AdultCore\Moderation\MediaScanSchema;
use AdultCore\Creator\CreatorVideoSchema;

$checks=0;
$ok=static function (bool $truth,string $description) use (&$checks): void {
    if (!$truth) throw new RuntimeException('Creator media test: '.$description);
    ++$checks;
};

$root=dirname(__DIR__);
$schema=(string)file_get_contents($root.'/src/Creator/CreatorMediaSchema.php');
$intake=(string)file_get_contents($root.'/src/Creator/CreatorMediaIntake.php');
$member=(string)file_get_contents($root.'/src/Http/MemberController.php');
$privateMedia=(string)file_get_contents($root.'/src/Media/PrivateMedia.php');
$normalizer=(string)file_get_contents($root.'/src/Media/ImageNormalizer.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$contract=json_decode((string)file_get_contents(
    $root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);

$ok(CreatorMediaSchema::VERSION==='m23_creator_private_media_intake_v1',
    'Additive migration has a stable identifier');
$ok(str_contains($schema,'creator_draft_id BIGINT UNSIGNED NOT NULL PRIMARY KEY')
    && str_contains($schema,'content_id BIGINT UNSIGNED NOT NULL UNIQUE')
    && str_contains($schema,'FOREIGN KEY (creator_draft_id) REFERENCES ac_creator_drafts(id)')
    && str_contains($schema,'FOREIGN KEY (content_id) REFERENCES ac_content(id)'),
    'One-to-one creator ownership bridge is enforced by foreign keys');
$ok(str_contains($intake,'is_uploaded_file($temporaryPath)')
    && str_contains($intake,"p.status='enabled'")
    && str_contains($intake,"u.status IN ('pending','active')")
    && str_contains($intake,'FOR UPDATE'),
    'Upload admission rechecks an active confirmed creator and locks ownership state');
$ok(str_contains($intake,"'draft','private','pending',1")
    && str_contains($intake,"VALUES (?,?,?,'pending')")
    && str_contains($intake,"'creator_image_staged'")
    && !str_contains($intake,"UPDATE ac_content SET status='published'")
    && !str_contains($intake,"review_status='approved'"),
    'Intake creates only private pending records and has no approval or publication transition');
$ok(str_contains($intake,'storeNormalizedImage($temporaryPath,$uploaded)')
    && str_contains($privateMedia,'ImageNormalizer::normalize($temporaryPath,$mime,$dest)')
    && str_contains($normalizer,"'image/jpeg' => imagecreatefromjpeg(\$source)")
    && str_contains($normalizer,'ImageMetadataPolicy::assertAllowed($destination,$mime)')
    && !str_contains($privateMedia,'move_uploaded_file($temporaryPath,$dest)'),
    'Creator image path has no binary pass-through and rechecks normalized output');
$withdrawal=strstr($intake,'public function withdrawImage');
$withdrawal=is_string($withdrawal)?strstr($withdrawal,'public function attachImage',true):false;
$ok(is_string($withdrawal)
    && str_contains($withdrawal,"UPDATE ac_media SET review_status='rejected'")
    && str_contains($withdrawal,"'creator_image_withdrawn'")
    && str_contains($withdrawal,'FOR UPDATE')
    && !str_contains($withdrawal,'unlink(')
    && !str_contains($withdrawal,'DELETE FROM'),
    'Creator withdrawal is ownership-locked, audited, retained and cannot publish or delete evidence');
$ok(str_contains($intake,'public function pendingItems')
    && str_contains($intake,"m.review_status='pending'")
    && str_contains($intake,'LIMIT 2000'),
    'Creator pending media inventory is member-scoped and bounded by the account maximum');
$ok(str_contains($member,'enctype="multipart/form-data"')
    && str_contains($member,'name="creator_image"')
    && str_contains($member,'MemberSession::csrfValid')
    && str_contains($member,'Draft changed; reload your workspace.')
    && str_contains($member,'Nothing was approved or published.')
    && str_contains($member,'Normalize and store privately for moderation'),
    'Member route is CSRF/revision bound and states its private pending boundary');
$ok(str_contains($member,'name="action" value="withdraw_image"')
    && str_contains($member,'Withdraw pending image')
    && str_contains($member,'private evidence record was retained'),
    'Creator workspace exposes withdrawal with explicit retained-evidence language');
$ok(str_contains($setup,'CreatorMediaSchema::migrate($pdo)')
    && str_contains($setup,'Private creator media intake'),
    'Site setup installs and reports the creator media migration');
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
    'Signed database contract declares the additive migration append-only');

echo "Passed {$checks} private creator media boundary checks.\n";
