<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Package\PackageStore;
use AdultCore\Package\PackageVerifier;
use AdultCore\Package\PackageCatalog;
use AdultCore\Theme\ThemeAssets;
use AdultCore\Theme\ThemeVerifiedGeneration;

if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) {
    throw new RuntimeException('Package tests require pdo_sqlite for retained theme customization gates.');
}

$passed = 0;
$failed = [];
function verifyPackageTest(string $name, bool $value): void
{
    global $passed, $failed;
    if ($value) {
        ++$passed;
    } else {
        $failed[] = $name;
    }
}
function expectRefusal(string $name, callable $action): void
{
    try {
        $action();
        verifyPackageTest($name, false);
    } catch (RuntimeException) {
        verifyPackageTest($name, true);
    }
}
function packageFixture(string $path, array $manifest, array $contents, string $privateKey, array $additional = []): void
{
    @unlink($path);
    $manifest['files'] = [];
    foreach ($contents as $name => $value) {
        $manifest['files'][] = ['path' => $name, 'sha256' => hash('sha256', $value)];
    }
    $raw = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    openssl_sign($raw, $signature, $privateKey, OPENSSL_ALGO_SHA256);
    $zip = new PharData($path, 0, null, Phar::ZIP);
    $zip['package.json'] = $raw;
    $zip['package.sig'] = base64_encode($signature);
    foreach ($contents as $name => $value) {
        $zip['payload/' . $name] = $value;
    }
    foreach ($additional as $name => $value) {
        $zip[$name] = $value;
    }
    unset($zip);
}
function manifestFixture(string $id, string $type = 'module', array $editions = ['lite', 'pro'], array $deps = []): array
{
    return [
        'id' => $id, 'name' => ucwords(str_replace('-', ' ', $id)),
        'type' => $type, 'publisher' => 'example-author', 'version' => '1.0.0',
        'minimum_core_version' => '0.1.0', 'editions' => $editions,
        'required_capabilities' => ['fileinfo'], 'dependencies' => $deps,
    ];
}
function wipeFixture(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    foreach (new FilesystemIterator($directory) as $file) {
        if ($file->isDir() && !$file->isLink()) {
            wipeFixture($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($directory);
}
/** @param array{raw_manifest:string,signature:string,files:array<string,string>} $package */
function writeInspectedFixture(string $directory,array $package):void
{
    if(!is_dir($directory)&&!mkdir($directory,0700,true)){
        throw new RuntimeException('Cannot create inspected package fixture.');
    }
    chmod($directory,0700);
    $payload=$directory.'/payload';
    if(!is_dir($payload)&&!mkdir($payload,0700,true)){
        throw new RuntimeException('Cannot create inspected package payload fixture.');
    }
    chmod($payload,0700);
    foreach(['package.json'=>$package['raw_manifest'],'package.sig'=>$package['signature']] as $path=>$bytes){
        if(file_put_contents($directory.'/'.$path,$bytes)===false)throw new RuntimeException('Cannot write inspected package fixture.');
        chmod($directory.'/'.$path,0600);
    }
    foreach($package['files'] as $path=>$bytes){
        $target=$payload.'/'.$path;
        if(!is_dir(dirname($target))&&!mkdir(dirname($target),0700,true)){
            throw new RuntimeException('Cannot create inspected package payload path.');
        }
        chmod(dirname($target),0700);
        if(file_put_contents($target,$bytes)===false)throw new RuntimeException('Cannot write inspected package payload fixture.');
        chmod($target,0600);
    }
}

$root = sys_get_temp_dir() . '/ac-package-tests-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
mkdir($root . '/storage', 0700);
mkdir($root . '/config', 0700);
mkdir($root . '/config/trusted-publishers', 0700);
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($key === false) {
    throw new RuntimeException('Could not generate ephemeral test signing key.');
}
openssl_pkey_export($key, $privateKey);
$publicKey = openssl_pkey_get_details($key)['key'];
$keyPath = $root . '/config/trusted-publishers/example-author.pem';
file_put_contents($keyPath, $publicKey);
file_put_contents($root . '/config/trusted-publishers/adult-core-studio.pem', $publicKey);
$foreignKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($foreignKey === false || !openssl_pkey_export($foreignKey, $foreignPrivateKey)) {
    throw new RuntimeException('Could not generate second ephemeral publisher key.');
}
$foreignDetails=openssl_pkey_get_details($foreignKey);
if(!is_array($foreignDetails)||!is_string($foreignDetails['key']??null)){
    throw new RuntimeException('Could not export second ephemeral publisher key.');
}
file_put_contents($root . '/config/trusted-publishers/other-trusted-studio.pem', $foreignDetails['key']);
$fixtureDir = $root . '/fixtures';
mkdir($fixtureDir, 0700);
$verifier = new PackageVerifier($root . '/config/trusted-publishers');
$packagePdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$packagePdo->exec('CREATE TABLE ac_schema_migrations (version TEXT PRIMARY KEY,applied_at TEXT NOT NULL)');
$store = new PackageStore($root,null,$packagePdo);
$caps = ['fileinfo', 'storage_writable', 'image_normalization'];
try {
    $catalogFixtures = [
        ['id'=>'search-module','name'=>'Searchable Module','type'=>'module','version'=>'1.0.0','publisher'=>'publisher-one','enabled'=>true,'blocked'=>[]],
        ['id'=>'blocked-module','name'=>'License Helper','type'=>'module','version'=>'2.0.0','publisher'=>'publisher-two','enabled'=>true,'blocked'=>['License required']],
        ['id'=>'quiet-theme','name'=>'Quiet Theme','type'=>'theme','version'=>'1.2.0','publisher'=>'publisher-one','enabled'=>false,'blocked'=>[]],
        ['id'=>'choice-module','name'=>'Choice Module','type'=>'module','version'=>'1.0.0','publisher'=>'publisher-one','enabled'=>true,'blocked'=>[],
            'admin_info_settings'=>['schema'=>['mode'=>['label'=>'Mode','choices'=>['One']]],'values'=>['mode'=>'One'],'revision'=>str_repeat('0',32)]],
        ['id'=>'configured-module','name'=>'Configured Module','type'=>'module','version'=>'1.1.0','publisher'=>'publisher-one','enabled'=>true,'blocked'=>[],
            'admin_info_settings'=>['schema'=>['mode'=>['label'=>'Mode','choices'=>['One']]],'values'=>['mode'=>'One'],'revision'=>str_repeat('a',32)]],
    ];
    $catalogSummary = PackageCatalog::summary($catalogFixtures);
    verifyPackageTest('Package catalog summarizes visible operational state', $catalogSummary === [
        'installed'=>5,'active'=>3,'attention'=>1,'themes'=>1,'configurable'=>2,'setup'=>1,'configured'=>1,
    ]);
    verifyPackageTest('Package catalog normalizes hostile and unsupported filters', PackageCatalog::filters([
        'q'=>str_repeat('x', 100),'type'=>'executable','status'=>['enabled'],
    ]) === ['q'=>str_repeat('x', 80),'type'=>'all','status'=>'all']);
    verifyPackageTest('Package catalog searches publisher metadata case-insensitively', count(PackageCatalog::filter(
        $catalogFixtures, PackageCatalog::filters(['q'=>'PUBLISHER-TWO'])
    )) === 1);
    verifyPackageTest('Package catalog combines type and status filters', array_column(PackageCatalog::filter(
        $catalogFixtures, PackageCatalog::filters(['type'=>'module','status'=>'configurable'])
    ), 'id') === ['choice-module','configured-module']);
    verifyPackageTest('Package catalog distinguishes signed defaults from explicitly saved choices',
        array_column(PackageCatalog::filter($catalogFixtures, PackageCatalog::filters(['status'=>'setup'])), 'id')
            === ['choice-module']
        && array_column(PackageCatalog::filter($catalogFixtures, PackageCatalog::filters(['status'=>'configured'])), 'id')
            === ['configured-module']);

    $baseZip = $fixtureDir . '/base-module.zip';
    packageFixture($baseZip, manifestFixture('base-module'), ['readme.txt' => 'This is a metadata-only test module.'], $privateKey);
    $verified = $verifier->inspect($baseZip);
    verifyPackageTest('Valid publisher-signed module accepted', $verified['manifest']['id'] === 'base-module');
    verifyPackageTest('Archive reads exact verified content', $verified['files']['readme.txt'] === 'This is a metadata-only test module.');
    $store->install($baseZip, 'lite', $caps);
    verifyPackageTest('Signed module installed in private storage', is_file($root . '/storage/packages/modules/base-module/payload/readme.txt'));
    verifyPackageTest('New extension disabled until admin enables', !$store->isRunnable('module', 'base-module', 'lite', $caps));
    $store->changeStatus('module', 'base-module', true, 'lite', $caps);
    verifyPackageTest('Validated module enables on Lite', $store->isRunnable('module', 'base-module', 'lite', $caps));
    verifyPackageTest('Runtime fails closed on missing capability', !$store->isRunnable('module', 'base-module', 'lite', []));
    expectRefusal('Repeated module install refused', fn () => $store->install($baseZip, 'lite', $caps));
    $updateZip=$fixtureDir.'/base-update.zip';
    $updateManifest=manifestFixture('base-module');
    $updateManifest['version']='1.1.0';
    packageFixture($updateZip,$updateManifest,['readme.txt'=>'Signed newer version'], $privateKey);
    expectRefusal('Signed update preflight refuses an enabled module',
        fn()=> $store->previewUpdate($updateZip,'lite',$caps));
    $store->changeStatus('module','base-module',false,'lite',$caps);
    $beforeUpdateRegistry=file_get_contents($root.'/storage/packages/registry.json');
    $beforeUpdatePayload=file_get_contents($root.'/storage/packages/modules/base-module/payload/readme.txt');
    $updatePreview=$store->previewUpdate($updateZip,'lite',$caps);
    verifyPackageTest('Compatible signed update preview reports exact old/new identities',
        $updatePreview['id']==='base-module'
        && $updatePreview['current_version']==='1.0.0'
        && $updatePreview['proposed_version']==='1.1.0');
    verifyPackageTest('Signed update preview cannot mutate installed package or registry',
        file_get_contents($root.'/storage/packages/registry.json')===$beforeUpdateRegistry
        && file_get_contents($root.'/storage/packages/modules/base-module/payload/readme.txt')===$beforeUpdatePayload);
    $downgradeManifest=manifestFixture('base-module');
    $downgradeManifest['version']='0.9.0';
    $downgradeZip=$fixtureDir.'/base-downgrade.zip';
    packageFixture($downgradeZip,$downgradeManifest,['readme.txt'=>'Not a newer version'], $privateKey);
    expectRefusal('Downgrade rejected before package update can be applied',
        fn()=> $store->previewUpdate($downgradeZip,'lite',$caps));
    $proUpdateManifest=manifestFixture('base-module','module',['pro']);
    $proUpdateManifest['version']='1.2.0';
    $proUpdateZip=$fixtureDir.'/base-pro-update.zip';
    packageFixture($proUpdateZip,$proUpdateManifest,['readme.txt'=>'Pro-only update'], $privateKey);
    expectRefusal('Incompatible Pro-only update rejected on Lite',
        fn()=> $store->previewUpdate($proUpdateZip,'lite',$caps));
    $previewUpload=$fixtureDir.'/upload-without-extension';
    copy($updateZip,$previewUpload);
    $confirmed=$store->previewUploadedUpdate($previewUpload,'lite',$caps);
    verifyPackageTest('Browser upload preview identifies exact archive and installed version',
        $confirmed['archive_sha256']===hash_file('sha256',$updateZip)&&$confirmed['current_version']==='1.0.0');
    $stale=$confirmed;$stale['current_version']='0.9.0';
    expectRefusal('Stale preview refuses update without mutation',fn()=> $store->applyUpdate($previewUpload,'lite',$caps,$stale));
    $wrongHash=$confirmed;$wrongHash['archive_sha256']=str_repeat('0',64);
    expectRefusal('Different archive hash refuses update',fn()=> $store->applyUpdate($previewUpload,'lite',$caps,$wrongHash));
    verifyPackageTest('Rejected confirmations preserve current package',
        file_get_contents($root.'/storage/packages/registry.json')===$beforeUpdateRegistry);
    $_SESSION??=[];
    $renderUpdate=new \ReflectionMethod(\AdultCore\Http\AdminController::class,'packagesContent');
    $previewHtml=$renderUpdate->invoke(null,'lite',$store->listPackages('lite',$caps),null,null,$confirmed);
    verifyPackageTest('Preview renders a separate explicit version-bound apply form',
        str_contains($previewHtml,'value="apply_update"')&&str_contains($previewHtml,$confirmed['archive_sha256'])
        &&str_contains($previewHtml,'name="confirm_change"'));
    $applied=$store->applyUpdate($previewUpload,'lite',$caps,$confirmed);
    verifyPackageTest('Actual signed data-only update replaces payload and remains disabled',
        $applied['previous_version_retained']===true
        &&file_get_contents($root.'/storage/packages/modules/base-module/payload/readme.txt')==='Signed newer version'
        &&!$store->isRunnable('module','base-module','lite',$caps));
    $rollbackPath=$root.'/storage/packages/.previous-modules-base-module';
    verifyPackageTest('Previous version retains exact signed bytes',
        $verifier->verifyInstalled($rollbackPath)['version']==='1.0.0');
    $store->changeStatus('module','base-module',true,'lite',$caps);
    expectRefusal('Enabled package cannot roll back',fn()=> $store->rollbackUpdate('module','base-module','lite',$caps));
    $store->changeStatus('module','base-module',false,'lite',$caps);
    expectRefusal('Stale rollback version refuses restoration',fn()=> $store->rollbackUpdate('module','base-module','lite',$caps,'1.2.0','1.0.0'));
    $rollbackHtml=$renderUpdate->invoke(null,'lite',$store->listPackages('lite',$caps),null,null);
    verifyPackageTest('Disabled updated package exposes verified previous version',
        str_contains($rollbackHtml,'value="rollback_update"')&&str_contains($rollbackHtml,'name="previous_version" value="1.0.0"'));
    $store->rollbackUpdate('module','base-module','lite',$caps,'1.1.0','1.0.0');
    verifyPackageTest('Rollback restores original disabled data-only package',
        !file_exists($rollbackPath)&&file_get_contents($root.'/storage/packages/modules/base-module/payload/readme.txt')===$beforeUpdatePayload
        &&!$store->isRunnable('module','base-module','lite',$caps));
    $pendingPackage=$root.'/storage/packages/.package-update-pending';
    file_put_contents($pendingPackage,'synthetic interrupted update');
    expectRefusal('Interrupted replacement blocks package mutation',fn()=> $store->changeStatus('module','base-module',true,'lite',$caps));
    verifyPackageTest('Interrupted update blocks package runtime and backup',
        !$store->isRunnable('module','base-module','lite',$caps)
        &&!(new \AdultCore\Installer\InstallationGate($root))->eligibleForBackup());
    expectRefusal('Malformed legacy journal cannot authorize recovery',fn()=> $store->recoverInterruptedUpdate('lite',$caps));
    verifyPackageTest('Invalid journal remains present',file_exists($pendingPackage));
    unlink($pendingPackage);
    // Recreate the exact three interruption states from real independently
    // signed old/new generations, without injecting arbitrary write callbacks.
    $baseDirectory=$root.'/storage/packages/modules/base-module';
    $registryPath=$root.'/storage/packages/registry.json';
    $stagePath=$root.'/storage/packages/.staging-'.str_repeat('a',24);
    $writeJournal=new ReflectionMethod(PackageStore::class,'writeUpdateJournal');
    foreach(['before_first_rename','between_renames','after_second_rename','registry_committed'] as $phase){
        $store->applyUpdate($updateZip,'lite',$caps);
        $newRegistry=file_get_contents($registryPath);
        rename($baseDirectory,$stagePath);
        rename($rollbackPath,$baseDirectory);
        file_put_contents($registryPath,$beforeUpdateRegistry);
        $writeJournal->invoke($store,'apply','module','base-module',$baseDirectory,$stagePath,
            basename($stagePath),'1.0.0','1.1.0');
        if($phase!=='before_first_rename')rename($baseDirectory,$rollbackPath);
        if(in_array($phase,['after_second_rename','registry_committed'],true))rename($stagePath,$baseDirectory);
        if($phase==='registry_committed')file_put_contents($registryPath,$newRegistry);
        $result=$store->recoverInterruptedUpdate('lite',$caps);
        verifyPackageTest('Recovery completes '.$phase,
            $result['version']==='1.1.0'&&!file_exists($pendingPackage)
            &&file_get_contents($baseDirectory.'/payload/readme.txt')==='Signed newer version'
            &&$verifier->verifyInstalled($rollbackPath)['version']==='1.0.0'
            &&!$store->isRunnable('module','base-module','lite',$caps));
        $store->rollbackUpdate('module','base-module','lite',$caps);
    }
    $store->applyUpdate($updateZip,'lite',$caps);
    $retired=$root.'/storage/packages/.retired-'.str_repeat('b',24);
    $writeJournal->invoke($store,'rollback','module','base-module',$baseDirectory,$rollbackPath,
        basename($retired),'1.1.0','1.0.0');
    rename($baseDirectory,$retired);
    file_put_contents($rollbackPath.'/payload/readme.txt','tampered');
    expectRefusal('Recovery refuses altered signed payload',fn()=> $store->recoverInterruptedUpdate('lite',$caps));
    verifyPackageTest('Tampered recovery keeps journal and both generations',
        file_exists($pendingPackage)&&is_dir($retired)&&is_dir($rollbackPath)&&!file_exists($baseDirectory));
    file_put_contents($rollbackPath.'/payload/readme.txt',$beforeUpdatePayload);
    $recovered=$store->recoverInterruptedUpdate('lite',$caps);
    verifyPackageTest('Interrupted rollback restores original signed bytes and disabled registry',
        $recovered['operation']==='rollback'&&$recovered['version']==='1.0.0'
        &&file_get_contents($registryPath)===$beforeUpdateRegistry
        &&file_get_contents($baseDirectory.'/payload/readme.txt')===$beforeUpdatePayload
        &&!file_exists($pendingPackage)&&is_dir($retired));
    $store->changeStatus('module','base-module',true,'lite',$caps);
    verifyPackageTest('Signed update preview leaves original module executable state intact',
        $store->isRunnable('module','base-module','lite',$caps));

    $proZip = $fixtureDir . '/pro-only.zip';
    packageFixture($proZip, manifestFixture('pro-only', 'module', ['pro']), ['readme.txt' => 'pro'], $privateKey);
    expectRefusal('Pro-only module rejected on Lite', fn () => $store->install($proZip, 'lite', $caps));
    verifyPackageTest('Rejected module never enters storage', !is_dir($root . '/storage/packages/modules/pro-only'));
    $store->install($proZip, 'pro', $caps);
    $store->changeStatus('module', 'pro-only', true, 'pro', $caps);
    verifyPackageTest('Pro-only module accepted when edition is Pro', $store->isRunnable('module', 'pro-only', 'pro', $caps));
    verifyPackageTest('Pro-only module cannot run under Lite context', !$store->isRunnable('module', 'pro-only', 'lite', $caps));

    // Product licenses are independent from the core edition license.
    file_put_contents($root.'/config/app-key.php', '<?php return '.var_export(str_repeat('a',64),true).';');
    file_put_contents($root.'/config/license.php', '<?php return '.var_export([
        'license_key'=>'ABCD-EF12-3456-7890','domain'=>'example.test',
        'sku'=>\AdultCore\Licensing\CajunWebClient::SKU_LITE_ONCE,'edition'=>'lite','term'=>'once'
    ],true).';');
    // Paid add-ons must have an actually completed, signed and licensed core
    // installation. The package registry fixture alone is not enough.
    $siteSecret = str_repeat('a',64);
    $coreSku = \AdultCore\Licensing\CajunWebClient::SKU_LITE_ONCE;
    $coreCache = $root.'/storage/license-cache.json';
    $installedState = $root.'/storage/install-state.json';
    file_put_contents($root.'/config/database.php',
        '<?php return '.var_export(['driver'=>'mysql','database'=>'fixture','username'=>'fixture'],true).';');
    file_put_contents($installedState, \AdultCore\Installer\InstallationState::encode('lite',$siteSecret));
    file_put_contents($coreCache, \AdultCore\Licensing\LicenseState::encode(
        'ABCD-EF12-3456-7890','example.test',$siteSecret,'valid',time(),time(),$coreSku));
    verifyPackageTest('Paid module fixture has a signed, valid core license',
        (new \AdultCore\Licensing\LicenseManager($root))->status('example.test') === 'valid');
    // Version 2 executes a fixed equality rule over owner-selected enum data.
    $ruleManifest=manifestFixture('rule-panel');
    $ruleManifest['extension_api']='admin-info-v2';
    $ruleManifest['admin_info_settings']=[['key'=>'display_mode','label'=>'Display mode','choices'=>['Compact','Detailed'],'default'=>'Compact']];
    $ruleDescriptor=['schema'=>'admin-info-v2','title'=>'Conditional information','items'=>[
        ['label'=>'Always','value'=>'Public fixture'],
        ['label'=>'Detail','value'=>'Detailed fixture','when'=>['setting'=>'display_mode','equals'=>'Detailed']]
    ]];
    $ruleZip=$fixtureDir.'/rule-panel.zip';
    packageFixture($ruleZip,$ruleManifest,['extension.json'=>json_encode($ruleDescriptor,JSON_THROW_ON_ERROR)],$privateKey);
    foreach ([
        ['setting'=>'missing','equals'=>'Detailed'],
        ['setting'=>'display_mode','equals'=>'Unknown'],
        ['setting'=>'display_mode','equals'=>'Detailed','command'=>'echo unsafe'],
    ] as $ruleIndex=>$badRule) {
        $invalid=$ruleDescriptor;$invalid['items'][1]['when']=$badRule;
        $badRuleZip=$fixtureDir.'/invalid-rule-'.$ruleIndex.'.zip';
        packageFixture($badRuleZip,$ruleManifest,['extension.json'=>json_encode($invalid,JSON_THROW_ON_ERROR)],$privateKey);
        expectRefusal('Invalid signed rule refused',fn()=>$verifier->inspect($badRuleZip));
    }
    $store->install($ruleZip,'lite',$caps);
    $store->changeStatus('module','rule-panel',true,'lite',$caps);
    verifyPackageTest('Rule execution requires separate grant',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    $ruleDigest=hash_file('sha256',$root.'/storage/packages/modules/rule-panel/package.json');
    $store->setAdminInfoGrant('rule-panel','1.0.0',$ruleDigest,true,'lite',$caps);
    $rulePanel=$store->adminInfoPanels('lite',$caps,'example.test')[0];
    verifyPackageTest('Default choice hides conditional row',count($rulePanel['items'])===1&&$rulePanel['items'][0]['label']==='Always');
    $store->saveAdminInfoSettings('rule-panel','1.0.0',$ruleDigest,str_repeat('0',32),['display_mode'=>'Detailed'],'lite',$caps);
    $rulePanel=$store->adminInfoPanels('lite',$caps,'example.test')[0];
    verifyPackageTest('Explicit owner choice executes signed equality rule',count($rulePanel['items'])===2
        &&$rulePanel['items'][1]===['label'=>'Detail','value'=>'Detailed fixture']);
    $store->setAdminInfoGrant('rule-panel','1.0.0',$ruleDigest,false,'lite',$caps);
    verifyPackageTest('Revoked rule grant prevents any panel output',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    $store->changeStatus('module','rule-panel',false,'lite',$caps);

    // Pure migration tests exercise signed-schema validation and bounded
    // same-key enum transformation without executing publisher code.
    $migrationOld=manifestFixture('mapping-fixture');
    $migrationOld['extension_api']='admin-info-v1';
    $migrationOld['files']=[['path'=>'extension.json','sha256'=>str_repeat('a',64)]];
    $migrationOld['admin_info_settings']=[['key'=>'display_mode','label'=>'Display mode','choices'=>['Compact','Detailed'],'default'=>'Compact']];
    $migrationNew=$migrationOld;
    $migrationNew['version']='1.1.0';
    $migrationNew['admin_info_settings'][0]['choices']=['Compact','Expanded'];
    $migrationNew['admin_info_migration']=['from_version'=>'1.0.0','preserve'=>[],
        'map_choices'=>[['key'=>'display_mode','label'=>'Display mode','from'=>'Detailed','to'=>'Expanded']]];
    $oldDigest=str_repeat('a',64);$newDigest=str_repeat('b',64);
    $migrationEntry=['admin_info_settings'=>['manifest_sha256'=>$oldDigest,
        'values'=>['display_mode'=>'Detailed'],'revision'=>str_repeat('c',32)],
        'admin_info_grant'=>$oldDigest];
    $migratedChoice=\AdultCore\Package\AdminInfoExtension::migrateSettings(
        $migrationOld,$migrationNew,$oldDigest,$newDigest,$migrationEntry);
    verifyPackageTest('Bounded migration maps explicitly saved matching enum only',
        $migratedChoice['values']===['display_mode'=>'Expanded']
        &&$migratedChoice['manifest_sha256']===$newDigest
        &&!isset($migratedChoice['admin_info_grant']));
    $migrationEntry['admin_info_settings']['values']['display_mode']='Compact';
    verifyPackageTest('Nonmatching enum migration retains candidate default',
        \AdultCore\Package\AdminInfoExtension::migrateSettings($migrationOld,$migrationNew,$oldDigest,$newDigest,$migrationEntry)['values']===['display_mode'=>'Compact']);
    $invalidMigration=$migrationNew;
    $invalidMigration['admin_info_migration']['preserve']=['display_mode'];
    expectRefusal('Overlapping migration target refused',fn()=>\AdultCore\Package\AdminInfoExtension::migrationSchema($invalidMigration));
    $invalidMigration=$migrationNew;
    $invalidMigration['admin_info_migration']['map_choices'][0]['to']='Undeclared';
    expectRefusal('Undeclared mapped destination refused',fn()=>\AdultCore\Package\AdminInfoExtension::migrationSchema($invalidMigration));
    $invalidMigration=$migrationNew;
    $invalidMigration['admin_info_migration']['map_choices'][0]['command']='forbidden';
    expectRefusal('Arbitrary migration operation refused',fn()=>\AdultCore\Package\AdminInfoExtension::migrationSchema($invalidMigration));
    // v3 executes only bounded boolean bytecode on approved enum settings.
    $predicateManifest=manifestFixture('predicate-panel');
    $predicateManifest['extension_api']='admin-info-v3';
    $predicateManifest['admin_info_settings']=[
        ['key'=>'display_mode','label'=>'Display mode','choices'=>['Compact','Detailed'],'default'=>'Compact'],
        ['key'=>'show_help','label'=>'Show help','choices'=>['Off','On'],'default'=>'Off']
    ];
    $predicateProgram=[
        ['op'=>'equals','setting'=>'display_mode','value'=>'Detailed'],
        ['op'=>'equals','setting'=>'show_help','value'=>'On'],
        ['op'=>'not'],['op'=>'and']
    ];
    $predicateDescriptor=['schema'=>'admin-info-v3','title'=>'Predicate fixture','items'=>[
        ['label'=>'Always','value'=>'Default'],
        ['label'=>'Computed','value'=>'Conditional output','predicate'=>$predicateProgram]
    ]];
    $decodedPredicate=\AdultCore\Package\AdminInfoExtension::decode(json_encode($predicateDescriptor,JSON_THROW_ON_ERROR),$predicateManifest);
    verifyPackageTest('Default predicate false',
        count(\AdultCore\Package\AdminInfoExtension::evaluate($decodedPredicate,$predicateManifest,['display_mode'=>'Compact','show_help'=>'Off'])['items'])===1);
    verifyPackageTest('Typed boolean program supports conjunction and negation',
        count(\AdultCore\Package\AdminInfoExtension::evaluate($decodedPredicate,$predicateManifest,['display_mode'=>'Detailed','show_help'=>'Off'])['items'])===2);
    verifyPackageTest('Second condition can deny output',
        count(\AdultCore\Package\AdminInfoExtension::evaluate($decodedPredicate,$predicateManifest,['display_mode'=>'Detailed','show_help'=>'On'])['items'])===1);
    $schema=\AdultCore\Package\AdminInfoExtension::settingsSchema($predicateManifest);
    foreach([
        [['op'=>'exec','command'=>'forbidden']],
        [['op'=>'jump','target'=>0]],
        [['op'=>'and']],
        [['op'=>'equals','setting'=>'private_key','value'=>'x']],
        array_fill(0,25,$predicateProgram[0]),
        array_fill(0,9,$predicateProgram[0]),
        [$predicateProgram[0],$predicateProgram[1]],
    ] as $invalidProgram){
        expectRefusal('Invalid or unbounded predicate program refused',fn()=>\AdultCore\Package\ExtensionPredicate::validate($invalidProgram,$schema));
    }
    $predicateZip=$fixtureDir.'/predicate-panel.zip';
    packageFixture($predicateZip,$predicateManifest,['extension.json'=>json_encode($predicateDescriptor,JSON_THROW_ON_ERROR)],$privateKey);
    $store->install($predicateZip,'lite',$caps);
    $store->changeStatus('module','predicate-panel',true,'lite',$caps);
    verifyPackageTest('Predicate hook requires approval',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    $predicateDigest=hash_file('sha256',$root.'/storage/packages/modules/predicate-panel/package.json');
    $store->setAdminInfoGrant('predicate-panel','1.0.0',$predicateDigest,true,'lite',$caps);
    $store->saveAdminInfoSettings('predicate-panel','1.0.0',$predicateDigest,str_repeat('0',32),
        ['display_mode'=>'Detailed','show_help'=>'Off'],'lite',$caps);
    verifyPackageTest('Signed approved predicate executes through real package store',
        count($store->adminInfoPanels('lite',$caps,'example.test')[0]['items'])===2);
    $store->changeStatus('module','predicate-panel',false,'lite',$caps);

    // Inert signed guest envelope admission; a real worker is not advertised.
    $guestManifest=manifestFixture('wasm-fixture','module',['pro']);
    $guestManifest['pro_guest_api']='pro-wasm-boolean-v1';
    $guestManifest['required_capabilities'][]='pro_guest_wasm';
    $guestBytes="\0asm\x01\0\0\0";
    $guestZip=$fixtureDir.'/wasm-fixture.zip';
    packageFixture($guestZip,$guestManifest,['guest.wasm'=>$guestBytes],$privateKey);
    verifyPackageTest('Signed Pro guest envelope is inspectable',$verifier->inspect($guestZip)['files']['guest.wasm']===$guestBytes);
    expectRefusal('Lite refuses executable guest even with supplied worker capability',
        fn()=>$store->install($guestZip,'lite',array_merge($caps,['pro_guest_wasm'])));
    expectRefusal('Pro refuses guest without worker capability',fn()=>$store->install($guestZip,'pro',$caps));
    $guestFixture=$fixtureDir.'/installed-wasm';mkdir($guestFixture,0700);mkdir($guestFixture.'/payload',0700);
    $guestInspection=$verifier->inspect($guestZip);
    foreach(['package.json'=>$guestInspection['raw_manifest'],'package.sig'=>$guestInspection['signature'],
        'payload/guest.wasm'=>$guestBytes] as $file=>$bytes){
        file_put_contents($guestFixture.'/'.$file,$bytes);chmod($guestFixture.'/'.$file,0600);
    }
    verifyPackageTest('Private installed guest verifies without enlarging generic capture limit',
        $verifier->verifyInstalled($guestFixture)['id']==='wasm-fixture');
    $alias=$fixtureDir.'/guest-alias';
    if(!link($guestFixture.'/payload/guest.wasm',$alias))throw new RuntimeException('Guest hardlink fixture failed.');
    try{expectRefusal('Linked installed guest refused',fn()=>$verifier->verifyInstalled($guestFixture));}
    finally{unlink($alias);}
    // Synthetic capability and signed Pro state exercise the permission
    // boundary without exposing a production worker or using real keys.
    $guestCaps=array_merge($caps,['pro_guest_wasm']);
    $savedCoreFiles=[];
    foreach(['config/license.php','storage/install-state.json','storage/license-cache.json'] as $name){
        $savedCoreFiles[$name]=file_get_contents($root.'/'.$name);
    }
    $guestKey=bin2hex(random_bytes(32));$dispatchCount=0;
    $transport=static function(array $request)use($guestKey,&$dispatchCount):string{
        ++$dispatchCount;
        $mac=hash_hmac('sha256',"adult-core-pro-guest-result-v1\n".$request['id']."\n".$request['mac']."\n1",hex2bin($guestKey));
        return json_encode(['schema'=>'adult-core-pro-extension-wasm-result-v1','id'=>$request['id'],
            'request_mac'=>$request['mac'],'result'=>true,'mac'=>$mac],JSON_THROW_ON_ERROR);
    };
    try{
        $store->install($guestZip,'pro',$guestCaps);
        $store->changeStatus('module','wasm-fixture',true,'pro',$guestCaps);
        $guestDigest=hash_file('sha256',$root.'/storage/packages/modules/wasm-fixture/package.json');
        expectRefusal('Signed Lite site cannot approve Pro guest',fn()=>$store->setProGuestGrant('wasm-fixture','1.0.0',$guestDigest,true,$guestCaps,'example.test'));
        $proSku=\AdultCore\Licensing\CajunWebClient::SKU_PRO_ONCE;
        file_put_contents($root.'/config/license.php','<?php return '.var_export([
            'license_key'=>'ABCD-EF12-3456-7890','domain'=>'example.test','sku'=>$proSku,'edition'=>'pro','term'=>'once'
        ],true).';');
        file_put_contents($installedState,\AdultCore\Installer\InstallationState::encode('pro',$siteSecret));
        file_put_contents($coreCache,\AdultCore\Licensing\LicenseState::encode(
            'ABCD-EF12-3456-7890','example.test',$siteSecret,'valid',time(),time(),$proSku));
        $evaluate=fn()=>$store->evaluateProGuest('wasm-fixture',[1,0,0,0],$guestCaps,'example.test',$guestKey,$transport);
        expectRefusal('Enabled executable package alone cannot dispatch',$evaluate);
        expectRefusal('Stale guest digest cannot be approved',fn()=>$store->setProGuestGrant('wasm-fixture','1.0.0',str_repeat('0',64),true,$guestCaps,'example.test'));
        $store->setProGuestGrant('wasm-fixture','1.0.0',$guestDigest,true,$guestCaps,'example.test');
        verifyPackageTest('Approved current Pro guest dispatches authenticated request',$evaluate()===true&&$dispatchCount===1);
        $guestList=array_values(array_filter($store->listPackages('pro',$guestCaps),static fn($p)=>$p['id']==='wasm-fixture'));
        verifyPackageTest('Package manager distinguishes local guest grant from production availability',
            count($guestList)===1&&$guestList[0]['pro_guest']===true
            &&$guestList[0]['pro_guest_approved']===true&&$guestList[0]['pro_guest_available']===false);
        expectRefusal('Missing worker capability blocks dispatch',fn()=>$store->evaluateProGuest('wasm-fixture',[1,0,0,0],$caps,'example.test',$guestKey,$transport));
        expectRefusal('Wrong license host blocks dispatch',fn()=>$store->evaluateProGuest('wasm-fixture',[1,0,0,0],$guestCaps,'other.test',$guestKey,$transport));
        file_put_contents($root.'/storage/.source-update-maintenance','fixture');
        try{expectRefusal('Maintenance blocks guest dispatch',$evaluate);}
        finally{unlink($root.'/storage/.source-update-maintenance');}
        $store->setProGuestGrant('wasm-fixture','1.0.0',$guestDigest,false,$guestCaps,'example.test');
        expectRefusal('Revocation blocks guest dispatch',$evaluate);
        $store->setProGuestGrant('wasm-fixture','1.0.0',$guestDigest,true,$guestCaps,'example.test');
        $store->changeStatus('module','wasm-fixture',false,'pro',$guestCaps);
        $store->changeStatus('module','wasm-fixture',true,'pro',$guestCaps);
        expectRefusal('Reenable does not revive old executable permission',$evaluate);
        $store->changeStatus('module','wasm-fixture',false,'pro',$guestCaps);
        verifyPackageTest('Denied requests never reached synthetic worker',$dispatchCount===1);
    }finally{
        foreach($savedCoreFiles as $name=>$bytes)file_put_contents($root.'/'.$name,$bytes);
    }
    $badGuests=[];
    $undeclared=$guestManifest;unset($undeclared['pro_guest_api']);
    $badGuests[]=[$undeclared,['guest.wasm'=>$guestBytes]];
    $both=$guestManifest;$both['editions']=['lite','pro'];
    $badGuests[]=[$both,['guest.wasm'=>$guestBytes]];
    $noCap=$guestManifest;$noCap['required_capabilities']=$caps;
    $badGuests[]=[$noCap,['guest.wasm'=>$guestBytes]];
    $badGuests[]=[$guestManifest,['guest.wasm'=>'not-wasm']];
    $badGuests[]=[$guestManifest,['guest.wasm'=>$guestBytes.str_repeat('x',32768)]];
    $badGuests[]=[$guestManifest,['other.wasm'=>$guestBytes]];
    foreach($badGuests as $guestIndex=>[$badGuest,$badFiles]){
        $badGuestZip=$fixtureDir.'/invalid-guest-'.$guestIndex.'.zip';
        packageFixture($badGuestZip,$badGuest,$badFiles,$privateKey);
        expectRefusal('Invalid signed executable envelope refused',fn()=>$verifier->inspect($badGuestZip));
    }

    $infoManifest=manifestFixture('info-panel');
    $infoManifest['extension_api']='admin-info-v1';
    $infoManifest['admin_info_settings']=[['key'=>'display_mode','label'=>'Display mode','choices'=>['Compact','Detailed'],'default'=>'Compact']];
    $infoZip=$fixtureDir.'/info-panel.zip';
    $infoRaw=json_encode(['schema'=>'admin-info-v1','title'=>'Fixture <panel>',
        'items'=>[['label'=>'Example','value'=>'<script>alert(1)</script>']]],JSON_THROW_ON_ERROR);
    packageFixture($infoZip,$infoManifest,['extension.json'=>$infoRaw],$privateKey);
    $missingInfo=$fixtureDir.'/info-missing.zip';
    packageFixture($missingInfo,$infoManifest,['readme.txt'=>'missing'], $privateKey);
    expectRefusal('Declared extension requires signed descriptor',fn()=> $verifier->inspect($missingInfo));
    $badInfo=$fixtureDir.'/info-bad.zip';
    packageFixture($badInfo,$infoManifest,['extension.json'=>'{"schema":"admin-info-v1","title":"Bad","items":[{"label":"x","value":"y","url":"https://example.test"}]}'],$privateKey);
    expectRefusal('Unrecognized extension action or field denied',fn()=> $verifier->inspect($badInfo));
    $oversizeInfo=$fixtureDir.'/info-oversized.zip';
    packageFixture($oversizeInfo,$infoManifest,['extension.json'=>$infoRaw.str_repeat(' ',4096)],$privateKey);
    expectRefusal('Descriptor larger than private reader limit rejected at ZIP admission',fn()=> $verifier->inspect($oversizeInfo));
    $store->install($infoZip,'lite',$caps);
    verifyPackageTest('Disabled extension provides no panels',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    $store->changeStatus('module','info-panel',true,'lite',$caps);
    verifyPackageTest('Enabled module alone grants no extension permission',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    $infoDigest=hash_file('sha256',$root.'/storage/packages/modules/info-panel/package.json');
    expectRefusal('Stale manifest digest cannot grant permission',fn()=> $store->setAdminInfoGrant('info-panel','1.0.0',str_repeat('0',64),true,'lite',$caps));
    $store->setAdminInfoGrant('info-panel','1.0.0',$infoDigest,true,'lite',$caps);
    $configurable=array_values(array_filter($store->listPackages('lite',$caps),
        static fn(array $package):bool=>($package['id']??null)==='info-panel'))[0];
    $managerHtml=$renderUpdate->invoke(null,'lite',[$configurable],null,null);
    verifyPackageTest('Package manager promotes approved add-on into dedicated setup workspace',
        str_contains($managerHtml,'Setup required')
        &&str_contains($managerHtml,'/admin/packages/configure?id=info-panel')
        &&!str_contains($managerHtml,'name="settings[display_mode]"'));
    $renderConfiguration=new \ReflectionMethod(\AdultCore\Http\AdminController::class,'packageConfigurationContent');
    $configurationHtml=$renderConfiguration->invoke(null,'lite',$configurable);
    verifyPackageTest('Dedicated add-on workspace binds exact generation and only signed choices',
        str_contains($configurationHtml,'ADD-ON CONFIGURATION')
        &&str_contains($configurationHtml,'name="configuration_return" value="info-panel"')
        &&str_contains($configurationHtml,'name="settings_revision" value="'.str_repeat('0',32).'"')
        &&str_contains($configurationHtml,'name="settings[display_mode]"')
        &&!str_contains($configurationHtml,'type="password"')
        &&!str_contains($configurationHtml,'name="api_'));
    $panels=$store->adminInfoPanels('lite',$caps,'example.test');
    verifyPackageTest('Declared local choice starts at signed default',$panels[0]['configured'][0]['value']==='Compact');
    expectRefusal('Unknown setting value refused',fn()=> $store->saveAdminInfoSettings('info-panel','1.0.0',$infoDigest,str_repeat('0',32),['display_mode'=>'unknown'],'lite',$caps));
    expectRefusal('Undeclared setting refused',fn()=> $store->saveAdminInfoSettings('info-panel','1.0.0',$infoDigest,str_repeat('0',32),['display_mode'=>'Detailed','extra'=>'x'],'lite',$caps));
    $store->saveAdminInfoSettings('info-panel','1.0.0',$infoDigest,str_repeat('0',32),['display_mode'=>'Detailed'],'lite',$caps);
    expectRefusal('Stale settings revision refused',fn()=> $store->saveAdminInfoSettings('info-panel','1.0.0',$infoDigest,str_repeat('0',32),['display_mode'=>'Compact'],'lite',$caps));
    $panels=(new PackageStore($root))->adminInfoPanels('lite',$caps,'example.test');
    $configured=array_values(array_filter($store->listPackages('lite',$caps),
        static fn(array $package):bool=>($package['id']??null)==='info-panel'))[0];
    verifyPackageTest('Saved add-on choices have distinct configured catalog state',
        PackageCatalog::configurationState($configured)==='configured'
        &&str_contains($renderConfiguration->invoke(null,'lite',$configured),'Current configuration is saved.'));
    verifyPackageTest('Configured choice persists in fresh store',$panels[0]['configured'][0]['value']==='Detailed');
    verifyPackageTest('Signed enabled extension provides one bounded panel',count($panels)===1&&$panels[0]['title']==='Fixture <panel>');
    $panelHtml=$renderUpdate->invoke(null,'lite',[],null,null,null,$panels);
    verifyPackageTest('Extension panel displays escaped publisher text only',
        str_contains($panelHtml,'Fixture &lt;panel&gt;')&&str_contains($panelHtml,'&lt;script&gt;alert(1)&lt;/script&gt;')
        &&!str_contains($panelHtml,'<script>alert(1)</script>'));
    verifyPackageTest('Extension rejects wrong edition/domain and missing capability',
        $store->adminInfoPanels('pro',$caps,'example.test')===[]
        &&$store->adminInfoPanels('lite',$caps,'other.test')===[]
        &&$store->adminInfoPanels('lite',[],'example.test')===[]);
    $infoPath=$root.'/storage/packages/modules/info-panel/payload/extension.json';
    file_put_contents($infoPath,'tampered');
    verifyPackageTest('Modified signed descriptor cannot contribute a panel',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    file_put_contents($infoPath,$infoRaw);
    $store->setAdminInfoGrant('info-panel','1.0.0',$infoDigest,false,'lite',$caps);
    verifyPackageTest('Revocation hides panel without disabling module',
        $store->adminInfoPanels('lite',$caps,'example.test')===[]&&$store->isRunnable('module','info-panel','lite',$caps));
    $store->setAdminInfoGrant('info-panel','1.0.0',$infoDigest,true,'lite',$caps);
    $store->changeStatus('module','info-panel',false,'lite',$caps);
    $store->changeStatus('module','info-panel',true,'lite',$caps);
    verifyPackageTest('Reenable never resurrects prior panel grant',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    $store->setAdminInfoGrant('info-panel','1.0.0',$infoDigest,true,'lite',$caps);
    verifyPackageTest('Local choice retained after disable and reapproval',$store->adminInfoPanels('lite',$caps,'example.test')[0]['configured'][0]['value']==='Detailed');
    $store->changeStatus('module','info-panel',false,'lite',$caps);
    $infoNext=$infoManifest;$infoNext['version']='1.1.0';
    $infoNextZip=$fixtureDir.'/info-next.zip';
    packageFixture($infoNextZip,$infoNext,['extension.json'=>$infoRaw],$privateKey);
    $store->applyUpdate($infoNextZip,'lite',$caps);
    $store->changeStatus('module','info-panel',true,'lite',$caps);
    $nextDigest=hash_file('sha256',$root.'/storage/packages/modules/info-panel/package.json');
    $store->setAdminInfoGrant('info-panel','1.1.0',$nextDigest,true,'lite',$caps);
    verifyPackageTest('Updated generation starts with signed defaults',$store->adminInfoPanels('lite',$caps,'example.test')[0]['configured'][0]['value']==='Compact');
    $store->saveAdminInfoSettings('info-panel','1.1.0',$nextDigest,str_repeat('0',32),['display_mode'=>'Detailed'],'lite',$caps);
    $store->changeStatus('module','info-panel',false,'lite',$caps);
    $store->retirePrevious('module','info-panel','1.1.0','1.0.0');
    $archiveRows=array_values(array_filter($store->archivedGenerations(),
        static fn(array $row):bool=>($row['id']??null)==='info-panel'&&($row['version']??null)==='1.0.0'));
    verifyPackageTest('Retired generation listed with exact signed digest',count($archiveRows)===1
        &&$archiveRows[0]['status']==='verified');
    $archiveRow=$archiveRows[0];
    $archiveRoot=$root.'/storage/packages/'.$archiveRow['slot'];
    $beforeArchiveRegistry=file_get_contents($registryPath);
    expectRefusal('Wrong digest refuses archive purge',fn()=>$store->purgeArchivedGeneration($archiveRow['slot'],str_repeat('0',64)));
    expectRefusal('Live package cannot be purged',fn()=>$store->purgeArchivedGeneration('modules/info-panel',$archiveRow['manifest_sha256']));
    $alias=$fixtureDir.'/linked-retired-manifest';
    if (!link($archiveRoot.'/package.json',$alias)) throw new RuntimeException('Cannot create archive alias fixture.');
    try {
        expectRefusal('Linked archive refused',fn()=>$store->purgeArchivedGeneration($archiveRow['slot'],$archiveRow['manifest_sha256']));
    } finally { unlink($alias); }
    $store->purgeArchivedGeneration($archiveRow['slot'],$archiveRow['manifest_sha256']);
    verifyPackageTest('Explicit retention purge removes only detached archive',
        !file_exists($archiveRoot)&&file_get_contents($registryPath)===$beforeArchiveRegistry
        &&is_file($root.'/storage/packages/modules/info-panel/package.json'));
    $infoThird=$infoNext;$infoThird['version']='1.2.0';
    $infoThird['admin_info_migration']=['from_version'=>'1.1.0','preserve'=>['display_mode']];
    $infoThird['admin_info_settings'][]=['key'=>'new_option','label'=>'New option','choices'=>['Off','On'],'default'=>'Off'];
    $infoThirdZip=$fixtureDir.'/info-third.zip';
    packageFixture($infoThirdZip,$infoThird,['extension.json'=>$infoRaw],$privateKey);
    $badMigration=$infoThird;$badMigration['admin_info_migration']['preserve']=['unknown'];
    $badMigrationZip=$fixtureDir.'/info-invalid-migration.zip';
    packageFixture($badMigrationZip,$badMigration,['extension.json'=>$infoRaw],$privateKey);
    expectRefusal('Unknown migration field refused',fn()=> $verifier->inspect($badMigrationZip));
    $store->applyUpdate($infoThirdZip,'lite',$caps);
    $store->changeStatus('module','info-panel',true,'lite',$caps);
    verifyPackageTest('Migration cannot carry panel approval',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    $thirdDigest=hash_file('sha256',$root.'/storage/packages/modules/info-panel/package.json');
    $store->setAdminInfoGrant('info-panel','1.2.0',$thirdDigest,true,'lite',$caps);
    $third=$store->adminInfoPanels('lite',$caps,'example.test')[0]['configured'];
    verifyPackageTest('Signed migration preserves unchanged choice and defaults new fields',
        $third[0]['value']==='Detailed'&&$third[1]['value']==='Off');
    $store->changeStatus('module','info-panel',false,'lite',$caps);
    $store->rollbackUpdate('module','info-panel','lite',$caps);
    $store->changeStatus('module','info-panel',true,'lite',$caps);
    $store->setAdminInfoGrant('info-panel','1.1.0',$nextDigest,true,'lite',$caps);
    verifyPackageTest('Rollback resets settings rather than applying a reverse migration',
        $store->adminInfoPanels('lite',$caps,'example.test')[0]['configured'][0]['value']==='Compact');
    $store->saveAdminInfoSettings('info-panel','1.1.0',$nextDigest,str_repeat('0',32),['display_mode'=>'Detailed'],'lite',$caps);
    $store->changeStatus('module','info-panel',false,'lite',$caps);
    // Interrupt after moving old generation, before publishing candidate.
    $infoLive=$root.'/storage/packages/modules/info-panel';
    $infoPrior=$root.'/storage/packages/.previous-modules-info-panel';
    $infoStage=$root.'/storage/packages/.staging-'.str_repeat('d',24);
    $infoRegistryBefore=file_get_contents($registryPath);
    $store->applyUpdate($infoThirdZip,'lite',$caps);
    $infoRegistryAfter=file_get_contents($registryPath);
    rename($infoLive,$infoStage);
    rename($infoPrior,$infoLive);
    file_put_contents($registryPath,$infoRegistryBefore);
    $writeJournal->invoke($store,'apply','module','info-panel',$infoLive,$infoStage,basename($infoStage),'1.1.0','1.2.0');
    rename($infoLive,$infoPrior);
    $store->recoverInterruptedUpdate('lite',$caps);
    $migrated=json_decode(file_get_contents($registryPath),true)['modules']['info-panel'];
    verifyPackageTest('Interrupted migration preserves compatible choice',
        $migrated['admin_info_settings']['values']===['display_mode'=>'Detailed','new_option'=>'Off']
        &&!isset($migrated['admin_info_grant']));
    // Simulate marker surviving an already-committed registry.
    $writeJournal->invoke($store,'apply','module','info-panel',$infoPrior,$infoLive,basename($infoStage),'1.1.0','1.2.0');
    $store->recoverInterruptedUpdate('lite',$caps);
    verifyPackageTest('Recovery after registry commit retains settings and revision exactly',
        json_decode(file_get_contents($registryPath),true)['modules']['info-panel']===$migrated);
    verifyPackageTest('Disabling removes administrative extension panel',$store->adminInfoPanels('lite',$caps,'example.test')===[]);
    $paidSku='SOFTWARE-ADULT-CORE-MODULE-CHAT';
    $paidZip=$fixtureDir.'/paid-chat.zip';
    $paidManifest=manifestFixture('paid-chat');
    $paidManifest['license_sku']=$paidSku;
    packageFixture($paidZip,$paidManifest,['readme.txt'=>'Test paid module'], $privateKey);
    $moduleIssuerCalls=0;
    $licenseClient=new \AdultCore\Licensing\CajunWebClient(static function(string $body)use($paidSku,&$moduleIssuerCalls):array{
        $moduleIssuerCalls++;
        $data=json_decode($body,true,8,JSON_THROW_ON_ERROR);
        $allowed=($data['product_id']??null)===$paidSku
            &&($data['license_key']??null)==='AAAA-BBBB-CCCC-DDDD'
            &&($data['domain']??null)==='example.test';
        return ['status'=>200,'body'=>json_encode(['authorized'=>$allowed],JSON_THROW_ON_ERROR)];
    });
    $paidStore=new PackageStore($root,$licenseClient);
    $paidStore->install($paidZip,'lite',$caps);
    verifyPackageTest('Paid module accepted as signed but default disabled', !$paidStore->isRunnable('module','paid-chat','lite',$caps));
    expectRefusal('Paid module cannot activate without separate key',fn()=> $paidStore->changeStatus('module','paid-chat',true,'lite',$caps));
    expectRefusal('Wrong paid module key denied',fn()=> $paidStore->changeStatus('module','paid-chat',true,'lite',$caps,'FAKE-FAKE-FAKE-FAKE'));
    $paidStore->changeStatus('module','paid-chat',true,'lite',$caps,'AAAA-BBBB-CCCC-DDDD');
    verifyPackageTest('Correct paid module key activates', $paidStore->isRunnable('module','paid-chat','lite',$caps));
    $licenseCache=$root.'/storage/packages/module-licenses/paid-chat.json';
    verifyPackageTest('Module receipt does not expose key', !str_contains((string)file_get_contents($licenseCache),'AAAA-BBBB-CCCC-DDDD'));
    $moduleLicenses = new \AdultCore\Licensing\ModuleLicenseManager($root,$licenseClient);
    $moduleDir = dirname($licenseCache);
    $modulePending = $moduleDir.'/.pending-paid-chat';
    $moduleConfigFile = $moduleDir.'/paid-chat.php';
    file_put_contents($modulePending, "simulated activation interruption\n");
    verifyPackageTest('Incomplete addon activation disables valid cached module',
        !$paidStore->isRunnable('module','paid-chat','lite',$caps));
    // Enabled-but-blocked modules must present a repair form; otherwise the
    // operator has no straightforward path to revalidate the interrupted key.
    $_SESSION ??= [];
    $renderPackageUi = new \ReflectionMethod(\AdultCore\Http\AdminController::class, 'packagesContent');
    $packageHtml = $renderPackageUi->invoke(null, 'lite',
        $paidStore->listPackages('lite', $caps), null, null);
    verifyPackageTest('Enabled paid module with interrupted activation exposes repair form',
        is_string($packageHtml) && str_contains($packageHtml, 'Repair paid module license')
        && str_contains($packageHtml, 'name="module_license_key"')
        && !str_contains($packageHtml, 'AAAA-BBBB-CCCC-DDDD'));
    verifyPackageTest('Package manager update compatibility preview cannot silently install',
        str_contains($packageHtml, 'value="preview_update"')
        && str_contains($packageHtml, 'Check compatibility without installing')
        && str_contains($packageHtml, 'does not apply, replace or execute'));
    verifyPackageTest('Incomplete module activation blocks snapshot backups',
        !(new \AdultCore\Installer\InstallationGate($root))->eligibleForBackup());
    // Match the admin repair action: reenable the already enabled package
    // with a newly supplied key, without first toggling it off.
    $paidStore->changeStatus('module','paid-chat',true,'lite',$caps,'AAAA-BBBB-CCCC-DDDD');
    verifyPackageTest('Verified retry clears pending module activation',
        !file_exists($modulePending) && $paidStore->isRunnable('module','paid-chat','lite',$caps));
    // Crash after writing a different config, before its matching cache: the
    // pending marker must prevent an old positive receipt from authorizing it.
    file_put_contents($moduleConfigFile,'<?php return '.var_export([
        'key'=>'XXXX-YYYY-ZZZZ-9999','sku'=>$paidSku,'domain'=>'example.test'
    ],true).';');
    file_put_contents($modulePending, "simulated half-written activation\n");
    verifyPackageTest('Half-written module license cannot use old receipt',
        !$paidStore->isRunnable('module','paid-chat','lite',$caps));
    $moduleLicenses->activate('paid-chat',$paidSku,'AAAA-BBBB-CCCC-DDDD');
    verifyPackageTest('Reverified module activation repairs interrupted pair',
        !file_exists($modulePending)
        && $paidStore->isRunnable('module','paid-chat','lite',$caps)
        && (require $moduleConfigFile)['key'] === 'AAAA-BBBB-CCCC-DDDD');
    verifyPackageTest('Completed module recovery restores backup eligibility',
        (new \AdultCore\Installer\InstallationGate($root))->eligibleForBackup());
    // A malicious marker symlink cannot bypass the lockout or overwrite the
    // signed module cache as a side effect of reactivation.
    $cacheBeforePendingLink=file_get_contents($licenseCache);
    if (!@symlink($licenseCache,$modulePending)) {
        throw new RuntimeException('Could not create module pending marker symlink fixture.');
    }
    try {
        verifyPackageTest('Symlinked activation marker disables module runtime',
            !$paidStore->isRunnable('module','paid-chat','lite',$caps));
        verifyPackageTest('Symlinked activation marker disables backup',
            !(new \AdultCore\Installer\InstallationGate($root))->eligibleForBackup());
        $issuerBeforePendingLink=$moduleIssuerCalls;
        expectRefusal('Module activation refuses symlinked pending recovery marker',
            fn()=> $moduleLicenses->activate('paid-chat',$paidSku,'AAAA-BBBB-CCCC-DDDD'));
        verifyPackageTest('Unsafe pending marker never reaches addon issuer or changes receipt',
            $moduleIssuerCalls === $issuerBeforePendingLink
            && file_get_contents($licenseCache) === $cacheBeforePendingLink);
    } finally {
        unlink($modulePending);
    }
    verifyPackageTest('Removing unsafe marker restores valid module runtime',
        $paidStore->isRunnable('module','paid-chat','lite',$caps));
    $moduleLock = $moduleDir.'/.lock';
    $moduleLockBackup = $moduleLock.'.original';
    if (!rename($moduleLock, $moduleLockBackup) || !@symlink($moduleLockBackup, $moduleLock)) {
        throw new RuntimeException('Could not create paid-module lock fixture.');
    }
    try {
        verifyPackageTest('Symlinked module lock invalidates fresh signed grant',
            !$paidStore->isRunnable('module','paid-chat','lite',$caps));
        $moduleCallsBeforeUnsafe=$moduleIssuerCalls;
        expectRefusal('Module activation refuses symlinked private lock',
            fn()=> $moduleLicenses->activate('paid-chat',$paidSku,'AAAA-BBBB-CCCC-DDDD'));
        verifyPackageTest('Unsafe module lock blocks issuer request',
            $moduleIssuerCalls === $moduleCallsBeforeUnsafe);
    } finally {
        if (is_link($moduleLock)) unlink($moduleLock);
        rename($moduleLockBackup, $moduleLock);
    }
    verifyPackageTest('Restored private lock restores authorized module',
        $paidStore->isRunnable('module','paid-chat','lite',$caps));

    $held=fopen($moduleLock,'c+');
    if(!is_resource($held)||!flock($held,LOCK_EX|LOCK_NB))
        throw new RuntimeException('Unable to simulate in-flight module license replacement.');
    try{
        $before=$moduleIssuerCalls;
        verifyPackageTest('In-flight activation blocks even a fresh cached module grant',
            $moduleLicenses->status('paid-chat',$paidSku)==='unavailable'
            &&!$paidStore->isRunnable('module','paid-chat','lite',$caps));
        verifyPackageTest('Contended module read does not contact issuer',$moduleIssuerCalls===$before);
    }finally{flock($held,LOCK_UN);fclose($held);}
    verifyPackageTest('Released activation lock restores authorized module',
        $paidStore->isRunnable('module','paid-chat','lite',$caps));

    // Unsafe existing cache files are not equivalent to a cache miss:
    // do not issue a new validation or silently replace them.
    $receiptAlias=$licenseCache.'.alias';
    if(!link($licenseCache,$receiptAlias))
        throw new RuntimeException('Cannot create module receipt custody fixture.');
    $originalReceipt=file_get_contents($licenseCache);
    $before=$moduleIssuerCalls;
    try{
        verifyPackageTest('Multiply linked module receipt denies cached access',
            $moduleLicenses->status('paid-chat',$paidSku)==='unavailable');
        verifyPackageTest('Unsafe receipt remains unchanged without issuer call',
            $moduleIssuerCalls===$before&&file_get_contents($receiptAlias)===$originalReceipt);
    }finally{unlink($receiptAlias);}
    file_put_contents($licenseCache,str_repeat('x',4097));
    try{
        verifyPackageTest('Oversized module receipt denied without issuer call',
            $moduleLicenses->status('paid-chat',$paidSku)==='unavailable'&&$moduleIssuerCalls===$before);
        verifyPackageTest('Oversized receipt is not automatically replaced',filesize($licenseCache)===4097);
    }finally{file_put_contents($licenseCache,$originalReceipt);}
    verifyPackageTest('Restored private module receipt permits access',
        $paidStore->isRunnable('module','paid-chat','lite',$caps));


    $moduleConfig = $moduleDir.'/paid-chat.php';
    $originalModuleConfig = file_get_contents($moduleConfig);
    $cacheBackup = $licenseCache.'.original';
    if (!rename($licenseCache, $cacheBackup) || !@symlink($cacheBackup, $licenseCache)) {
        throw new RuntimeException('Could not create paid-module cache fixture.');
    }
    try {
        $moduleCallsBeforeUnsafe=$moduleIssuerCalls;
        expectRefusal('Module activation preflights symlinked receipt before rewriting config',
            fn()=> $moduleLicenses->activate('paid-chat',$paidSku,'AAAA-BBBB-CCCC-DDDD'));
        verifyPackageTest('Unsafe module receipt blocks issuer request',
            $moduleIssuerCalls === $moduleCallsBeforeUnsafe);
        verifyPackageTest('Unsafe module receipt preserves original license configuration',
            file_get_contents($moduleConfig) === $originalModuleConfig);
    } finally {
        if (is_link($licenseCache)) unlink($licenseCache);
        rename($cacheBackup, $licenseCache);
    }
    $moduleConfigBackup = $moduleConfig.'.original';
    $originalModuleCache = file_get_contents($licenseCache);
    if (!rename($moduleConfig, $moduleConfigBackup) || !@symlink($moduleConfigBackup, $moduleConfig)) {
        throw new RuntimeException('Could not create paid-module config fixture.');
    }
    try {
        $moduleCallsBeforeUnsafe=$moduleIssuerCalls;
        expectRefusal('Module activation refuses symlinked private configuration',
            fn()=> $moduleLicenses->activate('paid-chat',$paidSku,'AAAA-BBBB-CCCC-DDDD'));
        verifyPackageTest('Unsafe module config blocks issuer request',
            $moduleIssuerCalls === $moduleCallsBeforeUnsafe);
        verifyPackageTest('Unsafe module config preserves previous signed receipt',
            file_get_contents($licenseCache) === $originalModuleCache);
    } finally {
        if (is_link($moduleConfig)) unlink($moduleConfig);
        rename($moduleConfigBackup, $moduleConfig);
    }
    // A symlinked containing directory must never redirect addon licensing.
    $moduleDirBackup = $moduleDir.'.original';
    if (!rename($moduleDir, $moduleDirBackup) || !@symlink($moduleDirBackup, $moduleDir)) {
        throw new RuntimeException('Could not create paid-module directory fixture.');
    }
    try {
        verifyPackageTest('Symlinked module license directory invalidates cached grant',
            !$paidStore->isRunnable('module','paid-chat','lite',$caps));
        $moduleCallsBeforeUnsafe=$moduleIssuerCalls;
        expectRefusal('Module activation refuses symlinked license directory',
            fn()=> $moduleLicenses->activate('paid-chat',$paidSku,'AAAA-BBBB-CCCC-DDDD'));
        verifyPackageTest('Unsafe module directory blocks issuer request',
            $moduleIssuerCalls === $moduleCallsBeforeUnsafe);
    } finally {
        if (is_link($moduleDir)) unlink($moduleDir);
        rename($moduleDirBackup, $moduleDir);
    }
    verifyPackageTest('Module license restored after rejecting unsafe storage',
        $paidStore->isRunnable('module','paid-chat','lite',$caps));
    // A paid add-on cannot outlive a revoked core license, even while its own
    // independent signed receipt remains fresh and valid.
    file_put_contents($coreCache, \AdultCore\Licensing\LicenseState::encode(
        'ABCD-EF12-3456-7890','example.test',$siteSecret,'denied',time(),time()-60,$coreSku));
    verifyPackageTest('Core revocation disables otherwise valid paid add-on',
        !$paidStore->isRunnable('module','paid-chat','lite',$caps));
    $issuerBeforeRevokedActivation=$moduleIssuerCalls;
    expectRefusal('Revoked core license prevents new paid module activation',
        fn()=> $moduleLicenses->activate('paid-chat',$paidSku,'AAAA-BBBB-CCCC-DDDD'));
    verifyPackageTest('Revoked core license refuses addon before module issuer request',
        $moduleIssuerCalls === $issuerBeforeRevokedActivation);
    file_put_contents($coreCache, \AdultCore\Licensing\LicenseState::encode(
        'ABCD-EF12-3456-7890','example.test',$siteSecret,'valid',time(),time(),$coreSku));
    verifyPackageTest('Reauthorized core restores valid paid module access',
        $paidStore->isRunnable('module','paid-chat','lite',$caps));
    $pendingLicenseUpdate = $root.'/storage/.license-update-pending';
    file_put_contents($pendingLicenseUpdate,'synthetic incomplete core replacement');
    verifyPackageTest('Interrupted core license replacement disables paid add-on',
        !$paidStore->isRunnable('module','paid-chat','lite',$caps));
    $issuerBeforePendingActivation=$moduleIssuerCalls;
    expectRefusal('Pending core replacement prevents module activation',
        fn()=> $moduleLicenses->activate('paid-chat',$paidSku,'AAAA-BBBB-CCCC-DDDD'));
    verifyPackageTest('Pending core update refuses addon before module issuer request',
        $moduleIssuerCalls === $issuerBeforePendingActivation);
    unlink($pendingLicenseUpdate);
    verifyPackageTest('Recovered core transition restores module runtime',
        $paidStore->isRunnable('module','paid-chat','lite',$caps));
    foreach ([
        '.edition-upgrade-pending' => 'interrupted Lite-to-Pro upgrade',
        '.backup-restore-pending' => 'interrupted backup restore',
        '.backup-maintenance' => 'private backup maintenance',
    ] as $pendingFile => $purpose) {
        $pendingPath = $root.'/storage/'.$pendingFile;
        file_put_contents($pendingPath, 'synthetic gated operation');
        try {
            verifyPackageTest('Paid modules stop during '.$purpose,
                !$paidStore->isRunnable('module','paid-chat','lite',$caps));
        } finally {
            unlink($pendingPath);
        }
        verifyPackageTest('Paid modules recover after '.$purpose,
            $paidStore->isRunnable('module','paid-chat','lite',$caps));
    }
    $signedInstalled = file_get_contents($installedState);
    unlink($installedState);
    verifyPackageTest('Missing signed core installation prevents paid add-on runtime',
        !$paidStore->isRunnable('module','paid-chat','lite',$caps));
    file_put_contents($installedState,$signedInstalled);
    verifyPackageTest('Restored signed installation permits paid module runtime',
        $paidStore->isRunnable('module','paid-chat','lite',$caps));
    file_put_contents($licenseCache, \AdultCore\Licensing\LicenseState::encode('AAAA-BBBB-CCCC-DDDD','example.test',str_repeat('a',64),'denied',time(),time()-5,$paidSku));
    verifyPackageTest('Revoked module receipt prevents runtime', !$paidStore->isRunnable('module','paid-chat','lite',$caps));
    $paidStore->changeStatus('module','paid-chat',false,'lite',$caps);
    // An unsigned or invalid module SKU must fail signature-manifest admission.
    $badSku=manifestFixture('bad-sku');$badSku['license_sku']='SOFTWARE-ADULT-CORE-LITE';
    $badZip=$fixtureDir.'/bad-sku.zip';packageFixture($badZip,$badSku,['readme.txt'=>'Invalid entitlement'], $privateKey);
    expectRefusal('Theme/add-on SKU cannot masquerade as a core SKU',fn()=> $verifier->inspect($badZip));
    $fakeTheme=manifestFixture('paid-theme','theme');$fakeTheme['license_sku']=$paidSku;
    $fakeZip=$fixtureDir.'/paid-theme.zip';packageFixture($fakeZip,$fakeTheme,['readme.txt'=>'No paid themes'], $privateKey);
    expectRefusal('Theme cannot include module-only license SKU',fn()=> $verifier->inspect($fakeZip));

    $dependentZip = $fixtureDir . '/dependent-module.zip';
    $dependentManifest=manifestFixture('dependent-module','module',['lite','pro'],['base-module']);
    $dependentManifest['dependency_versions']=[['id'=>'base-module','min'=>'1.0.0','max_exclusive'=>'1.1.0']];
    $incompatibleManifest=$dependentManifest;
    $incompatibleManifest['dependency_versions'][0]['min']='1.1.0';
    $incompatibleManifest['dependency_versions'][0]['max_exclusive']='2.0.0';
    $incompatibleZip=$fixtureDir.'/incompatible-dependent.zip';
    packageFixture($incompatibleZip,$incompatibleManifest,['info.json'=>'{}'],$privateKey);
    expectRefusal('Installed dependency below signed minimum prevents installation',fn()=> $store->install($incompatibleZip,'lite',$caps));
    $invalidRange=$dependentManifest;
    $invalidRange['dependency_versions'][0]['max_exclusive']='1.0.0';
    $invalidRangeZip=$fixtureDir.'/invalid-range.zip';
    packageFixture($invalidRangeZip,$invalidRange,['info.json'=>'{}'],$privateKey);
    expectRefusal('Empty signed dependency range rejected',fn()=> $verifier->inspect($invalidRangeZip));
    packageFixture($dependentZip,$dependentManifest,['info.json'=>'{}'],$privateKey);
    $store->install($dependentZip, 'lite', $caps);
    $store->changeStatus('module', 'dependent-module', true, 'lite', $caps);
    verifyPackageTest('Dependent is runnable when dependency is healthy', $store->isRunnable('module', 'dependent-module', 'lite', $caps));
    verifyPackageTest('Dependent fails closed if base capability disappears', !$store->isRunnable('module', 'dependent-module', 'lite', []));
    $basePayload = $root . '/storage/packages/modules/base-module/payload/readme.txt';
    $originalBaseContents = file_get_contents($basePayload);
    file_put_contents($basePayload, 'tampered dependency');
    verifyPackageTest('Dependent fails closed if signed dependency becomes corrupted', !$store->isRunnable('module', 'dependent-module', 'lite', $caps));
    file_put_contents($basePayload, $originalBaseContents);
    expectRefusal('Cannot disable active dependency', fn () => $store->changeStatus('module', 'base-module', false, 'lite', $caps));
    $store->changeStatus('module', 'dependent-module', false, 'lite', $caps);
    $store->changeStatus('module', 'base-module', false, 'lite', $caps);
    expectRefusal('Dependent activation requires active dependency', fn () => $store->changeStatus('module', 'dependent-module', true, 'lite', $caps));
    verifyPackageTest('Disabling module works', !$store->isRunnable('module', 'base-module', 'lite', $caps));

    // Disabled dependents must be removed before their dependency.
    expectRefusal('Disabled installed dependent blocks incompatible upgrade preview',fn()=> $store->previewUpdate($updateZip,'lite',$caps));
    expectRefusal('Disabled installed dependent blocks incompatible apply',fn()=> $store->applyUpdate($updateZip,'lite',$caps));
    expectRefusal('Disabled dependency still protects installed dependent',fn()=> $store->removePackage('module','base-module','1.0.0'));
    $store->removePackage('module','dependent-module','1.0.0');
    verifyPackageTest('Removed dependent is absent from registry and private active path',
        !is_dir($root.'/storage/packages/modules/dependent-module')
        &&!isset(json_decode(file_get_contents($registryPath),true)['modules']['dependent-module']));
    $store->applyUpdate($updateZip,'lite',$caps);
    $store->changeStatus('module','base-module',true,'lite',$caps);
    $store->install($incompatibleZip,'lite',$caps);
    $store->changeStatus('module','base-module',false,'lite',$caps);
    expectRefusal('Installed dependent prevents rollback below its signed minimum',fn()=> $store->rollbackUpdate('module','base-module','lite',$caps));
    $store->removePackage('module','dependent-module','1.0.0');
    expectRefusal('Cannot remove while prior version is retained',fn()=> $store->removePackage('module','base-module','1.1.0'));
    expectRefusal('Stale retirement denied',fn()=> $store->retirePrevious('module','base-module','1.1.0','0.9.0'));
    $store->retirePrevious('module','base-module','1.1.0','1.0.0');
    verifyPackageTest('Retirement frees previous-version slot but preserves current package',
        !file_exists($rollbackPath)&&$verifier->verifyInstalled($baseDirectory)['version']==='1.1.0');
    $store->changeStatus('module','base-module',true,'lite',$caps);
    expectRefusal('Enabled package cannot be removed',fn()=> $store->removePackage('module','base-module','1.1.0'));
    $store->changeStatus('module','base-module',false,'lite',$caps);
    $removeJournal=['schema'=>'package-removal-v1','type'=>'module','id'=>'base-module','version'=>'1.1.0',
        'publisher'=>'example-author','sha256'=>hash_file('sha256',$baseDirectory.'/package.json'),
        'slot'=>'.removed-'.str_repeat('c',24)];
    file_put_contents($pendingPackage,json_encode($removeJournal)."\n");chmod($pendingPackage,0600);
    $removedPath=$root.'/storage/packages/'.$removeJournal['slot'];
    rename($baseDirectory,$removedPath);
    $removal=$store->recoverInterruptedUpdate('lite',$caps);
    verifyPackageTest('Interrupted removal recovered with signed bytes retained',
        $removal['operation']==='remove'&&!file_exists($pendingPackage)&&!file_exists($baseDirectory)
        &&$verifier->verifyInstalled($removedPath)['version']==='1.1.0'
        &&!isset(json_decode(file_get_contents($registryPath),true)['modules']['base-module']));
    $store->install($baseZip,'lite',$caps);
    verifyPackageTest('Removed identifier can be installed again as disabled',!$store->isRunnable('module','base-module','lite',$caps));

    $themeZip = $fixtureDir . '/midnight-theme.zip';
    $themeManifest=manifestFixture('midnight-theme', 'theme');
    $themeManifest['theme_catalog']=[
        'description'=>'A complete publisher-signed theme catalog description.',
        'access'=>'premium','desktop_layout'=>'editorial-split','mobile_layout'=>'stacked-editorial',
        'palette'=>['#080A10','#161B28','#E2C18B','#F7F1E7'],
        'features'=>['Editorial split hero','Champagne call to action'],
    ];
    packageFixture($themeZip, $themeManifest, ['assets/theme.css' => '.theme{color:white}'], $privateKey);
    $store->install($themeZip, 'lite', $caps);
    $listedTheme=array_values(array_filter($store->listPackages('lite',$caps),
        static fn(array $package):bool=>$package['id']==='midnight-theme'));
    verifyPackageTest('Signed theme metadata survives verification into installed catalog',
        count($listedTheme)===1&&($listedTheme[0]['theme_catalog']['desktop_layout']??null)==='editorial-split'
        &&($listedTheme[0]['theme_catalog']['access']??null)==='premium');

    $foreignReservedManifest=manifestFixture('neon-nights','theme');
    $foreignReservedManifest['publisher']='other-trusted-studio';
    $foreignReservedZip=$fixtureDir.'/foreign-reserved-theme.zip';
    packageFixture($foreignReservedZip,$foreignReservedManifest,
        ['assets/theme.css'=>'.foreign-reserved{color:#fff}'],$foreignPrivateKey);
    expectRefusal('Correctly signed trusted foreign publisher cannot occupy a reserved Professional Theme ID',
        fn()=> $store->install($foreignReservedZip,'lite',$caps));
    verifyPackageTest('Reserved publisher refusal happens before package or registry mutation',
        !is_dir($root.'/storage/packages/themes/neon-nights')
        &&!isset(json_decode((string)file_get_contents($root.'/storage/packages/registry.json'),true)['themes']['neon-nights']));

    $foreignIndependentManifest=$foreignReservedManifest;
    $foreignIndependentManifest['id']='independent-studio-theme';
    $foreignIndependentManifest['name']='Independent Studio Theme';
    $foreignIndependentZip=$fixtureDir.'/foreign-independent-theme.zip';
    packageFixture($foreignIndependentZip,$foreignIndependentManifest,
        ['assets/theme.css'=>'.independent-theme{color:#fff}'],$foreignPrivateKey);
    $store->install($foreignIndependentZip,'lite',$caps);
    $store->changeStatus('theme','independent-studio-theme',true,'lite',$caps);
    verifyPackageTest('Unknown theme IDs remain available to independently trusted publishers',
        $store->isRunnable('theme','independent-studio-theme','lite',$caps));
    $store->changeStatus('theme','independent-studio-theme',false,'lite',$caps);
    $store->removePackage('theme','independent-studio-theme','1.0.0');

    // Simulate an installation created before catalog ownership was enforced.
    // Quarantine must not delete it or prevent its explicit removal.
    $legacyPackage=$verifier->inspect($foreignReservedZip);
    verifyPackageTest('Generic signature verifier remains publisher-agnostic for reserved IDs',
        ($legacyPackage['manifest']['publisher']??null)==='other-trusted-studio');
    $legacyPath=$root.'/storage/packages/themes/neon-nights';
    writeInspectedFixture($legacyPath,$legacyPackage);
    $registryPath=$root.'/storage/packages/registry.json';
    $legacyRegistry=json_decode((string)file_get_contents($registryPath),true,16,JSON_THROW_ON_ERROR);
    $legacyRegistry['themes']['neon-nights']=[
        'version'=>'1.0.0','publisher'=>'other-trusted-studio','enabled'=>true,
        'installed_at'=>'2026-12-05T00:00:00Z',
    ];
    $legacyRegistry['selected_theme']='neon-nights';
    file_put_contents($registryPath,json_encode($legacyRegistry,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n");
    $legacyListed=array_values(array_filter($store->listPackages('lite',$caps),
        static fn(array $package):bool=>$package['id']==='neon-nights'));
    verifyPackageTest('Legacy reserved-ID publisher mismatch is listed with a specific blocker',
        count($legacyListed)===1&&in_array(
            'Professional Theme identifier neon-nights is reserved for publisher adult-core-studio.',
            $legacyListed[0]['blocked'],true,
        ));
    verifyPackageTest('Legacy publisher mismatch is quarantined from runtime and every verified preview generation',
        !$store->isRunnable('theme','neon-nights','lite',$caps)
        &&!$store->isPreviewableTheme('neon-nights','lite',$caps)
        &&$store->runnableThemeGeneration('neon-nights','lite',$caps)===null
        &&$store->previewableThemeGeneration('neon-nights','lite',$caps)===null);
    expectRefusal('Legacy reserved-ID publisher mismatch cannot be re-enabled',
        fn()=> $store->changeStatus('theme','neon-nights',true,'lite',$caps));
    $store->changeStatus('theme','neon-nights',false,'lite',$caps);
    $foreignUpdateManifest=$foreignReservedManifest;$foreignUpdateManifest['version']='1.1.0';
    $foreignUpdateZip=$fixtureDir.'/foreign-reserved-update.zip';
    packageFixture($foreignUpdateZip,$foreignUpdateManifest,
        ['assets/theme.css'=>'.foreign-reserved{color:#eee}'],$foreignPrivateKey);
    expectRefusal('Legacy reserved-ID publisher mismatch cannot update under the foreign publisher',
        fn()=> $store->previewUpdate($foreignUpdateZip,'lite',$caps));
    $legacyPrevious=$root.'/storage/packages/.previous-themes-neon-nights';
    rename($legacyPath,$legacyPrevious);
    $legacyOldManifest=$foreignReservedManifest;$legacyOldManifest['version']='0.9.0';
    $legacyOldZip=$fixtureDir.'/foreign-reserved-previous.zip';
    packageFixture($legacyOldZip,$legacyOldManifest,
        ['assets/theme.css'=>'.foreign-reserved{color:#ddd}'],$foreignPrivateKey);
    $legacyOld=$verifier->inspect($legacyOldZip);
    writeInspectedFixture($legacyPath,$legacyPackage);
    wipeFixture($legacyPrevious);
    writeInspectedFixture($legacyPrevious,$legacyOld);
    expectRefusal('Legacy reserved-ID publisher mismatch cannot roll back under the foreign publisher',
        fn()=> $store->rollbackUpdate('theme','neon-nights','lite',$caps,'1.0.0','0.9.0'));
    $store->retirePrevious('theme','neon-nights','1.0.0','0.9.0');
    $legacyUpdate=$verifier->inspect($foreignUpdateZip);
    $legacyStaging=$root.'/storage/packages/.staging-aaaaaaaaaaaaaaaaaaaaaaaa';
    writeInspectedFixture($legacyStaging,$legacyUpdate);
    $legacyRecoveryJournal=[
        'schema'=>'package-transition-v2','operation'=>'apply','type'=>'theme','id'=>'neon-nights',
        'from'=>'1.0.0','to'=>'1.1.0','slot'=>basename($legacyStaging),
        'from_sha256'=>hash_file('sha256',$legacyPath.'/package.json'),
        'to_sha256'=>hash_file('sha256',$legacyStaging.'/package.json'),
    ];
    file_put_contents($pendingPackage,json_encode($legacyRecoveryJournal,JSON_THROW_ON_ERROR)."\n");
    chmod($pendingPackage,0600);
    $legacyRecovery=$store->recoverInterruptedUpdate('lite',$caps);
    verifyPackageTest('Legacy reserved-ID publisher mismatch remains recoverable but quarantined',
        $legacyRecovery['operation']==='apply'&&$legacyRecovery['version']==='1.1.0'
        &&!$store->isRunnable('theme','neon-nights','lite',$caps)
        &&!$store->isPreviewableTheme('neon-nights','lite',$caps)
        &&$store->previewableThemeGeneration('neon-nights','lite',$caps)===null);
    $store->retirePrevious('theme','neon-nights','1.1.0','1.0.0');
    $store->removePackage('theme','neon-nights','1.1.0');
    $removedRegistry=json_decode((string)file_get_contents($registryPath),true,16,JSON_THROW_ON_ERROR);
    verifyPackageTest('Legacy reserved-ID mismatch remains disableable, recoverable, archivable and removable without migration',
        !isset($removedRegistry['themes']['neon-nights'])&&!is_dir($legacyPath));

    $blueprintManifest=json_decode((string)file_get_contents(dirname(__DIR__).'/themes/midnight-luxury/manifest.json'),true,16,JSON_THROW_ON_ERROR);
    $blueprintZip=$fixtureDir.'/midnight-luxury-blueprint.zip';
    $blueprintPayload=[];
    $blueprintPayloadRoot=dirname(__DIR__).'/themes/midnight-luxury/payload';
    $blueprintPrefix=str_replace('\\','/',(string)realpath($blueprintPayloadRoot)).'/';
    $blueprintIterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($blueprintPayloadRoot,FilesystemIterator::SKIP_DOTS));
    foreach($blueprintIterator as $file){
        if(!$file->isFile()||$file->isLink())throw new RuntimeException('Unsafe source theme fixture path.');
        $real=str_replace('\\','/',(string)$file->getRealPath());
        $blueprintPayload[substr($real,strlen($blueprintPrefix))]=(string)file_get_contents($file->getPathname());
    }
    $blueprintBytes=$blueprintPayload['theme.json'];
    $sourceBackground=$blueprintPayload['assets/backgrounds/hero-environment-v2.webp'];
    $sourceDemoCutout=$blueprintPayload['assets/demo-creator-cutout.png'];
    packageFixture($blueprintZip,$blueprintManifest,$blueprintPayload,$privateKey);
    $store->install($blueprintZip,'lite',$caps);
    verifyPackageTest('Explicit signed theme blueprint passes archive and installed-generation verification',
        $verifier->inspect($blueprintZip)['manifest']['theme_blueprint']['schema']==='theme-blueprint-v2'
        &&$verifier->verifyInstalled($root.'/storage/packages/themes/midnight-luxury')['id']==='midnight-luxury'
        &&$store->isPreviewableTheme('midnight-luxury','lite',$caps));
    $sourceThemeAssets=new ThemeAssets($root);
    $verifiedPreview=ThemeVerifiedGeneration::preview($root,'midnight-luxury','lite',$caps);
    verifyPackageTest('Renderer capability is issued only from a freshly verified installed generation',
        $verifiedPreview!==null
        &&$verifiedPreview->themeId()==='midnight-luxury'
        &&hash_equals($verifiedPreview->generationId(),hash('sha256',
            (string)file_get_contents($root.'/storage/packages/themes/midnight-luxury/package.json')."\0"
            .(string)file_get_contents($root.'/storage/packages/themes/midnight-luxury/package.sig'))));
    $sourceBackgroundPreview=$sourceThemeAssets->previewAsset('midnight-luxury','hero_background','lite',$caps);
    $sourceDemoPreview=$sourceThemeAssets->previewAsset('midnight-luxury','demo-hero_cutout_primary','lite',$caps);
    verifyPackageTest('Packaged source theme previews environment and fixed demo keys separately',
        is_array($sourceBackgroundPreview)&&$sourceBackgroundPreview['bytes']===$sourceBackground
        &&is_array($sourceDemoPreview)&&$sourceDemoPreview['bytes']===$sourceDemoCutout
        &&$sourceThemeAssets->previewAsset('midnight-luxury','hero_cutout_primary','lite',$caps)===null);
    $store->changeStatus('theme','midnight-luxury',true,'lite',$caps);
    verifyPackageTest('Active renderer capability re-verifies selected enabled generation',
        ThemeVerifiedGeneration::active($root,'lite',$caps)?->generationId()===$verifiedPreview->generationId());
    $sourceActiveBackground=$sourceThemeAssets->asset('hero_background','lite',$caps);
    verifyPackageTest('Active source theme serves environment but never its demo creator cutout',
        is_array($sourceActiveBackground)&&$sourceActiveBackground['bytes']===$sourceBackground
        &&$sourceThemeAssets->asset('demo-hero_cutout_primary','lite',$caps)===null
        &&$sourceThemeAssets->asset('hero_cutout_primary','lite',$caps)===null);
    $store->changeStatus('theme','midnight-luxury',false,'lite',$caps);
    $assetManifest=$blueprintManifest;
    $assetManifest['id']='signed-art-theme';
    $assetManifest['publisher']='example-author';
    $assetManifest['theme_blueprint']['asset_mode']='packaged';
    $assetManifest['required_capabilities']=['fileinfo','image_normalization'];
    unset($assetManifest['theme_catalog']['previews']);
    unset($assetManifest['asset_provenance']);
    $assetBlueprint=json_decode($blueprintBytes,true,32,JSON_THROW_ON_ERROR);
    $opaquePng=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==',true);
    $alphaPng=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DAAAAEAQEARwbK3gAAAABJRU5ErkJggg==',true);
    if(!is_string($opaquePng)||!is_string($alphaPng))throw new RuntimeException('Image fixture decode failed.');
    $assetContents=['assets/theme.css'=>'.theme{color:white}'];
    foreach($assetBlueprint['slots'] as &$slot){
        if(($slot['type']??null)==='background'&&array_key_exists('assets',$slot)){
            $slot['assets']=['assets/'.$slot['role'].'.png'];
            $assetContents[$slot['assets'][0]]=$opaquePng;
        }elseif(($slot['type']??null)==='background'){
            $slot['asset']='assets/'.$slot['role'].'.png';
            $assetContents[$slot['asset']]=$opaquePng;
        }elseif($slot['role']==='hero_cutout_primary'){
            $slot['asset']='assets/hero_cutout_primary.png';
            $assetContents[$slot['asset']]=$alphaPng;
        }else{
            $slot['asset']=null;
        }
    }
    unset($slot);
    $optionalArtwork=$assetBlueprint['slots'][4];
    $optionalArtwork['id']=$optionalArtwork['role']='section_transitions';
    $optionalArtwork['assets']=['assets/section-transition.png'];
    $assetBlueprint['slots'][]=$optionalArtwork;
    $assetBlueprint['pages'][0]['slots'][]='section_transitions';
    $assetContents['assets/section-transition.png']=$alphaPng;
    $assetContents['theme.json']=json_encode($assetBlueprint,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $assetZip=$fixtureDir.'/signed-art-theme.zip';
    packageFixture($assetZip,$assetManifest,$assetContents,$privateKey);
    $store->install($assetZip,'lite',$caps);
    $assetThemes=new ThemeAssets($root);
    $previewArtwork=$assetThemes->previewAsset('signed-art-theme','hero_cutout_primary','lite',$caps);
    verifyPackageTest('Disabled signed theme exposes only a fixed logical preview artwork key',
        is_array($previewArtwork)&&$previewArtwork['bytes']===$alphaPng&&$previewArtwork['mime']==='image/png'
        &&($assetThemes->previewAsset('signed-art-theme','section_transitions-1','lite',$caps)['bytes']??null)===$alphaPng
        &&$assetThemes->previewAsset('signed-art-theme','../package.json','lite',$caps)===null
        &&$assetThemes->previewAsset('signed-art-theme','assets_hero_cutout_primary_png','lite',$caps)===null);
    $store->changeStatus('theme','signed-art-theme',true,'lite',$caps);
    $activeArtwork=$assetThemes->asset('hero_background','lite',$caps);
    verifyPackageTest('Active signed theme resolves verified artwork bytes by logical key',
        is_array($activeArtwork)&&$activeArtwork['bytes']===$opaquePng);
    $assetPath=$root.'/storage/packages/themes/signed-art-theme/payload/assets/hero_cutout_primary.png';
    file_put_contents($assetPath,$opaquePng);
    verifyPackageTest('Runtime artwork recheck refuses hash-tampered installed bytes',
        $assetThemes->asset('hero_cutout_primary','lite',$caps)===null
        &&$assetThemes->previewAsset('signed-art-theme','hero_cutout_primary','lite',$caps)===null);
    file_put_contents($assetPath,$alphaPng);
    $store->changeStatus('theme','signed-art-theme',false,'lite',$caps);
    $tamperedInstalledBlueprint=json_decode($blueprintBytes,true,32,JSON_THROW_ON_ERROR);
    $tamperedInstalledBlueprint['slots'][1]['responsive']['mobile']['scale']=301;
    file_put_contents($root.'/storage/packages/themes/midnight-luxury/payload/theme.json',
        json_encode($tamperedInstalledBlueprint,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    verifyPackageTest('Runtime package recheck refuses a changed signed blueprint generation',
        !$store->isPreviewableTheme('midnight-luxury','lite',$caps));
    $undeclaredBlueprintManifest=manifestFixture('undeclared-blueprint-theme','theme');
    $undeclaredBlueprintZip=$fixtureDir.'/undeclared-blueprint-theme.zip';
    packageFixture($undeclaredBlueprintZip,$undeclaredBlueprintManifest,[
        'assets/theme.css'=>'.theme{color:white}','theme.json'=>$blueprintBytes,
    ],$privateKey);
    expectRefusal('Theme blueprint bytes without an explicit signed opt-in are rejected',
        fn()=> $verifier->inspect($undeclaredBlueprintZip));
    $missingBlueprintManifest=$themeManifest;
    $missingBlueprintManifest['id']='missing-blueprint-theme';
    $missingBlueprintManifest['theme_blueprint']=[
        'schema'=>'theme-blueprint-v1','path'=>'theme.json','asset_mode'=>'packaged',
    ];
    $missingBlueprintManifest['required_capabilities']=['fileinfo','image_normalization'];
    $missingBlueprintZip=$fixtureDir.'/missing-blueprint-theme.zip';
    packageFixture($missingBlueprintZip,$missingBlueprintManifest,['assets/theme.css'=>'.theme{color:white}'],$privateKey);
    expectRefusal('Signed blueprint declaration without theme.json is rejected before install',
        fn()=> $verifier->inspect($missingBlueprintZip));
    $invalidBlueprint=json_decode($blueprintBytes,true,32,JSON_THROW_ON_ERROR);
    $invalidBlueprint['slots'][1]['responsive']['mobile']['scale']=301;
    $invalidBlueprintZip=$fixtureDir.'/invalid-signed-blueprint.zip';
    $invalidBlueprintPayload=$blueprintPayload;
    $invalidBlueprintPayload['theme.json']=json_encode($invalidBlueprint,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    packageFixture($invalidBlueprintZip,$blueprintManifest,$invalidBlueprintPayload,$privateKey);
    expectRefusal('Authentically signed but structurally invalid blueprint is rejected by package admission',
        fn()=> $verifier->inspect($invalidBlueprintZip));
    $reorderedThemeManifest=$themeManifest;
    $reorderedThemeManifest['id']='reordered-theme-metadata';
    $reorderedThemeManifest['theme_catalog']=[
        'features'=>['Editorial split hero','Champagne call to action'],
        'palette'=>['#080A10','#161B28','#E2C18B','#F7F1E7'],
        'mobile_layout'=>'stacked-editorial','desktop_layout'=>'editorial-split',
        'access'=>'premium','description'=>'A complete publisher-signed theme catalog description.',
    ];
    $reorderedThemeZip=$fixtureDir.'/reordered-theme-metadata.zip';
    packageFixture($reorderedThemeZip,$reorderedThemeManifest,
        ['assets/theme.css'=>'.theme{color:white}'],$privateKey);
    verifyPackageTest('Signed theme metadata accepts semantically identical reordered JSON fields',
        $verifier->inspect($reorderedThemeZip)['manifest']['id']==='reordered-theme-metadata');
    $badThemeManifest=$themeManifest;
    $badThemeManifest['id']='bad-theme-metadata';
    $badThemeManifest['theme_catalog']['remote_image']='https://example.test/unlicensed.jpg';
    $badThemeZip=$fixtureDir.'/bad-theme-metadata.zip';
    packageFixture($badThemeZip,$badThemeManifest,['assets/theme.css'=>'.theme{color:red}'],$privateKey);
    expectRefusal('Signed theme catalog refuses unknown remote-image metadata',
        fn()=> $verifier->inspect($badThemeZip));
    $remoteCssManifest=manifestFixture('remote-css-theme','theme');
    $remoteCssZip=$fixtureDir.'/remote-css-theme.zip';
    packageFixture($remoteCssZip,$remoteCssManifest,
        ['assets/theme.css'=>'.hero{background:url(https://tracker.test/pixel)}'],$privateKey);
    expectRefusal('Signed theme CSS cannot load remote images or trackers',
        fn()=> $verifier->inspect($remoteCssZip));
    $themeAssets = new ThemeAssets($root);
    verifyPackageTest('Disabled signed theme is privately previewable',
        $store->isPreviewableTheme('midnight-theme', 'lite', $caps)
        && $themeAssets->previewCss('midnight-theme', 'lite', $caps) === '.theme{color:white}'
        && $themeAssets->previewAsset('midnight-theme', 'hero_background', 'lite', $caps) === null);
    verifyPackageTest('Preview does not activate a disabled signed theme',
        $themeAssets->css('lite', $caps) === null);
    $store->changeStatus('theme', 'midnight-theme', true, 'lite', $caps);
    verifyPackageTest('Theme selection state works', $store->isRunnable('theme', 'midnight-theme', 'lite', $caps));
    $theme2 = $fixtureDir . '/sunset-theme.zip';
    packageFixture($theme2, manifestFixture('sunset-theme', 'theme'), ['assets/theme.css' => '.theme{color:orange}'], $privateKey);
    $store->install($theme2, 'lite', $caps);
    verifyPackageTest('Second disabled theme previews without changing live selection',
        $themeAssets->previewCss('sunset-theme', 'lite', $caps) === '.theme{color:orange}'
        && $themeAssets->css('lite', $caps) === '.theme{color:white}');
    $store->changeStatus('theme', 'sunset-theme', true, 'lite', $caps);
    verifyPackageTest('Selecting next theme disables previous one', !$store->isRunnable('theme', 'midnight-theme', 'lite', $caps));
    verifyPackageTest('New theme selected', $store->isRunnable('theme', 'sunset-theme', 'lite', $caps));

    $unsignedExtra = $fixtureDir . '/extra.zip';
    packageFixture($unsignedExtra, manifestFixture('unsigned-extra'), ['readme.txt' => 'ok'], $privateKey, ['payload/evil.css' => 'bad']);
    expectRefusal('Unsigned archive files rejected', fn () => $verifier->inspect($unsignedExtra));

    $badSig = $fixtureDir . '/bad-signature.zip';
    packageFixture($badSig, manifestFixture('bad-signature'), ['readme.txt' => 'ok'], $privateKey);
    $zip = new PharData($badSig, 0, null, Phar::ZIP);
    $zip['package.sig'] = base64_encode(random_bytes(256));
    unset($zip);
    expectRefusal('Invalid signature rejected', fn () => $verifier->inspect($badSig));

    $badPath = manifestFixture('unsafe-path');
    $badPath['files'] = [['path' => '../config.php', 'sha256' => hash('sha256', 'bad')]];
    $raw = json_encode($badPath, JSON_THROW_ON_ERROR);
    openssl_sign($raw, $sig, $privateKey, OPENSSL_ALGO_SHA256);
    expectRefusal('Traversal even if signed rejected', fn () => $verifier->verifyManifest($raw, base64_encode($sig)));

    $badPhp = manifestFixture('code-drop');
    $badPhp['files'] = [['path' => 'auto-run.php', 'sha256' => hash('sha256', '<?php echo 1;')]];
    $raw = json_encode($badPhp, JSON_THROW_ON_ERROR);
    openssl_sign($raw, $sig, $privateKey, OPENSSL_ALGO_SHA256);
    expectRefusal('Executable PHP payload rejected', fn () => $verifier->verifyManifest($raw, base64_encode($sig)));

    // Tamper with the installed payload after activation: even registry-enabled
    // modules must never be trusted without integrity and compatibility checks.
    file_put_contents($root . '/storage/packages/themes/sunset-theme/payload/assets/theme.css', 'evil');
    verifyPackageTest('Tampered enabled theme no longer runnable', !$store->isRunnable('theme', 'sunset-theme', 'lite', $caps));
    verifyPackageTest('Tampered theme is never privately previewable',
        !$store->isPreviewableTheme('sunset-theme', 'lite', $caps)
        && $themeAssets->previewCss('sunset-theme', 'lite', $caps) === null);
    file_put_contents($root . '/storage/packages/themes/sunset-theme/payload/extra.txt', 'unsigned');
    expectRefusal('Unexpected installed files are rejected', fn () => $verifier->verifyInstalled($root . '/storage/packages/themes/sunset-theme'));

    $listed = $store->listPackages('lite', $caps);
    $bad = array_values(array_filter($listed, fn (array $p) => $p['id'] === 'sunset-theme'));
    verifyPackageTest('Tampered package displayed as blocked', count($bad) === 1 && count($bad[0]['blocked']) >= 1);
    unlink($keyPath);
    verifyPackageTest('Revoked trust disables active modules', !$store->isRunnable('theme', 'midnight-theme', 'lite', $caps));
    expectRefusal('Unknown publisher cannot install', fn () => $verifier->inspect($themeZip));
} finally {
    wipeFixture($root);
}
if ($failed !== []) {
    fwrite(STDERR, "FAILED package tests:\n- " . implode("\n- ", $failed) . "\n");
    exit(1);
}
echo "Passed {$passed} signed-package lifecycle tests.\n";
