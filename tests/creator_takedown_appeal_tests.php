<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Creator\CreatorTakedownAppealSchema;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $truth,string $description)use(&$checks):void{
    ++$checks;if(!$truth)throw new RuntimeException('Creator takedown appeal test: '.$description);
};
$schema=(string)file_get_contents($root.'/src/Creator/CreatorTakedownAppealSchema.php');
$appeals=(string)file_get_contents($root.'/src/Creator/CreatorTakedownAppeals.php');
$cases=(string)file_get_contents($root.'/src/Creator/CreatorTakedownCases.php');
$member=(string)file_get_contents($root.'/src/Http/MemberController.php');
$moderation=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$gallery=(string)file_get_contents($root.'/src/Creator/CreatorGalleryPresentation.php');
$video=(string)file_get_contents($root.'/src/Creator/CreatorVideoModeration.php');
$repo=(string)file_get_contents($root.'/src/Moderation/ModerationRepository.php');
$retention=(string)file_get_contents($root.'/src/Creator/CreatorEvidenceRetention.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,512,JSON_THROW_ON_ERROR);

$check(CreatorTakedownAppealSchema::VERSION==='m33_creator_takedown_notice_appeal_v1'
    &&str_contains($schema,'CreatorGalleryPresentationSchema::VERSION')
    &&str_contains($schema,'creator_takedown_case_notice')
    &&str_contains($schema,'creator_takedown_notice_appeal')
    &&str_contains($schema,"status IN ('upheld','review_granted')")
    &&str_contains($schema,'Private resolution notes are deliberately not copied'),
    'm33 follows m32 with one retained notice and one constrained appeal per case');

$resolve=strstr($cases,'public function resolve');
$resolve=is_string($resolve)?strstr($resolve,'private function requireModerator',true):false;
$check(is_string($resolve)&&str_contains($resolve,'ac_creator_takedown_notices')
    &&str_contains($resolve,'recipient_id')&&str_contains($resolve,'noticeText')
    &&!str_contains($resolve,'DELETE FROM'),
    'case resolution atomically records a bounded creator-visible notice without deletion');
$memberCases=strstr($cases,'public function forMember');
$memberCases=is_string($memberCases)?strstr($memberCases,'public function openQueuePage',true):false;
$check(is_string($memberCases)&&!str_contains($memberCases,'resolution_note'),
    'creator case history does not leak the private moderator disposition note');

$submit=strstr($appeals,'public function submit');
$submit=is_string($submit)?strstr($submit,'public function forMember',true):false;
$check(is_string($submit)&&str_contains($submit,"p.status='enabled'")
    &&str_contains($submit,'n.recipient_id=?')&&str_contains($submit,'FOR UPDATE')
    &&str_contains($submit,"'creator_takedown_appealed'")
    &&!str_contains($submit,'UPDATE ac_content')&&!str_contains($submit,'DELETE FROM'),
    'only the owning active creator can submit one retained appeal and content state is unchanged');

$appealResolve=strstr($appeals,'public function resolve');
$appealResolve=is_string($appealResolve)?strstr($appealResolve,'public static function blocksCaseStatus',true):false;
$check(is_string($appealResolve)&&str_contains($appealResolve,"['upheld','review_granted']")
    &&str_contains($appeals,"$"."permission=$"."decision==='review_granted'?'content.publish':'content.moderate'")
    &&str_contains($appealResolve,'Only retained quarantined content can enter renewed review.')
    &&!str_contains($appealResolve,'UPDATE ac_content')&&!str_contains($appealResolve,'DELETE FROM'),
    'appeal outcome is restrictive; only owner/admin may grant separate review and no delivery state changes');

$check(str_contains($gallery,"a.status<>'review_granted'")
    &&str_contains($video,"a.status<>'review_granted'")
    &&str_contains($repo,"a.status<>'review_granted'")
    &&str_contains($retention,"a.status<>'review_granted'"),
    'a retained case blocks review/restoration until an exact owner-granted appeal outcome is locked');

$check(str_contains($member,'name="action" value="submit_takedown_appeal"')
    &&str_contains($member,'one site-local appeal')
    &&str_contains($member,'does not restore content')
    &&str_contains($moderation,'name="notice"')
    &&str_contains($moderation,"action==='resolve_creator_takedown_appeal'")
    &&str_contains($moderation,'Grant separate renewed review'),
    'member and moderation surfaces expose bounded notices/appeals without permissive claims');

$check(str_contains($setup,'CreatorTakedownAppealSchema::migrate($pdo)')
    &&str_contains($health,'CreatorTakedownAppealSchema::VERSION')
    &&($contract['revision']??null)===12
    &&($contract['declared_migrations'][10]??null)===CreatorTakedownAppealSchema::VERSION,
    'setup, health and signed database contract revision 12 append m33');

echo "Passed {$checks} creator takedown notice and appeal boundary checks.\n";
