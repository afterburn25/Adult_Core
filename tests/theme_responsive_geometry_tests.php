<?php

declare(strict_types=1);

$root=dirname(__DIR__);$checks=0;
function geometryCheck(bool $condition,string $label):void
{
    global $checks;if(!$condition)throw new RuntimeException('Theme responsive geometry test failed: '.$label);++$checks;
}

$expected=[
    'midnight-luxury'=>[
        'primary'=>[[28,52,106,'start'],[34,54,90,'start'],[50,62,76,'center']],
        'primary_effects'=>['shadow'=>'strong','glow'=>'soft','outline'=>'none','opacity'=>100],
        'about_desktop'=>[24,52,94,'start'],
    ],
    'red-velvet'=>[
        'primary'=>[[30,55,112,'start'],[36,57,96,'start'],[50,64,82,'center']],
        'primary_effects'=>['shadow'=>'strong','glow'=>'soft','outline'=>'dark','opacity'=>100],
        'about_desktop'=>[28,53,98,'start'],
    ],
    'neon-nights'=>[
        'primary'=>[[29,53,114,'start'],[35,55,96,'start'],[50,63,82,'center']],
        'primary_effects'=>['shadow'=>'strong','glow'=>'strong','outline'=>'accent','opacity'=>100],
        'about_desktop'=>[75,52,96,'end'],
    ],
    'pink-obsession'=>[
        'primary'=>[[68,55,108,'end'],[62,57,92,'end'],[50,63,78,'center']],
        'primary_effects'=>['shadow'=>'soft','glow'=>'none','outline'=>'light','opacity'=>100],
        'about_desktop'=>[25,52,92,'start'],
    ],
    'monochrome'=>[
        'primary'=>[[32,52,118,'start'],[38,54,100,'start'],[48,62,86,'center']],
        'primary_effects'=>['shadow'=>'strong','glow'=>'none','outline'=>'accent','opacity'=>100],
        'about_desktop'=>[27,51,100,'start'],
    ],
    'cyber-afterdark'=>[
        'primary'=>[[25,55,108,'start'],[31,57,92,'start'],[50,64,78,'center']],
        'primary_effects'=>['shadow'=>'strong','glow'=>'soft','outline'=>'light','opacity'=>100],
        'about_desktop'=>[24,54,94,'start'],
    ],
];
$creatorRoles=['hero_cutout_primary','hero_cutout_secondary','about_cutout','callout_cutout'];
$breakpoints=['desktop','tablet','mobile'];$signatures=[];
foreach($expected as $themeId=>$contract){
    $manifest=json_decode((string)file_get_contents($root.'/themes/'.$themeId.'/manifest.json'),true,32,JSON_THROW_ON_ERROR);
    $blueprint=json_decode((string)file_get_contents($root.'/themes/'.$themeId.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
    geometryCheck(($manifest['id']??null)===$themeId&&($manifest['version']??null)==='1.6.0'
        &&($manifest['publisher']??null)==='adult-core-studio'
        &&($manifest['asset_provenance']['review_status']??null)==='publisher_review_required'
        &&($manifest['asset_provenance']['commercial_approval']??null)===false,
        $themeId.' advances source identity without changing authority');
    $slots=[];
    foreach($blueprint['slots']??[] as $slot){
        if(is_array($slot)&&in_array($slot['role']??null,$creatorRoles,true))$slots[$slot['role']]=$slot;
    }
    geometryCheck(array_keys($slots)===$creatorRoles,$themeId.' retains the four stable creator roles in order');
    foreach($slots as $role=>$slot){
        geometryCheck(($slot['type']??null)==='creator_cutout'
            &&($slot['asset']['path']??null)==='assets/demo-creator-cutout.png'
            &&($slot['asset']['demo']??null)===true&&($slot['asset']['public_default']??null)===false,
            $themeId.' '.$role.' remains a separate preview-only transparent cutout');
        geometryCheck(array_keys($slot['responsive']??[])===$breakpoints
            &&array_keys($slot['effects']??[])===['shadow','glow','outline','opacity'],
            $themeId.' '.$role.' retains bounded responsive and effect vocabularies');
    }
    $primary=$slots['hero_cutout_primary'];$actual=[];
    foreach($breakpoints as $breakpoint){
        $value=$primary['responsive'][$breakpoint];
        $actual[]=[$value['x'],$value['y'],$value['scale'],$value['alignment']];
        geometryCheck($value['visible']===true,$themeId.' primary cutout remains visible on '.$breakpoint);
    }
    geometryCheck($actual===$contract['primary']&&$primary['effects']===$contract['primary_effects'],
        $themeId.' has its reviewed hero creator composition');
    $about=$slots['about_cutout']['responsive']['desktop'];
    geometryCheck([$about['x'],$about['y'],$about['scale'],$about['alignment']]===$contract['about_desktop'],
        $themeId.' has its reviewed biography creator anchor');
    geometryCheck($primary['responsive']['mobile']['scale']<$primary['responsive']['desktop']['scale']
        &&$slots['hero_cutout_secondary']['responsive']['desktop']['visible']===false
        &&$slots['callout_cutout']['responsive']['mobile']['visible']===false,
        $themeId.' intentionally simplifies its narrow composition');
    $canonical=[];foreach($creatorRoles as $role)$canonical[$role]=[
        'layer'=>$slots[$role]['layer'],'responsive'=>$slots[$role]['responsive'],'effects'=>$slots[$role]['effects'],
    ];
    $signatures[$themeId]=hash('sha256',json_encode($canonical,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}
geometryCheck(count(array_unique($signatures))===6,
    'all six source packs have distinct complete responsive creator-composition signatures');
geometryCheck(count(array_unique(array_map(static fn(array $item):string=>json_encode($item['primary'],JSON_THROW_ON_ERROR),$expected)))===6,
    'all six primary desktop tablet and mobile geometry contracts are distinct');

echo "Passed {$checks} theme responsive geometry checks.\n";
