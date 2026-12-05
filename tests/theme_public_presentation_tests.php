<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Theme\ThemeCustomization;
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
foreach ($layouts as $themeId=>$layout) {
    $blueprint=json_decode((string)file_get_contents(dirname(__DIR__).'/themes/'.$themeId.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
    $presentation=ThemePublicPresentation::compose($themeId,$blueprint,'home',null,static fn(int $id):bool=>false);
    $check($presentation!==null&&$presentation['layout']===$layout,
        $themeId.' retains its signed distinct homepage layout');
    $check(count($presentation['assignments'])===1
        &&$presentation['assignments'][0]['role']==='hero_background'
        &&$presentation['assignments'][0]['source']['logical_key']==='hero_background',
        $themeId.' publishes its signed scene but never auto-publishes its demo cutout');
}

$themeId='midnight-luxury';
$blueprint=json_decode((string)file_get_contents(dirname(__DIR__).'/themes/'.$themeId.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$responsive=[];
foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
    $responsive[$breakpoint]=['x'=>$breakpoint==='mobile'?60:25,'y'=>48,'scale'=>$breakpoint==='mobile'?70:110,
        'alignment'=>'center','visible'=>true,'layer'=>22];
}
$effects=['opacity'=>92,'brightness'=>105,'contrast'=>110,'shadow'=>'soft','glow'=>'strong',
    'outline'=>'accent','soft_fade'=>'soft'];
$design=['source'=>['kind'=>'design','asset_id'=>41],'responsive'=>$responsive,'effects'=>$effects];
$demo=['source'=>['kind'=>'package','asset'=>'assets/demo-creator-cutout.png'],'responsive'=>$responsive,'effects'=>$effects];
$customization=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>$themeId,'slots'=>[
    'hero_cutout_primary'=>[$design],'hero_cutout_secondary'=>[$demo],
]];
$presentation=ThemePublicPresentation::compose($themeId,$blueprint,'home',$customization,
    static fn(int $id):bool=>$id===41);
$check($presentation!==null&&count($presentation['assignments'])===2,
    'signed background and explicitly published public-safe creator cutout compose together');
$cutout=$presentation['assignments'][1];
$check($cutout['role']==='hero_cutout_primary'&&$cutout['source']===['kind'=>'design','asset_id'=>41]
    &&$cutout['responsive']['mobile']['x']===60&&$cutout['effects']['glow']==='strong',
    'published bounded responsive placement and effect enums survive composition');
$check(!array_filter($presentation['assignments'],static fn(array $a):bool=>($a['role']??null)==='hero_cutout_secondary'),
    'preview-only demo package cutout cannot cross the public catalog boundary');

$css=ThemePublicPresentation::css($presentation);
$check(str_contains($css,'left:60%;')&&str_contains($css,'scale(0.7)')
    &&str_contains($css,'brightness(105%) contrast(110%)')
    &&!str_contains($css,'url(')&&!str_contains($css,'</style>')&&!str_contains($css,'assets/'),
    'core CSS contains only normalized numeric declarations and no publisher URL or markup');
$html=Layout::site('Welcome','Public text',[],'Fixture Site',true,
    ['theme_public_presentation'=>$presentation]);
$check(str_contains($html,'professional-theme')&&str_contains($html,'theme-package-midnight-luxury')
    &&str_contains($html,'theme-layout-editorial-split')&&str_contains($html,'/theme-public.css?page=home'),
    'public shell exposes only bounded server-owned theme identity classes and placement stylesheet');
$check(str_contains($html,'src="/theme-asset/hero_background"')
    &&str_contains($html,'src="/theme-public-asset/hero_cutout_primary/41"')
    &&!str_contains($html,'demo-creator-cutout')&&!str_contains($html,'assets/demo-'),
    'public shell uses logical signed artwork and exact-role published design delivery only');
$coreCss=(string)file_get_contents(dirname(__DIR__).'/public/assets/style.css');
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
$check(str_contains($html,'>18+</span>')&&str_contains($html,'>Privacy</a>')
    &&str_contains($html,'>Terms</a>')&&str_contains($html,'>Support</a>')
    &&str_contains($html,'>Report content</a>'),'public theme footer carries required safety and legal navigation');
$check(ThemePublicPresentation::compose($themeId,$blueprint,'signin',null,static fn(int $id):bool=>true)===null
    &&ThemePublicPresentation::compose($themeId,$blueprint,'member_dashboard',null,static fn(int $id):bool=>true)===null,
    'credential and authenticated member shells remain outside publisher theme rendering');

$pageBackgrounds=['galleries'=>'gallery_banner_background','videos'=>'section_backgrounds',
    'about'=>'section_backgrounds','updates'=>'section_backgrounds',
    'membership'=>'membership_banner_background','contact'=>'section_backgrounds'];
foreach ($pageBackgrounds as $pageId=>$role) {
    $page=ThemePublicPresentation::compose($themeId,$blueprint,$pageId,null,static fn(int $id):bool=>false);
    $check($page!==null&&count($page['assignments'])===1
        &&$page['assignments'][0]['role']===$role
        &&str_starts_with($page['assignments'][0]['source']['logical_key'],$role),
        $pageId.' receives its exact signed page-specific public background without a creator cutout');
}
$memberHtml=Layout::member('Sign in','<form></form>');
$check(!str_contains($memberHtml,'/theme.css')&&!str_contains($memberHtml,'/theme-public.css')
    &&!str_contains($memberHtml,'professional-theme'),
    'credential and member shell output does not load publisher or public-presentation CSS');

echo "Theme public presentation tests passed: {$checks}.\n";
