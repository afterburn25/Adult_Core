<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorEvidenceRetentionSchema;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $truth,string $description)use(&$checks):void{
    ++$checks;if(!$truth)throw new RuntimeException('Creator retention test: '.$description);
};
$schema=(string)file_get_contents($root.'/src/Creator/CreatorEvidenceRetentionSchema.php');
$service=(string)file_get_contents($root.'/src/Creator/CreatorEvidenceRetention.php');
$controller=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,512,JSON_THROW_ON_ERROR);

$check(CreatorEvidenceRetentionSchema::VERSION==='m31_creator_evidence_retention_holds_v1'
    &&str_contains($schema,'creator_content_active_hold')
    &&str_contains($schema,"status='active'")
    &&str_contains($schema,"status='released'")
    &&str_contains($schema,'release_note IS NOT NULL'),
    'm31 permits one active hold and retains a constrained release record');
$check(str_contains($service,"RolePolicy::allows((string)$"."q->fetchColumn(),'content.publish')")
    &&str_contains($service,'FOR UPDATE')
    &&str_contains($service,"'creator_evidence_hold_placed'")
    &&str_contains($service,"'creator_evidence_hold_released'"),
    'only locked owner/admin transitions are separately audited');
$check(str_contains($service,"'external_retention_policy_verified'=>false")
    &&str_contains($service,"'jurisdictional_review_verified'=>false")
    &&str_contains($service,"'erasure_permitted'=>false")
    &&!str_contains($service,'unlink(')
    &&!str_contains($service,'DELETE FROM'),
    'assessment inventories evidence but cannot delete or authorize erasure');
$check(str_contains($controller,'place_creator_evidence_hold')
    &&str_contains($controller,'release_creator_evidence_hold')
    &&str_contains($controller,'Releasing a hold keeps its history and does not authorize erasure')
    &&str_contains($setup,'Creator evidence-retention holds'),
    'authenticated moderation and setup surfaces expose the explicit fail-closed boundary');
$check(($contract['revision']??null)===11
    &&($contract['declared_migrations'][8]??null)===CreatorEvidenceRetentionSchema::VERSION,
    'signed database contract retains m31 at revision 11');

echo "Passed {$checks} creator evidence-retention boundary checks.\n";
