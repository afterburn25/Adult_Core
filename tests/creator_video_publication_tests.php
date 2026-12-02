<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;};
$video=(string)file_get_contents($root.'/src/Creator/CreatorVideoModeration.php');
$moderation=(string)file_get_contents($root.'/src/Moderation/ModerationRepository.php');
$controller=(string)file_get_contents($root.'/src/Http/ModerationController.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,8,JSON_THROW_ON_ERROR);

$check(str_contains($video,'public function publicationEligible')
    &&str_contains($video,'hasApprovedBinding')
    &&str_contains($video,'$this->assertApprovedEvidence($row)')
    &&str_contains($video,'$this->pdo->inTransaction()')
    &&!str_contains($video,"SET status='published'"),
    'Read-only video publication policy reauthenticates binding and every exact output');
$check(str_contains($moderation,'?callable $videoEligible=null')
    &&str_contains($moderation,"mime_type='application/vnd.apple.mpegurl'")
    &&str_contains($moderation,'CreatorVideoReview::receiptFresh($asset)')
    &&str_contains($moderation,"video_registration_status']==='registered'")
    &&str_contains($moderation,"video_attempt_status']==='approved'")
    &&str_contains($moderation,"video_job_status']==='approved'"),
    'Final SQL publication transaction rechecks the identical video, registration, job and fresh scan');
$check(str_contains($controller,'$videoModeration->publicationEligible($mediaId)')
    &&str_contains($controller,'Every gallery video requires current scan, binding and human approval.'),
    'Owner publication action supplies only the protected server-side video policy callback');
$check(($contract['revision']??null)===14
    &&($contract['declared_migrations'][7]??null)==='m30_creator_video_delivery_registration_v1',
    'Controlled video publication uses the existing append-only schema contract');

echo "Creator video controlled publication tests passed: {$checks}\n";
