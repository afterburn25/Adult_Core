<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Http\AdminController;
use AdultCore\Package\PackageCatalog;

$checks=0;
$failures=[];
$check=static function(string $name,bool $condition)use(&$checks,&$failures):void{
    ++$checks;
    if(!$condition)$failures[]=$name;
};

$_SESSION=['admin_csrf'=>str_repeat('a',64)];
$base=[
    'id'=>'guided-addon','type'=>'module','name'=>'Guided add-on','version'=>'1.2.3',
    'publisher'=>'fixture-publisher','enabled'=>true,'blocked'=>[],
    'admin_info_digest'=>str_repeat('b',64),'admin_info_allowed'=>true,
    'admin_info_settings'=>[
        'schema'=>[
            'display_mode'=>[
                'label'=>'Display mode','choices'=>['Compact','Detailed'],'default'=>'Compact',
            ],
        ],
        'values'=>['display_mode'=>'Compact'],'revision'=>str_repeat('0',32),
    ],
];
$configured=$base;
$configured['admin_info_settings']['values']['display_mode']='Detailed';
$configured['admin_info_settings']['revision']=str_repeat('c',32);
$plain=[
    'id'=>'plain-addon','type'=>'module','name'=>'Plain add-on','version'=>'1.0.0',
    'publisher'=>'fixture-publisher','enabled'=>false,'blocked'=>[],
];

$check('Unsigned/default state is not misreported as explicitly saved',
    PackageCatalog::configurationState($base)==='setup');
$check('Persisted revision is reported as configured',
    PackageCatalog::configurationState($configured)==='configured');
$check('Package without signed settings has no configuration state',
    PackageCatalog::configurationState($plain)==='none');
$check('Summary separates setup from configured add-ons',
    PackageCatalog::summary([$base,$configured,$plain])===[
        'installed'=>3,'active'=>2,'attention'=>0,'themes'=>0,
        'configurable'=>2,'setup'=>1,'configured'=>1,
    ]);
$check('Configuration filters are canonical and composable',
    array_column(PackageCatalog::filter([$base,$configured,$plain],
        PackageCatalog::filters(['type'=>'module','status'=>'configured'])),'id')===['guided-addon']);

$manager=new ReflectionMethod(AdminController::class,'packagesContent');
$managerHtml=$manager->invoke(null,'lite',[$base],null,null,null,[],
    ['q'=>'','type'=>'all','status'=>'all'],PackageCatalog::summary([$base]));
$check('Manager links configuration instead of embedding controls in a crowded card',
    str_contains($managerHtml,'/admin/packages/configure?id=guided-addon')
    &&str_contains($managerHtml,'Setup required')
    &&!str_contains($managerHtml,'name="settings[display_mode]"'));

$workspace=new ReflectionMethod(AdminController::class,'packageConfigurationContent');
$setupHtml=$workspace->invoke(null,'lite',$base);
$check('Workspace binds exact package identity and optimistic revision',
    str_contains($setupHtml,'name="id" value="guided-addon"')
    &&str_contains($setupHtml,'name="current_version" value="1.2.3"')
    &&str_contains($setupHtml,'name="manifest_sha256" value="'.str_repeat('b',64).'"')
    &&str_contains($setupHtml,'name="settings_revision" value="'.str_repeat('0',32).'"'));
$check('Workspace accepts only signed enum choices and a confirmation',
    str_contains($setupHtml,'name="settings[display_mode]"')
    &&str_contains($setupHtml,'<option value="Compact" selected>Compact</option>')
    &&str_contains($setupHtml,'name="confirm_change" value="1" required'));
$check('Workspace contains no secret or arbitrary integration fields',
    !str_contains($setupHtml,'type="password"')
    &&!str_contains($setupHtml,'<textarea')
    &&!str_contains($setupHtml,'name="url"')
    &&!str_contains($setupHtml,'name="secret"'));
$configuredHtml=$workspace->invoke(null,'pro',$configured);
$check('Saved state is derived from persisted revision and selected value',
    str_contains($configuredHtml,'Current configuration is saved.')
    &&str_contains($configuredHtml,'<option value="Detailed" selected>Detailed</option>'));

if($failures!==[]){
    fwrite(STDERR,"Failed package configuration UI checks:\n- ".implode("\n- ",$failures)."\n");
    exit(1);
}
fwrite(STDOUT,"Passed {$checks} package configuration UI checks.\n");
