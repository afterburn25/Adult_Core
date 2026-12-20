<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';
require __DIR__.'/theme_generation_fixture.php';

use AdultCore\Membership\PublicMembership;
use AdultCore\Membership\PublicMembershipSchema;
use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\Http\TierController;
use AdultCore\UI\Layout;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('Public membership test failed: '.$label);++$checks;
};

$plain=Layout::site('Membership','Owner-published membership introduction',[],'Fixture Site',false,[
    'public_membership_names'=>['Founders <Circle>','Night & Day'],
],false,'membership');
$check(substr_count($plain,'data-public-membership-options')===1
    &&str_contains($plain,'Founders &lt;Circle&gt;')&&!str_contains($plain,'Founders <Circle>')
    &&strpos($plain,'Founders &lt;Circle&gt;')<strpos($plain,'Night &amp; Day'),
    'plain public page renders only escaped explicitly ordered tier names');
$check(!str_contains($plain,'$9.99')&&!str_contains($plain,'benefit')
    &&!str_contains($plain,'/members/library/')&&!str_contains($plain,'checkout'),
    'plain public component invents no price, benefit, private route or checkout claim');
$empty=Layout::site('Membership','Public body',[],'Fixture Site',false,[
    'public_membership_names'=>[],
],false,'membership');
$check(str_contains($empty,'data-public-membership-empty')
    &&str_contains($empty,'No membership options are currently published.'),
    'missing publication renders a truthful empty state');
$other=Layout::site('About','Public body',[],'Fixture Site',false,[
    'public_membership_names'=>['Must not cross routes'],
],false,'about');
$check(!str_contains($other,'data-public-membership-options')&&!str_contains($other,'Must not cross routes'),
    'forged membership data cannot cross into another public page');
$forged=Layout::site('Membership','Public body',[],'Fixture Site',false,[
    'public_membership_names'=>['Valid name',"unsafe\nname"],
],false,'membership');
$check(str_contains($forged,'data-public-membership-empty')&&!str_contains($forged,'Valid name'),
    'renderer fails the complete component closed for malformed caller data');

$blueprint=json_decode((string)file_get_contents($root.'/themes/midnight-luxury/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$presentation=ThemePublicPresentation::compose(themeGenerationFixture('midnight-luxury',$blueprint),'membership',null,static fn(int $id):bool=>false);
$themed=Layout::site('Membership','Owner-published body',[],'Fixture Site',false,[
    'theme_public_presentation'=>$presentation,
    'public_membership_names'=>['Founders <Circle>','Night Pass'],
],false,'membership');
$check(str_contains($themed,'data-theme-schema="v2"')
    &&str_contains($themed,'theme-v2-component-membership-comparison')
    &&substr_count($themed,'data-public-membership-options')===1
    &&str_contains($themed,'Founders &lt;Circle&gt;'),
    'Blueprint v2 comparison receives the same core-owned data component');
$v1=$blueprint;$v1['schema']='adult-core-theme-blueprint-v1';
foreach($v1['pages'] as &$v1Page){unset($v1Page['profile'],$v1Page['sections']);}unset($v1Page);
$v1Presentation=ThemePublicPresentation::compose(themeGenerationFixture('midnight-luxury',$v1),'membership',null,static fn(int $id):bool=>false);
$v1Themed=Layout::site('Membership','Owner-published v1 body',[],'Fixture Site',false,[
    'theme_public_presentation'=>$v1Presentation,
    'public_membership_names'=>['Night & Day','Founders <Circle>'],
],false,'membership');
$check(str_contains($v1Themed,'data-theme-schema="v1"')
    &&substr_count($v1Themed,'data-public-membership-options')===1
    &&strpos($v1Themed,'Night &amp; Day')<strpos($v1Themed,'Founders &lt;Circle&gt;')
    &&!str_contains($v1Themed,'Night & Day')&&!str_contains($v1Themed,'Founders <Circle>'),
    'actual Blueprint v1 membership composition renders one escaped ordered core snapshot');
$v1AboutPresentation=ThemePublicPresentation::compose(themeGenerationFixture('midnight-luxury',$v1),'about',null,static fn(int $id):bool=>false);
$v1About=Layout::site('About','Owner-published v1 body',[],'Fixture Site',false,[
    'theme_public_presentation'=>$v1AboutPresentation,
    'public_membership_names'=>['Must remain scoped'],
],false,'about');
$check(!str_contains($v1About,'data-public-membership-options')&&!str_contains($v1About,'Must remain scoped'),
    'Blueprint v1 membership data remains route-scoped');
$blueprintSource=(string)file_get_contents($root.'/src/Theme/ThemeBlueprintV2.php');
$check(!str_contains($blueprintSource,'public_membership')
    &&!str_contains($blueprintSource,'membership_tiers'),
    'signed Blueprint v2 grammar gains no package-controlled membership data token');

$repository=(string)file_get_contents($root.'/src/Membership/PublicMembership.php');
$controller=(string)file_get_contents($root.'/src/Http/TierController.php');
$site=(string)file_get_contents($root.'/src/Website/PublicSite.php');
$check(str_contains($repository,"SELECT id FROM ac_membership_tiers WHERE is_active=1")
    &&str_contains($repository,'publishedNames')
    &&!str_contains($repository,'TierPlanDrafts')&&!str_contains($repository,'ac_content'),
    'public reader rechecks only tier eligibility and never reads plan or private content metadata');
$tupleCheck=new ReflectionMethod(PublicMembership::class,'assertPublicationTuple');
foreach([
    ['revision'=>'2','published_revision'=>null,'published_json'=>'[{"id":1,"name":"Unsafe"}]','published_at'=>null],
    ['revision'=>'2','published_revision'=>'2','published_json'=>'[{"id":1,"name":"Unsafe"}]','published_at'=>null],
    ['revision'=>'2','published_revision'=>'3','published_json'=>'[{"id":1,"name":"Unsafe"}]','published_at'=>'2030-01-01 00:00:00'],
] as $malformedTuple){
    try{$tupleCheck->invoke(null,$malformedTuple);throw new RuntimeException('accepted');}
    catch(ReflectionException $e){throw $e;}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','malformed publication tuple fails closed before public decode');}
}
$tupleCheck->invoke(null,[
    'revision'=>'3','published_revision'=>'2','published_json'=>'[{"id":1,"name":"Safe"}]',
    'published_at'=>'2030-01-01 00:00:00',
]);
$check(true,'coherent retained publication tuple remains readable after a later private draft revision');
$check(str_contains($controller,'PublicMembership::PUBLISH_CONFIRMATION')
    &&str_contains($controller,'PublicMembership::UNPUBLISH_CONFIRMATION')
    &&str_contains($repository,"PUBLISH_CONFIRMATION='PUBLISH MEMBERSHIP NAMES'")
    &&str_contains($repository,"UNPUBLISH_CONFIRMATION='UNPUBLISH MEMBERSHIP NAMES'")
    &&str_contains($controller,'name="revision"')&&str_contains($controller,'published_revision'),
    'admin workflow exposes typed confirmation and optimistic revision fields');
$adminRenderer=new ReflectionMethod(TierController::class,'publicSnapshotHtml');
$adminFragment=$adminRenderer->invoke(new TierController($root),[
    'revision'=>4,
    'draft_ids'=>[7],
    'tiers'=>[
        ['id'=>7,'name'=>'Founders <Circle>','is_active'=>1],
        ['id'=>8,'name'=>'Inactive & Private','is_active'=>0],
    ],
    'published'=>[],
    'published_revision'=>null,
],true,'csrf-fixture');
$adminDom=new DOMDocument();
$priorLibxml=libxml_use_internal_errors(true);
$loaded=$adminDom->loadHTML('<!doctype html><html><body>'.$adminFragment.'</body></html>',LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);
libxml_clear_errors();libxml_use_internal_errors($priorLibxml);
$adminXpath=new DOMXPath($adminDom);
$visibleControls=$adminXpath->query('//input[not(@type="hidden")] | //textarea | //select');
$labelled=true;
if($visibleControls===false){$labelled=false;}
else foreach($visibleControls as $control){
    if(!$control instanceof DOMElement)continue;
    $id=$control->getAttribute('id');
    $hasFor=$id!==''&&$adminXpath->query('//label[@for="'.$id.'"]')->length>0;
    $hasAncestor=$adminXpath->query('ancestor::label',$control)->length>0;
    $hasAria=$control->getAttribute('aria-label')!==''||$control->getAttribute('aria-labelledby')!=='';
    if(!$hasFor&&!$hasAncestor&&!$hasAria){$labelled=false;break;}
}
$foundersCheckbox=$adminXpath->query('//input[@type="checkbox" and @name="tier_ids[]" and @value="7"]')->item(0);
$inactiveCheckbox=$adminXpath->query('//input[@type="checkbox" and @name="tier_ids[]" and @value="8"]')->item(0);
$check($loaded&&$labelled&&$visibleControls!==false&&$visibleControls->length===5
    &&$foundersCheckbox instanceof DOMElement
    &&$foundersCheckbox->getAttribute('aria-label')==='Include Founders <Circle> in the public membership snapshot'
    &&$inactiveCheckbox instanceof DOMElement
    &&$inactiveCheckbox->getAttribute('aria-label')==='Include Inactive & Private in the public membership snapshot'
    &&$inactiveCheckbox->hasAttribute('disabled'),
    'rendered public snapshot form gives every visible control an exact accessible name');
$check(str_contains($site,'$slug===\'membership\'')&&str_contains($site,"['public_membership_names']=[]")
    &&str_contains($site,'PublicMembershipSchema::installed'),
    'public controller loads optional data only after the published membership route resolves');
$check(PublicMembershipSchema::VERSION==='m43_public_membership_snapshot_v1',
    'm43 has a stable append-only migration identity');

$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,32,JSON_THROW_ON_ERROR);
$check(($contract['revision']??null)===26&&array_slice($contract['declared_migrations']??[],-5)===[PublicMembershipSchema::VERSION,'m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1'],
    'signed database contract retains m43 before appended m44');
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,32,JSON_THROW_ON_ERROR);
$entry=array_values(array_filter($registry['migrations'],static fn(array $row):bool=>($row['id']??null)===PublicMembershipSchema::VERSION))[0]??null;
$check(($entry['id']??null)===PublicMembershipSchema::VERSION
    &&($entry['path']??null)==='src/Membership/PublicMembershipSchema.php'
    &&($entry['verify_forward']??null)==='verifyForward'&&($entry['rollback']??null)==='rollback',
    'signed migration registry binds the exact m43 lifecycle');

fwrite(STDOUT,"Passed {$checks} public membership snapshot checks.\n");
