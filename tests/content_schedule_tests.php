<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Media\ContentScheduleSchema;
use AdultCore\Media\ContentSchedules;

$root=dirname(__DIR__);$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('Scheduled publication test failed: '.$label);++$checks;};
$now=new DateTimeImmutable('2030-01-01 00:00:00',new DateTimeZone('UTC'));
$check(ContentSchedules::parseScheduledAt('2030-01-01T00:05',$now)==='2030-01-01 00:05:00','valid UTC datetime-local value canonicalizes');
foreach(['2029-12-31T23:59','2031-01-03T00:01','2030-02-30T10:00','2030-01-01 00:05'] as $bad){try{ContentSchedules::parseScheduledAt($bad,$now);throw new RuntimeException('accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='accepted','malformed or out-of-window time fails closed');}}
$controller=(string)file_get_contents($root.'/src/Http/AdminContentLibraryController.php');$runner=(string)file_get_contents($root.'/src/Media/ScheduledPublicationRunner.php');$cli=(string)file_get_contents($root.'/scripts/publish-scheduled-content.php');
$check(str_contains($controller,"RolePolicy::allows(\$admin['role'],'content.publish')")&&str_contains($controller,'AdminSession::csrfValid'),'mutations require publisher permission and CSRF');
$check(str_contains($runner,'publishDraft')&&str_contains($runner,'publicationEligible'),'due runner delegates to final content and Pro video publication authorities');
$check(str_contains($cli,'InstallationGate::READY')&&str_contains($cli,'->run(10)'),'installed CLI is readiness-gated and bounded');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,512,JSON_THROW_ON_ERROR);
$check(($contract['revision']??null)===26&&array_slice($contract['declared_migrations']??[],-7)===[ContentScheduleSchema::VERSION,'m42_global_navigation_builder_v1','m43_public_membership_snapshot_v1','m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1'],'signed DB contract retains m41 before appended migrations');
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,512,JSON_THROW_ON_ERROR);$entry=null;
foreach($registry['migrations'] as $candidate)if(($candidate['id']??null)===ContentScheduleSchema::VERSION)$entry=$candidate;
$schema=(string)file_get_contents($root.'/src/Media/ContentScheduleSchema.php');
$check(($entry['id']??null)===ContentScheduleSchema::VERSION&&($entry['path']??null)==='src/Media/ContentScheduleSchema.php'
    &&($entry['sha256']??null)===hash('sha256',str_replace(["\r\n","\r"],"\n",$schema))
    &&($entry['verify_forward']??null)==='verifyForward'&&($entry['rollback']??null)==='rollback'
    &&($entry['verify_rollback']??null)==='verifyRollback','signed registry binds exact m41 source and inverse verifiers');
echo "Passed {$checks} scheduled publication boundary checks.\n";
