<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Theme\ThemeCreatorBatch;
use AdultCore\Theme\ThemeCustomization;

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $condition,string $message)use(&$checks):void {
    ++$checks;if (!$condition) throw new RuntimeException('FAIL: '.$message);
};
$refuse=static function(callable $operation,string $message)use($check):void {
    try {$operation();$check(false,$message);} catch (RuntimeException) {$check(true,$message);}
};

$blueprint=json_decode((string)file_get_contents($root.'/themes/midnight-luxury/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
$slots=[];
foreach ($blueprint['slots'] as $slot) $slots[$slot['role']]=$slot;
$assignment=static function(array $slot,string $kind,int|string $identity):array {
    $responsive=[];
    foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
        $responsive[$breakpoint]=$slot['responsive'][$breakpoint]+['layer'=>$slot['layer']['z_index']];
    }
    $source=$kind==='design'?['kind'=>'design','asset_id'=>(int)$identity]:['kind'=>'package','asset'=>(string)$identity];
    return ['source'=>$source,'responsive'=>$responsive,
        'effects'=>$slot['effects']+['brightness'=>100,'contrast'=>100,'soft_fade'=>'none']];
};
$base=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>'midnight-luxury','slots'=>[
    'hero_background'=>[$assignment($slots['hero_background'],'package','assets/backgrounds/hero-environment-v2.webp')],
    'hero_cutout_primary'=>[$assignment($slots['hero_cutout_primary'],'package','assets/demo-creator-cutout.png')],
    'about_cutout'=>[$assignment($slots['about_cutout'],'design',91)],
]];
$base['slots']['hero_cutout_primary'][0]['responsive']['desktop']['x']=37;

$creator=ThemeCreatorBatch::slots($blueprint);
$check(array_keys($creator)===['hero_cutout_primary','hero_cutout_secondary','about_cutout','callout_cutout'],
    'wizard roles are the exact blueprint-declared creator roles consumed by the public presentation');
$clean=ThemeCreatorBatch::withoutDemoAssignments('midnight-luxury',$blueprint,$base);
$check(isset($clean['slots']['hero_background'],$clean['slots']['about_cutout'])
    &&!isset($clean['slots']['hero_cutout_primary']),
    'preview-only demo assignment is removed without touching background or legitimate local assignments');
$positions=ThemeCreatorBatch::positions($blueprint,$clean,2);
$check(count($positions)===4&&array_column($positions,'role')===array_keys($creator),
    'single-cardinality creator blueprint exposes exactly one position per declared role');

$selection=[];
foreach ($positions as $position) $selection[$position['role']][$position['index']]='none';
$selection['hero_cutout_primary'][0]='design:101';
$selection['about_cutout'][0]='design:102';
$candidate=ThemeCreatorBatch::assign('midnight-luxury',$blueprint,$base,$selection,[101,102]);
$check(($candidate['slots']['hero_background'][0]['source']['asset']??null)==='assets/backgrounds/hero-environment-v2.webp'
    &&($candidate['slots']['hero_cutout_primary'][0]['source']['asset_id']??null)===101
    &&($candidate['slots']['about_cutout'][0]['source']['asset_id']??null)===102,
    'batch assignment changes only selected creator sources and retains the independent background');
$check(($candidate['slots']['hero_cutout_primary'][0]['responsive']['desktop']['x']??null)===37,
    'replacement preserves the prior responsive transform instead of resetting it');
$check(!str_contains(ThemeCustomization::encode($candidate),'demo-creator-cutout'),
    'canonical wizard candidate contains no preview-only demo package reference');

$invalid=$selection;$invalid['hero_background']=[0=>'design:101'];
$refuse(static fn()=>ThemeCreatorBatch::assign('midnight-luxury',$blueprint,$base,$invalid,[101,102]),
    'background role cannot be submitted through creator assignment flow');
$invalid=$selection;$invalid['about_cutout'][0]='design:999';
$refuse(static fn()=>ThemeCreatorBatch::assign('midnight-luxury',$blueprint,$base,$invalid,[101,102]),
    'asset outside the private upload batch is refused');
$invalid=$selection;unset($invalid['about_cutout']);
$refuse(static fn()=>ThemeCreatorBatch::assign('midnight-luxury',$blueprint,$base,$invalid,[101,102]),
    'every declared creator position requires an explicit keep, remove or batch-image choice');
$refuse(static fn()=>ThemeCreatorBatch::positions($blueprint,$clean,ThemeCreatorBatch::MAX_UPLOADS+1),
    'batch upload count is bounded before role positions are constructed');

fwrite(STDOUT,"Theme creator batch tests passed ({$checks} checks).\n");
