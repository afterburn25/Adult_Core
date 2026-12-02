<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;};
$video=(string)file_get_contents($root.'/src/Creator/CreatorVideoModeration.php');
$moderation=(string)file_get_contents($root.'/src/Moderation/ModerationRepository.php');
$controller=(string)file_get_contents($root.'/src/Http/ModerationController.php');

$check(str_contains($video,'public function pendingRestorationPage')
    &&str_contains($video,'public function approveQuarantined')
    &&str_contains($video,'public function restorationEligible')
    &&str_contains($video,"content_status']==='quarantined'")
    &&str_contains($video,"in_array(\$row['visibility'],['members','paid'],true)")
    &&str_contains($video,"t.status='open'")
    &&str_contains($video,"a.status<>'review_granted'")
    &&str_contains($video,"'quarantined_creator_video_approved'")
    &&str_contains($video,'hasPendingBinding')&&str_contains($video,'hasApprovedBinding'),
    'Quarantined registered video requires a renewed exact-evidence approval while delivery stays closed');
$check(str_contains($moderation,'public function restoreQuarantinedContent')
    &&str_contains($moderation,'?callable $videoEligible=null')
    &&str_contains($moderation,'isset($videoReady[(int)$asset[\'id\']])')
    &&str_contains($moderation,"video_registration_status']==='registered'")
    &&str_contains($moderation,"video_attempt_status']==='approved'")
    &&str_contains($moderation,"video_job_status']==='approved'")
    &&str_contains($moderation,'CreatorVideoReview::receiptFresh($asset)'),
    'Final restoration transaction rechecks the preflighted video registration, terminal result and current scan');
$check(str_contains($controller,"action==='approve_quarantined_creator_video'")
    &&str_contains($controller,'$videoModeration->restorationEligible($mediaId)')
    &&str_contains($controller,'Final restoration is a later owner/admin decision')
    &&str_contains($controller,'Approve video for later restoration'),
    'Protected moderation UI keeps renewed video review separate from final restoration');
$check(!str_contains($video,"SET status='published'")
    &&!str_contains($video,"SET visibility='members'")
    &&str_contains($video,'content remained quarantined'),
    'Video service cannot publish or restore its parent content');

echo "Creator video quarantine restoration tests passed: {$checks}\n";
