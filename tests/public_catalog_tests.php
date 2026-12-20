<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';
require __DIR__.'/theme_generation_fixture.php';

use AdultCore\Http\PublicCatalogController;
use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\UI\Layout;
use AdultCore\Website\PublicCatalogSchema;
use AdultCore\Website\PublicCatalogs;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('Public catalog test failed: '.$label);++$checks;
};
$items=[
    ['key'=>'velvet-preview','title'=>'Velvet Preview','category'=>'Editorial','description'=>'A deliberately public gallery preview selected by the site owner.',
        'locked'=>false,'entry_action'=>'none','preview_asset_id'=>17,'preview_asset_sha256'=>str_repeat('a',64)],
    ['key'=>'after-hours','title'=>'After Hours','category'=>'Studio Notes','description'=>'A deliberately public video description with protected viewing boundaries.',
        'locked'=>true,'entry_action'=>'member_library','preview_asset_id'=>null,'preview_asset_sha256'=>null],
];
$projection=['items'=>$items,'categories'=>['Editorial','Studio Notes'],'page'=>1,'has_previous'=>false,'has_next'=>false,'category'=>'','search'=>''];

foreach(PublicCatalogs::SECTIONS as $section){
    $plain=Layout::site(ucfirst($section),'Published page body',[],'Fixture Site',false,[
        'public_catalog_active'=>true,'public_catalog'=>$projection,
    ],false,$section);
    $check(substr_count($plain,'data-public-catalog="'.$section.'"')===1
        &&str_contains($plain,'data-public-catalog-entry="velvet-preview"')
        &&str_contains($plain,'/public-catalog-asset/'.$section.'/velvet-preview/17')
        &&str_contains($plain,'href="/members/library"')
        &&!str_contains($plain,'public-teaser-snapshot'),$section.' plain route renders one core catalog only');
    $other=Layout::site('About','Public body',[],'Fixture Site',false,[
        'public_catalog_active'=>true,'public_catalog'=>$projection,
    ],false,'about');
    $check(!str_contains($other,'data-public-catalog')&&!str_contains($other,'Velvet Preview'),$section.' catalog cannot cross routes');
    $empty=Layout::site(ucfirst($section),'Published page body',[],'Fixture Site',false,[
        'public_catalog_active'=>true,'public_catalog'=>PublicCatalogs::presentation(null),
    ],false,$section);
    $check(str_contains($empty,'data-public-catalog-empty'),$section.' missing snapshot renders a truthful empty catalog');
}

$forged=$projection;$forged['items'][0]['private_url']='https://private.invalid';
$html=Layout::site('Galleries','Body',[],'Fixture',false,['public_catalog_active'=>true,'public_catalog'=>$forged],false,'galleries');
$check(str_contains($html,'data-public-catalog-empty')&&!str_contains($html,'Velvet Preview'),'unknown snapshot fields fail the component closed');
$unbound=$projection;$unbound['items'][0]['preview_asset_sha256']=null;
$html=Layout::site('Galleries','Body',[],'Fixture',false,['public_catalog_active'=>true,'public_catalog'=>$unbound],false,'galleries');
$check(str_contains($html,'data-public-catalog-empty')&&!str_contains($html,'/public-catalog-asset/'),
    'asset ID without its exact digest fails the whole presentation closed');
$forgedCount=$projection;$forgedCount['total']=14;$forgedCount['count']='FORGED_PRIVATE_COUNT';
$html=Layout::site('Galleries','Body',[],'Fixture',false,['public_catalog_active'=>true,'public_catalog'=>$forgedCount],false,'galleries');
$check(!str_contains($html,'FORGED_PRIVATE_COUNT')&&!str_contains($html,'Total entries')
    &&!str_contains($html,'data-public-catalog-total'),'unknown count fields cannot enter rendered public catalog DOM');
$check(!str_contains(Layout::site('Videos','Body',[],'Fixture',false,['public_catalog_active'=>true,'public_catalog'=>$projection],false,'videos'),'/members/library/'),
    'catalog never emits a media-specific protected route');

$themes=['midnight-luxury','red-velvet','neon-nights','pink-obsession','monochrome','cyber-afterdark'];
foreach($themes as $theme){
    $blueprint=json_decode((string)file_get_contents($root.'/themes/'.$theme.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
    foreach(PublicCatalogs::SECTIONS as $section){
        $presentation=ThemePublicPresentation::compose(themeGenerationFixture($theme,$blueprint),$section,null,static fn(int $id):bool=>false);
        $html=Layout::site(ucfirst($section),'Owner route body',[],'Fixture Site',false,[
            'theme_public_presentation'=>$presentation,'public_catalog_active'=>true,'public_catalog'=>$projection,
        ],false,$section);
        $expectedComponent=$section==='galleries'?'theme-v2-component-gallery-collections':'theme-v2-component-video-collections';
        $check(str_contains($html,'data-theme-schema="v2"')&&str_contains($html,$expectedComponent)
            &&substr_count($html,'data-public-catalog="'.$section.'"')===1,$theme.' '.$section.' v2 receives one core catalog');
    }
}
$blueprint=json_decode((string)file_get_contents($root.'/themes/midnight-luxury/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$blueprint['schema']='adult-core-theme-blueprint-v1';foreach($blueprint['pages'] as &$page){unset($page['profile'],$page['sections']);}unset($page);
foreach(PublicCatalogs::SECTIONS as $section){
    $presentation=ThemePublicPresentation::compose(themeGenerationFixture('midnight-luxury',$blueprint),$section,null,static fn(int $id):bool=>false);
    $html=Layout::site(ucfirst($section),'Owner body',[],'Fixture Site',false,[
        'theme_public_presentation'=>$presentation,'public_catalog_active'=>true,'public_catalog'=>$projection,
    ],false,$section);
    $check(str_contains($html,'data-theme-schema="v1"')&&substr_count($html,'data-public-catalog="'.$section.'"')===1,
        $section.' v1 receives one core catalog');
}

$repository=(string)file_get_contents($root.'/src/Website/PublicCatalogs.php');
$controller=(string)file_get_contents($root.'/src/Http/PublicCatalogController.php');
$assetController=(string)file_get_contents($root.'/src/Http/PublicCatalogAssetController.php');
$site=(string)file_get_contents($root.'/src/Website/PublicSite.php');
$layoutSource=(string)file_get_contents($root.'/src/UI/Layout.php');
$catalogStart=strpos($layoutSource,'private static function publicCatalogComponent');
$catalogEnd=strpos($layoutSource,'private static function professionalThemePage',$catalogStart===false?0:$catalogStart);
$catalogRenderer=$catalogStart!==false&&$catalogEnd!==false?substr($layoutSource,$catalogStart,$catalogEnd-$catalogStart):'';
$blueprintSource=(string)file_get_contents($root.'/src/Theme/ThemeBlueprintV2.php');
foreach(['ac_content','ac_media','ac_memberships','ac_tiers','ac_billing','ac_creator_videos'] as $privateTable){
    $check(!str_contains($repository,$privateTable),'repository never reads '.$privateTable);
}
$check(str_contains($repository,'ac_design_assets')&&str_contains($repository,'public_ok=1')
    &&str_contains($repository,"hash_file('sha256'")&&str_contains($repository,'PAGE_SIZE=12'),
    'repository binds approved bytes and bounded pagination');
$check(!str_contains($repository,'SELECT COUNT(*) FROM ac_public_catalogs')&&!str_contains($repository,"'total'=>"),
    'public projection exposes no total-count query or field');
$check($catalogRenderer!==''&&!str_contains($catalogRenderer,'count(')&&!str_contains(strtolower($catalogRenderer),'total'),
    'core catalog renderer cannot derive or render a snapshot total');
$check(str_contains($controller,'PublicCatalogs::PUBLISH_CONFIRMATION')&&str_contains($controller,'PublicCatalogs::UNPUBLISH_CONFIRMATION')
    &&str_contains($controller,'AdminSession::csrfValid')&&str_contains($controller,"RolePolicy::allows(\$admin['role'],'site.settings.manage')")
    &&str_contains($controller,'name="revision"')&&str_contains($controller,'published_revision'),
    'admin workflow retains role, CSRF, typed confirmation and optimistic revisions');
$check(str_contains($assetController,'PublicTeaserAssetController::streamAuthorized')
    &&str_contains($assetController,'([a-z0-9][a-z0-9-]{0,39})')
    &&str_contains($assetController,'[0-9]{0,17}'),'asset route binds section, public key and pre-cast bounded ID');
$check(str_contains($site,'PublicCatalogSchema::installed')&&str_contains($site,"['public_catalog_active']=false")
    &&str_contains($site,'PublicCatalogs::SECTIONS'),'public controller is empty until the additive schema and route resolve');
$check(!str_contains($blueprintSource,'public_catalog')&&!str_contains($blueprintSource,'preview_asset_sha256'),
    'signed theme grammar cannot select catalog data');

$adminRenderer=new PublicCatalogController($root);
$fragment=$adminRenderer->editorFragment([
    'section'=>'galleries','revision'=>3,'draft'=>$items,'published_revision'=>2,'published'=>$items,
    'assets'=>[['id'=>17,'mime'=>'image/png','byte_size'=>69]],
],true,['kind'=>'theme-studio','theme_id'=>'midnight-luxury'],'published');
$dom=new DOMDocument();$prior=libxml_use_internal_errors(true);
$loaded=$dom->loadHTML('<!doctype html><html><body>'.$fragment.'</body></html>',LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);
libxml_clear_errors();libxml_use_internal_errors($prior);$xpath=new DOMXPath($dom);$labelled=true;
$controls=$xpath->query('//input[not(@type="hidden")] | //textarea | //select');
if($controls===false)$labelled=false;else foreach($controls as $control){
    if(!$control instanceof DOMElement)continue;$id=$control->getAttribute('id');
    if(!(($id!==''&&$xpath->query('//label[@for="'.$id.'"]')->length>0)||$xpath->query('ancestor::label',$control)->length>0)){$labelled=false;break;}
}
$check($loaded&&$labelled&&$xpath->query('//input[@name="revision" and @value="3"]')->length===2
    &&$xpath->query('//input[@name="published_revision" and @value="2"]')->length===1
    &&$xpath->query('//form[@method="post" and @action="/admin/public-catalogs"]')->length===3
    &&$xpath->query('//input[@name="return_context" and @value="theme-studio"]')->length===3
    &&$xpath->query('//input[@name="theme_id" and @value="midnight-luxury"]')->length===3
    &&str_contains($fragment,'Public catalog snapshot published.')
    &&str_contains($fragment,'/admin/public-catalogs?section=galleries'),
    'compact catalog editor labels controls and binds revisions plus the closed Studio return context');
$returnLocation=new ReflectionMethod(PublicCatalogController::class,'returnLocation');
$check($returnLocation->invoke(null,['kind'=>'theme-studio','theme_id'=>'red-velvet'],'videos','published')
        ==='/admin/design/theme-slots?theme=red-velvet&page=videos&core_editor=public-catalogs&catalog_result=published#theme-studio-core-editor',
    'catalog Studio return is an exact same-origin route derived only from validated identifiers');

$check(PublicCatalogSchema::VERSION==='m45_public_catalog_snapshots_v1','m45 migration identity is append-only');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,32,JSON_THROW_ON_ERROR);
$check(($contract['revision']??null)===26&&array_slice($contract['declared_migrations']??[],-3)===[PublicCatalogSchema::VERSION,'m46_public_page_seo_v1','m47_design_image_retirement_journal_v1'],
    'signed database contract retains m45 before m46');
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,32,JSON_THROW_ON_ERROR);
$entry=array_values(array_filter($registry['migrations'],static fn(array $row):bool=>($row['id']??null)===PublicCatalogSchema::VERSION))[0]??null;
$check(($entry['id']??null)===PublicCatalogSchema::VERSION&&($entry['path']??null)==='src/Website/PublicCatalogSchema.php'
    &&hash_equals((string)($entry['sha256']??''),hash('sha256',str_replace("\r\n","\n",(string)file_get_contents($root.'/'.$entry['path'])))),
    'signed migration registry binds exact m45 lifecycle source');
fwrite(STDOUT,"Passed {$checks} explicit public catalog snapshot checks.\n");
