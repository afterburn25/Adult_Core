<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Design\DesignSchema;
use AdultCore\Member\MemberNotificationSchema;
use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemeCustomizationSchema;
use AdultCore\Theme\ThemeCustomizationMutex;
use AdultCore\Theme\ThemeCustomizations;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\Package\PackageStore;
if (getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE') {
    fwrite(STDERR,"Refusing theme customization test without disposable database confirmation.\n");exit(2);
}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if (!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user===''||$port<1||$port>65535) {
    throw new RuntimeException('Disposable MySQL theme customization test configuration incomplete.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$contender=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);
$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void {if (!$ok) throw new RuntimeException('MySQL theme customization test failed: '.$label);++$checks;};
$tables=['ac_design_image_retirements','ac_theme_customization_history','ac_theme_customizations','ac_design_settings','ac_design_assets','ac_schema_migrations'];
try {
    $pdo->exec('CREATE TABLE ac_schema_migrations (version VARCHAR(80) NOT NULL PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    DesignSchema::migrate($pdo);
    $q=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');$q->execute([MemberNotificationSchema::VERSION]);
    ThemeCustomizationSchema::migrate($pdo);ThemeCustomizationSchema::migrate($pdo);ThemeCustomizationSchema::verifyForward($pdo);
    $check(ThemeCustomizationSchema::installed($pdo),'m40 migrates idempotently and verifies on MySQL/MariaDB');
    $pdo->exec("INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES ('".str_repeat('a',40).".webp','image/webp',100,1,UTC_TIMESTAMP())");
    $asset=(int)$pdo->lastInsertId();
    // The candidate journal is deliberately exercised only in this isolated
    // fixture until installation, backup and recovery wiring are qualified.
    \AdultCore\Design\DesignImageRetirementJournalSchema::migrate($pdo);
    \AdultCore\Design\DesignImageRetirementJournalSchema::migrate($pdo);
    $journalRoot=sys_get_temp_dir().'/ac-journal-fixture-'.bin2hex(random_bytes(12));
    mkdir($journalRoot,0700);mkdir($journalRoot.'/storage',0700);mkdir($journalRoot.'/storage/design-assets',0700);
    $journalBytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGO4p2gOAAMXATf6OqxSAAAAAElFTkSuQmCC',true);
    $journalName=bin2hex(random_bytes(20)).'.png';
    $journalPath=$journalRoot.'/storage/design-assets/'.$journalName;
    file_put_contents($journalPath,$journalBytes);chmod($journalPath,0600);
    $pdo->prepare("INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES (?,'image/png',?,0,UTC_TIMESTAMP())")
        ->execute([$journalName,strlen($journalBytes)]);
    $journalId=(int)$pdo->lastInsertId();
    $journal=new \AdultCore\Design\DesignImageRetirementJournal($pdo,$journalRoot);
    $journalOther=new \AdultCore\Design\DesignImageRetirementJournal($contender,$journalRoot);
    try {
        $refused=false;
        try {$journal->recordObservation($journalId);} catch (RuntimeException) {$refused=true;}
        $check($refused&&$journal->load($journalId)===null,'journal refuses writes outside an owning transaction');
        $pdo->beginTransaction();
        $observed=$journal->recordObservation($journalId);
        $check($observed['sha256']===hash('sha256',$journalBytes)&&$observed['filename']===$journalName
            &&$observed['byte_size']===strlen($journalBytes)&&$observed['public_ok']===false
            &&$journal->load($journalId)===$observed&&$journalOther->load($journalId)===null,
            'journal preserves exact private file evidence and uncommitted records are invisible');
        $pdo->rollBack();
        $check($journalOther->load($journalId)===null,'journal rolls back atomically with caller transaction');
        $pdo->beginTransaction();
        $observed=$journal->recordObservation($journalId);
        $pdo->commit();
        $check($journalOther->load($journalId)===$observed,'committed journal survives a separate connection');
        $pdo->beginTransaction();
        $refused=false;
        try {$journal->recordObservation($journalId);} catch (RuntimeException $e) {$refused=str_contains($e->getMessage(),'unresolved cycle');}
        finally {$pdo->rollBack();}
        $check($refused&&$journalOther->load($journalId)===$observed,'duplicate record cannot overwrite evidence');
        $invalid=$observed;$invalid['filename']='../escape.png';$refused=false;
        try {\AdultCore\Design\DesignImageRetirementRecord::decode(json_encode($invalid,JSON_THROW_ON_ERROR),$journalId);}
        catch (RuntimeException) {$refused=true;}
        $check($refused,'journal rejects stored traversal metadata');
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE ac_design_image_retirements SET record_json=? WHERE asset_id=?')->execute([str_repeat('x',2049),$journalId]);
        $refused=false;
        try {$journal->load($journalId);} catch (RuntimeException) {$refused=true;}
        finally {$pdo->rollBack();}
        $check($refused&&$journalOther->load($journalId)===$observed,'oversized journal records fail closed');
        $check(file_get_contents($journalPath)===$journalBytes
            &&(new \AdultCore\Design\DesignRepository($pdo))->asset($journalId)!==null,
            'journal observation never deletes, moves or retires the original image');
        // Simulated future removal of the active row in the disposable fixture
        // proves the journal has no cascading foreign key to that row.
        $pdo->prepare('DELETE FROM ac_design_assets WHERE id=?')->execute([$journalId]);
        $check($journalOther->load($journalId)===$observed,'recovery evidence survives active row removal in fixture');
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->prepare('DELETE FROM ac_design_image_retirements WHERE asset_id=?')->execute([$journalId]);
        $pdo->prepare('DELETE FROM ac_design_assets WHERE id=?')->execute([$journalId]);
        @unlink($journalPath);@rmdir($journalRoot.'/storage/design-assets');@rmdir($journalRoot.'/storage');@rmdir($journalRoot);
    }
    $blueprint=['schema'=>ThemePackageBlueprint::SCHEMA,'pages'=>[],'slots'=>[]];
    foreach (ThemePackageBlueprint::REQUIRED_SLOTS as $role=>$definition) {
        $slot=['id'=>$role,'role'=>$role,'type'=>$definition['type']];
        if ($definition['cardinality']==='list') $slot['assets']=[]; else $slot['asset']=null;
        $blueprint['slots'][]=$slot;
    }
    $responsive=[];foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) $responsive[$breakpoint]=['x'=>0,'y'=>0,'scale'=>100,'alignment'=>'center','visible'=>true,'layer'=>0];
    $customization=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>'neon-nights','slots'=>[
        'hero_cutout_primary'=>[globalAssignment($asset,$responsive)],
    ]];
    $customization['slots']['hero_cutout_primary'][0]['editor']=['label'=>'Lead creator','locked'=>true];
    $repo=new ThemeCustomizations($pdo);
    $contendingRepo=new ThemeCustomizations($contender);
    // A row lock held by a prospective retire operation must prevent a
    // reference from committing, including the first revision/history.
    $contender->exec('SET SESSION innodb_lock_wait_timeout=1');
    $pdo->beginTransaction();
    \AdultCore\Design\DesignImageReferenceLocks::require($pdo,[$asset]);
    $blocked=false;
    try {$contendingRepo->save('neon-nights',$customization,0,$blueprint);}
    catch (PDOException $e) {$blocked=(int)($e->errorInfo[1]??0)===1205;}
    finally {$pdo->rollBack();}
    $check($blocked&&!$contender->inTransaction(),'locked design image prevents concurrent reference commit and rolls back');
    $check((int)$pdo->query('SELECT COUNT(*) FROM ac_theme_customizations')->fetchColumn()===0
        &&(int)$pdo->query('SELECT COUNT(*) FROM ac_theme_customization_history')->fetchColumn()===0,'failed reference write leaves no draft or history');
    $check($repo->save('neon-nights',$customization,0,$blueprint)===1,'first private draft saves');
    $check(($repo->load('neon-nights',$blueprint)['customization']['slots']['hero_cutout_primary'][0]['editor']??null)
        ===['label'=>'Lead creator','locked'=>true],
        'private display label and editing lock persist through the MySQL/MariaDB draft JSON authority');
    $held=ThemeCustomizationMutex::acquire($pdo,'neon-nights');
    refuseGlobal(static fn()=>$contendingRepo->publish('neon-nights',1,$blueprint),
        'second-session publish must contend on shared database/theme mutex');
    $held->release();
    $repo->publish('neon-nights',1,$blueprint);
    $snapshot=$repo->load('neon-nights',$blueprint)['published'];
    $check(($snapshot['customization']['slots']['hero_cutout_primary'][0]['editor']??null)
        ===['label'=>'Lead creator','locked'=>true],
        'editor metadata remains inert but byte-stable in the immutable publication snapshot');
    $held=ThemeCustomizationMutex::acquire($pdo,'neon-nights');
    refuseGlobal(static fn()=>$contendingRepo->unpublish('neon-nights',1),
        'second-session unpublish must contend on shared database/theme mutex');
    $held->release();
    $customization['slots']['hero_cutout_primary'][0]['responsive']['mobile']['visible']=false;
    $repo->save('neon-nights',$customization,1,$blueprint);
    $loaded=$repo->load('neon-nights',$blueprint);
    $check($loaded['revision']===2&&$loaded['published']===$snapshot&&$loaded['customization']!==$snapshot['customization'],
        'published bytes remain immutable while the optimistic draft advances');
    $held=ThemeCustomizationMutex::acquire($pdo,'neon-nights');
    refuseGlobal(static fn()=>$contendingRepo->restore('neon-nights',2,1,$blueprint),
        'second-session history restore must contend on shared database/theme mutex');
    $held->release();
    $check($repo->restore('neon-nights',2,1,$blueprint)===3&&count($repo->history('neon-nights'))===3,
        'history restore creates a new private revision');
    $usage=(new \AdultCore\Design\DesignImageUsage($pdo))->inspect($asset);
    $check($usage['complete']===false&&$usage['counts']['theme_drafts']===1
        &&$usage['counts']['theme_publications']===1&&$usage['counts']['theme_history']===3,
        'inventory counts retained theme references even when other reference tables are missing');
    $preflight=new \AdultCore\Design\DesignImageRetirementPreflight($pdo);
    $partialReport=$preflight->inspect($asset);
    $check($partialReport['status']==='incomplete'&&!$partialReport['complete']
        &&$partialReport['counts']['theme_history']===3&&!$pdo->inTransaction(),
        'retirement preflight refuses incomplete reference coverage and releases its own transaction');
    $preflightContender=new \AdultCore\Design\DesignImageRetirementPreflight($contender);
    $pdo->beginTransaction();
    \AdultCore\Design\DesignImageReferenceLocks::require($pdo,[$asset]);
    try {
        $blocked=false;
        try {$preflightContender->inspect($asset);} catch (PDOException $e) {$blocked=(int)($e->errorInfo[1]??0)===1205;}
        $check($blocked&&!$contender->inTransaction()&&$pdo->inTransaction(),
            'preflight contends on the same asset row and rolls back its failed transaction');
    } finally {$pdo->rollBack();}
    $check($preflightContender->inspect($asset)['status']==='incomplete'&&!$contender->inTransaction(),
        'preflight can recheck on a fresh transaction after contention clears');
    // Simulate a damaged legacy reference authority without altering schema.
    // The inventory must preserve known theme counts and report partial status.
    $pdo->exec('RENAME TABLE ac_design_settings TO ac_design_settings_usage_test');
    try {
        $partial=(new \AdultCore\Design\DesignImageUsage($pdo))->inspect($asset);
        $check($partial['complete']===false&&$partial['counts']['theme_drafts']===1
            &&$partial['counts']['theme_publications']===1&&$partial['counts']['theme_history']===3,
            'missing legacy hero table yields partial inventory, not a complete negative or exception');
    } finally {
        $pdo->exec('RENAME TABLE ac_design_settings_usage_test TO ac_design_settings');
    }
    try {$repo->save('neon-nights',$customization,2,$blueprint);throw new RuntimeException('stale write accepted');}
    catch (RuntimeException $e) {$check($e->getMessage()!=='stale write accepted','stale revision fails closed');}
    $packageRoot=sys_get_temp_dir().'/ac-mysql-theme-recovery-'.bin2hex(random_bytes(8));
    mkdir($packageRoot,0700);mkdir($packageRoot.'/storage',0700);mkdir($packageRoot.'/config',0700);
    mkdir($packageRoot.'/config/trusted-publishers',0700);file_put_contents($packageRoot.'/VERSION',"1.0.0-beta.12\n");
    $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
    if($key===false||!openssl_pkey_export($key,$privateKey))throw new RuntimeException('MySQL theme recovery key unavailable.');
    $keyDetails=openssl_pkey_get_details($key);
    if(!is_array($keyDetails)||!is_string($keyDetails['key']??null))throw new RuntimeException('MySQL theme recovery public key unavailable.');
    file_put_contents($packageRoot.'/config/trusted-publishers/adult-core-studio.pem',$keyDetails['key']);
    $sourceRoot=dirname(__DIR__).'/themes/midnight-luxury';
    $manifest=json_decode((string)file_get_contents($sourceRoot.'/manifest.json'),true,16,JSON_THROW_ON_ERROR);
    $payloadRoot=$sourceRoot.'/payload';$packageFiles=[];
    $payloadPrefix=str_replace('\\','/',(string)realpath($payloadRoot)).'/';
    $payloadIterator=new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($payloadRoot,FilesystemIterator::SKIP_DOTS),
    );
    foreach($payloadIterator as $payloadFile){
        if(!$payloadFile->isFile()||$payloadFile->isLink())throw new RuntimeException('Unsafe MySQL theme fixture payload.');
        $payloadReal=str_replace('\\','/',(string)$payloadFile->getRealPath());
        $packageFiles[substr($payloadReal,strlen($payloadPrefix))]=(string)file_get_contents($payloadFile->getPathname());
    }
    $baseZip=$packageRoot.'/theme-1.2.0.zip';$nextZip=$packageRoot.'/theme-1.3.0.zip';
    globalThemePackage($baseZip,$manifest,$packageFiles,$privateKey,'1.2.0');
    globalThemePackage($nextZip,$manifest,$packageFiles,$privateKey,'1.3.0');
    $store=new PackageStore($packageRoot,null,$contender);$caps=['fileinfo','image_normalization','storage_writable'];
    $store->install($baseZip,'lite',$caps);$store->applyUpdate($nextZip,'lite',$caps);
    $packages=$packageRoot.'/storage/packages';$current=$packages.'/themes/midnight-luxury';
    $previous=$packages.'/.previous-themes-midnight-luxury';$retired='.retired-'.str_repeat('b',24);
    $journal=['schema'=>'package-transition-v2','operation'=>'rollback','type'=>'theme','id'=>'midnight-luxury',
        'from'=>'1.3.0','to'=>'1.2.0','slot'=>$retired,
        'from_sha256'=>hash_file('sha256',$current.'/package.json'),
        'to_sha256'=>hash_file('sha256',$previous.'/package.json')];
    file_put_contents($packages.'/.package-update-pending',json_encode($journal,JSON_THROW_ON_ERROR)."\n");
    chmod($packages.'/.package-update-pending',0600);
    $registryBefore=(string)file_get_contents($packages.'/registry.json');
    $journalBefore=(string)file_get_contents($packages.'/.package-update-pending');
    $currentBefore=globalThemeTree($current);$previousBefore=globalThemeTree($previous);
    $retiredPath=$packages.'/'.$retired;
    $check(!file_exists($retiredPath)&&!is_link($retiredPath),
        'recovery fixture begins with no retired path or dangling link before the first rename');
    $held=ThemeCustomizationMutex::acquire($pdo,'midnight-luxury');
    refuseGlobal(static fn()=>$store->recoverInterruptedUpdate('lite',$caps),
        'second-session interrupted theme recovery must contend before rename and registry commit');
    $held->release();
    $check(hash_equals($registryBefore,(string)file_get_contents($packages.'/registry.json'))
        &&hash_equals($journalBefore,(string)file_get_contents($packages.'/.package-update-pending'))
        &&$currentBefore===globalThemeTree($current)
        &&$previousBefore===globalThemeTree($previous)
        &&!file_exists($retiredPath)&&!is_link($retiredPath),
        'refused recovery preserves exact registry and journal bytes plus both complete generation trees and topology');
    $recovered=$store->recoverInterruptedUpdate('lite',$caps);
    $check(($recovered['version']??null)==='1.2.0'
        &&($recovered['recovered_from']??null)==='before_first_rename',
        'interrupted theme recovery succeeds from the proven pre-rename phase after mutex release');
    wipeGlobalTheme($packageRoot);
    ThemeCustomizationSchema::rollback($pdo);ThemeCustomizationSchema::verifyRollback($pdo);
    $check(!ThemeCustomizationSchema::installed($pdo),'m40 rollback removes only its tables and marker');
    echo "Passed {$checks} disposable MySQL/MariaDB theme customization checks.\n";
} finally {
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach ($tables as $table) $pdo->exec('DROP TABLE IF EXISTS '.$table);$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}

/** @param array<string,array<string,mixed>> $responsive @return array<string,mixed> */
function globalAssignment(int $asset,array $responsive):array
{
    return ['source'=>['kind'=>'design','asset_id'=>$asset],'responsive'=>$responsive,'effects'=>[
        'opacity'=>100,'brightness'=>100,'contrast'=>100,'shadow'=>'soft','glow'=>'none','outline'=>'none','soft_fade'=>'none',
    ]];
}

function refuseGlobal(callable $operation,string $label):void
{
    try{$operation();}catch(RuntimeException $error){
        if(str_contains($error->getMessage(),'already in progress'))return;
        throw $error;
    }
    throw new RuntimeException('MySQL theme customization test failed: '.$label);
}

/** @param array<string,mixed> $manifest @param array<string,string> $files */
function globalThemePackage(string $path,array $manifest,array $files,string $privateKey,string $version):void
{
    @unlink($path);$manifest['version']=$version;$manifest['files']=[];
    foreach($files as $name=>$bytes)$manifest['files'][]=['path'=>$name,'sha256'=>hash('sha256',$bytes)];
    $raw=json_encode($manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if(!openssl_sign($raw,$signature,$privateKey,OPENSSL_ALGO_SHA256))throw new RuntimeException('MySQL theme recovery signature failed.');
    $zip=new PharData($path,0,null,Phar::ZIP);$zip['package.json']=$raw;$zip['package.sig']=base64_encode($signature);
    foreach($files as $name=>$bytes)$zip['payload/'.$name]=$bytes;unset($zip);
}

function wipeGlobalTheme(string $directory):void
{
    if(!is_dir($directory))return;foreach(new FilesystemIterator($directory)as$entry){
        if($entry->isDir()&&!$entry->isLink())wipeGlobalTheme($entry->getPathname());else unlink($entry->getPathname());
    }rmdir($directory);
}

/** @return array<string,array{type:string,size?:int,sha256?:string}> */
function globalThemeTree(string $directory):array
{
    if(!is_dir($directory)||is_link($directory))throw new RuntimeException('Unsafe theme tree fixture.');
    $root=rtrim((string)realpath($directory),DIRECTORY_SEPARATOR);$inventory=[];
    $iterator=new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach($iterator as $entry){
        $relative=str_replace('\\','/',substr($entry->getPathname(),strlen($root)+1));
        if($entry->isLink())$inventory[$relative]=['type'=>'link'];
        elseif($entry->isDir())$inventory[$relative]=['type'=>'directory'];
        elseif($entry->isFile())$inventory[$relative]=['type'=>'file','size'=>$entry->getSize(),
            'sha256'=>(string)hash_file('sha256',$entry->getPathname())];
        else $inventory[$relative]=['type'=>'other'];
    }
    ksort($inventory,SORT_STRING);return $inventory;
}
