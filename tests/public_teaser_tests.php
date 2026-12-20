<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';
require __DIR__.'/theme_generation_fixture.php';

use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\UI\Layout;
use AdultCore\Http\PublicTeaserController;
use AdultCore\Website\PublicTeaserSchema;
use AdultCore\Website\PublicTeasers;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('Public teaser test failed: '.$label);++$checks;
};
$items=[
    ['title'=>'Studio public preview','summary'=>'An editorial preview selected for public visitors.','preview_asset_id'=>17,'preview_asset_sha256'=>str_repeat('a',64)],
    ['title'=>'Featured public preview','summary'=>'A public preview selected by the site owner.','preview_asset_id'=>null,'preview_asset_sha256'=>null],
];

foreach(PublicTeasers::SECTIONS as $section){
    $plain=Layout::site(ucfirst($section),'Published page body',[],'Fixture Site',false,[
        'public_teasers'=>$items,
    ],false,$section);
    $check(substr_count($plain,'data-public-teaser-snapshot="'.$section.'"')===1
        &&str_contains($plain,'Studio public preview')
        &&str_contains($plain,'/public-teaser-asset/'.$section.'/17'),
        $section.' plain page renders one escaped route-bound snapshot');
    $other=Layout::site('About','Public body',[],'Fixture Site',false,['public_teasers'=>$items],false,'about');
    $check(!str_contains($other,'data-public-teaser-snapshot')&&!str_contains($other,'Studio public preview'),
        $section.' snapshot cannot cross into another public route');
    $empty=Layout::site(ucfirst($section),'Published page body',[],'Fixture Site',false,['public_teasers'=>[]],false,$section);
    $check(str_contains($empty,'data-public-teaser-empty'),$section.' missing publication renders truthful empty state');
}

$forged=Layout::site('Galleries','Public body',[],'Fixture Site',false,['public_teasers'=>[
    ['title'=>'Studio public preview','summary'=>'An editorial preview selected for public visitors.','preview_asset_id'=>null,'preview_asset_sha256'=>null],
    ['title'=>'Pay ten dollars','summary'=>'A public preview selected by the site owner.','preview_asset_id'=>null,'preview_asset_sha256'=>null],
]],false,'galleries');
$check(str_contains($forged,'data-public-teaser-empty')&&!str_contains($forged,'Studio public preview'),
    'one malformed caller item fails the entire component closed');

$themes=['midnight-luxury','neon-nights','red-velvet','pink-obsession','monochrome','cyber-afterdark'];
foreach($themes as $theme){
    $blueprint=json_decode((string)file_get_contents($root.'/themes/'.$theme.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
    foreach(PublicTeasers::SECTIONS as $section){
        $presentation=ThemePublicPresentation::compose(themeGenerationFixture($theme,$blueprint),$section,null,static fn(int $id):bool=>false);
        $html=Layout::site(ucfirst($section),'Owner published route body',[],'Fixture Site',false,[
            'theme_public_presentation'=>$presentation,'public_teasers'=>$items,
        ],false,$section);
        if($section==='updates'){
            $check(str_contains($html,'data-theme-schema="v2"')
                &&str_contains($html,'theme-v2-component-update-journal')
                &&substr_count($html,'data-public-teaser-snapshot="updates"')===1,
                $theme.' updates v2 composition receives one core-owned journal snapshot');
        }else{
            $check(str_contains($html,'data-theme-schema="v2"')
                &&!str_contains($html,'data-public-teaser-snapshot'),
                $theme.' '.$section.' specialized catalog does not substitute teaser data');
        }
    }
}

$blueprint=json_decode((string)file_get_contents($root.'/themes/midnight-luxury/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$blueprint['schema']='adult-core-theme-blueprint-v1';
foreach($blueprint['pages'] as &$page){unset($page['profile'],$page['sections']);}unset($page);
foreach(PublicTeasers::SECTIONS as $section){
    $presentation=ThemePublicPresentation::compose(themeGenerationFixture('midnight-luxury',$blueprint),$section,null,static fn(int $id):bool=>false);
    $html=Layout::site(ucfirst($section),'Owner published v1 body',[],'Fixture Site',false,[
        'theme_public_presentation'=>$presentation,'public_teasers'=>$items,
    ],false,$section);
    $check(str_contains($html,'data-theme-schema="v1"')
        &&substr_count($html,'data-public-teaser-snapshot="'.$section.'"')===1,
        $section.' v1 composition receives one route-bound snapshot');
}

$repository=(string)file_get_contents($root.'/src/Website/PublicTeasers.php');
$controller=(string)file_get_contents($root.'/src/Http/PublicTeaserController.php');
$assetController=(string)file_get_contents($root.'/src/Http/PublicTeaserAssetController.php');
$css=(string)file_get_contents($root.'/public/assets/style.css');
$site=(string)file_get_contents($root.'/src/Website/PublicSite.php');
$blueprintSource=(string)file_get_contents($root.'/src/Theme/ThemeBlueprintV2.php');
$check(!str_contains($repository,'ac_content')&&!str_contains($repository,'ac_media')
    &&str_contains($repository,'ac_design_assets')&&str_contains($repository,'public_ok=1')
    &&str_contains($repository,"hash_file('sha256'")&&str_contains($repository,'TITLE_OPTIONS'),
    'repository never derives teasers from private content and rechecks approved decorative assets');
$methodSource=static function(string $class,string $method):string{
    $reflection=new ReflectionMethod($class,$method);$lines=file((string)$reflection->getFileName());
    if(!is_array($lines))throw new RuntimeException('Unable to inspect method source.');
    return implode('',array_slice($lines,$reflection->getStartLine()-1,$reflection->getEndLine()-$reflection->getStartLine()+1));
};
$publishedSource=$methodSource(PublicTeasers::class,'published');
$publishedAssetSource=$methodSource(PublicTeasers::class,'publishedAsset');
$check(str_contains($publishedSource,'assetMetadata(')&&!str_contains($publishedSource,'$this->asset('),
    'public page rendering checks publication metadata without reading every preview file');
$check(str_contains($publishedAssetSource,'assetMetadata(')&&!str_contains($publishedAssetSource,'$this->published(')
    &&!str_contains($publishedAssetSource,'hash_file('),
    'asset lookup locates one coherent snapshot item without hashing unrelated assets');
$check(str_contains($assetController,'fopen($path,\'rb\')')&&str_contains($assetController,'fstat($handle)')
    &&str_contains($assetController,'stream_get_contents($handle)')&&str_contains($assetController,'echo $bytes')
    &&!str_contains($assetController,'fpassthru($handle)')&&!str_contains($assetController,'readfile('),
    'asset delivery emits the exact bounded bytes it inspected without a post-hash live-file read');
$check(str_contains($controller,"[0-9]{0,17}")&&str_contains($assetController,"[0-9]{0,17}")
    &&!str_contains($controller,"[0-9]{0,18}")&&!str_contains($assetController,"[0-9]{0,18}"),
    'admin and public asset identities are capped before integer conversion');
$check(str_contains($css,'.public-teaser-card h3 { color:var(--pt-ink,var(--text))')
    &&!str_contains($css,'public-teaser-card h3 { color:var(--pt-text'),
    'professional teaser headings bind the authoritative theme ink token');
$check(str_contains($controller,'PublicTeasers::PUBLISH_CONFIRMATION')
    &&str_contains($controller,'PublicTeasers::UNPUBLISH_CONFIRMATION')
    &&str_contains($controller,'AdminSession::csrfValid')&&str_contains($controller,"RolePolicy::allows(\$admin['role'],'site.settings.manage')")
    &&str_contains($controller,'name="revision"')&&str_contains($controller,'published_revision'),
    'admin workflow retains authorization, CSRF, typed confirmation and optimistic concurrency');
$teaserController=new PublicTeaserController($root);
$adminFragment=$teaserController->editorFragment([
    'section'=>'galleries','revision'=>3,'draft'=>$items,'published_revision'=>2,
    'published'=>$items,'assets'=>[['id'=>17,'mime'=>'image/png','byte_size'=>69]],
]);
$dom=new DOMDocument();$prior=libxml_use_internal_errors(true);
$loaded=$dom->loadHTML('<!doctype html><html><body>'.$adminFragment.'</body></html>',LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);
libxml_clear_errors();libxml_use_internal_errors($prior);$xpath=new DOMXPath($dom);$labelled=true;
$controls=$xpath->query('//input[not(@type="hidden")] | //textarea | //select');
if($controls===false)$labelled=false;else foreach($controls as $control){
    if(!$control instanceof DOMElement)continue;$id=$control->getAttribute('id');
    if(!(($id!==''&&$xpath->query('//label[@for="'.$id.'"]')->length>0)
        ||$xpath->query('ancestor::label',$control)->length>0
        ||$control->getAttribute('aria-label')!==''||$control->getAttribute('aria-labelledby')!=='')){
        $labelled=false;break;
    }
}
$check($loaded&&$labelled&&$controls!==false&&$controls->length===26
    &&$xpath->query('//input[@name="revision" and @value="3"]')->length===2
    &&$xpath->query('//input[@name="published_revision" and @value="2"]')->length===1,
    'rendered teaser editor labels every visible control and binds private/public revisions');
$compactFragment=$teaserController->editorFragment([
    'section'=>'videos','revision'=>7,'draft'=>$items,'published_revision'=>5,
    'published'=>$items,'assets'=>[['id'=>17,'mime'=>'image/png','byte_size'=>69]],
],true,['kind'=>'theme-studio','theme_id'=>'midnight-luxury'],'draft');
$compactDom=new DOMDocument();$prior=libxml_use_internal_errors(true);
$compactLoaded=$compactDom->loadHTML('<!doctype html><html><body>'.$compactFragment.'</body></html>',LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);
libxml_clear_errors();libxml_use_internal_errors($prior);$compactXpath=new DOMXPath($compactDom);
$compactForms=$compactXpath->query('//form');
$check($compactLoaded&&$compactForms!==false&&$compactForms->length===3
    &&$compactXpath->query('//form[@method="post" and @action="/admin/public-teasers"]')->length===3
    &&$compactXpath->query('//form/input[@name="section" and @value="videos"]')->length===3
    &&$compactXpath->query('//form/input[@name="return_context" and @value="theme-studio"]')->length===3
    &&$compactXpath->query('//form/input[@name="theme_id" and @value="midnight-luxury"]')->length===3
    &&$compactXpath->query('//iframe')->length===0
    &&str_contains($compactFragment,'Private teaser draft saved. The public website and Studio canvas were not changed.')
    &&str_contains($compactFragment,'/admin/public-teasers?section=videos'),
    'compact Studio fragment keeps all mutations on the owning editor with exact closed return fields and no iframe');
$returnParser=new ReflectionMethod(PublicTeaserController::class,'returnContext');
$returnLocation=new ReflectionMethod(PublicTeaserController::class,'returnLocation');
$context=$returnParser->invoke(null,['return_context'=>'theme-studio','theme_id'=>'red-velvet']);
$check($context===['kind'=>'theme-studio','theme_id'=>'red-velvet']
    &&$returnLocation->invoke(null,$context,'updates','published')
        ==='/admin/design/theme-slots?theme=red-velvet&page=updates&core_editor=public-teasers&teaser_result=published#theme-studio-core-editor',
    'closed Studio context produces the exact same-origin section-bound 303 target');
foreach([
    ['return_context'=>'theme-studio','theme_id'=>'../admin'],
    ['return_context'=>'https://attacker.example','theme_id'=>'midnight-luxury'],
    ['return_context'=>'theme-studio','theme_id'=>'Midnight Luxury'],
    ['theme_id'=>'midnight-luxury'],
] as $invalidContext){
    try{$returnParser->invoke(null,$invalidContext);throw new RuntimeException('accepted');}
    catch(ReflectionException $e){throw $e;}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','arbitrary or incomplete teaser return target fails closed');}
}
$check(!str_contains($controller,'return_url')&&!str_contains($controller,'HTTP_REFERER')
    &&str_contains($controller,"'Choose a supported public teaser return target.'"),
    'teaser mutations never accept caller URLs or referrer-derived redirects');
ob_start();$teaserController->handle('GET',['id'=>77,'email'=>'moderator@example.test','role'=>'moderator']);
$deniedFragment=(string)ob_get_clean();$deniedStatus=http_response_code();http_response_code(200);
$check($deniedStatus===403&&str_contains($deniedFragment,'Access denied')
    &&str_contains($deniedFragment,'site settings permission')&&!str_contains($deniedFragment,'Public teaser 1'),
    'restricted moderator is refused before database or teaser state access');
ob_start();$teaserController->handle('PUT',['id'=>1,'email'=>'owner@example.test','role'=>'admin']);
$methodFragment=(string)ob_get_clean();$methodStatus=http_response_code();http_response_code(200);
$check($methodStatus===405&&str_contains($methodFragment,'Method not allowed')
    &&str_contains($methodFragment,'Unsupported request.')&&!str_contains($methodFragment,'Public teaser 1'),
    'unsupported method is refused before database or teaser state access');
$check(str_contains($site,'PublicTeaserSchema::installed')&&str_contains($site,"['public_teasers']=[]")
    &&str_contains($site,'PublicTeasers::SECTIONS'),
    'public controller defaults to empty and loads snapshots only after route resolution');
$check(!str_contains($blueprintSource,'public_teasers')&&!str_contains($blueprintSource,'preview_asset_id'),
    'signed Blueprint grammar gains no package-controlled teaser data source');

$tuple=new ReflectionMethod(PublicTeasers::class,'assertPublicationTuple');
foreach([
    ['revision'=>'2','published_revision'=>null,'published_json'=>'[]','published_at'=>'2030-01-01 00:00:00'],
    ['revision'=>'2','published_revision'=>'2','published_json'=>'[]','published_at'=>null],
    ['revision'=>'2','published_revision'=>'3','published_json'=>'[]','published_at'=>'2030-01-01 00:00:00'],
] as $row){
    try{$tuple->invoke(null,$row);throw new RuntimeException('accepted');}
    catch(ReflectionException $e){throw $e;}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','malformed publication tuple fails closed');}
}
$check(PublicTeaserSchema::VERSION==='m44_public_teaser_snapshots_v1','m44 migration identity is append-only');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,32,JSON_THROW_ON_ERROR);
$check(($contract['revision']??null)===26&&array_slice($contract['declared_migrations']??[],-4)===[PublicTeaserSchema::VERSION,'m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1'],
    'signed database contract retains m44 before m45');
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,32,JSON_THROW_ON_ERROR);
$entry=array_values(array_filter($registry['migrations'],static fn(array $row):bool=>($row['id']??null)===PublicTeaserSchema::VERSION))[0]??null;
$check(($entry['id']??null)===PublicTeaserSchema::VERSION
    &&($entry['path']??null)==='src/Website/PublicTeaserSchema.php'
    &&hash_equals((string)($entry['sha256']??''),hash('sha256',str_replace("\r\n","\n",(string)file_get_contents($root.'/'.$entry['path'])))),
    'signed migration registry binds the exact m44 lifecycle source');

fwrite(STDOUT,"Passed {$checks} explicit public teaser snapshot checks.\n");
