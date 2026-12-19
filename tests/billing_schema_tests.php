<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Billing\BillingSchema;

$checks=0;
$check=static function(bool $condition,string $message)use(&$checks):void{
    if(!$condition)throw new RuntimeException('Billing schema regression: '.$message);
    $checks++;
};
$root=dirname(__DIR__);
$schema=(string)file_get_contents($root.'/src/Billing/BillingSchema.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$milestones=(string)file_get_contents($root.'/src/Support/ReleaseMilestones.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,16,JSON_THROW_ON_ERROR);

$check(BillingSchema::VERSION==='m35_verified_billing_lifecycle_v1',
    'stable additive migration version');
$check(str_contains($schema,'PerformerConsentScopeSchema::VERSION')
    &&str_contains($schema,'WebhookInbox::migrate($pdo)')
    &&str_contains($schema,'PurchaseLifecycle::migrate($pdo)')
    &&str_contains($schema,'SubscriptionLifecycle::migrate($pdo)')
    &&str_contains($schema,'SubscriptionCancellationRequests::migrate($pdo)')
    &&str_contains($schema,'CancellationDispatch::migrate($pdo)'),
    'migration provisions the complete existing provider-neutral lifecycle in dependency order');
$check(!str_contains($schema,'enabled=true')&&!str_contains($schema,'checkout'),
    'schema installation does not activate a processor or checkout');
$check(str_contains($setup,'BillingSchema::migrate($pdo)')
    &&str_contains($setup,"'Verified billing lifecycle storage'=>BillingSchema::VERSION")
    &&str_contains($health,'BillingSchema::VERSION'),
    'normal setup and health require the installed schema');
$check(($contract['revision']??null)===26
    &&array_slice($contract['declared_migrations']??[],-14)===[
        'm34_performer_consent_media_scope_v1','m35_verified_billing_lifecycle_v1',
        'm36_staff_mfa_password_recovery_v1','m37_member_favorites_collections_v1',
        'm38_member_viewing_history_v1','m39_member_onsite_notifications_v1','m40_theme_customization_persistence_v1','m41_content_scheduled_publication_v1','m42_global_navigation_builder_v1','m43_public_membership_snapshot_v1','m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1'],
    'signed contract retains billing history before appended m39 and m40');
$check(str_contains($milestones,'installed default-off billing lifecycle storage')
    &&str_contains($milestones,'default-off HTTPS canonical adapter ingress')
    &&str_contains($milestones,'Owner-selected adult-content-compatible processor'),
    'release matrix records internal progress without claiming provider acceptance');

echo "Passed {$checks} installed billing schema checks.\n";
