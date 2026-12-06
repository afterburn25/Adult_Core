<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemeCustomizationSchema;
use AdultCore\Theme\ThemeCustomizations;
use AdultCore\Theme\ThemeCustomizationCompatibility;
use AdultCore\Theme\ThemeCustomizationMutex;
use AdultCore\Theme\ThemeBlueprintV2;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\Package\PackageStore;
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
$withEditor=$input;
$withEditor['slots']['hero_cutout_primary'][0]['editor']=['label'=>'  Lead portrait  ','locked'=>true];
$editorDecoded=ThemeCustomization::decode($withEditor,'neon-nights',$blueprint);
$check(($editorDecoded['slots']['hero_cutout_primary'][0]['editor']??null)===['label'=>'Lead portrait','locked'=>true]
    &&ThemeCustomization::decode(ThemeCustomization::encode($editorDecoded),'neon-nights',$blueprint)===$editorDecoded,
    'bounded private display labels and editing locks canonicalize without changing signed slot identity');
foreach ([
    ['label'=>str_repeat('a',81),'locked'=>false],
    ['label'=>"unsafe\nlabel",'locked'=>false],
    ['label'=>'Layer','locked'=>1],
    ['label'=>'Layer','locked'=>false,'html'=>'<b>unsafe</b>'],
] as $editor) {
    $bad=$input;$bad['slots']['hero_cutout_primary'][0]['editor']=$editor;
    $reject(static fn()=>ThemeCustomization::decode($bad,'neon-nights',$blueprint),
        'editor metadata remains bounded, typed and exact-key only');
}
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
    $pdo->exec('CREATE TABLE ac_schema_migrations (version TEXT PRIMARY KEY,applied_at TEXT NOT NULL)');
    $pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,CURRENT_TIMESTAMP)')
        ->execute([ThemeCustomizationSchema::VERSION]);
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
    $heldMutation=ThemeCustomizationMutex::acquire($pdo,'neon-nights');
    $reject(static fn()=>$repository->publish('neon-nights',3,$blueprint),
        'shared transition mutex refuses a concurrent publish');
    $reject(static fn()=>$repository->unpublish('neon-nights',1),
        'shared transition mutex refuses a concurrent unpublish');
    $reject(static fn()=>$repository->restore('neon-nights',3,1,$blueprint),
        'shared transition mutex refuses a concurrent history restore');
    $reject(static fn()=>$repository->saveWithMutex($heldMutation,'pink-obsession',$decoded,0,$blueprint),
        'already-held repository API refuses a mutex owned for another theme');
    $heldMutation->release();
    $reject(static fn()=>$repository->saveWithMutex($heldMutation,'neon-nights',$decoded,3,$blueprint),
        'already-held repository API refuses a released mutex');
    $repository->unpublish('neon-nights',1);
    $check($repository->load('neon-nights',$blueprint)['published']===null,'unpublish removes only publication assignment');
    $private=$input;$private['theme_id']='pink-obsession';$private['slots']['hero_cutout_primary'][0]['source']['asset_id']=8;
    $repository->save('pink-obsession',$private,0,$blueprint);
    $reject(static fn()=>$repository->publish('pink-obsession',1,$blueprint),'non-public design asset cannot be published');
    $check($repository->load('neon-nights',$blueprint)['revision']===3,'theme IDs isolate update-safe ownership');
    $check(count($repository->history('neon-nights'))===3,'successful draft revisions retain private history');
    $layeredBlueprint=$blueprint;$layeredBlueprint['schema']=ThemeBlueprintV2::SCHEMA;
    $layeredSlot=$layeredBlueprint['slots'][4];$layeredSlot['id']=$layeredSlot['role']='lighting_overlays';
    $layeredSlot['assets']=[];$layeredBlueprint['slots'][]=$layeredSlot;
    $layeredCustomization=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>'layered-theme','slots'=>[
        'lighting_overlays'=>[$assignment(['kind'=>'design','asset_id'=>7])],
    ]];
    $repository->save('layered-theme',$layeredCustomization,0,$layeredBlueprint);
    $repository->publish('layered-theme',1,$layeredBlueprint);
    ThemeCustomizationCompatibility::assertRetained($pdo,'layered-theme',$layeredBlueprint);
    $reject(static fn()=>ThemeCustomizationCompatibility::assertRetained($pdo,'layered-theme',$blueprint),
        'target blueprint cannot strand retained optional-role draft, publication or history bytes');
    $packageRoot=sys_get_temp_dir().'/ac-theme-transition-'.bin2hex(random_bytes(8));
    mkdir($packageRoot,0700);mkdir($packageRoot.'/storage',0700);mkdir($packageRoot.'/config',0700);
    mkdir($packageRoot.'/config/trusted-publishers',0700);file_put_contents($packageRoot.'/VERSION',"1.0.0-beta.12\n");
    $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
    if ($key===false||!openssl_pkey_export($key,$privateKey)) throw new RuntimeException('Theme transition key unavailable.');
    $keyDetails=openssl_pkey_get_details($key);
    if (!is_array($keyDetails)||!is_string($keyDetails['key']??null)) throw new RuntimeException('Theme transition public key unavailable.');
    file_put_contents($packageRoot.'/config/trusted-publishers/adult-core-studio.pem',$keyDetails['key']);
    $sourceRoot=dirname(__DIR__).'/themes/midnight-luxury';
    $sourceManifest=json_decode((string)file_get_contents($sourceRoot.'/manifest.json'),true,16,JSON_THROW_ON_ERROR);
    $sourceBlueprint=json_decode((string)file_get_contents($sourceRoot.'/payload/theme.json'),true,32,JSON_THROW_ON_ERROR);
    $sourceOptionalSlots=array_values(array_filter($sourceBlueprint['slots'],
        static fn(array $slot):bool=>($slot['role']??null)==='lighting_overlays'));
    if(count($sourceOptionalSlots)!==1)throw new RuntimeException('Missing exact optional-layer transition fixture.');
    $sourceBlueprint['slots']=array_values(array_filter($sourceBlueprint['slots'],
        static fn(array $slot):bool=>!isset(ThemePackageBlueprint::OPTIONAL_V2_SLOTS[$slot['role']??''])));
    foreach($sourceBlueprint['pages'] as &$sourcePage){
        $sourcePage['slots']=array_values(array_filter($sourcePage['slots'],
            static fn(string $role):bool=>!isset(ThemePackageBlueprint::OPTIONAL_V2_SLOTS[$role])));
    }
    unset($sourcePage);
    $payloadRoot=$sourceRoot.'/payload';$packageFiles=[];
    $payloadPrefix=str_replace('\\','/',(string)realpath($payloadRoot)).'/';
    $payloadIterator=new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($payloadRoot,FilesystemIterator::SKIP_DOTS),
    );
    foreach($payloadIterator as $payloadFile){
        if(!$payloadFile->isFile()||$payloadFile->isLink())throw new RuntimeException('Unsafe theme transition payload.');
        $payloadReal=str_replace('\\','/',(string)$payloadFile->getRealPath());
        $packageFiles[substr($payloadReal,strlen($payloadPrefix))]=(string)file_get_contents($payloadFile->getPathname());
    }
    unset($packageFiles['theme.json']);
    $baseZip=$packageRoot.'/theme-1.2.0.zip';
    themeTransitionPackage($baseZip,$sourceManifest,$sourceBlueprint,$packageFiles,$privateKey,'1.2.0');
    $store=new PackageStore($packageRoot,null,$pdo);$caps=['fileinfo','image_normalization','storage_writable'];
    $store->install($baseZip,'lite',$caps);
    $optionalBlueprint=$sourceBlueprint;
    $optionalBlueprint['slots'][]=$sourceOptionalSlots[0];
    $optionalBlueprint['pages'][0]['slots'][]='lighting_overlays';
    $optionalZip=$packageRoot.'/theme-1.3.0.zip';
    themeTransitionPackage($optionalZip,$sourceManifest,$optionalBlueprint,$packageFiles,$privateKey,'1.3.0');
    $staleGeneration=$store->previewableThemeGeneration('midnight-luxury','lite',$caps);
    $check(($staleGeneration['manifest']['version']??null)==='1.2.0',
        'race fixture begins with a freshly verified old theme generation');
    $store->applyUpdate($optionalZip,'lite',$caps);
    $lockedVersion=$store->mutatePreviewableThemeCustomization(
        'midnight-luxury','lite',$caps,
        static function(array $package,PDO $lockedPdo,ThemeCustomizationMutex $mutex):string{
            $mutex->assertHeld($lockedPdo,'midnight-luxury');
            return (string)$package['manifest']['version'];
        },
    );
    $check($lockedVersion==='1.3.0',
        'Studio mutation authority re-verifies the new exact generation only after both locks');
    $transitionCustomization=$layeredCustomization;$transitionCustomization['theme_id']='midnight-luxury';
    $repository->save('midnight-luxury',$transitionCustomization,0,$optionalBlueprint);
    $repository->publish('midnight-luxury',1,$optionalBlueprint);
    $reject(static fn()=>$store->rollbackUpdate('theme','midnight-luxury','lite',$caps,'1.3.0','1.2.0'),
        'rollback refuses a target generation that would strand assigned and published optional layers');
    $store->retirePrevious('theme','midnight-luxury','1.3.0','1.2.0');
    $missingZip=$packageRoot.'/theme-1.4.0-missing.zip';
    themeTransitionPackage($missingZip,$sourceManifest,$sourceBlueprint,$packageFiles,$privateKey,'1.4.0');
    $reject(static fn()=>$store->applyUpdate($missingZip,'lite',$caps),
        'update refuses a target generation that would strand retained optional-layer history');
    $compatibleZip=$packageRoot.'/theme-1.4.0.zip';
    themeTransitionPackage($compatibleZip,$sourceManifest,$optionalBlueprint,$packageFiles,$privateKey,'1.4.0');
    $held=ThemeCustomizationMutex::acquire($pdo,'midnight-luxury');
    $reject(static fn()=>ThemeCustomizationMutex::acquire($pdo,'midnight-luxury'),
        'one database session cannot re-enter a MySQL-style named theme mutex');
    $reject(static fn()=>$repository->save('midnight-luxury',$transitionCustomization,1,$optionalBlueprint),
        'concurrent transition mutex refuses a Design Studio save');
    $reject(static fn()=>$store->mutatePreviewableThemeCustomization(
        'midnight-luxury','lite',$caps,static fn():never=>throw new RuntimeException('Callback must not run.'),
    ),'held theme mutex refuses the coordinated Studio mutation before its callback');
    $reject(static fn()=>$store->applyUpdate($compatibleZip,'lite',$caps),
        'concurrent Design Studio mutex refuses an update before compatibility or rename');
    $held->release();
    $store->applyUpdate($compatibleZip,'lite',$caps);
    $held=ThemeCustomizationMutex::acquire($pdo,'midnight-luxury');
    $reject(static fn()=>$store->rollbackUpdate('theme','midnight-luxury','lite',$caps,'1.4.0','1.3.0'),
        'concurrent Design Studio mutex refuses rollback before compatibility or rename');
    $held->release();
    $packages=$packageRoot.'/storage/packages';$current=$packages.'/themes/midnight-luxury';
    $previous=$packages.'/.previous-themes-midnight-luxury';$retired='.retired-'.str_repeat('a',24);
    $journal=['schema'=>'package-transition-v2','operation'=>'rollback','type'=>'theme','id'=>'midnight-luxury',
        'from'=>'1.4.0','to'=>'1.3.0','slot'=>$retired,
        'from_sha256'=>hash_file('sha256',$current.'/package.json'),
        'to_sha256'=>hash_file('sha256',$previous.'/package.json')];
    file_put_contents($packages.'/.package-update-pending',json_encode($journal,JSON_THROW_ON_ERROR)."\n");
    chmod($packages.'/.package-update-pending',0600);
    $held=ThemeCustomizationMutex::acquire($pdo,'midnight-luxury');
    $reject(static fn()=>$store->recoverInterruptedUpdate('lite',$caps),
        'concurrent Design Studio mutex refuses theme recovery before rename or registry commit');
    $held->release();
    $recovered=$store->recoverInterruptedUpdate('lite',$caps);
    $check(($recovered['version']??null)==='1.3.0','recovery completes only after the shared mutex is released');
    $check($repository->load('midnight-luxury',$optionalBlueprint)['published']!==null,
        'compatible update and rollback preserve assigned, published and historical optional layers');
    $beforeRows=$pdo->query("SELECT * FROM ac_theme_customizations WHERE theme_id='midnight-luxury'")->fetchAll(PDO::FETCH_ASSOC);
    $beforeHistory=$pdo->query("SELECT * FROM ac_theme_customization_history WHERE theme_id='midnight-luxury' ORDER BY revision")->fetchAll(PDO::FETCH_ASSOC);
    $registryBeforeRemoval=(string)file_get_contents($packages.'/registry.json');
    $held=ThemeCustomizationMutex::acquire($pdo,'midnight-luxury');
    $reject(static fn()=>$store->removePackage('theme','midnight-luxury','1.3.0'),
        'concurrent Studio mutex refuses removal before journal or archive mutation');
    $held->release();
    $check($registryBeforeRemoval===(string)file_get_contents($packages.'/registry.json')
        &&is_dir($packages.'/themes/midnight-luxury')&&!file_exists($packages.'/.package-update-pending'),
        'refused removal leaves exact registry, current generation and journal topology unchanged');
    $store->removePackage('theme','midnight-luxury','1.3.0');
    $check($beforeRows===$pdo->query("SELECT * FROM ac_theme_customizations WHERE theme_id='midnight-luxury'")->fetchAll(PDO::FETCH_ASSOC)
        &&$beforeHistory===$pdo->query("SELECT * FROM ac_theme_customization_history WHERE theme_id='midnight-luxury' ORDER BY revision")->fetchAll(PDO::FETCH_ASSOC),
        'theme removal preserves exact draft, publication and history rows');
    $removedRegistry=(string)file_get_contents($packages.'/registry.json');
    $reject(static fn()=>$store->install($missingZip,'lite',$caps),
        'reinstall refuses an incompatible blueprint before package or registry publication');
    $check(!is_dir($packages.'/themes/midnight-luxury')
        &&$removedRegistry===(string)file_get_contents($packages.'/registry.json')
        &&(glob($packages.'/.staging-*')?:[])===[],
        'incompatible reinstall leaves no package staging, installed directory or registry mutation');
    $store->install($optionalZip,'lite',$caps);
    $afterRows=$pdo->query("SELECT * FROM ac_theme_customizations WHERE theme_id='midnight-luxury'")->fetchAll(PDO::FETCH_ASSOC);
    $afterHistory=$pdo->query("SELECT * FROM ac_theme_customization_history WHERE theme_id='midnight-luxury' ORDER BY revision")->fetchAll(PDO::FETCH_ASSOC);
    $installedTheme=array_values(array_filter($store->listPackages('lite',$caps),
        static fn(array $package):bool=>($package['type']??null)==='theme'&&($package['id']??null)==='midnight-luxury'));
    $check($afterRows===$beforeRows&&$afterHistory===$beforeHistory
        &&count($installedTheme)===1&&$installedTheme[0]['enabled']===false,
        'compatible reinstall is disabled and preserves exact retained customization rows');
    wipeThemeTransition($packageRoot);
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

/** @param array<string,mixed> $manifest @param array<string,mixed> $blueprint @param array<string,string> $files */
function themeTransitionPackage(string $path,array $manifest,array $blueprint,array $files,string $privateKey,string $version):void
{
    @unlink($path);$manifest['version']=$version;$files['theme.json']=json_encode($blueprint,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $manifest['files']=[];foreach($files as $name=>$bytes)$manifest['files'][]=['path'=>$name,'sha256'=>hash('sha256',$bytes)];
    $raw=json_encode($manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if(!openssl_sign($raw,$signature,$privateKey,OPENSSL_ALGO_SHA256))throw new RuntimeException('Theme transition signature failed.');
    $zip=new PharData($path,0,null,Phar::ZIP);$zip['package.json']=$raw;$zip['package.sig']=base64_encode($signature);
    foreach($files as $name=>$bytes)$zip['payload/'.$name]=$bytes;unset($zip);
}

function wipeThemeTransition(string $directory):void
{
    if(!is_dir($directory))return;foreach(new FilesystemIterator($directory) as $entry){
        if($entry->isDir()&&!$entry->isLink())wipeThemeTransition($entry->getPathname());else unlink($entry->getPathname());
    }rmdir($directory);
}
