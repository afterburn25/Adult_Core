<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';
require __DIR__.'/theme_generation_fixture.php';

use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\UI\Layout;

$root=dirname(__DIR__);
$themes=[
    'midnight-luxury'=>['name'=>'Midnight Temptation','title'=>'After dark. By invitation.'],
    'red-velvet'=>['name'=>'The Red Room','title'=>'Enter the Red Room.'],
    'neon-nights'=>['name'=>'Neon After Hours','title'=>'Never just ordinary.'],
    'pink-obsession'=>['name'=>'Private Obsession','title'=>'A little more personal.'],
    'monochrome'=>['name'=>'Beautiful Chaos','title'=>'Break the mold.'],
    'cyber-afterdark'=>['name'=>'Velvet Cinema','title'=>'The private screening.'],
];
$themeId='midnight-luxury';
$requestQuery=[];parse_str((string)(parse_url((string)($_SERVER['REQUEST_URI']??'/'),PHP_URL_QUERY)??''),$requestQuery);
if(is_string($requestQuery['theme']??null)&&isset($themes[$requestQuery['theme']]))$themeId=$requestQuery['theme'];
elseif(is_string($_SERVER['HTTP_REFERER']??null)){
    $refererQuery=[];parse_str((string)(parse_url($_SERVER['HTTP_REFERER'],PHP_URL_QUERY)??''),$refererQuery);
    if(is_string($refererQuery['theme']??null)&&isset($themes[$refererQuery['theme']]))$themeId=$refererQuery['theme'];
}
$themeRoot=$root.'/themes/'.$themeId.'/payload';
$blueprint=json_decode((string)file_get_contents($themeRoot.'/theme.json'),true,32,JSON_THROW_ON_ERROR);
$customization=['slots'=>[
    'hero_cutout_primary'=>[['source'=>['kind'=>'design','asset_id'=>41]]],
    'about_cutout'=>[['source'=>['kind'=>'design','asset_id'=>42]]],
]];
$presentation=ThemePublicPresentation::compose(
    themeGenerationFixture($themeId,$blueprint),'home',$customization,
    static fn(int $id):bool=>in_array($id,[41,42],true),
);
if($presentation===null)throw new RuntimeException('Unable to compose Midnight visual fixture.');

$path=parse_url((string)($_SERVER['REQUEST_URI']??'/'),PHP_URL_PATH)?:'/';
$serve=static function(string $file,string $mime):never{
    header('Content-Type: '.$mime);header('Cache-Control: no-store');readfile($file);exit;
};
if($path==='/assets/style.css')$serve($root.'/public/assets/style.css','text/css; charset=utf-8');
if($path==='/assets/theme-public-components.css')$serve($root.'/public/assets/theme-public-components.css','text/css; charset=utf-8');
if($path==='/theme.css')$serve($themeRoot.'/assets/theme.css','text/css; charset=utf-8');
if($path==='/design.css'||$path==='/assets/visual-widgets.js'){
    header('Content-Type: '.($path==='/design.css'?'text/css':'application/javascript').' ; charset=utf-8');exit;
}
if($path==='/theme-public.css'){
    header('Content-Type: text/css; charset=utf-8');header('Cache-Control: no-store');
    echo ThemePublicPresentation::css($presentation);exit;
}
if(preg_match('#^/theme-asset/([a-z][a-z0-9_-]{1,63})$#D',$path,$match)===1){
    $catalog=\AdultCore\Theme\ThemePackageBlueprint::assetCatalog($blueprint,false);
    $entry=$catalog[$match[1]]??null;
    if(is_array($entry)&&is_string($entry['path']??null))$serve($themeRoot.'/'.$entry['path'],'image/webp');
}
if(preg_match('#^/theme-public-asset/(hero_cutout_primary|about_cutout)/(41|42)$#D',$path)===1){
    $serve($themeRoot.'/assets/demo-creator-cutout.png','image/png');
}
if(preg_match('#^/(?:public-catalog-asset/(?:galleries|videos)/[a-z0-9-]+/[0-9]+|public-teaser-asset/updates/[0-9]+)$#D',$path)===1){
    $serve($themeRoot.'/assets/backgrounds/gallery-preview-v1.webp','image/webp');
}
if($path!=='/') {http_response_code(404);exit;}

$catalog=['items'=>[
    ['key'=>'velvet-nights','title'=>'Velvet Nights','category'=>'Featured gallery','description'=>'An elegant public preview from the latest collection.','locked'=>true,'entry_action'=>'sign_in','preview_asset_id'=>801,'preview_asset_sha256'=>str_repeat('a',64)],
    ['key'=>'after-dark','title'=>'After Dark','category'=>'Private collection','description'=>'A cinematic glimpse behind the velvet curtain.','locked'=>true,'entry_action'=>'sign_in','preview_asset_id'=>802,'preview_asset_sha256'=>str_repeat('b',64)],
    ['key'=>'candlelight','title'=>'Candlelight','category'=>'Editorial set','description'=>'Champagne light, velvet shadows and a refined mood.','locked'=>true,'entry_action'=>'member_library','preview_asset_id'=>803,'preview_asset_sha256'=>str_repeat('c',64)],
    ['key'=>'midnight-suite','title'=>'Midnight Suite','category'=>'VIP collection','description'=>'A polished preview reserved for the private experience.','locked'=>true,'entry_action'=>'member_library','preview_asset_id'=>804,'preview_asset_sha256'=>str_repeat('d',64)],
],'categories'=>['Editorial set','Featured gallery','Private collection','VIP collection'],'page'=>1,
    'has_previous'=>false,'has_next'=>false,'category'=>'','search'=>''];
$updates=[
    ['title'=>'New public preview','summary'=>'A new public note from the site owner.','preview_asset_id'=>901,'preview_asset_sha256'=>str_repeat('e',64)],
    ['title'=>'Studio public preview','summary'=>'An editorial preview selected for public visitors.','preview_asset_id'=>902,'preview_asset_sha256'=>str_repeat('f',64)],
];
$menu=[];
foreach(['galleries'=>'Galleries','videos'=>'Videos','about'=>'About Me','updates'=>'Updates','membership'=>'Membership','contact'=>'Contact'] as $slug=>$title){
    $menu[]=['slug'=>$slug,'title'=>$title,'children'=>[]];
}
echo Layout::site($themes[$themeId]['title'],
    'Exclusive galleries, private videos and a more personal experience.',$menu,
    $themes[$themeId]['name'],true,[
        'theme_public_presentation'=>$presentation,
        'navigation_settings'=>\AdultCore\Design\VisualNavigation::defaultSettings(),
        'public_home_sections'=>[
            'galleries'=>['active'=>true,'data'=>$catalog],
            'videos'=>['active'=>true,'data'=>$catalog],
            'about'=>['active'=>true,'data'=>['title'=>'About Me','body'=>'Welcome to my private world — a place for elegant editorials, personal updates and a closer connection.']],
            'updates'=>['active'=>true,'data'=>$updates],
            'membership'=>['active'=>true,'data'=>['Basic','Premium','VIP']],
        ],
    ],false,'home');
