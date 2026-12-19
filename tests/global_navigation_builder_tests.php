<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Design\GlobalNavigationSchema;
use AdultCore\Design\VisualNavigation;
use AdultCore\UI\Layout;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('Global navigation builder test failed: '.$label);++$checks;};
$items=VisualNavigation::decode(json_encode([
    ['page_id'=>7,'label'=>'About'],
    ['page_id'=>8,'label'=>'Gallery','parent_id'=>7],
    ['type'=>'external','url'=>'https://support.example.test/help?q=1','label'=>'Support'],
],JSON_THROW_ON_ERROR));
$check(count($items)===3&&$items[0]===['page_id'=>7,'label'=>'About'],'legacy internal item remains canonical and rollback-compatible');
$check($items[1]['parent_id']===7&&$items[2]['type']==='external','dropdown and external item canonicalize separately');
$check(VisualNavigation::externalUrl('https://example.test/help')==='https://example.test/help','public HTTPS external URL accepted');
foreach(['http://example.test','javascript:alert(1)','https://user:pass@example.test','https://127.0.0.1/help','https://localhost/help','https://example.test:444/help','https://example.test/help#secret'] as $bad){
    try{VisualNavigation::externalUrl($bad);throw new RuntimeException('accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='accepted','unsafe external URL refused: '.$bad);}
}
try{VisualNavigation::decode('[{"type":"external","url":"https://example.test","label":""}]');throw new RuntimeException('accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='accepted','external link requires bounded non-empty label');}
try{VisualNavigation::decode('[{"type":"external","url":"https://example.test","label":"One","parent_id":7}]');throw new RuntimeException('accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='accepted','external link cannot smuggle dropdown parent');}
$settings=VisualNavigation::defaultSettings();$settings['signin']=['visible'=>true,'label'=>'Secure sign in'];
$settings['membership']=['visible'=>true,'label'=>'Join safely'];$settings['member']=['visible'=>true,'label'=>'My private account'];$settings['desktop']=['layout'=>'left','density'=>'compact'];
$settings['mobile']=['layout'=>'wrap','actions'=>'stacked'];$settings['position']='overlay';$settings['sticky']=true;$settings['transparent']=true;
$check(VisualNavigation::settings($settings)===$settings,'closed responsive/action settings canonicalize');
foreach([
    array_replace($settings,['sticky'=>'yes']),
    array_replace($settings,['desktop'=>['layout'=>'package-css','density'=>'compact']]),
    array_replace($settings,['position'=>'package-controlled']),
    array_replace($settings,['signin'=>['visible'=>true,'label'=>"unsafe\x00label"]]),
] as $bad){try{VisualNavigation::settings($bad);throw new RuntimeException('accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='accepted','arbitrary navigation setting refused');}}
$html=Layout::site('Home','Safe body',[
    ['slug'=>'about','title'=>'About'],
    ['external_url'=>'https://support.example.test/help','title'=>'Support <script>'],
], 'Test Site',true,['navigation_settings'=>$settings]);
$check(str_contains($html,'nav-desktop-left')&&str_contains($html,'nav-density-compact')&&str_contains($html,'nav-mobile-wrap')
    &&str_contains($html,'nav-mobile-actions-stacked')&&str_contains($html,'nav-position-overlay')&&str_contains($html,'nav-sticky')&&str_contains($html,'nav-transparent'),'public renderer selects only bounded core presentation classes');
$check(str_contains($html,'href="/members/login">Secure sign in</a>')&&str_contains($html,'href="/join">Join safely'),
    'action labels change while credential and membership routes remain server-owned');
$memberHtml=Layout::site('Home','Safe body',[],'Test Site',true,['navigation_settings'=>$settings,'member_authenticated'=>true]);
$check(str_contains($memberHtml,'href="/members">My private account</a>')&&!str_contains($memberHtml,'>Secure sign in</a>')&&!str_contains($memberHtml,'>Join safely'),
    'revalidated member context selects only the fixed member route while guest actions stay hidden');
$check(str_contains($html,'href="https://support.example.test/help" rel="external nofollow noopener noreferrer"')
    &&str_contains($html,'Support &lt;script&gt;')&&!str_contains($html,'Support <script>'),'external URL and label render escaped with fixed relationship policy');
$layoutSource=(string)file_get_contents($root.'/src/UI/Layout.php');
$check(str_contains($layoutSource,'$professional[\'classes\'].$navigationClasses')
    &&str_contains($layoutSource,"' theme-public-header'"),
    'navigation presentation classes coexist with the core-owned six-theme composition header identity');
$hidden=$settings;$hidden['signin']['visible']=false;$hidden['membership']['visible']=false;
$hiddenHtml=Layout::site('Home','Safe body',[],'Test Site',true,['navigation_settings'=>$hidden]);
$check(!str_contains($hiddenHtml,'class="header-login"')&&!str_contains($hiddenHtml,'class="site-join"'),
    'header action visibility is bounded without changing credential routes or authorization');
$controller=(string)file_get_contents($root.'/src/Http/DesignController.php');
$navigationEditor=(string)file_get_contents($root.'/src/Design/NavigationEditor.php');
$check(str_contains($controller,'navigation_restore')&&str_contains($controller,'NavigationEditor::render')
    &&str_contains($navigationEditor,'navigationPreviewHtml')
    &&str_contains($navigationEditor,'GlobalNavigationSchema::installed')
    &&str_contains($navigationEditor,'navigation-settings-grid')&&str_contains($navigationEditor,'navigation-action-card')
    &&substr_count($navigationEditor,'navigation-publication-form')===2
    &&substr_count($navigationEditor,'navigation-publication-confirm')===2,
    'admin workspace reuses draft/history/preview/publish authority with explicit responsive control groups');
$check(str_contains($navigationEditor,'Always routes to <code>/members/login</code>')
    &&str_contains($navigationEditor,'Billing and entitlement decisions remain server-owned')
    &&str_contains($navigationEditor,'Always routes to <code>/members</code>'),'admin copy preserves server-owned member boundaries');
$publicSite=(string)file_get_contents($root.'/src/Website/PublicSite.php');
$check(str_contains($publicSite,'memberAuthenticated')&&str_contains($publicSite,'PasswordRecovery($pdo)')
    &&str_contains($publicSite,'$_COOKIE[\'adultcore_member\']'),'public member action requires an existing revalidated member cookie');
$js=(string)file_get_contents($root.'/public/assets/visual-navigation.js');
$check(str_contains($js,"document.createElement")&&str_contains($js,"textContent=value")&&!str_contains($js,'innerHTML'),
    'client editor builds preview through textContent without markup injection');
$css=(string)file_get_contents($root.'/public/assets/style.css');
$check(str_contains($css,'.public-site.nav-position-overlay:not(.nav-sticky) .site-header')
    &&str_contains($css,'.public-site.nav-mobile-wrap .site-nav{display:flex')
    &&str_contains($css,'.public-site.nav-mobile-scroll .site-nav{display:flex')
    &&str_contains($css,'.navigation-settings-grid,.navigation-action-grid{grid-template-columns:1fr}')
    &&str_contains($css,'.navigation-publication-form button{justify-self:stretch;width:100%}'),
    'closed header/mobile presets and narrow builder/publication groups render core CSS instead of package styles');
$check(GlobalNavigationSchema::VERSION==='m42_global_navigation_builder_v1','m42 has stable append-only migration identity');
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,32,JSON_THROW_ON_ERROR);
$check(($contract['revision']??null)===26&&array_slice($contract['declared_migrations']??[],-6)===[GlobalNavigationSchema::VERSION,'m43_public_membership_snapshot_v1','m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1'],'signed database contract retains m42 before appended migrations');
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,32,JSON_THROW_ON_ERROR);
$entry=array_values(array_filter($registry['migrations'],static fn(array $row):bool=>($row['id']??null)===GlobalNavigationSchema::VERSION))[0]??null;
$check(($entry['id']??null)===GlobalNavigationSchema::VERSION&&($entry['path']??null)==='src/Design/GlobalNavigationSchema.php'
    &&($entry['verify_forward']??null)==='verifyForward'&&($entry['rollback']??null)==='rollback','signed registry binds exact m42 lifecycle');
fwrite(STDOUT,"Passed {$checks} global navigation builder checks.\n");
