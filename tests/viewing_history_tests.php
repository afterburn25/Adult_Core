<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Member\ViewingHistory;
use AdultCore\Member\ViewingHistorySchema;
use AdultCore\Member\MemberCollectionsSchema;

$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{if(!$ok)throw new RuntimeException('Viewing history regression: '.$message);$checks++;};
$root=dirname(__DIR__);
$schema=(string)file_get_contents($root.'/src/Member/ViewingHistorySchema.php');
$service=(string)file_get_contents($root.'/src/Member/ViewingHistory.php');
$controller=(string)file_get_contents($root.'/src/Http/MemberController.php');
$router=(string)file_get_contents($root.'/public/index.php');
$layout=(string)file_get_contents($root.'/src/UI/Layout.php');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,16,JSON_THROW_ON_ERROR);
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,16,JSON_THROW_ON_ERROR);

$check(ViewingHistorySchema::VERSION==='m38_member_viewing_history_v1','reserved append-only migration identity');
$check(str_contains($schema,'MemberCollectionsSchema::VERSION')&&str_contains($schema,'verifyForward')&&str_contains($schema,'verifyRollback'),
    'm38 follows merged m37 and retains complete rehearsal methods');
$historyTableStart=strpos($schema,'ac_member_viewing_history (');
$check(is_int($historyTableStart)&&!preg_match('/(title|storage|provider|media_key)/i',substr($schema,$historyTableStart,700)),'history schema stores no descriptive or storage metadata');
$check(($contract['revision']??null)===26
    &&array_slice($contract['declared_migrations']??[],-11)===[MemberCollectionsSchema::VERSION,ViewingHistorySchema::VERSION,'m39_member_onsite_notifications_v1','m40_theme_customization_persistence_v1','m41_content_scheduled_publication_v1','m42_global_navigation_builder_v1','m43_public_membership_snapshot_v1','m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1'],
    'signed schema contract retains m38 after m37 before appended m39');
$entry=array_values(array_filter($registry['migrations'],static fn(array $row):bool=>($row['id']??null)===ViewingHistorySchema::VERSION))[0]??null;
$check(($entry['id']??null)===ViewingHistorySchema::VERSION&&($entry['verify_forward']??null)==='verifyForward'&&($entry['verify_rollback']??null)==='verifyRollback','signed migration registry has complete protocol');
$check(str_contains($controller,'recordAuthorizedView')&&strpos($controller,'recordAuthorizedView')>strpos($controller,'if ($gallery===null)'),'recording follows successful gallery authorization');
$check(str_contains($controller,'MemberSession::csrfValid')&&str_contains($controller,"['enable','clear','disable']"),'privacy mutations require CSRF and exact actions');
$check(str_contains($router,"'/members/history'")&&str_contains($controller,"$"."path === '/members/history'"),
    'installed public router hands the private history route to the member controller');
$check(str_contains($layout,"'/members/history','Viewing history'"),
    'member account dashboard exposes the privacy control directly');
$html=ViewingHistory::render(false,[],'csrf<token>');
$check(str_contains($html,'off until you enable it')&&str_contains($html,'Enable viewing history')&&!str_contains($html,'Recently viewed'),'default-off UI is explicit');
$html=ViewingHistory::render(true,[['id'=>9,'title'=>'Private <script>title','viewed_at'=>'2026-12-04 01:02:03']],'csrf');
$check(str_contains($html,'Clear viewing history')&&str_contains($html,'Turn off and clear')&&str_contains($html,'Private &lt;script&gt;title')&&!str_contains($html,'Private <script>'),'controls and private titles render safely');
$check(str_contains($service,'canView($userId,$id)')&&substr_count($service,'canView($userId,$id)')>=2,'recent rows are authorized before and after title lookup');
$check(str_contains($service,"WHERE user_id=?")&&str_contains($service,'DELETE FROM ac_member_viewing_history WHERE user_id=?'),'reads and erasure remain member scoped');
$check(str_contains($service,"status IN ('pending','active')"),
    'signed-in pending members may control privacy without gaining content entitlement');

echo "Passed {$checks} viewing-history privacy checks.\n";
