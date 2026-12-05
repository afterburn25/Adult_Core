<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemeCustomizationSchema;
use AdultCore\Theme\ThemeCustomizations;
use AdultCore\Theme\ThemePackageBlueprint;
$checks=0;
$check=static function(bool $condition,string $message)use(&$checks):void {
    ++$checks;if (!$condition) throw new RuntimeException('FAIL: '.$message);
};
$reject=static function(callable $operation,string $message)use($check):void {
    try {$operation();$check(false,$message);} catch (RuntimeException) {$check(true,$message);}
};

$responsive=[];
foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
    $responsive[$breakpoint]=['x'=>0,'y'=>0,'scale'=>100,'alignment'=>'center','visible'=>true,'layer'=>0];
}
$effects=['opacity'=>100,'brightness'=>100,'contrast'=>100,'shadow'=>'soft','glow'=>'none','outline'=>'none','soft_fade'=>'none'];
$blueprint=['schema'=>ThemePackageBlueprint::SCHEMA,'pages'=>[],'slots'=>[]];
foreach (ThemePackageBlueprint::REQUIRED_SLOTS as $role=>$definition) {
    $slot=['id'=>$role,'role'=>$role,'type'=>$definition['type']];
    if ($definition['cardinality']==='list') $slot['assets']=$role==='section_backgrounds'?['assets/section.webp']:[];
    else $slot['asset']=$role==='hero_background'?'assets/hero.webp':null;
    $blueprint['slots'][]=$slot;
}
$assignment=static fn(array $source,array $overrides=[]):array=>array_replace_recursive([
    'source'=>$source,'responsive'=>$responsive,'effects'=>$effects,
],$overrides);
$input=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>'neon-nights','slots'=>[
    'hero_background'=>[$assignment(['kind'=>'package','asset'=>'assets/hero.webp'])],
    'hero_cutout_primary'=>[$assignment(['kind'=>'design','asset_id'=>7])],
    'about_cutout'=>[['source'=>['kind'=>'none']]],
]];
$decoded=ThemeCustomization::decode($input,'neon-nights',$blueprint);
$check(array_keys($decoded['slots'])===['hero_background','hero_cutout_primary'],
    'none means assignment removal and canonical slots have stable order');
$check(ThemeCustomization::designAssetIds($decoded)===[7],'design source identity remains a stable local asset ID');
$check(ThemeCustomization::decode(ThemeCustomization::encode($decoded),'neon-nights',$blueprint)===$decoded,
    'canonical theme customization round trips deterministically');
$listInput=$input;
$listInput['slots']['section_backgrounds']=[
    ['source'=>['kind'=>'none']],
    $assignment(['kind'=>'package','asset'=>'assets/section.webp']),
];
$listDecoded=ThemeCustomization::decode($listInput,'neon-nights',$blueprint);
$check(($listDecoded['slots']['section_backgrounds'][0]['source']??null)===['kind'=>'none']
    &&($listDecoded['slots']['section_backgrounds'][1]['source']['asset']??null)==='assets/section.webp'
    &&ThemeCustomization::decode(ThemeCustomization::encode($listDecoded),'neon-nights',$blueprint)===$listDecoded,
    'list removal placeholders retain stable later identities through canonical round trips');
$objectBlueprint=$blueprint;
foreach ($objectBlueprint['slots'] as &$slot) {
    if (($slot['role']??null)==='hero_background') {
        $slot['asset']=['path'=>'assets/hero.webp','demo'=>false,'public_default'=>true];
    }
}
unset($slot);
$check(ThemeCustomization::decode($input,'neon-nights',$objectBlueprint)===$decoded,
    'signed object asset references retain package customization compatibility');
$reject(static fn()=>ThemeCustomization::decode($input,'different-theme',$blueprint),
    'theme identity cannot be moved to another theme');
$bad=$input;$bad['theme_id']='UPPER';
$reject(static fn()=>ThemeCustomization::decode($bad,'UPPER',$blueprint),'theme ID uses signed package identifier grammar');
$bad=$input;$bad['slots']['unknown']=[];
$reject(static fn()=>ThemeCustomization::decode($bad,'neon-nights',$blueprint),'unknown slot is rejected');
$bad=$input;$bad['slots']['hero_background'][0]['source']['asset']='assets/not-signed.webp';
$reject(static fn()=>ThemeCustomization::decode($bad,'neon-nights',$blueprint),'package source must belong to the signed slot');
$bad=$input;$bad['slots']['hero_cutout_primary'][0]['source']['asset_id']=0;
$reject(static fn()=>ThemeCustomization::decode($bad,'neon-nights',$blueprint),'design source requires a positive stable ID');
foreach ([
    ['responsive','desktop','x',201],['responsive','tablet','y',-101],['responsive','mobile','scale',301],
    ['responsive','desktop','layer',101],['effects',null,'opacity',101],['effects',null,'brightness',201],
    ['effects',null,'contrast',-1],
] as [$section,$breakpoint,$field,$value]) {
    $bad=$input;
    if ($breakpoint===null) $bad['slots']['hero_background'][0][$section][$field]=$value;
    else $bad['slots']['hero_background'][0][$section][$breakpoint][$field]=$value;
    $reject(static fn()=>ThemeCustomization::decode($bad,'neon-nights',$blueprint),$field.' bound is enforced');
}
foreach ([['shadow','huge'],['glow','rainbow'],['outline','script'],['soft_fade','custom-css']] as [$field,$value]) {
    $bad=$input;$bad['slots']['hero_background'][0]['effects'][$field]=$value;
    $reject(static fn()=>ThemeCustomization::decode($bad,'neon-nights',$blueprint),$field.' is a closed enum');
}
$bad=$input;$bad['slots']['hero_background'][]=$assignment(['kind'=>'package','asset'=>'assets/hero.webp']);
$reject(static fn()=>ThemeCustomization::decode($bad,'neon-nights',$blueprint),'single slots cannot retain multiple assignments');

if (in_array('sqlite',PDO::getAvailableDrivers(),true)) {
    $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE ac_design_assets (id INTEGER PRIMARY KEY, public_ok INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE ac_theme_customizations (
        theme_id TEXT PRIMARY KEY,revision INTEGER NOT NULL,draft_json TEXT NOT NULL,
        published_revision INTEGER NULL,published_json TEXT NULL,updated_at TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE ac_theme_customization_history (
        theme_id TEXT NOT NULL,revision INTEGER NOT NULL,customization_json TEXT NOT NULL,saved_at TEXT NOT NULL,
        PRIMARY KEY(theme_id,revision))');
    $pdo->exec('INSERT INTO ac_design_assets(id,public_ok) VALUES (7,1),(8,0)');
    $repository=new ThemeCustomizations($pdo);
    $check($repository->load('neon-nights',$blueprint)['revision']===0,'missing theme begins at revision zero');
    $check($repository->save('neon-nights',$decoded,0,$blueprint)===1,'first save creates revision one');
    $reject(static fn()=>$repository->save('neon-nights',$decoded,0,$blueprint),'stale create revision is rejected');
    $repository->publish('neon-nights',1,$blueprint);
    $published=$repository->load('neon-nights',$blueprint)['published'];
    $check($published!==null&&$published['revision']===1&&$published['customization']===$decoded,
        'publication copies an immutable canonical snapshot');
    $changed=$decoded;$changed['slots']['hero_cutout_primary'][0]['responsive']['mobile']['visible']=false;
    $check($repository->save('neon-nights',$changed,1,$blueprint)===2,'optimistic draft update advances revision');
    $loaded=$repository->load('neon-nights',$blueprint);
    $check($loaded['published']===$published&&$loaded['customization']!==$published['customization'],
        'later draft edits do not mutate the publication snapshot');
    $check($repository->restore('neon-nights',2,1,$blueprint)===3,'restore creates a new draft revision');
    $check($repository->load('neon-nights',$blueprint)['published']===$published,'restore never publishes');
    $repository->unpublish('neon-nights',1);
    $check($repository->load('neon-nights',$blueprint)['published']===null,'unpublish removes only publication assignment');
    $private=$input;$private['theme_id']='pink-obsession';$private['slots']['hero_cutout_primary'][0]['source']['asset_id']=8;
    $repository->save('pink-obsession',$private,0,$blueprint);
    $reject(static fn()=>$repository->publish('pink-obsession',1,$blueprint),'non-public design asset cannot be published');
    $check($repository->load('neon-nights',$blueprint)['revision']===3,'theme IDs isolate update-safe ownership');
    $check(count($repository->history('neon-nights'))===3,'successful draft revisions retain private history');
} else {
    fwrite(STDOUT,"SKIP: pdo_sqlite unavailable; portable repository exercised by MySQL/MariaDB job.\n");
}

$root=dirname(__DIR__);
$schema=(string)file_get_contents($root.'/src/Theme/ThemeCustomizationSchema.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');
$build=(string)file_get_contents($root.'/scripts/build-release.php');
$registry=json_decode((string)file_get_contents($root.'/src/Database/release-migration-registry.json'),true,32,JSON_THROW_ON_ERROR);
$contract=json_decode((string)file_get_contents($root.'/src/Database/release-schema-contract.json'),true,16,JSON_THROW_ON_ERROR);
$entry=null;foreach($registry['migrations'] as $candidate)if(($candidate['id']??null)===ThemeCustomizationSchema::VERSION)$entry=$candidate;
$check(ThemeCustomizationSchema::VERSION==='m40_theme_customization_persistence_v1','m40 has stable migration ID');
$check(is_array($entry)&&($entry['id']??null)===ThemeCustomizationSchema::VERSION
    &&($entry['path']??null)==='src/Theme/ThemeCustomizationSchema.php'
    &&($entry['sha256']??null)===hash('sha256',str_replace(["\r\n","\r"],"\n",$schema))
    &&($entry['verify_forward']??null)==='verifyForward'&&($entry['rollback']??null)==='rollback'
    &&($entry['verify_rollback']??null)==='verifyRollback','signed migration registry binds exact canonical m40 source');
$check(($contract['revision']??null)===24&&in_array(ThemeCustomizationSchema::VERSION,$contract['declared_migrations'],true),
    'database contract retains m40 after the appended schedule migration');
$check(str_contains($setup,'ThemeCustomizationSchema::migrate($pdo)')
    &&str_contains($setup,"'Private theme customization drafts and publication snapshots'=>ThemeCustomizationSchema::VERSION")
    &&str_contains($health,'ThemeCustomizationSchema::VERSION'),'authenticated Setup and generic Site Health include m40');
$check(str_contains($build,"'src/Theme/ThemeCustomization.php','src/Theme/ThemeCustomizationSchema.php','src/Theme/ThemeCustomizations.php'")
    &&str_contains($build,"'docs/PROFESSIONAL_THEMES.md','docs/THEME_CUSTOMIZATION_PERSISTENCE.md'"),
    'release inventory contains persistence runtime and operator documentation');

fwrite(STDOUT,"Theme customization tests passed ({$checks} checks).\n");
