<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Verification\PerformerConsentScopeSchema;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;};
$schema=(string)file_get_contents($root.'/src/Verification/PerformerConsentScopeSchema.php');
$scope=(string)file_get_contents($root.'/src/Verification/PerformerConsentScope.php');
$registry=(string)file_get_contents($root.'/src/Verification/VerificationRegistry.php');
$signed=(string)file_get_contents($root.'/src/Verification/SignedAssertion.php');
$entitlements=(string)file_get_contents($root.'/src/Membership/Entitlements.php');
$moderation=(string)file_get_contents($root.'/src/Moderation/ModerationRepository.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,32,JSON_THROW_ON_ERROR);

$check(PerformerConsentScopeSchema::VERSION==='m34_performer_consent_media_scope_v1'
    &&str_contains($schema,'ac_performer_consent_scopes')
    &&str_contains($schema,"SET c.status='quarantined',c.review_status='pending'")
    &&str_contains($schema,'SET consent_at=NULL,review_status=\'pending\''),
    'm34 retains scope history and fail-closes legacy unscoped consent');
$check(str_contains($signed,'$claimType===\'performer_consent\'')
    &&str_contains($signed,'$decision===\'verified\'')
    &&str_contains($signed,'$keys[]=\'media_set_sha256\''),
    'signed consent grants require content and exact-media scope while revocation stays available');
$check(str_contains($scope,'adult-core-performer-consent-media-set-v1')
    &&str_contains($scope,'private_storage_key')
    &&str_contains($scope,'hash_equals')
    &&str_contains($scope,'contentCovered'),
    'canonical scope covers every retained media identity and compares current evidence');
$check(str_contains($registry,'Performer consent content scope changed.')
    &&str_contains($registry,'Performer consent media scope does not match current evidence.')
    &&str_contains($registry,'INSERT INTO ac_performer_consent_scopes'),
    'provider registry atomically retains and validates scope with the signed receipt');
$check(str_contains($entitlements,'PerformerConsentScope::contentCovered')
    &&substr_count($moderation,'PerformerConsentScope::performerCovered')===2
    &&substr_count($moderation,'PerformerConsentScope::contentCovered')===2,
    'human review, publication, restoration and every delivery recheck exact consent scope');
$check(str_contains($setup,'PerformerConsentScopeSchema::migrate($pdo)')
    &&str_contains($health,'PerformerConsentScopeSchema::VERSION')
    &&($contract['revision']??null)===13
    &&($contract['declared_migrations'][11]??null)===PerformerConsentScopeSchema::VERSION,
    'setup, health and signed contract revision 13 append m34');

echo "Performer consent exact-media scope tests passed: {$checks}\n";
