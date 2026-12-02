<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoRegistrationSchema;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;};
$schema=(string)file_get_contents($root.'/src/Creator/CreatorVideoRegistrationSchema.php');
$service=(string)file_get_contents($root.'/src/Creator/CreatorVideoRegistration.php');
$binding=(string)file_get_contents($root.'/src/Pro/VideoAssetBinding.php');
$script=(string)file_get_contents($root.'/scripts/register-creator-video.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);

$check(CreatorVideoRegistrationSchema::VERSION==='m30_creator_video_delivery_registration_v1'
    &&str_contains($schema,'CreatorVideoReviewSchema::VERSION')
    &&str_contains($schema,'ac_creator_video_registrations')
    &&str_contains($schema,"'registering','registered','failed'")
    &&str_contains($schema,'FOREIGN KEY (media_id) REFERENCES ac_media(id)'),
    'm30 adds one crash-recoverable registration ledger per approved attempt and pending media row');
$check(str_contains($service,"job_status']!=='approved'")
    &&str_contains($service,"owner_decision']!=='approved'")
    &&str_contains($service,'CreatorVideoReview::receiptFresh($row)')
    &&str_contains($service,'CreatorVideoManifestVerifier')
    &&str_contains($service,"VALUES (?,?,?,'pending')")
    &&str_contains($service,'hasPendingBinding')
    &&!str_contains($service,"review_status='approved'")
    &&!str_contains($service,"status='published'"),
    'Only fresh clean owner-approved exact outputs can become pending bound media, never approved or published media');
$check(str_contains($binding,'public function hasPendingBinding')
    &&str_contains($binding,"return \$this->binding(\$id,'approved');")
    &&str_contains($binding,"\$this->binding(\$assetId,'pending')"),
    'Pending recovery authentication is separate from all approved delivery readers');
$check(str_contains($script,'--job-id JOB_ID --actor-id OWNER_ID')
    &&str_contains($script,'No approval, entitlement, or publication occurred.')
    &&str_contains($setup,'CreatorVideoRegistrationSchema::migrate($pdo)')
    &&str_contains($health,'CreatorVideoRegistrationSchema::VERSION')
    &&($contract['revision']??null)===10
    &&($contract['declared_migrations'][7]??null)===CreatorVideoRegistrationSchema::VERSION,
    'Trusted CLI, setup, health and signed revision 10 contract expose the narrow m30 boundary');

echo "Creator video registration tests passed: {$checks}\n";
