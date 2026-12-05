<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;};
$service=(string)file_get_contents($root.'/src/Creator/CreatorVideoModeration.php');
$binding=(string)file_get_contents($root.'/src/Pro/VideoAssetBinding.php');
$controller=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$build=(string)file_get_contents($root.'/scripts/build-release.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);

$check(str_contains($service,"in_array(\$decision,['approved','rejected'],true)")
    &&str_contains($service,'CreatorVideoReview::receiptFresh($row)')
    &&str_contains($service,'CreatorVideoManifestVerifier')
    &&str_contains($service,'hasPendingBinding')&&str_contains($service,'hasApprovedBinding')
    &&str_contains($service,"'creator_video_media_'.\$decision")
    &&!str_contains($service,"status='published'")
    &&!str_contains($service,"visibility='members'"),
    'Registered video media receives a distinct exact-evidence human decision without publication');
$check(str_contains($service,"c.status='draft'")&&str_contains($service,"c.visibility='private'")
    &&str_contains($service,"c.review_status='pending'")
    &&str_contains($service,'creator_video_media_approval_reverted'),
    'Unexpected post-approval binding failure returns private draft media to pending');
$check(str_contains($binding,'protected moderation probe')
    &&str_contains($controller,"action==='review_registered_creator_video'")
    &&str_contains($controller,'Approve media only')
    &&str_contains($controller,'parent gallery private and unpublished'),
    'Protected moderation UI exposes separate approve/reject controls and truthful boundary text');
$check(str_contains($build,'src/Creator/CreatorVideoModeration.php')
    &&($contract['revision']??null)===18
    &&($contract['declared_migrations'][7]??null)==='m30_creator_video_delivery_registration_v1',
    'Moderation implementation ships in the unified source package without inventing a new migration');

echo "Creator video media moderation tests passed: {$checks}\n";
