<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';
require __DIR__.'/theme_generation_fixture.php';

use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemePublicComposition;
use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\UI\Layout;

$checks=0;
$check=static function(bool $condition,string $message)use(&$checks):void {
    ++$checks;if (!$condition) throw new RuntimeException('FAIL: '.$message);
};

$layouts=[
    'midnight-luxury'=>'editorial-split','neon-nights'=>'neon-stage','red-velvet'=>'cinema-panel',
    'pink-obsession'=>'playful-grid','monochrome'=>'gallery-grid','cyber-afterdark'=>'asymmetric-console',
];
$directions=[
    'midnight-luxury'=>['Midnight Temptation','midnight','invitation','editorial','gilded','velvet','salon','editorial-stack'],
    'red-velvet'=>['Red Room','red-room','crimson-bar','lounge','cinema','spotlight','curtain','lounge-stack'],
    'neon-nights'=>['Neon After Hours','neon','neon-pills','club-stage','glow-grid','console','ticker','stage-stack'],
    'pink-obsession'=>['Private Obsession','obsession','script-line','diary','polaroid','ribbon','signature','airy-stack'],
    'monochrome'=>['Beautiful Chaos','chaos','torn-strip','collage','zine','poster','sticker','zine-stack'],
    'cyber-afterdark'=>['Velvet Cinema','cinema','marquee','screening','reel','ticket','credits','cinema-stack'],
];
$pageRoles=['home'=>'hero_background','galleries'=>'gallery_banner_background','videos'=>'section_backgrounds',
    'about'=>'about_cutout','updates'=>'section_backgrounds','membership'=>'membership_banner_background',
    'contact'=>'section_backgrounds','legal_safety'=>'footer_background_optional'];
$studioThemePages=ThemePublicPresentation::studioPageIds();
$check(!in_array('signin',$studioThemePages,true)&&!in_array('global_footer',$studioThemePages,true),
    'core shell Studio previews do not widen the signed public theme page-role vocabulary');
$signatures=[];
foreach ($layouts as $themeId=>$layout) {
    $blueprint=json_decode((string)file_get_contents(dirname(__DIR__).'/themes/'.$themeId.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
    $presentation=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),'home',null,static fn(int $id):bool=>false);
    $check($presentation!==null&&$presentation['layout']===$layout,
        $themeId.' retains its signed distinct homepage layout');
    $check(in_array('hero_background',array_column($presentation['assignments'],'role'),true)
        &&$presentation['assignments'][0]['source']['logical_key']==='hero_background',
        $themeId.' publishes its signed scene and section roles');
    $check(count(array_filter($presentation['assignments'],static fn(array $item):bool=>$item['type']==='creator_cutout'))===0,
        $themeId.' never auto-publishes its demo cutout');
    $composition=$presentation['composition'];
    [$name,$family,$navigation,$hero,$cards,$membership,$footer,$responsive]=$directions[$themeId];
    $check($composition['theme']['name']===$name&&$composition['theme']['family']===$family
        &&$composition['theme']['navigation']===$navigation&&$composition['theme']['hero']===$hero
        &&$composition['theme']['cards']===$cards&&$composition['theme']['membership']===$membership
        &&$composition['theme']['footer']===$footer&&$composition['theme']['responsive']===$responsive,
        $themeId.' resolves its complete core-owned visual direction vocabulary');
    $signatures[]=implode('|',[$navigation,$hero,$cards,$membership,$footer,$responsive]);
    foreach ($pageRoles as $pageId=>$role) {
        $page=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),$pageId,null,static fn(int $id):bool=>false);
        $html=Layout::site('Published title','Owner published body',[],'Fixture Site',$pageId==='home',
            ['theme_public_presentation'=>$page],false,$pageId);
        $roles=array_column($page['assignments'],'role');
        $signedArt=$pageId==='about'
            ?(!in_array($role,$roles,true)&&str_contains($html,'data-theme-asset-key="about_cutout"'))
            :(in_array($role,$roles,true)&&str_starts_with($page['assignments'][0]['source']['logical_key'],$role));
        $check($page!==null&&$page['page_id']===$pageId&&$page['route_id']===$pageId
            &&$signedArt
            &&count(array_filter($page['assignments'],static fn(array $item):bool=>$item['type']==='creator_cutout'))===0,
            $themeId.' '.$pageId.' honors its signed section art and never auto-publishes a demo cutout');
        $check(str_contains($html,'theme-family-'.$family)&&str_contains($html,'theme-nav-'.$navigation)
            &&str_contains($html,'theme-cards-'.$cards)&&str_contains($html,'theme-footer-'.$footer)
            &&str_contains($html,'theme-responsive-'.$responsive)
            &&str_contains($html,'data-theme-blueprint="'.$themeId.'-'.$pageId.'-v2"')
            &&str_contains($html,'Owner published body')&&!str_contains($html,'$9.99')
            &&!str_contains($html,'demo-creator')&&!str_contains($html,'/members/library/'),
            $themeId.' '.$pageId.' renders a distinct safe core component composition without invented prices or private URLs');
    }
}
$check(count(array_unique($signatures))===6&&ThemePublicComposition::stableThemeIds()===array_keys($directions),
    'all six release-bound themes have distinct complete component signatures in stable catalog order');

$midnightBlueprint=json_decode((string)file_get_contents(dirname(__DIR__).'/themes/midnight-luxury/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
foreach (['privacy','terms','support','legal-safety','report-content'] as $legalRoute) {
    $legal=ThemePublicPresentation::compose(themeGenerationFixture('midnight-luxury',$midnightBlueprint),$legalRoute,null,
        static fn(int $id):bool=>false);
    $check($legal!==null&&$legal['route_id']===$legalRoute&&$legal['page_id']==='legal_safety'
        &&$legal['assignments'][0]['role']==='footer_background_optional',
        $legalRoute.' maps to the signed legal/safety page and background without expanding package authority');
}
$fallback=ThemePublicComposition::resolve('http-art-theme','home','editorial-split');
$check($fallback!==null&&$fallback['theme']['family']==='foundation'
    &&$fallback['theme']['navigation']==='foundation',
    'third-party signed themes receive a safe core foundation composition instead of executable package templates');

$themeId='midnight-luxury';
$blueprint=json_decode((string)file_get_contents(dirname(__DIR__).'/themes/'.$themeId.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$autoCutoutBlueprint=$blueprint;
foreach ($autoCutoutBlueprint['slots'] as &$autoSlot) {
    if (($autoSlot['role']??null)==='hero_cutout_primary') {
        $autoSlot['asset']['demo']=false;
        $autoSlot['asset']['public_default']=true;
    }
}
unset($autoSlot);
$autoCutout=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$autoCutoutBlueprint),'home',null,
    static fn(int $id):bool=>false);
$check($autoCutout!==null
    &&!in_array('hero_cutout_primary',array_column($autoCutout['assignments'],'role'),true),
    'v2 global creator overlays require an immutable publication assignment even if package metadata marks a cutout public-default');
$responsive=[];
foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
    $responsive[$breakpoint]=['x'=>$breakpoint==='mobile'?60:25,'y'=>48,'scale'=>$breakpoint==='mobile'?70:110,
        'alignment'=>'center','visible'=>true,'layer'=>22];
}
$effects=['opacity'=>92,'brightness'=>105,'contrast'=>110,'shadow'=>'soft','glow'=>'strong',
    'outline'=>'accent','soft_fade'=>'soft'];
$design=['source'=>['kind'=>'design','asset_id'=>41],'responsive'=>$responsive,'effects'=>$effects];
$design['editor']=['label'=>'Private lead layer','locked'=>true];
$demo=['source'=>['kind'=>'package','asset'=>'assets/demo-creator-cutout.png'],'responsive'=>$responsive,'effects'=>$effects];
$customization=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>$themeId,'slots'=>[
    'hero_cutout_primary'=>[$design],'hero_cutout_secondary'=>[$demo],
]];
$presentation=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),'home',$customization,
    static fn(int $id):bool=>$id===41);
$check($presentation!==null&&in_array('gallery_preview_backgrounds',array_column($presentation['assignments'],'role'),true),
    'signed backgrounds and explicitly published public-safe creator cutout compose together');
$cutouts=array_values(array_filter($presentation['assignments'],static fn(array $assignment):bool=>$assignment['type']==='creator_cutout'));
$check(count($cutouts)===1,'only the explicitly published creator cutout crosses the public boundary');
$cutout=$cutouts[0];
$check($cutout['role']==='hero_cutout_primary'&&$cutout['source']===['kind'=>'design','asset_id'=>41]
    &&$cutout['responsive']['mobile']['x']===60&&$cutout['effects']['glow']==='strong'
    &&!isset($cutout['editor'])&&!str_contains(json_encode($presentation,JSON_THROW_ON_ERROR),'Private lead layer'),
    'published bounded responsive placement and effect enums survive composition while private editor metadata does not');
$check(!array_filter($presentation['assignments'],static fn(array $a):bool=>($a['role']??null)==='hero_cutout_secondary'),
    'preview-only demo package cutout cannot cross the public catalog boundary');
$check(ThemePublicPresentation::studioPageIds()===['home','galleries','videos','about','updates','membership','contact','legal_safety']
    &&ThemePublicPresentation::composeStudio(themeGenerationFixture($themeId,$blueprint),'signin',$customization,static fn(int $id):bool=>true)===null,
    'studio projection accepts only the closed eight-page public composition vocabulary');
$studio=ThemePublicPresentation::composeStudio(themeGenerationFixture($themeId,$blueprint),'home',$customization,
    static fn(int $id):bool=>$id===41);
$studioCutouts=[];
foreach ($studio['assignments'] as $assignment) if (in_array($assignment['role'],['hero_cutout_primary','hero_cutout_secondary'],true)) {
    $studioCutouts[$assignment['role']]=$assignment;
}
$check($studio!==null&&($studio['admin_canvas']??false)===true&&count($studioCutouts)===2
    &&$studioCutouts['hero_cutout_primary']['slot_index']===0
    &&$studioCutouts['hero_cutout_primary']['source']===['kind'=>'design','asset_id'=>41]
    &&$studioCutouts['hero_cutout_secondary']['source']['logical_key']==='demo-hero_cutout_secondary',
    'private studio projection reuses canonical v2 while retaining authenticated design and demo preview layers');
$removedBackground=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>$themeId,'slots'=>[
    'hero_background'=>[['source'=>['kind'=>'none']]],
]];
$removedBackgroundStudio=ThemePublicPresentation::composeStudio(
    themeGenerationFixture($themeId,$blueprint),'home',$removedBackground,static fn(int $id):bool=>false
);
$removedBackgroundLayers=array_values(array_filter($removedBackgroundStudio['assignments'],
    static fn(array $assignment):bool=>$assignment['role']==='hero_background'));
$check(count($removedBackgroundLayers)===1
    &&$removedBackgroundLayers[0]['source']===['kind'=>'package','logical_key'=>'hero_background']
    &&$removedBackgroundLayers[0]['slot_index']===0,
    'fresh or explicitly removed background override retains the signed theme-default canvas scene');
$multiDefaultBlueprint=$blueprint;
foreach ($multiDefaultBlueprint['slots'] as &$multiDefaultSlot) {
    if (($multiDefaultSlot['role']??null)==='gallery_preview_backgrounds') {
        $multiDefaultSlot['assets'][]=['path'=>'assets/hero-background.png','demo'=>false,'public_default'=>true];
    }
}
unset($multiDefaultSlot);
$multiDefault=ThemePublicPresentation::composeStudio(
    themeGenerationFixture($themeId,$multiDefaultBlueprint),'home',null,static fn(int $id):bool=>false
);
$multiDefaultLayers=array_values(array_filter($multiDefault['assignments'],
    static fn(array $assignment):bool=>$assignment['role']==='gallery_preview_backgrounds'));
$check(array_column($multiDefaultLayers,'slot_index')===[0,1]
    &&array_column(array_column($multiDefaultLayers,'source'),'logical_key')
        ===['gallery_preview_backgrounds-1','gallery_preview_backgrounds-2'],
    'multiple signed public-default list assets retain deterministic canonical slot identities');
$multiOverride=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>$themeId,'slots'=>[
    'gallery_preview_backgrounds'=>[
    $design,
    ['source'=>['kind'=>'none']],
    ],
]];
$multiOverridePresentation=ThemePublicPresentation::composeStudio(
    themeGenerationFixture($themeId,$multiDefaultBlueprint),'home',$multiOverride,static fn(int $id):bool=>$id===41
);
$multiOverrideLayers=array_values(array_filter($multiOverridePresentation['assignments'],
    static fn(array $assignment):bool=>$assignment['role']==='gallery_preview_backgrounds'));
$check(array_column($multiOverrideLayers,'slot_index')===[0,1]
    &&$multiOverrideLayers[0]['source']===['kind'=>'design','asset_id'=>41]
    &&$multiOverrideLayers[1]['source']===['kind'=>'package','logical_key'=>'gallery_preview_backgrounds-2'],
    'index-zero list override leaves the later signed default at its stable identity');
$multiRemoved=$multiOverride;
$multiRemoved['slots']['gallery_preview_backgrounds'][0]=['source'=>['kind'=>'none']];
$multiRemovedPresentation=ThemePublicPresentation::composeStudio(
    themeGenerationFixture($themeId,$multiDefaultBlueprint),'home',$multiRemoved,static fn(int $id):bool=>false
);
$multiRemovedLayers=array_values(array_filter($multiRemovedPresentation['assignments'],
    static fn(array $assignment):bool=>$assignment['role']==='gallery_preview_backgrounds'));
$check(array_column($multiRemovedLayers,'slot_index')===[0,1]
    &&array_column(array_column($multiRemovedLayers,'source'),'logical_key')
        ===['gallery_preview_backgrounds-1','gallery_preview_backgrounds-2'],
    'removing index-zero override restores only its signed default without dropping index one');
$multiDefaultHtml=Layout::site('Welcome','Private page copy',[],'Fixture Site',true,
    ['theme_public_presentation'=>$multiDefault],true,'home',null,null,
    '/admin/design/theme-slots?theme=midnight-luxury&page=home','PRIVATE THEME CANVAS',true);
$check(substr_count($multiDefaultHtml,'data-theme-role="gallery_preview_backgrounds"')===2
    &&str_contains($multiDefaultHtml,'data-canvas-slot-index="0"')
    &&str_contains($multiDefaultHtml,'data-canvas-slot-index="1"'),
    'core canvas markup preserves distinct identities for every signed default list layer');
$studioHtml=Layout::site('Welcome','Private page copy',[],'Fixture Site',true,
    ['theme_public_presentation'=>$studio],true,'home',null,null,'/admin/design/theme-slots?theme=midnight-luxury&page=home',
    'PRIVATE THEME CANVAS — PAGE CONTENT IS READ-ONLY',true);
$check(str_contains($studioHtml,'theme-studio-canvas-page')
    &&str_contains($studioHtml,'/admin/design/theme-slots/package-asset/demo-hero_cutout_secondary?theme=midnight-luxury')
    &&str_contains($studioHtml,'/admin/design/asset/41')
    &&str_contains($studioHtml,'/admin/design/theme-slots/canvas.css?theme=midnight-luxury&amp;page=home')
    &&str_contains($studioHtml,'/assets/theme-slot-canvas.js')
    &&!str_contains($studioHtml,'href="/theme.css"'),
    'studio canvas uses authenticated core URLs and bridge script without loading publisher CSS into the admin preview');

$css=ThemePublicPresentation::css($presentation);
$check(str_contains($css,'left:60%;')&&str_contains($css,'scale(0.7)')
    &&str_contains($css,'brightness(105%) contrast(110%)')
    &&!str_contains($css,'url(')&&!str_contains($css,'</style>')&&!str_contains($css,'assets/'),
    'core CSS contains only normalized numeric declarations and no publisher URL or markup');
$html=Layout::site('Welcome','Public text',[],'Fixture Site',true,
    ['theme_public_presentation'=>$presentation]);
$sceneMarkup='';
if(preg_match('/<div class="theme-public-scene"[^>]*>(.*?)<\/div>/s',$html,$sceneMatch)===1)$sceneMarkup=$sceneMatch[1];
$check(str_contains($html,'professional-theme')&&str_contains($html,'theme-package-midnight-luxury')
    &&str_contains($html,'theme-layout-editorial-split')&&str_contains($html,'theme-family-midnight')
    &&str_contains($html,'theme-nav-invitation')&&str_contains($html,'theme-hero-editorial')
    &&str_contains($html,'theme-membership-velvet')&&str_contains($html,'/theme-public.css?page=home'),
    'public shell exposes only bounded server-owned theme identity and component classes plus placement stylesheet');
$check(str_contains($html,'src="/theme-asset/hero_background"')
    &&str_contains($html,'src="/theme-public-asset/hero_cutout_primary/41"')
    &&!str_contains($html,'demo-creator-cutout')&&!str_contains($html,'assets/demo-'),
    'public shell uses logical signed artwork and exact-role published design delivery only');
$check(str_contains($html,'href="/assets/theme-public-components.css"')
    &&str_contains($html,'data-theme-section-art="lead"')
    &&preg_match('/data-theme-section-art="lead"[^>]*>.*?data-theme-role="hero_background"[^>]*loading="eager"/s',$html)===1,
    'v2 binds its public-safe hero background to the signed lead section');
$check(preg_match('/data-theme-section-art="lead"[^>]*>.*?data-theme-role="hero_cutout_primary"[^>]*loading="eager"/s',$html)===1,
    'v2 binds its separate creator cutout to the signed lead section');
$check(!str_contains($sceneMarkup,'data-theme-role="hero_cutout_primary"'),
    'v2 does not leave the creator cutout behind the page-wide section stack');
$check(str_contains($html,'data-theme-role="gallery_preview_backgrounds"')
    &&str_contains($html,'data-theme-section-art="previews"')
    &&preg_match('/data-theme-section-art="previews"[^>]*>.*?data-theme-role="gallery_preview_backgrounds"[^>]*loading="lazy"/s',$html)===1,
    'v2 binds lazy supporting artwork to its exact signed section');
$sectionCustomization=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>$themeId,'slots'=>[
    'gallery_preview_backgrounds'=>[['source'=>['kind'=>'design','asset_id'=>52],
        'responsive'=>$responsive,'effects'=>$effects]],
]];
$sectionPublished=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),'home',$sectionCustomization,
    static fn(int $id):bool=>$id===52);
$sectionPublishedHtml=Layout::site('Welcome','Public text',[],'Fixture Site',true,
    ['theme_public_presentation'=>$sectionPublished]);
$check(preg_match('#data-theme-section-art="previews"[^>]*>.*src="/theme-public-asset/gallery_preview_backgrounds/52"#s',
        $sectionPublishedHtml)===1,
    'explicitly published public-safe local artwork binds to its signed v2 section role');
$sectionRevoked=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),'home',$sectionCustomization,
    static fn(int $id):bool=>false);
$sectionRevokedHtml=Layout::site('Welcome','Public text',[],'Fixture Site',true,
    ['theme_public_presentation'=>$sectionRevoked]);
$check(!str_contains($sectionRevokedHtml,'/theme-public-asset/gallery_preview_backgrounds/52')
    &&str_contains($sectionRevokedHtml,'src="/theme-asset/gallery_preview_backgrounds-1"'),
    'public_ok revocation removes local section artwork and retains signed environment fallback');
$aboutCustomization=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>$themeId,'slots'=>[
    'about_cutout'=>[['source'=>['kind'=>'design','asset_id'=>61],
        'responsive'=>$responsive,'effects'=>$effects]],
    'section_backgrounds'=>[['source'=>['kind'=>'design','asset_id'=>62],
        'responsive'=>$responsive,'effects'=>$effects]],
]];
$aboutPresentation=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),'about',$aboutCustomization,
    static fn(int $id):bool=>in_array($id,[61,62],true));
$aboutHtml=Layout::site('About','Public text',[],'Fixture Site',false,
    ['theme_public_presentation'=>$aboutPresentation],false,'about');
$aboutDesignRoles=array_values(array_map(
    static fn(array $assignment):string=>(string)$assignment['role'],
    array_filter($aboutPresentation['assignments']??[],
        static fn(array $assignment):bool=>($assignment['source']['kind']??null)==='design'),
));
$check($aboutPresentation!==null
    &&$aboutDesignRoles===['about_cutout']
    &&str_contains($aboutHtml,'data-theme-section-art="lead"')
    &&str_contains($aboutHtml,'src="/theme-public-asset/about_cutout/61"')
    &&!str_contains($aboutHtml,'/theme-public-asset/section_backgrounds/62')
    &&str_contains($aboutHtml,'data-theme-role="theme_decorations"')
    &&str_contains($aboutHtml,'data-theme-role="lighting_overlays"')
    &&str_contains($aboutHtml,'theme-public-scene'),
    'v2 admits signed optional global art but refuses an unselected section role from leaking into that scene');
$forgedAbout=$aboutPresentation;
$forgedAbout['assignments'][]=['id'=>'section_backgrounds-forged','role'=>'section_backgrounds',
    'type'=>'background','source'=>['kind'=>'design','asset_id'=>62],
    'responsive'=>$responsive,'effects'=>$effects];
$forgedAboutHtml=Layout::site('About','Public text',[],'Fixture Site',false,
    ['theme_public_presentation'=>$forgedAbout],false,'about');
$forgedHome=$presentation;
$forgedHome['assignments'][]=['id'=>'gallery_banner_background-forged','role'=>'gallery_banner_background',
    'type'=>'creator_cutout','source'=>['kind'=>'design','asset_id'=>63],
    'responsive'=>$responsive,'effects'=>$effects];
$forgedHomeHtml=Layout::site('Welcome','Public text',[],'Fixture Site',true,
    ['theme_public_presentation'=>$forgedHome]);
$omittedSlotHome=$presentation;
$omittedSlotHome['blueprint_page']['slots']=array_values(array_filter(
    $omittedSlotHome['blueprint_page']['slots'],static fn(string $role):bool=>$role!=='hero_cutout_primary'));
$omittedSlotHomeHtml=Layout::site('Welcome','Public text',[],'Fixture Site',true,
    ['theme_public_presentation'=>$omittedSlotHome]);
$check(!str_contains($forgedAboutHtml,'/theme-public-asset/section_backgrounds/62')
    &&str_contains($forgedAboutHtml,'data-theme-role="theme_decorations"')
    &&str_contains($forgedAboutHtml,'data-theme-role="lighting_overlays"')
    &&!str_contains($forgedHomeHtml,'/theme-public-asset/gallery_banner_background/63')
    &&!str_contains($omittedSlotHomeHtml,'/theme-public-asset/hero_cutout_primary/41'),
    'layout independently drops forged roles outside canonical sections while retaining signed optional global art');
$v1Blueprint=$blueprint;
$v1Blueprint['schema']='adult-core-theme-blueprint-v1';
foreach ($v1Blueprint['pages'] as &$v1Page) {
    unset($v1Page['profile'],$v1Page['sections']);
}
unset($v1Page);
$v1About=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$v1Blueprint),'about',null,
    static fn(int $id):bool=>false);
$v1AboutHtml=Layout::site('About','Public text',[],'Fixture Site',false,
    ['theme_public_presentation'=>$v1About],false,'about');
$check($v1About!==null
    &&in_array('section_backgrounds',array_column($v1About['assignments'],'role'),true)
    &&str_contains($v1AboutHtml,'theme-public-scene')
    &&str_contains($v1AboutHtml,'data-theme-role="section_backgrounds"')
    &&!str_contains($v1AboutHtml,'data-theme-section-art='),
    'v1 retains its legacy page-role global scene without v2 section wrappers');
$coreCss=(string)file_get_contents(dirname(__DIR__).'/public/assets/style.css');
$componentCss=(string)file_get_contents(dirname(__DIR__).'/public/assets/theme-public-components.css');
$check(str_contains($html,'theme-effect-shadow-soft')&&str_contains($html,'theme-effect-glow-strong')
    &&str_contains($html,'theme-effect-outline-accent')&&str_contains($html,'theme-effect-soft-fade-soft')
    &&str_contains($coreCss,'.theme-effect-shadow-soft{')
    &&str_contains($coreCss,'.theme-effect-glow-strong{')
    &&str_contains($coreCss,'.theme-effect-outline-accent{')
    &&str_contains($coreCss,'.theme-effect-soft-fade-soft{')
    &&str_contains($coreCss,'box-shadow:var(--theme-shadow),var(--theme-glow)')
    &&str_contains($coreCss,'.theme-effect-shadow-soft{--theme-shadow:')
    &&str_contains($coreCss,'.theme-effect-glow-strong{--theme-glow:'),
    'simultaneous bounded shadow and glow enums compose through fixed server-owned CSS presets');
$check(str_contains($coreCss,'.theme-package-midnight-luxury{')
    &&str_contains($coreCss,'.theme-package-red-velvet{')
    &&str_contains($coreCss,'.theme-package-neon-nights{')
    &&str_contains($coreCss,'.theme-package-pink-obsession{')
    &&str_contains($coreCss,'.theme-package-monochrome{')
    &&str_contains($coreCss,'.theme-package-cyber-afterdark{')
    &&str_contains($coreCss,'.theme-nav-invitation ')&&str_contains($coreCss,'.theme-nav-crimson-bar ')
    &&str_contains($coreCss,'.theme-nav-neon-pills ')&&str_contains($coreCss,'.theme-nav-script-line ')
    &&str_contains($coreCss,'.theme-nav-torn-strip ')&&str_contains($coreCss,'.theme-nav-marquee ')
    &&str_contains($coreCss,'@media(max-width:1000px)')&&str_contains($coreCss,'@media(max-width:760px)'),
    'core stylesheet implements six distinct navigation, typography, card, footer and responsive directions');
$check(substr_count($componentCss,'--theme-section-scrim-start:')===7
    &&str_contains($componentCss,'.theme-package-pink-obsession .theme-blueprint-v2')
    &&str_contains($componentCss,'rgb(255 248 247 / 94%)')
    &&str_contains($componentCss,'--pt-muted: #67404e')
    &&str_contains($componentCss,'--pt-accent: #8b2f50')
    &&str_contains($componentCss,'.theme-v2-component-highlights .theme-v2-highlights > .site-highlights .highlight-number')
    &&str_contains($componentCss,'.theme-v2-component-highlights .theme-v2-highlights > .site-highlights strong')
    &&str_contains($componentCss,'.theme-v2-component-highlights .theme-v2-highlights > .site-highlights p')
    &&str_contains($componentCss,'color: var(--pt-accent) !important')
    &&str_contains($componentCss,'color: var(--pt-ink) !important')
    &&str_contains($componentCss,'color: var(--pt-muted) !important')
    &&str_contains($componentCss,'background: linear-gradient(90deg, var(--theme-section-scrim-start)'),
    'core section-art overlay and authoritative rendered highlight descendants use six fixed theme-aware contrast surfaces');
$forged=$presentation;
$forged['composition']['theme']=['family'=>'evil','navigation'=>'evil','hero'=>'evil','cards'=>'evil',
    'membership'=>'evil','footer'=>'evil','responsive'=>'evil','name'=>'Injected'];
$forgedHtml=Layout::site('Safe','Body',[],'Fixture Site',true,['theme_public_presentation'=>$forged]);
$check(!str_contains($forgedHtml,'theme-family-evil')&&!str_contains($forgedHtml,'Injected')
    &&str_contains($forgedHtml,'theme-family-midnight'),
    'layout recomputes the core composition and ignores caller-supplied component vocabulary');
$check(str_contains($html,'>18+</span>')&&str_contains($html,'>Privacy</a>')
    &&str_contains($html,'>Terms</a>')&&str_contains($html,'>Support</a>')
    &&str_contains($html,'>Report content</a>'),'public theme footer carries required safety and legal navigation');
$check(ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),'signin',null,static fn(int $id):bool=>true)===null
    &&ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),'member_dashboard',null,static fn(int $id):bool=>true)===null,
    'credential and authenticated member shells remain outside publisher theme rendering');

$pageBackgrounds=['galleries'=>'gallery_banner_background','videos'=>'section_backgrounds',
    'updates'=>'section_backgrounds','membership'=>'membership_banner_background','contact'=>'section_backgrounds'];
foreach ($pageBackgrounds as $pageId=>$role) {
    $page=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),$pageId,null,static fn(int $id):bool=>false);
    $check($page!==null&&in_array($role,array_column($page['assignments'],'role'),true)
        &&str_starts_with($page['assignments'][0]['source']['logical_key'],$role),
        $pageId.' receives its exact signed page-specific public background without a creator cutout');
}
$aboutWithoutCutout=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),'about',null,
    static fn(int $id):bool=>false);
$aboutWithoutCutoutHtml=Layout::site('About','Owner biography',[],'Fixture Site',false,
    ['theme_public_presentation'=>$aboutWithoutCutout],false,'about');
$check($aboutWithoutCutout!==null
    &&array_column($aboutWithoutCutout['assignments'],'role')===['lighting_overlays','theme_decorations']
    &&str_contains($aboutWithoutCutoutHtml,'data-theme-asset-key="about_cutout"')
    &&str_contains($aboutWithoutCutoutHtml,'Owner biography')
    &&str_contains($aboutWithoutCutoutHtml,'theme-public-scene')
    &&!str_contains($aboutWithoutCutoutHtml,'data-theme-section-art='),
    'demo-only About cutout stays absent while signed decoration and lighting remain independently usable');
$memberHtml=Layout::member('Sign in','<form></form>');
$check(!str_contains($memberHtml,'/theme.css')&&!str_contains($memberHtml,'/theme-public.css')
    &&!str_contains($memberHtml,'professional-theme'),
    'credential and member shell output does not load publisher or public-presentation CSS');
$credential=ThemePublicComposition::credentialIdentity('neon-nights');
$themedMember=Layout::member('Sign in','<form><input name="password"></form>',false,false,false,$credential);
$check($credential!==null&&str_contains($themedMember,'member-theme theme-package-neon-nights')
    &&str_contains($themedMember,'theme-family-neon')
    &&str_contains($themedMember,'Neon After Hours</span> · Protected core access')
    &&!str_contains($themedMember,'/theme.css')&&!str_contains($themedMember,'/theme-public.css'),
    'stable active identity adds core-only branded credential chrome without package CSS or artwork');
$studioSignin=Layout::member('Member sign in','<p>No account data.</p>',false,false,false,$credential,true);
$check(str_contains($studioSignin,'inert data-theme-studio-shell-preview')
    &&str_contains($studioSignin,'Private inert preview · no credentials or submissions')
    &&str_contains($studioSignin,'theme-package-neon-nights')
    &&!str_contains($studioSignin,'<form')&&!str_contains($studioSignin,'name="password"')
    &&!str_contains($studioSignin,'/theme.css')&&!str_contains($studioSignin,'/theme-public.css')
    &&!str_contains($studioSignin,'/theme-asset/')&&!str_contains($studioSignin,'theme-public-layer'),
    'Design Studio sign-in projection is inert core chrome without forms, secrets, package CSS or artwork');
$footerLayout=['version'=>1,'rows'=>[['columns'=>[['width'=>12,'elements'=>[
    ['type'=>'text','text'=>'Private footer <draft>','size'=>24,'align'=>'center'],
    ['type'=>'image','asset_id'=>42,'width'=>40,'alt'=>'Private decorative preview'],
]]],'gap'=>12]]];
$footerPreview=Layout::themeStudioFooterPreview('Fixture <Site>','midnight-luxury',$footerLayout,[42],7);
$check(str_contains($footerPreview,'inert data-theme-studio-shell-preview')
    &&str_contains($footerPreview,'data-global-footer-draft-preview')
    &&str_contains($footerPreview,'Private footer &lt;draft&gt;')
    &&str_contains($footerPreview,'src="/admin/design/asset/42"')
    &&str_contains($footerPreview,'theme-package-midnight-luxury')
    &&str_contains($footerPreview,'theme-footer-salon')
    &&str_contains($footerPreview,'>18+</span>')&&str_contains($footerPreview,'>Privacy</a>')
    &&str_contains($footerPreview,'>Terms</a>')&&str_contains($footerPreview,'>Support</a>')
    &&str_contains($footerPreview,'>Report content</a>')
    &&!str_contains($footerPreview,'/theme.css')&&!str_contains($footerPreview,'/theme-public.css')
    &&!str_contains($footerPreview,'/theme-asset/')&&!str_contains($footerPreview,'<form'),
    'shared-footer projection uses fixed private asset delivery, escaped structured content and core safety links');
$footerWithoutAsset=\AdultCore\Design\VisualLayoutRenderer::renderAdminPreview($footerLayout,[]);
$check(!str_contains($footerWithoutAsset,'/admin/design/asset/42')
    &&str_contains($footerWithoutAsset,'Private footer &lt;draft&gt;'),
    'private footer renderer still requires the caller-authorized exact draft asset inventory');
try {
    \AdultCore\Design\VisualLayoutRenderer::renderAdminPreview($footerLayout,[0]);
    throw new RuntimeException('Invalid private preview asset ID accepted.');
} catch (InvalidArgumentException $error) {
    $check($error->getMessage()==='Invalid private preview asset ID.',
        'private footer renderer rejects malformed asset authorization');
}
$check(ThemePublicComposition::credentialIdentity('publisher-theme')===null
    &&!str_contains(Layout::member('Sign in','Safe',false,false,false,['theme_id'=>'publisher-theme']),'member-theme'),
    'third-party package identity cannot style the credential or authenticated member shell');
$forgedCredential=['theme_id'=>'neon-nights','theme'=>['name'=>'Injected','family'=>'evil']];
$forgedMember=Layout::member('Account','Safe',false,false,true,$forgedCredential);
$check(str_contains($forgedMember,'Neon After Hours')&&str_contains($forgedMember,'theme-family-neon')
    &&!str_contains($forgedMember,'Injected')&&!str_contains($forgedMember,'theme-family-evil'),
    'member layout recomputes its fixed core identity and ignores caller-provided theme values');
$check(str_contains($coreCss,'.member-theme {')&&str_contains($coreCss,'.member-theme.theme-family-neon ')
    &&str_contains($coreCss,'.member-theme.theme-family-chaos '),
    'core stylesheet owns bounded branded sign-in and member-dashboard treatments');

echo "Theme public presentation tests passed: {$checks}.\n";
