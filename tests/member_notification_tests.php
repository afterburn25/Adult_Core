<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Member\MemberNotificationSchema;
use AdultCore\Member\MemberNotifications;

$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void {
    if (!$ok) throw new RuntimeException('Member notification test failed: '.$label);
    ++$checks;
};

$root=dirname(__DIR__);
$check(MemberNotificationSchema::VERSION==='m39_member_onsite_notifications_v1',
    'notification schema has an explicit additive identity');
$schema=(string)file_get_contents($root.'/src/Member/MemberNotificationSchema.php');
$digest=hash('sha256',str_replace("\r\n","\n",$schema));
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,32,JSON_THROW_ON_ERROR);
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,16,JSON_THROW_ON_ERROR);
$entry=array_values(array_filter($registry['migrations'],static fn(array $row):bool=>($row['id']??null)===MemberNotificationSchema::VERSION))[0]??null;
$check(is_array($entry) && $entry['id']===MemberNotificationSchema::VERSION
    && $entry['path']==='src/Member/MemberNotificationSchema.php'
    && hash_equals($digest,(string)$entry['sha256'])
    && $entry['verify_forward']==='verifyForward' && $entry['rollback']==='rollback'
    && $entry['verify_rollback']==='verifyRollback',
    'signed migration registry binds notification schema and complete inverse protocol');
$check(array_slice($contract['declared_migrations']??[],-9)===[MemberNotificationSchema::VERSION,'m40_theme_customization_persistence_v1','m41_content_scheduled_publication_v1','m42_global_navigation_builder_v1','m43_public_membership_snapshot_v1','m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1']
    && ($contract['revision']??0)===26,
    'signed database contract appends notification schema');

$csrf=str_repeat('a',64);
$disabled=MemberNotifications::render(
    ['enabled'=>false,'last_seen_event_id'=>0,'revision'=>0],[],$csrf
);
$check(str_contains($disabled,'On-site new-content notices are currently off.')
    && str_contains($disabled,'No email, push message, provider contact or public activity feed')
    && str_contains($disabled,'name="revision" value="0"')
    && !str_contains($disabled,'mark_read'),
    'default-off notification view is explicit and has no fictional delivery');
$enabled=MemberNotifications::render(
    ['enabled'=>true,'last_seen_event_id'=>1,'revision'=>3],
    [[
        'event_id'=>2,'content_id'=>19,'title'=>'Private <title> & notice',
        'visibility'=>'members','event_type'=>'published','created_at'=>'2026-12-04 12:00:00',
    ]],$csrf
);
$check(str_contains($enabled,'Private &lt;title&gt; &amp; notice')
    && !str_contains($enabled,'Private <title>')
    && str_contains($enabled,'href="/members/library/19"')
    && str_contains($enabled,'name="action" value="mark_read"')
    && str_contains($enabled,'name="revision" value="3"'),
    'authorized notification renderer escapes titles and uses guarded gallery route');
foreach ([
    [['enabled'=>true,'last_seen_event_id'=>0,'revision'=>-1],[],$csrf],
    [['enabled'=>true,'last_seen_event_id'=>0,'revision'=>1],[],'bad'],
] as $invalid) {
    try {
        MemberNotifications::render(...$invalid);
        throw new RuntimeException('Invalid notification view accepted.');
    } catch (RuntimeException $error) {
        $check($error->getMessage()!=='Invalid notification view accepted.',
            'invalid notification view is refused');
    }
}

$controller=(string)file_get_contents($root.'/src/Http/MemberController.php');
$moderation=(string)file_get_contents($root.'/src/Moderation/ModerationRepository.php');
$router=(string)file_get_contents($root.'/public/index.php');
$layout=(string)file_get_contents($root.'/src/UI/Layout.php');
$check(str_contains($router,"'/members/notifications'")
    && str_contains($controller,"$"."path === '/members/notifications'")
    && str_contains($controller,'MemberSession::csrfValid')
    && str_contains($controller,'MemberNotificationSchema::installed'),
    'notification route remains behind existing member session, CSRF and setup gates');
$check(str_contains($moderation,"recordContentEvent($"."this->pdo,$"."contentId,'published')")
    && str_contains($moderation,"recordContentEvent($"."this->pdo,$"."contentId,'restored')"),
    'controlled publication and restoration record events in their existing transaction');
$check(str_contains($layout,"'/members/notifications','Notifications'")
    && !str_contains($controller,'EmailDelivery::sendNotification')
    && !str_contains($controller,'push'),
    'member dashboard exposes on-site settings without an unaccepted delivery adapter');

echo "Passed {$checks} member notification boundary checks.\n";
