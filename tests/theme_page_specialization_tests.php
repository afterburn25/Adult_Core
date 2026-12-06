<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';
require __DIR__.'/theme_generation_fixture.php';

use AdultCore\Theme\ThemeBlueprintV2;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\Theme\ThemePublicPresentation;
use AdultCore\UI\Layout;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('Theme page specialization test failed: '.$label);++$checks;
};

$matrix=[
    'midnight-luxury'=>['gallery-collections'=>'luxury-rail','video-feature'=>'invitation-screen','video-collections'=>'gilded-row','biography'=>'editorial-portrait','social-links'=>'minimal-links','update-journal'=>'editorial-journal','membership-comparison'=>'gilded-plans','support-contact'=>'concierge'],
    'red-velvet'=>['gallery-collections'=>'crimson-masonry','video-feature'=>'red-screen','video-collections'=>'cinema-grid','biography'=>'lounge-profile','social-links'=>'lounge-links','update-journal'=>'crimson-feed','membership-comparison'=>'spotlight-plans','support-contact'=>'lounge-support'],
    'neon-nights'=>['gallery-collections'=>'neon-grid','video-feature'=>'neon-stage','video-collections'=>'glow-grid','biography'=>'club-profile','social-links'=>'neon-links','update-journal'=>'neon-feed','membership-comparison'=>'neon-plans','support-contact'=>'neon-support'],
    'pink-obsession'=>['gallery-collections'=>'polaroid-grid','video-feature'=>'diary-screen','video-collections'=>'soft-grid','biography'=>'polaroid-profile','social-links'=>'script-links','update-journal'=>'diary-pages','membership-comparison'=>'ribbon-plans','support-contact'=>'personal-note'],
    'monochrome'=>['gallery-collections'=>'zine-wall','video-feature'=>'zine-feature','video-collections'=>'torn-grid','biography'=>'zine-profile','social-links'=>'sticker-links','update-journal'=>'zine-feed','membership-comparison'=>'poster-plans','support-contact'=>'zine-contact'],
    'cyber-afterdark'=>['gallery-collections'=>'cinema-reel','video-feature'=>'private-screening','video-collections'=>'reel-grid','biography'=>'cinema-profile','social-links'=>'credits-links','update-journal'=>'screening-log','membership-comparison'=>'ticket-plans','support-contact'=>'box-office'],
];
$pages=['gallery-collections'=>'galleries','video-feature'=>'videos','video-collections'=>'videos','biography'=>'about','social-links'=>'about','update-journal'=>'updates','membership-comparison'=>'membership','support-contact'=>'contact'];
$catalog=['items'=>[
    ['key'=>'public-preview','title'=>'Public preview','category'=>'Editorial','description'=>'Deliberately public descriptive copy.','locked'=>false,'entry_action'=>'none','preview_asset_id'=>null,'preview_asset_sha256'=>null],
    ['key'=>'member-preview','title'=>'Member preview','category'=>'Studio','description'=>'A public shell with a fixed member action.','locked'=>true,'entry_action'=>'member_library','preview_asset_id'=>null,'preview_asset_sha256'=>null],
],'categories'=>['Editorial','Studio'],'page'=>1,'has_previous'=>false,'has_next'=>false,'category'=>'','search'=>''];
$teasers=[['title'=>'Published journal note','summary'=>'Explicit public update copy.','preview_asset_id'=>null,'preview_asset_sha256'=>null]];
$menu=[['external_url'=>'https://creator.example/profile','title'=>'Published profile']];
$validatePages=static function(array $blueprint,array $manifest):void{
    $slotIds=[];foreach($blueprint['slots']??[] as $slot){if(is_array($slot)&&is_string($slot['role']??null))$slotIds[]=$slot['role'];}
    ThemeBlueprintV2::validatePages($blueprint['pages']??null,$manifest,$slotIds);
};

foreach($matrix as $themeId=>$expected){
    $blueprint=json_decode((string)file_get_contents($root.'/themes/'.$themeId.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
    $manifest=json_decode((string)file_get_contents($root.'/themes/'.$themeId.'/manifest.json'),true,16,JSON_THROW_ON_ERROR);
    $check(($manifest['version']??null)==='1.5.0',$themeId.' source version advances coherently');
    $validatePages($blueprint,$manifest);$check(true,$themeId.' exact source blueprint passes the closed grammar');
    foreach($expected as $component=>$variant){
        $pageId=$pages[$component];$page=ThemePackageBlueprint::pagePresentation($blueprint,$pageId);
        $found=false;
        foreach(($page['sections']??[]) as $section){
            if(($section['component']??null)===$component&&($section['variant']??null)===$variant){$found=true;break;}
        }
        $check($found,$themeId.' '.$pageId.' uses its approved '.$component.'/'.$variant.' arrangement');
    }
    foreach(['galleries','videos','about','updates','membership','contact'] as $pageId){
        $presentation=ThemePublicPresentation::compose(themeGenerationFixture($themeId,$blueprint),$pageId,null,static fn(int $id):bool=>false);
        $html=Layout::site(ucfirst($pageId),'Owner body <script>private()</script>',$menu,'Fixture Site',false,[
            'theme_public_presentation'=>$presentation,
            'public_catalog_active'=>true,'public_catalog'=>$catalog,'public_teasers'=>$teasers,
            'public_membership_names'=>['Founders <Circle>','Night Pass'],
        ],false,$pageId);
        $check(str_contains($html,'data-theme-schema="v2"'),$themeId.' '.$pageId.' renders as authenticated v2 composition');
        $check(!str_contains($html,'<script>private()</script>')&&!str_contains($html,'private_url')
            &&!str_contains($html,'player_url')&&!str_contains($html,'$9.99'),$themeId.' '.$pageId.' emits no raw owner HTML, private URL or invented price');
        if($pageId==='galleries')$check(substr_count($html,'data-public-catalog="galleries"')===1&&str_contains($html,'data-public-collection-shell'),$themeId.' gallery collection uses one safe published catalog');
        if($pageId==='videos')$check(substr_count($html,'data-public-video-feature')===1&&substr_count($html,'data-public-catalog="videos"')===1&&str_contains($html,'data-public-collection-shell'),$themeId.' videos render one safe feature and one safe collection shell');
        if($pageId==='updates')$check(substr_count($html,'data-public-teaser-snapshot="updates"')===1,$themeId.' update journal uses one safe published teaser snapshot');
        if($pageId==='membership')$check(substr_count($html,'data-public-membership-options')===1&&str_contains($html,'Founders &lt;Circle&gt;'),$themeId.' membership comparison uses escaped published tier names only');
        if(in_array($pageId,['about','contact'],true))$check(str_contains($html,'href="https://creator.example/profile"')&&str_contains($html,'rel="external nofollow noopener noreferrer"'),$themeId.' '.$pageId.' reuses validated published external navigation');
    }
}

$probe=json_decode((string)file_get_contents($root.'/themes/midnight-luxury/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$probe['pages'][1]['sections'][1]['component']='arbitrary-template';
$manifest=json_decode((string)file_get_contents($root.'/themes/midnight-luxury/manifest.json'),true,16,JSON_THROW_ON_ERROR);
$rejected=false;try{$validatePages($probe,$manifest);}catch(RuntimeException){$rejected=true;}
$check($rejected,'arbitrary package component remains rejected');
$probe=json_decode((string)file_get_contents($root.'/themes/midnight-luxury/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$probe['pages'][1]['sections'][1]['tokens'][]='private_media_url';
$rejected=false;try{$validatePages($probe,$manifest);}catch(RuntimeException){$rejected=true;}
$check($rejected,'private or arbitrary package token remains rejected');
$probe=json_decode((string)file_get_contents($root.'/themes/midnight-luxury/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$probe['pages'][1]['sections'][1]['actions'][]='checkout';
$rejected=false;try{$validatePages($probe,$manifest);}catch(RuntimeException){$rejected=true;}
$check($rejected,'arbitrary package action remains rejected');

fwrite(STDOUT,"Passed {$checks} professional theme page specialization checks.\n");
