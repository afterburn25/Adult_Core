<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\SourceArchive;
use AdultCore\Release\SourceStage;
use AdultCore\Release\SourceUpdatePreflight;
use AdultCore\Release\SourceRollbackReadiness;
use AdultCore\Release\SourceTransitionRehearsal;
use AdultCore\Release\RuntimeSourceStage;
use AdultCore\Release\RuntimeSourceStageVerifier;

if (!class_exists(ZipArchive::class)) {
    throw new RuntimeException('Signed transition preflight tests require PHP ext-zip.');
}
$checks=0;
$check=static function(bool $condition,string $label) use (&$checks):void{
    if (!$condition) throw new RuntimeException('Signed transition preflight: '.$label);
    ++$checks;
};
$reject=static function(callable $fn,string $label) use ($check):void{
    try { $fn(); } catch(RuntimeException) { $check(true,$label); return; }
    $check(false,$label);
};
$remove=static function(string $path) use (&$remove):void {
    if (is_file($path)||is_link($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach(scandir($path)?:[] as $entry) {
        if ($entry!=='.' && $entry!=='..') $remove($path.'/'.$entry);
    }
    rmdir($path);
};
$root=dirname(__DIR__);
$tmp=sys_get_temp_dir().'/ac-transition-'.bin2hex(random_bytes(8));
if (!mkdir($tmp,0700)) throw new RuntimeException('Could not create disposable test directory.');
try {
    $candidate=$tmp.'/next.zip';
    exec(escapeshellarg(PHP_BINARY).' '
        .escapeshellarg($root.'/scripts/build-release.php').' '
        .escapeshellarg($candidate).' 2>&1',$buildLog,$built);
    $check($built===0 && is_file($candidate),'Build a real unified Lite/Pro ZIP');

    // Fixture adds one safe new source asset to simulate an actual change.
    $zip=new ZipArchive();
    if ($zip->open($candidate)!==true) throw new RuntimeException('Candidate ZIP unreadable.');
    $zip->addFromString('public/assets/preflight-new.css','/* disposable new source */');
    $zip->setExternalAttributesName('public/assets/preflight-new.css',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->close();

    $baseline=$tmp.'/previous.zip';
    if (!copy($candidate,$baseline)) throw new RuntimeException('Baseline fixture copy failed.');
    $zip=new ZipArchive();
    if ($zip->open($baseline)!==true) throw new RuntimeException('Baseline ZIP unreadable.');
    $zip->deleteName('public/assets/preflight-new.css');
    $zip->deleteName('scripts/check-creator-video-worker-alert.php');
    $zip->deleteName('scripts/deploy-creator-video-systemd.sh');
    $zip->deleteName('scripts/check-backup-s3.php');
    $zip->addFromString('VERSION',"0.8.11-old-dev\n");
    $zip->setExternalAttributesName('VERSION',ZipArchive::OPSYS_UNIX,0100644<<16);
    $auto=$zip->getFromName('src/Support/Autoload.php');
    if (!is_string($auto)) throw new RuntimeException('Baseline autoload source missing.');
    $zip->addFromString('src/Support/Autoload.php',$auto."\n// disposable older source\n");
    $zip->setExternalAttributesName('src/Support/Autoload.php',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->close();

    $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
    if ($key===false) throw new RuntimeException('Cannot create disposable signing key.');
    $trusted=openssl_pkey_get_details($key)['key'];
    $oldJson=SourceArchive::manifestJson($baseline);
    $newJson=SourceArchive::manifestJson($candidate);
    openssl_sign($oldJson,$oldSigBytes,$key,OPENSSL_ALGO_SHA256);
    openssl_sign($newJson,$newSigBytes,$key,OPENSSL_ALGO_SHA256);
    $oldSig=base64_encode($oldSigBytes);
    $newSig=base64_encode($newSigBytes);
    $previous=SourceArchive::verifiedInventory($baseline,$oldJson,$oldSig,$trusted);
    $check($previous['version']==='0.8.11-old-dev','Old package is separately signed');
    $check(!SourceUpdatePreflight::runtimePath('install/index.php')
        && !SourceUpdatePreflight::runtimePath('themes/default/theme.json')
        && !SourceUpdatePreflight::runtimePath('config/license.php')
        && !SourceUpdatePreflight::runtimePath('storage/license-cache.json')
        && !SourceUpdatePreflight::runtimePath('scripts/build-release.php')
        && !SourceUpdatePreflight::runtimePath('scripts/sign-source-release.php')
        && !SourceUpdatePreflight::runtimePath('examples/nginx/adult-core.conf')
        && SourceUpdatePreflight::runtimePath('src/Auth/AdminSession.php')
        && SourceUpdatePreflight::runtimePath('public/index.php')
        && SourceUpdatePreflight::runtimePath('scripts/process-creator-video.php')
        && SourceUpdatePreflight::runtimePath('scripts/deploy-creator-video-systemd.sh')
        && SourceUpdatePreflight::runtimePath('scripts/check-backup-s3.php')
        && SourceUpdatePreflight::runtimePath('examples/pro-worker/adult-core-creator-video.timer'),
        'Only exact installed operator commands join core runtime paths');

    // Reconstruct a complete installed OLD runtime solely from the signed old ZIP.
    // Do not copy installer/, test files, themes, module data or customer settings.
    $installed=$tmp.'/installed';
    mkdir($installed,0700);
    $zip=new ZipArchive();
    if ($zip->open($baseline,ZipArchive::RDONLY)!==true) throw new RuntimeException('Old ZIP missing.');
    foreach ($previous['files'] as $entry) {
        if (!SourceUpdatePreflight::runtimePath($entry['path'])) continue;
        $path=$installed.'/'.$entry['path'];
        $folder=dirname($path);
        if (!is_dir($folder)) mkdir($folder,0700,true);
        $bytes=$zip->getFromName($entry['path']);
        if (!is_string($bytes) || file_put_contents($path,$bytes)===false) {
            throw new RuntimeException('Cannot reconstruct signed prior source.');
        }
    }
    $zip->close();
    $check(!file_exists($installed.'/install/index.php'),
        'Production-style installed fixture has removed the web installer');
    mkdir($installed.'/storage',0700);
    file_put_contents($installed.'/storage/private-customer-record','do not touch');
    file_put_contents($installed.'/config/license.php','customer-license-should-remain');
    $customerBefore=file_get_contents($installed.'/config/license.php');
    $oldVersion=file_get_contents($installed.'/VERSION');

    $stage=$tmp.'/private-stage';
    SourceStage::prepare($installed,$candidate,$newJson,$newSig,$trusted,$stage);
    $inspect=static fn()=>SourceUpdatePreflight::inspect(
        $installed,$stage,$baseline,$oldJson,$oldSig,
        $candidate,$newJson,$newSig,$trusted
    );
    $previousStage=$tmp.'/private-previous-source';
    SourceStage::prepare($installed,$baseline,$oldJson,$oldSig,$trusted,$previousStage);
    $rollbackCheck=static fn()=>SourceRollbackReadiness::inspect(
        $installed,$previousStage,$stage,$baseline,$oldJson,$oldSig,
        $candidate,$newJson,$newSig,$trusted
    );
    $report=$inspect();
    $check($report['source_integrity_verified']===true
        && $report['candidate_stage_verified']===true
        && $report['read_only']===true
        && $report['ready_for_activation']===false
        && $report['rollback_implemented']===false,
        'Complete source verification still refuses live activation claims');
    $check($report['installed_version']==='0.8.11-old-dev'
        && $report['candidate_version']===trim((string)file_get_contents($root.'/VERSION')),
        'Preflight binds old and candidate signed versions');
    $check(in_array('public/assets/preflight-new.css',$report['would_add'],true)
        && in_array('src/Support/Autoload.php',$report['would_replace'],true)
        && in_array('VERSION',$report['would_replace'],true)
        && $report['unchanged_count']>50,
        'Signed diff correctly finds new, changed and unchanged runtime files');
    $check($report['installer_excluded']===true
        && $report['archive_entries_excluded']>0
        && !in_array('install/index.php',$report['would_add'],true)
        && !in_array('config/license.php',$report['would_add'],true),
        'Neither web installer nor private user config may be resurrected');
    $check($report['licensing_checked']===false
        && $report['migration_compatibility_checked']===false
        && $report['installed_database_migrations_checked']===false,
        'Missing external license, live SQL ledger and migration acceptance remain explicit');
    $check($report['signed_database_contract_checked']===true
        && $report['declared_database_contract_changed']===false
        && $report['new_declared_migration_ids'] === []
        && $report['signed_migration_registry_checked']===true
        && $report['baseline_migration_registry_checked']===true
        && $report['candidate_migration_implementations']===[]
        && $report['candidate_migration_methods_verified']===true
        && $report['candidate_migration_rollback_declared']===true
        && $report['migration_execution_ready']===false
        && $report['database_sensitive_source_changes'] === []
        && $report['manual_database_review_required']===true,
        'Signed DB declaration is unchanged but changed autoloader PHP still requires DB review');

    $plan=$report['transition_plan'];
    $ops=$plan['operations'];
    $byPath=array_column($ops,null,'path');
    $check($plan['schema']==='adult-core-source-transition-plan-v3'
        &&$plan['execution_authorized']===false
        &&$plan['baseline_manifest_sha256']===hash('sha256',$oldJson)
        &&$plan['candidate_manifest_sha256']===hash('sha256',$newJson),
        'Plan binds both independently signed manifests and grants no execution');
    $oldHashes=array_column($previous['files'],'sha256','path');
    $newHashes=array_column(SourceArchive::verifiedInventory($candidate,$newJson,$newSig,$trusted)['files'],'sha256','path');
    $check(count($ops)===count($report['would_add'])+count($report['would_replace'])
            +count($report['would_remove'])+count($report['would_create_directories'])
            +count($report['would_remove_directories'])
        &&$byPath['public/assets/preflight-new.css']['operation']==='add'
        &&$byPath['public/assets/preflight-new.css']['before_sha256']===null
        &&$byPath['public/assets/preflight-new.css']['after_sha256']===$newHashes['public/assets/preflight-new.css']
        &&$byPath['public/assets/preflight-new.css']['inverse']==='remove_added_file',
        'Plan records exact signed addition and inverse');
    $check($byPath['scripts/check-creator-video-worker-alert.php']['operation']==='add'
        &&$byPath['scripts/check-creator-video-worker-alert.php']['before_sha256']===null
        &&$byPath['scripts/check-creator-video-worker-alert.php']['after_sha256']
            ===$newHashes['scripts/check-creator-video-worker-alert.php']
        &&$byPath['scripts/deploy-creator-video-systemd.sh']['operation']==='add'
        &&$byPath['scripts/deploy-creator-video-systemd.sh']['before_sha256']===null
        &&$byPath['scripts/deploy-creator-video-systemd.sh']['after_sha256']
            ===$newHashes['scripts/deploy-creator-video-systemd.sh']
        &&$byPath['scripts/check-backup-s3.php']['operation']==='add'
        &&$byPath['scripts/check-backup-s3.php']['before_sha256']===null
        &&$byPath['scripts/check-backup-s3.php']['after_sha256']
            ===$newHashes['scripts/check-backup-s3.php'],
        'Plan can add the exact signed beta.2 worker and remote-monitor commands to an older baseline');
    $check($byPath['src/Support/Autoload.php']['before_sha256']===$oldHashes['src/Support/Autoload.php']
        &&$byPath['src/Support/Autoload.php']['after_sha256']===$newHashes['src/Support/Autoload.php']
        &&$byPath['src/Support/Autoload.php']['inverse']==='restore_baseline_file',
        'Plan records baseline and candidate digests for replacement');
    $check($ops[count($ops)-1]['path']==='VERSION'
        &&$plan['rollback_order']===array_reverse(array_column($ops,'path')),
        'Version marker last in forward plan, inverse order explicit');
    $check($report['transition_plan_sha256']===hash('sha256',json_encode($plan,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))
        &&$inspect()['transition_plan_sha256']===$report['transition_plan_sha256']
        &&$rollbackCheck()['transition_plan_sha256']===$report['transition_plan_sha256'],
        'Repeated preflight and verified rollback stage bind the same deterministic source plan');
    $check(!isset($byPath['config/license.php']) && !isset($byPath['install/index.php'])
        &&!str_contains(json_encode($plan),'customer-license-should-remain'),
        'Plan excludes customer secrets and removed installer');

    // Observe each exact signed operation prefix on the disposable installed
    // fixture, then reverse it. No actual customer or production writes.
    $interruption=static fn()=>SourceUpdatePreflight::inspectInterrupted(
        $installed,$stage,$baseline,$oldJson,$oldSig,$candidate,$newJson,$newSig,$trusted
    );
    $check($interruption()['observed_source_state']==='baseline',
        'Recovery inspection recognizes unchanged baseline');
    $prefix=[];
    try {
        foreach ($ops as $op) {
            $relative=$op['path'];
            $target=$installed.'/'.$relative;
            if (!is_dir(dirname($target))) mkdir(dirname($target),0700,true);
            if (!copy($stage.'/'.$relative,$target)) throw new RuntimeException('Cannot apply disposable recovery fixture.');
            $prefix[]=$relative;
            $observed=$interruption();
            $check($observed['applied_operations_observed']===count($prefix)
                &&$observed['inverse_review_order']===array_reverse($prefix)
                &&$observed['transition_plan_sha256']===$report['transition_plan_sha256']
                &&$observed['observed_source_state']===(count($prefix)===count($ops)?'candidate':'ordered_partial')
                &&$observed['journal_authenticated']===false
                &&$observed['ready_for_activation']===false,
                'Recovery classifier identifies exact signed prefix without authorizing writes');
        }
    } finally {
        foreach (array_reverse($prefix) as $relative) {
            if ($byPath[$relative]['operation']==='add') unlink($installed.'/'.$relative);
            else copy($previousStage.'/'.$relative,$installed.'/'.$relative);
        }
    }
    copy($stage.'/VERSION',$installed.'/VERSION');
    try { $reject($interruption,'Candidate version cannot precede earlier signed operations'); }
    finally { copy($previousStage.'/VERSION',$installed.'/VERSION'); }
    $unexpected=$installed.'/public/assets/preflight-new.css';
    file_put_contents($unexpected,'unknown bytes');
    try { $reject($interruption,'Unrecognized candidate addition bytes refused'); }
    finally { unlink($unexpected); }
    $check($interruption()['observed_source_state']==='baseline'
        && file_get_contents($installed.'/config/license.php')===$customerBefore,
        'Recovery inspection preserves restored baseline and private customer config');

    // A separately signed older baseline that predates the DB contract
    // must FAIL CLOSED in the integrated transition preflight, not quietly
    // return an incomplete migration risk report.
    $noDbBaseline=$tmp.'/old-missing-db-contract.zip';
    if(!copy($baseline,$noDbBaseline))
        throw new RuntimeException('Cannot create missing-contract source fixture.');
    $noDbZip=new ZipArchive();
    if($noDbZip->open($noDbBaseline)!==true)
        throw new RuntimeException('Cannot open missing-contract source fixture.');
    if(!$noDbZip->deleteName('src/Database/release-schema-contract.json'))
        throw new RuntimeException('Cannot remove DB contract from negative fixture.');
    $noDbZip->close();
    $noDbJson=SourceArchive::manifestJson($noDbBaseline);
    if(!openssl_sign($noDbJson,$noDbSigBytes,$key,OPENSSL_ALGO_SHA256))
        throw new RuntimeException('Cannot sign source without database contract.');
    $reject(static fn()=>SourceUpdatePreflight::inspect(
        $installed,$stage,$noDbBaseline,$noDbJson,base64_encode($noDbSigBytes),
        $candidate,$newJson,$newSig,$trusted
    ),'Signed baseline with missing database contract blocks integrated source preflight');

    // Actually execute the authenticated source change plan and every
    // inverse on a disposable private COPY, never on the installed fixture.
    $rehearsal=static fn(?int $stopAfter=null)=>SourceTransitionRehearsal::inspect(
        $installed,$previousStage,$stage,$baseline,$oldJson,$oldSig,
        $candidate,$newJson,$newSig,$trusted,$stopAfter
    );
    $rehearsed=$rehearsal();
    $check($rehearsed['schema']==='adult-core-source-transition-rehearsal-v1'
        &&$rehearsed['signed_source_plan_sha256']===$report['transition_plan_sha256']
        &&$rehearsed['candidate_source_verified']===true
        &&$rehearsed['baseline_source_restored']===true
        &&$rehearsed['installed_source_rechecked']===true
        &&$rehearsed['forward_operations']===count($report['would_replace'])+count($report['would_add'])+count($report['would_remove'])
        &&$rehearsed['forward_operations']===$rehearsed['inverse_operations']
        &&$rehearsed['ready_for_activation']===false
        &&$rehearsed['database_rollback_verified']===false
        &&$rehearsed['rollback_implemented']===false,
        'Disposable signed update and exact reverse prove source-only plan without authorizing activation');
    $check(file_get_contents($installed.'/VERSION')===$oldVersion
        &&file_get_contents($installed.'/config/license.php')===$customerBefore,
        'Offline forward and inverse operations never touch the installed version or private license');

    $totalPlanOperations=count($report['would_replace'])+count($report['would_add'])+count($report['would_remove']);
    $check($totalPlanOperations>=3, 'Synthetic transition provides early and late interrupted source states');
    foreach ([1,$totalPlanOperations-1] as $stopAfter) {
        $interrupted=$rehearsal($stopAfter);
        $check($interrupted['interruption_simulated']===true
            &&$interrupted['interrupted_after_operations']===$stopAfter
            &&$interrupted['forward_operations']===$stopAfter
            &&$interrupted['inverse_operations']===$stopAfter
            &&$interrupted['interrupted_before_version_commit']===true
            &&$interrupted['intermediate_source_verified']===true
            &&$interrupted['candidate_source_verified']===false
            &&$interrupted['baseline_source_restored']===true
            &&$interrupted['ready_for_activation']===false,
            'Partial source writes reverse cleanly without claiming candidate activation at step '.$stopAfter);
        $check(file_get_contents($installed.'/VERSION')===$oldVersion
            &&file_get_contents($installed.'/config/license.php')===$customerBefore,
            'Simulated source interruption cannot alter installed customer state');
    }
    foreach ([0,$totalPlanOperations,$totalPlanOperations+1,-1] as $invalidStop) {
        $reject(static fn()=>$rehearsal($invalidStop),
            'No simulated crash can commit VERSION or accept an invalid interruption point');
    }

    $recovery=$rollbackCheck();
    $check($recovery['previous_source_stage_verified']===true
        && $recovery['candidate_source_stage_verified']===true
        && $recovery['previous_source_files_preserved']===count($previous['files'])
        && $recovery['previous_version']==='0.8.11-old-dev',
        'Previous signed source is independently present and reverified');
    $check($recovery['read_only']===true
        && $recovery['rollback_implemented']===false
        && $recovery['ready_for_activation']===false
        && $recovery['database_rollback_verified']===false
        && $recovery['license_authorized']===false,
        'Verified rollback source alone never authorizes activation or database rollback');
    $oldStagedFile=$previousStage.'/src/Support/Autoload.php';
    $oldStagedBytes=file_get_contents($oldStagedFile);
    file_put_contents($oldStagedFile,"<?php echo 'tampered rollback source';");
    $reject($rollbackCheck,'Tampered previously staged source cannot be trusted as rollback');
    file_put_contents($oldStagedFile,$oldStagedBytes);
    $check($rollbackCheck()['previous_source_stage_verified']===true,
        'Restored signed previous-stage bytes pass re-verification');
    $pendingMarker=$previousStage.'/.ac-stage-pending';
    file_put_contents($pendingMarker,"incomplete\n");chmod($pendingMarker,0600);
    $reject($rollbackCheck,'Incomplete previous source stage must fail rollback material check');
    unlink($pendingMarker);
    $reject(static fn()=>SourceRollbackReadiness::inspect(
        $installed,$stage,$stage,$baseline,$oldJson,$oldSig,
        $candidate,$newJson,$newSig,$trusted
    ), 'Candidate may not substitute for separately signed previous source');
    $check($rollbackCheck()['previous_source_stage_verified']===true,
        'Distinct previous and new staged releases remain independently verified');

    $reject(static fn()=>SourceUpdatePreflight::inspect(
        $installed,$stage,$baseline,$oldJson,base64_encode(random_bytes(256)),
        $candidate,$newJson,$newSig,$trusted
    ), 'Forged OLD release signature refused');
    $reject(static fn()=>SourceUpdatePreflight::inspect(
        $installed,$stage,$baseline,$oldJson,$oldSig,
        $candidate,$newJson,base64_encode(random_bytes(256)),$trusted
    ), 'Forged NEW release signature refused');
    $reject(static fn()=>SourceUpdatePreflight::inspect(
        $installed,$stage,$candidate,$newJson,$newSig,
        $candidate,$newJson,$newSig,$trusted
    ), 'Same-version or downgrade transition refused');

    $local=$installed.'/src/Support/Autoload.php';
    $original=file_get_contents($local);
    file_put_contents($local,$original."\n/* local untracked edit */\n");
    $reject($inspect,'Modified locally patched runtime source refused');
    file_put_contents($local,$original);
    $check($inspect()['source_integrity_verified']===true,
        'Restored clean source passes signed baseline check');

    // Hashing only the path is insufficient: a same-content hard link can
    // share mutable bytes with another source outside the signed tree.
    // The installed baseline must be independently owned (nlink=1).
    foreach (['src/Support/Autoload.php', 'VERSION'] as $relative) {
        $signedPath=$installed.'/'.$relative;
        $alias=$tmp.'/external-runtime-hardlink-'.basename($relative);
        if (!link($signedPath,$alias)) {
            throw new RuntimeException('Could not prepare hard-linked installed source fixture.');
        }
        try {
            $reject($inspect,'Same-byte installed hard link refused: '.$relative);
            $reject($rollbackCheck,'Rollback preflight refuses linked baseline: '.$relative);
            $check(file_get_contents($signedPath)===file_get_contents($alias),
                'Hard-link negative fixture preserved exact authenticated bytes');
        } finally {
            unlink($alias);
        }
        $check($inspect()['source_integrity_verified']===true,
            'Removing installed hard link restores signed baseline: '.$relative);
    }
    $check($rollbackCheck()['installed_runtime_integrity_verified']===true,
        'Independently verified rollback remains available after hard link cleanup');

    $unsigned=$installed.'/public/unsigned-hook.php';
    file_put_contents($unsigned,"<?php echo 'unsigned';");
    $reject($inspect,'Unmanaged executable PHP in public tree refused');
    unlink($unsigned);

    // Non-PHP runtime files can alter browser code, server policy or edition
    // capabilities just as effectively as PHP. None may be silently retained.
    foreach (['public/unsigned.js','public/.user.ini','src/unsigned.json',
        'config/editions/unsigned.json'] as $relative) {
        $extra=$installed.'/'.$relative;
        file_put_contents($extra,'synthetic unsigned runtime file');
        try {
            $reject($inspect,'Unmanaged runtime file refused: '.$relative);
            $check(file_get_contents($extra)==='synthetic unsigned runtime file',
                'Read-only preflight does not delete unsigned file');
        } finally { unlink($extra); }
    }
    mkdir($installed.'/public/unsigned-directory',0700);
    file_put_contents($installed.'/public/unsigned-directory/.htaccess','synthetic server policy');
    try {
        $reject($inspect,'Unsigned nested server policy refused');
    } finally {
        unlink($installed.'/public/unsigned-directory/.htaccess');
        rmdir($installed.'/public/unsigned-directory');
    }
    $check($inspect()['source_integrity_verified']===true,
        'Clean inventory accepted after removing synthetic unsigned files');

    // Reject unknown EMPTY directories as well, not just the unsigned files
    // they might later contain. The allowed tree comes from signed source.
    foreach (['public/empty-source-dir','src/empty-source-dir',
              'config/editions/empty-source-dir'] as $relative) {
        $folder=$installed.'/'.$relative;
        if (!mkdir($folder,0700)) throw new RuntimeException('Cannot create extra directory fixture.');
        try {
            $reject($inspect,'Unsigned empty runtime directory refused: '.$relative);
            $reject($rollbackCheck,'Rollback readiness refuses empty unsigned directory: '.$relative);
        } finally {
            rmdir($folder);
        }
        $check($inspect()['source_integrity_verified']===true,
            'Signed runtime accepted after empty directory removal: '.$relative);
    }

    $target=$stage.'/src/Support/Autoload.php';
    $stageBytes=file_get_contents($target);
    file_put_contents($target,"<?php echo 'tamper';");
    $reject($inspect,'Tampered staged PHP refused on second audit');
    $reject($rehearsal,'Offline rehearsal refuses a tampered signed candidate stage');
    file_put_contents($target,$stageBytes);

    // A link in a local executable path must never be followed.
    $originalPath=$installed.'/public/index.php';
    $saved=$tmp.'/saved-index.php';
    rename($originalPath,$saved);
    if (function_exists('symlink') && symlink($saved,$originalPath)) {
        $reject($inspect,'Installed runtime symlink refused');
        unlink($originalPath);
    }
    rename($saved,$originalPath);

    $check($inspect()['source_integrity_verified']===true,
        'Checks pass after restoring all test modifications');
    $check(file_get_contents($installed.'/VERSION')===$oldVersion
        && file_get_contents($installed.'/config/license.php')===$customerBefore
        && file_get_contents($installed.'/storage/private-customer-record')==='do not touch',
        'Signed transition check never modifies installed code or private customer data');

    // Exercise CLI with all independently trusted detached inputs.
    $oldManifestPath=$tmp.'/old-manifest.json'; $oldSigPath=$tmp.'/old.sig';
    $newManifestPath=$tmp.'/new-manifest.json'; $newSigPath=$tmp.'/new.sig';
    $pubPath=$tmp.'/trusted.pem';
    foreach ([
        $oldManifestPath=>$oldJson,$oldSigPath=>$oldSig,$newManifestPath=>$newJson,
        $newSigPath=>$newSig,$pubPath=>$trusted
    ] as $path=>$value) file_put_contents($path,$value);
    $rehearsalCmd=escapeshellarg(PHP_BINARY).' '
        .escapeshellarg($root.'/scripts/rehearse-source-transition.php').' '
        .implode(' ',array_map('escapeshellarg',[
            $installed,$previousStage,$stage,$baseline,$oldManifestPath,$oldSigPath,
            $candidate,$newManifestPath,$newSigPath,$pubPath
        ])).' 2>&1';
    $rehearsalLines=[];exec($rehearsalCmd,$rehearsalLines,$rehearsalExit);
    $check($rehearsalExit===0
        &&str_contains(implode("\n",$rehearsalLines),'"baseline_source_restored": true')
        &&str_contains(implode("\n",$rehearsalLines),'"ready_for_activation": false')
        &&file_get_contents($installed.'/VERSION')===$oldVersion,
        'Offline rehearsal CLI verifies forward and exact source rollback without live-site writes');
    $interruptCmd=str_replace(' 2>&1',' --simulate-interrupt-after=1 2>&1',$rehearsalCmd);
    $interruptLines=[];exec($interruptCmd,$interruptLines,$interruptExit);
    $check($interruptExit===0
        &&str_contains(implode("\n",$interruptLines),'"interruption_simulated": true')
        &&str_contains(implode("\n",$interruptLines),'"candidate_source_verified": false')
        &&str_contains(implode("\n",$interruptLines),'"baseline_source_restored": true'),
        'CLI simulates one interrupted signed operation and verifies offline inverse');
    $invalidInterruptCmd=str_replace(' 2>&1',' --simulate-interrupt-after=0 2>&1',$rehearsalCmd);
    $invalidLines=[];exec($invalidInterruptCmd,$invalidLines,$invalidExit);
    $check($invalidExit===64,
        'CLI refuses invalid interruption option before opening authenticated sources');
    $command=escapeshellarg(PHP_BINARY).' '
        .escapeshellarg($root.'/scripts/preflight-source-transition.php').' '
        .implode(' ',array_map('escapeshellarg',[
            $installed,$stage,$baseline,$oldManifestPath,$oldSigPath,
            $candidate,$newManifestPath,$newSigPath,$pubPath
        ])).' 2>&1';
    $lines=[];exec($command,$lines,$code);
    $check($code===0 && str_contains(implode("\n",$lines),'"ready_for_activation": false')
        && str_contains(implode("\n",$lines),'"installer_excluded": true'),
        'Offline CLI emits explicit no-activation signed transition JSON');

    $rollbackCli=escapeshellarg(PHP_BINARY).' '
        .escapeshellarg($root.'/scripts/check-source-rollback-material.php').' '
        .implode(' ',array_map('escapeshellarg',[
            $installed,$previousStage,$stage,$baseline,$oldManifestPath,$oldSigPath,
            $candidate,$newManifestPath,$newSigPath,$pubPath
        ])).' 2>&1';
    $rollbackLines=[];exec($rollbackCli,$rollbackLines,$rollbackExit);
    $check($rollbackExit===0
        && str_contains(implode("\n",$rollbackLines),'"previous_source_stage_verified": true')
        && str_contains(implode("\n",$rollbackLines),'"database_rollback_verified": false'),
        'CLI refuses to confuse signed source preservation with database recovery');
    $check(file_get_contents($installed.'/config/license.php')===$customerBefore,
        'Both source rollback verification and CLI preserve private license config');

    // Create an additional PRIVATE staging representation containing only
    // immutable runtime paths, excluding the post-install browser installer.
    $runtimeStage=$tmp.'/private-runtime-only';
    $runtime=RuntimeSourceStage::prepare(
        $installed,$stage,$candidate,$newJson,$newSig,$trusted,$runtimeStage
    );
    $check($runtime['status']==='runtime_stage_only'
        && $runtime['install_authorized']===false
        && $runtime['ready_for_activation']===false
        && $runtime['installer_excluded']===true,
        'Runtime stage does not authorize installer re-entry or active deployment');
    $check($runtime['runtime_files']===$report['candidate_runtime_files']
        && $runtime['excluded_archive_entries']===$report['archive_entries_excluded'],
        'Private runtime staging matches signed transition allowlist exactly');
    $check(is_file($runtimeStage.'/public/index.php')
        && is_file($runtimeStage.'/src/Support/Autoload.php')
        && is_file($runtimeStage.'/VERSION')
        && is_file($runtimeStage.'/public/assets/preflight-new.css')
        && is_file($runtimeStage.'/scripts/process-creator-video.php')
        && is_file($runtimeStage.'/scripts/check-creator-video-worker-alert.php')
        && is_file($runtimeStage.'/scripts/deploy-creator-video-systemd.sh')
        && is_file($runtimeStage.'/examples/pro-worker/adult-core-creator-video.service')
        && is_file($runtimeStage.'/examples/pro-worker/adult-core-creator-video.timer'),
        'Signed runtime code, metadata, assets and exact operator entrypoints are staged');
    $check(!file_exists($runtimeStage.'/install/index.php')
        && !is_dir($runtimeStage.'/install')
        && !is_dir($runtimeStage.'/tests')
        && !file_exists($runtimeStage.'/scripts/build-release.php')
        && !file_exists($runtimeStage.'/scripts/sign-source-release.php')
        && !is_dir($runtimeStage.'/themes')
        && !is_dir($runtimeStage.'/modules')
        && !file_exists($runtimeStage.'/config/license.php')
        && !is_dir($runtimeStage.'/storage'),
        'Installer, general maintainer tools, themes/modules and customer secrets excluded');
    $check(hash_file('sha256',$runtimeStage.'/src/Support/Autoload.php')
        ===hash_file('sha256',$stage.'/src/Support/Autoload.php')
        && hash_file('sha256',$runtimeStage.'/VERSION')
        ===hash_file('sha256',$stage.'/VERSION'),
        'Runtime-only staged files match independently signed source bytes');
    $check((fileperms($runtimeStage)&0077)===0
        && (fileperms($runtimeStage.'/public')&0077)===0
        && (fileperms($runtimeStage.'/public/index.php')&0077)===0,
        'Runtime source files and directories remain private');
    $runtimeReceipt=json_decode(
        (string)file_get_contents($runtimeStage.'/.ac-runtime-stage-complete.json'),true
    );
    $check(is_array($runtimeReceipt)
        && $runtimeReceipt['schema']==='adult-core-runtime-source-stage-v1'
        && $runtimeReceipt['installer_excluded']===true
        && $runtimeReceipt['signed_manifest_sha256']===hash('sha256',$newJson)
        && !file_exists($runtimeStage.'/.ac-runtime-stage-pending'),
        'Complete private runtime stage carries signed receipt and no incomplete marker');
    $verifyRuntime=static fn()=>RuntimeSourceStageVerifier::verify(
        $runtimeStage,$candidate,$newJson,$newSig,$trusted
    );
    $verifiedRuntime=$verifyRuntime();
    $check($verifiedRuntime['runtime_stage_verified']===true
        && $verifiedRuntime['ready_for_activation']===false
        && $verifiedRuntime['install_authorized']===false
        && $verifiedRuntime['runtime_files_verified']===$report['candidate_runtime_files'],
        'Independent runtime stage verification matches signed immutable inventory');
    $reject(static fn()=>RuntimeSourceStageVerifier::verify(
        $runtimeStage,$candidate,$newJson,base64_encode(random_bytes(256)),$trusted
    ),'Independent runtime verifier rejects forged publisher signature');
    $runtimePhp=$runtimeStage.'/public/index.php';
    $runtimePhpBytes=file_get_contents($runtimePhp);
    file_put_contents($runtimePhp,"<?php echo 'injected';");
    $reject($verifyRuntime,'Modified staged runtime PHP rejected');
    file_put_contents($runtimePhp,$runtimePhpBytes);
    $check($verifyRuntime()['runtime_stage_verified']===true,
        'Restoring signed runtime PHP permits re-verification');

    $injectedInstall=$runtimeStage.'/install';
    mkdir($injectedInstall,0700);
    file_put_contents($injectedInstall.'/index.php',"<?php echo 'installer';");
    chmod($injectedInstall.'/index.php',0600);
    $reject($verifyRuntime,'Reintroduced browser installer refused even when private');
    unlink($injectedInstall.'/index.php');rmdir($injectedInstall);

    $extraPhp=$runtimeStage.'/public/unsigned.php';
    file_put_contents($extraPhp,"<?php echo 'extra';");chmod($extraPhp,0600);
    $reject($verifyRuntime,'Additional unsanctioned runtime PHP refused');
    unlink($extraPhp);

    $movedRuntime=$tmp.'/temporarily-missing-runtime.php';
    rename($runtimePhp,$movedRuntime);
    $reject($verifyRuntime,'Missing signed runtime file refused');
    rename($movedRuntime,$runtimePhp);

    chmod($runtimePhp,0644);
    $reject($verifyRuntime,'Public-readable runtime source permissions refused');
    chmod($runtimePhp,0600);

    if(function_exists('symlink') && symlink($runtimePhp,$runtimeStage.'/public/evil-link.php')){
        $reject($verifyRuntime,'Runtime stage symlink entry refused');
        unlink($runtimeStage.'/public/evil-link.php');
    }

    $runtimePending=$runtimeStage.'/.ac-runtime-stage-pending';
    file_put_contents($runtimePending,"incomplete\n");chmod($runtimePending,0600);
    $reject($verifyRuntime,'Incomplete runtime stage marker refuses verification');
    unlink($runtimePending);

    $runtimeReceiptPath=$runtimeStage.'/.ac-runtime-stage-complete.json';
    $receiptOriginal=file_get_contents($runtimeReceiptPath);
    file_put_contents($runtimeReceiptPath,str_repeat('x',4097));
    $reject($verifyRuntime,'Oversized runtime stage receipt refused');
    file_put_contents($runtimeReceiptPath,$receiptOriginal);
    if(link($runtimePhp,$tmp.'/linked-runtime-source.php')){
        $reject($verifyRuntime,'Runtime source hard link refused');
        unlink($tmp.'/linked-runtime-source.php');
    }
    if(link($runtimeReceiptPath,$tmp.'/linked-runtime-receipt.json')){
        $reject($verifyRuntime,'Runtime receipt hard link refused');
        unlink($tmp.'/linked-runtime-receipt.json');
    }
    $fake=json_decode($receiptOriginal,true);$fake['installer_excluded']=false;
    file_put_contents($runtimeReceiptPath,json_encode($fake));
    $reject($verifyRuntime,'Runtime receipt cannot falsely authorize installer restoration');
    file_put_contents($runtimeReceiptPath,$receiptOriginal);
    $check($verifyRuntime()['runtime_stage_verified']===true,
        'Restored complete private runtime stage passes all checks');

    $reject(static fn()=>RuntimeSourceStage::prepare(
        $installed,$stage,$candidate,$newJson,$newSig,$trusted,$runtimeStage
    ),'Runtime staging never overwrites an existing complete directory');
    $forgedRuntime=$tmp.'/unsigned-runtime-stage';
    $reject(static fn()=>RuntimeSourceStage::prepare(
        $installed,$stage,$candidate,$newJson,base64_encode(random_bytes(256)),
        $trusted,$forgedRuntime
    ),'Forged runtime source signature refused before writes');
    $check(!file_exists($forgedRuntime),'Forgery creates no private runtime source');
    $insideRuntime=$installed.'/unapproved-runtime-stage';
    $reject(static fn()=>RuntimeSourceStage::prepare(
        $installed,$stage,$candidate,$newJson,$newSig,$trusted,$insideRuntime
    ),'Runtime staging cannot occur inside installed live source');
    $check(!file_exists($insideRuntime),'Installed application is not modified by unsafe destination');
    $publicParent=$tmp.'/nonprivate-runtime-parent';
    mkdir($publicParent,0755);
    $reject(static fn()=>RuntimeSourceStage::prepare(
        $installed,$stage,$candidate,$newJson,$newSig,$trusted,$publicParent.'/next'
    ),'Publicly traversable runtime staging parent rejected');
    $check(!file_exists($publicParent.'/next'),'Unsafe staging parent creates no output');

    $tamperSource=$stage.'/src/Support/Autoload.php';
    $signedStageBytes=file_get_contents($tamperSource);
    file_put_contents($tamperSource,"<?php echo 'modified after signature';");
    $wouldBeTampered=$tmp.'/tampered-runtime';
    $reject(static fn()=>RuntimeSourceStage::prepare(
        $installed,$stage,$candidate,$newJson,$newSig,$trusted,$wouldBeTampered
    ),'Changed full staged source cannot be copied into runtime snapshot');
    file_put_contents($tamperSource,$signedStageBytes);
    $check(!file_exists($wouldBeTampered),'Tampered source was refused before creating destination');

    $runtimeCliPath=$tmp.'/runtime-from-cli';
    $runtimeCli=escapeshellarg(PHP_BINARY).' '
        .escapeshellarg($root.'/scripts/stage-runtime-source.php').' '
        .implode(' ',array_map('escapeshellarg',[
            $installed,$stage,$candidate,$newManifestPath,$newSigPath,$pubPath,$runtimeCliPath
        ])).' 2>&1';
    $runtimeCliLines=[];exec($runtimeCli,$runtimeCliLines,$runtimeCliExit);
    $check($runtimeCliExit===0
        && is_file($runtimeCliPath.'/.ac-runtime-stage-complete.json')
        && str_contains(implode("\n",$runtimeCliLines),'"ready_for_activation": false'),
        'Offline CLI stages only approved runtime source with explicit non-deployable receipt');
    $verificationCli=escapeshellarg(PHP_BINARY).' '
        .escapeshellarg($root.'/scripts/verify-runtime-stage.php').' '
        .implode(' ',array_map('escapeshellarg',[
            $runtimeCliPath,$candidate,$newManifestPath,$newSigPath,$pubPath
        ])).' 2>&1';
    $verificationLines=[];exec($verificationCli,$verificationLines,$verificationExit);
    $check($verificationExit===0
        && str_contains(implode("\n",$verificationLines),'"runtime_stage_verified": true')
        && str_contains(implode("\n",$verificationLines),'"ready_for_activation": false'),
        'Offline runtime stage verifier CLI authenticates private-only source without deploy permission');

    $check(file_get_contents($installed.'/config/license.php')===$customerBefore
        && file_get_contents($installed.'/VERSION')===$oldVersion,
        'Runtime source preparation, re-verification and CLI preserve installed version and license');

    // Persistent prepared journal on a disposable signed installation.
    $coord=$tmp.'/journal-coordination';mkdir($coord,0700);
    $appKey=bin2hex(random_bytes(32));
    file_put_contents($installed.'/config/app-key.php',"<?php return '".$appKey."';");
    file_put_contents($installed.'/config/database.php',"<?php return ['driver'=>'mysql','database'=>'fixture','username'=>'fixture'];");
    file_put_contents($installed.'/storage/install-state.json',\AdultCore\Installer\InstallationState::encode('lite',$appKey));
    $claim=\AdultCore\Release\SourceOperationLease::acquire($installed,$coord);
    $token=$claim['release_token'];
    $journal=static fn(string $action,string $owner)=>\AdultCore\Release\SourceTransitionJournal::review(
        $action,$installed,$coord,$owner,$previousStage,$stage,$baseline,$oldJson,$oldSig,$candidate,$newJson,$newSig,$trusted
    );
    $reject(static fn()=>$journal('prepare',$token),'Journal requires owned maintenance');
    \AdultCore\Release\SourceUpdateMaintenance::begin($installed,$coord,$token);
    $prepared=$journal('prepare',$token);
    $journalPath=$installed.'/storage/.source-transition-journal';
    $check(is_file($journalPath)&&$prepared['transition_plan_sha256']===$report['transition_plan_sha256']
        &&$prepared['execution_authorized']===false
        &&$prepared['source_transition_fsync_barriers_completed']===true
        &&$prepared['power_loss_recovery_verified']===false
        &&!str_contains(file_get_contents($journalPath),$token),
        'Fsynced prepared receipt binds exact plan without exposing token or claiming power-loss recovery');
    $reject(static fn()=>$journal('prepare',$token),'Duplicate preparation cannot overwrite receipt');
    $reject(static fn()=>$journal('cancel',str_repeat('0',64)),'Wrong lease cannot cancel journal');
    $reject(static fn()=>\AdultCore\Release\SourceUpdateMaintenance::end($installed,$coord,$token),'Prepared receipt blocks reopening');
    $check($journal('inspect',$token)['state']==='prepared_no_source_writes','Receipt reverified from signed stages');
    // CLI must reauthenticate the exact same prepared receipt and refuse
    // linked/oversized detached inputs without modifying it.
    $tokenPath=$tmp.'/journal-test-token';
    file_put_contents($tokenPath,$token);chmod($tokenPath,0600);
    $journalCli=static function (string $keyInput) use ($root,$installed,$coord,$previousStage,$stage,$baseline,$oldManifestPath,$oldSigPath,$candidate,$newManifestPath,$newSigPath,$tokenPath): array {
        $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/scripts/source-transition-journal.php').' '
            .implode(' ',array_map('escapeshellarg',[
                'inspect',$installed,$coord,$previousStage,$stage,$baseline,$oldManifestPath,$oldSigPath,
                $candidate,$newManifestPath,$newSigPath,$keyInput
            ])).' < '.escapeshellarg($tokenPath).' 2>&1';
        $lines=[];$exit=0;exec($cmd,$lines,$exit);
        return [$exit,implode("\n",$lines)];
    };
    [$exit,$output]=$journalCli($pubPath);
    $check($exit===0&&str_contains($output,'"ready_for_activation": false')&&!str_contains($output,$token),
        'Journal CLI reauthenticates receipt without disclosing lease token');
    $keyAlias=$tmp.'/journal-key-alias';
    if (!link($pubPath,$keyAlias)) throw new RuntimeException('Cannot create journal hard-link fixture.');
    try {
        [$exit,$output]=$journalCli($keyAlias);
        $check($exit===1&&!str_contains($output,$token),'Journal CLI refuses linked detached key');
        [$exit,$output]=$journalCli($pubPath);
        $check($exit===1,'Journal CLI refuses multiply linked original detached key');
    } finally { unlink($keyAlias); }
    file_put_contents($keyAlias,str_repeat('x',8193));
    [$exit,$output]=$journalCli($keyAlias);
    $check($exit===1&&!str_contains($output,$token),'Journal CLI refuses oversized detached key');
    unlink($keyAlias);unlink($tokenPath);
    $original=file_get_contents($journalPath);
    $recovery=$journal('inspect-interruption',$token);
    $check($recovery['observed_source_state']==='baseline'
        &&$recovery['journal_authenticated']===true
        &&$recovery['previous_source_stage_verified']===true
        &&$recovery['ready_for_activation']===false,
        'Recovery inspection binds baseline to exact owned prepared journal');
    $first=$ops[0]['path'];
    $firstTarget=$installed.'/'.$first;
    if (!copy($stage.'/'.$first,$firstTarget)) throw new RuntimeException('Cannot prepare interrupted fixture.');
    try {
        $observed=$journal('inspect-interruption',$token);
        $check($observed['observed_source_state']==='ordered_partial'
            &&$observed['applied_operations_observed']===1
            &&$observed['inverse_review_order']===[$first]
            &&$observed['journal_authenticated']===true
            &&$observed['journal_modified']===false
            &&$observed['rollback_implemented']===false
            &&file_get_contents($journalPath)===$original,
            'Owned recovery inspection identifies partial transition without modifying source or journal');
        $rehearsed=$journal('rehearse-interruption',$token);
        $check($rehearsed['disposable_recovery_rehearsal_passed']===true
            &&$rehearsed['inverse_operations_rehearsed']===1
            &&$rehearsed['baseline_files_verified_after_rehearsal']===$report['installed_runtime_files_checked']
            &&$rehearsed['installed_source_rechecked']===true
            &&$rehearsed['rollback_implemented']===false
            &&hash_file('sha256',$firstTarget)===$byPath[$first]['after_sha256']
            &&file_get_contents($journalPath)===$original,
            'Authenticated recovery rehearsal reverses only disposable copy and verifies baseline');
        $reject(static fn()=>\AdultCore\Release\SourceTransitionJournal::review('rollback-static-step',$installed,$coord,$token,$previousStage,$stage,$baseline,$oldJson,$oldSig,$candidate,$newJson,$newSig,$trusted,true),'Executable transition cannot use static rollback');
        $reject(static fn()=>\AdultCore\Release\SourceTransitionJournal::review('forward-static-step',$installed,$coord,$token,$previousStage,$stage,$baseline,$oldJson,$oldSig,$candidate,$newJson,$newSig,$trusted,true),'Executable transition cannot use static forward step');
        $reject(static fn()=>$journal('cancel',$token),'Partially changed source cannot cancel prepared journal');
        $reject(static fn()=>$journal('inspect-interruption',str_repeat('0',64)),'Wrong lease cannot inspect recovery');
        file_put_contents($journalPath,'broken');
        try { $reject(static fn()=>$journal('inspect-interruption',$token),'Corrupt journal refuses interruption report'); }
        finally { file_put_contents($journalPath,$original); }
    } finally {
        if ($byPath[$first]['operation']==='add') unlink($firstTarget);
        else copy($previousStage.'/'.$first,$firstTarget);
    }
    $journalAlias=$tmp.'/journal-hardlink';
    if (!link($journalPath,$journalAlias)) throw new RuntimeException('Cannot create journal receipt hard-link fixture.');
    try {
        $reject(static fn()=>$journal('cancel',$token),'Multiply linked journal cannot be cancelled');
        $check(file_get_contents($journalPath)===$original,'Rejected linked receipt remains unchanged');
    } finally { unlink($journalAlias); }
    file_put_contents($journalPath,'broken');
    $reject(static fn()=>$journal('cancel',$token),'Corrupt journal stays blocking');
    file_put_contents($journalPath,$original);
    $marker=$installed.'/storage/.source-update-maintenance';
    $markerBytes=file_get_contents($marker);unlink($marker);
    $check((new \AdultCore\Installer\InstallationGate($installed))->status()===\AdultCore\Installer\InstallationGate::SOURCE_UPDATE_MAINTENANCE,'Journal alone keeps site blocked');
    $reject(static fn()=>\AdultCore\Release\SourceOperationLease::release($installed,$coord,$token),'Journal alone prevents lease release');
    file_put_contents($marker,$markerBytes);chmod($marker,0600);
    $check($journal('cancel',$token)['state']==='cancelled_without_source_writes'&&!file_exists($journalPath),'Verified unchanged baseline allows cancellation');
    \AdultCore\Release\SourceUpdateMaintenance::end($installed,$coord,$token);
    \AdultCore\Release\SourceOperationLease::release($installed,$coord,$token);
    $check(file_get_contents($installed.'/VERSION')===$oldVersion&&file_get_contents($installed.'/config/license.php')===$customerBefore,'Journal lifecycle never changes runtime or license');

    // A separate signed candidate changes only existing public assets and
    // VERSION; no PHP or database-contract changes are permitted.
    $staticZip=$tmp.'/static-next.zip';copy($baseline,$staticZip);
    $zip=new ZipArchive();if($zip->open($staticZip)!==true)throw new RuntimeException('Static fixture ZIP missing.');
    $zip->addFromString('VERSION',"0.8.12-static-dev\n");
    $zip->setExternalAttributesName('VERSION',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->addFromString('public/assets/preflight-new.css','/* static addition */');
    $zip->setExternalAttributesName('public/assets/preflight-new.css',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->addFromString('public/assets/style.css','/* changed static fixture */');
    $zip->setExternalAttributesName('public/assets/style.css',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->close();
    $staticJson=SourceArchive::manifestJson($staticZip);
    openssl_sign($staticJson,$staticSigBytes,$key,OPENSSL_ALGO_SHA256);
    $staticSig=base64_encode($staticSigBytes);$staticStage=$tmp.'/static-stage';
    SourceStage::prepare($installed,$staticZip,$staticJson,$staticSig,$trusted,$staticStage);
    $staticLease=\AdultCore\Release\SourceOperationLease::acquire($installed,$coord);
    $staticToken=$staticLease['release_token'];
    \AdultCore\Release\SourceUpdateMaintenance::begin($installed,$coord,$staticToken);
    $staticJournal=static fn(string $action,bool $confirm=false)=>\AdultCore\Release\SourceTransitionJournal::review(
        $action,$installed,$coord,$staticToken,$previousStage,$staticStage,$baseline,$oldJson,$oldSig,
        $staticZip,$staticJson,$staticSig,$trusted,$confirm
    );
    $staticJournal('prepare');
    $staticReceipt=file_get_contents($journalPath);
    $reject(static fn()=>$staticJournal('forward-static-step'),'No forward step without explicit static-serving stop acknowledgment');
    foreach(['public/assets/preflight-new.css','public/assets/style.css','VERSION'] as $index=>$expected){
        $step=$staticJournal('forward-static-step',true);
        $check($step['applied_path']===$expected&&$step['applied_operations_observed']===$index+1
            &&$step['journal_authenticated']===true&&$step['read_only']===false
            &&$step['source_transition_fsync_barriers_completed']===true
            &&$step['power_loss_recovery_verified']===false
            &&$step['ready_for_activation']===false&&$step['maintenance_retained']===true
            &&hash_file('sha256',$installed.'/'.$expected)===hash_file('sha256',$staticStage.'/'.$expected)
            &&file_get_contents($journalPath)===$staticReceipt,
            'One exact forward operation per invocation with VERSION last');
    }
    $reject(static fn()=>$staticJournal('forward-static-step',true),'Completed candidate cannot apply another step');
    $reject(static fn()=>$staticJournal('cancel'),'Candidate cannot cancel prepared receipt');
    $reject(static fn()=>\AdultCore\Release\SourceUpdateMaintenance::end($installed,$coord,$staticToken),'Fully applied candidate remains blocked until separately verified recovery');
    $reject(static fn()=>$staticJournal('rollback-static-step'),'No rollback without explicit static-serving stop acknowledgment');
    $check($staticJournal('inspect-interruption')['observed_source_state']==='candidate','Fully applied signed static transition recognized');
    foreach(['VERSION','public/assets/style.css','public/assets/preflight-new.css'] as $index=>$expected){
        $step=$staticJournal('rollback-static-step',true);
        $check($step['reversed_path']===$expected&&$step['applied_operations_observed']===2-$index
            &&$step['source_transition_fsync_barriers_completed']===true
            &&$step['power_loss_recovery_verified']===false
            &&$step['maintenance_retained']===true&&file_get_contents($journalPath)===$staticReceipt,
            'One exact inverse per invocation, receipt and maintenance retained');
    }
    $check($staticJournal('inspect-interruption')['observed_source_state']==='baseline'
        &&file_get_contents($installed.'/VERSION')===$oldVersion
        &&!file_exists($installed.'/public/assets/preflight-new.css')
        &&hash_file('sha256',$installed.'/public/assets/style.css')===hash_file('sha256',$previousStage.'/public/assets/style.css')
        &&file_get_contents($installed.'/config/license.php')===$customerBefore,
        'Static rollback restores all baseline bytes without touching customer config');
    $staticJournal('cancel');
    \AdultCore\Release\SourceUpdateMaintenance::end($installed,$coord,$staticToken);
    \AdultCore\Release\SourceOperationLease::release($installed,$coord,$staticToken);

    // Repeat the exact static-only transition and finalize only after the
    // complete candidate (including VERSION last) is independently observed.
    $finalLease=\AdultCore\Release\SourceOperationLease::acquire($installed,$coord);
    $finalToken=$finalLease['release_token'];
    \AdultCore\Release\SourceUpdateMaintenance::begin($installed,$coord,$finalToken);
    $finalJournal=static fn(string $action,bool $confirm=false)=>\AdultCore\Release\SourceTransitionJournal::review(
        $action,$installed,$coord,$finalToken,$previousStage,$staticStage,$baseline,$oldJson,$oldSig,
        $staticZip,$staticJson,$staticSig,$trusted,$confirm
    );
    $finalJournal('prepare');
    $reject(static fn()=>$finalJournal('finalize-static-transition',true),
        'Baseline cannot finalize as the candidate');
    foreach(['public/assets/preflight-new.css','public/assets/style.css','VERSION'] as $expected)
        $check($finalJournal('forward-static-step',true)['applied_path']===$expected,
            'Second static transition follows the same authenticated order');
    $reject(static fn()=>$finalJournal('finalize-static-transition'),
        'Finalization requires explicit static-serving stop acknowledgment');
    $reject(static fn()=>\AdultCore\Release\SourceTransitionJournal::review(
        'finalize-static-transition',$installed,$coord,str_repeat('0',64),$previousStage,$staticStage,
        $baseline,$oldJson,$oldSig,$staticZip,$staticJson,$staticSig,$trusted,true
    ),'Wrong lease cannot finalize complete candidate');
    $finalized=$finalJournal('finalize-static-transition',true);
    $check($finalized['static_transition_finalized']===true
        &&$finalized['observed_source_state']==='candidate'
        &&$finalized['candidate_source_verified']===true
        &&$finalized['prepared_receipt_retained']===false
        &&$finalized['maintenance_retained']===true
        &&$finalized['database_migrations_executed']===false
        &&$finalized['database_rollback_verified']===false
        &&$finalized['source_transition_fsync_barriers_completed']===true
        &&$finalized['power_loss_recovery_verified']===false
        &&$finalized['production_ready']===false
        &&!file_exists($journalPath)
        &&(new \AdultCore\Installer\InstallationGate($installed))->status()===\AdultCore\Installer\InstallationGate::SOURCE_UPDATE_MAINTENANCE,
        'Complete exact static candidate alone releases receipt while maintenance remains fail closed');
    \AdultCore\Release\SourceUpdateMaintenance::end($installed,$coord,$finalToken);
    \AdultCore\Release\SourceOperationLease::release($installed,$coord,$finalToken);
    $check(file_get_contents($installed.'/VERSION')==="0.8.12-static-dev\n"
        &&hash_file('sha256',$installed.'/public/assets/style.css')===hash_file('sha256',$staticStage.'/public/assets/style.css')
        &&hash_file('sha256',$installed.'/public/assets/preflight-new.css')===hash_file('sha256',$staticStage.'/public/assets/preflight-new.css')
        &&file_get_contents($installed.'/config/license.php')===$customerBefore,
        'Finalized static-only source can reopen without touching customer configuration');

    // A no-migration executable candidate may replace existing runtime files
    // only. The recovery process itself must execute from the independently
    // signed baseline stage, never from the source tree being replaced.
    $executableZip=$tmp.'/executable-next.zip';copy($staticZip,$executableZip);
    $zip=new ZipArchive();
    if($zip->open($executableZip)!==true)throw new RuntimeException('Executable fixture ZIP missing.');
    $zip->addFromString('VERSION',"0.8.13-executable-dev\n");
    $zip->setExternalAttributesName('VERSION',ZipArchive::OPSYS_UNIX,0100644<<16);
    $execAutoload=$zip->getFromName('src/Support/Autoload.php');
    if(!is_string($execAutoload))throw new RuntimeException('Executable fixture autoloader missing.');
    $zip->addFromString('src/Support/Autoload.php',$execAutoload."\n// signed executable replacement fixture\n");
    $zip->setExternalAttributesName('src/Support/Autoload.php',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->close();
    $execJson=SourceArchive::manifestJson($executableZip);
    openssl_sign($execJson,$execSigBytes,$key,OPENSSL_ALGO_SHA256);
    $execSig=base64_encode($execSigBytes);
    $execStage=$tmp.'/executable-stage';
    SourceStage::prepare($installed,$executableZip,$execJson,$execSig,$trusted,$execStage);
    $staticManifestPath=$tmp.'/static.manifest.json';
    $staticSigPath=$tmp.'/static.sig';
    $execManifestPath=$tmp.'/executable.manifest.json';
    $execSigPath=$tmp.'/executable.sig';
    foreach([
        $staticManifestPath=>$staticJson,$staticSigPath=>$staticSig,
        $execManifestPath=>$execJson,$execSigPath=>$execSig,
    ] as $path=>$contents){file_put_contents($path,$contents);chmod($path,0600);}

    $execLease=\AdultCore\Release\SourceOperationLease::acquire($installed,$coord);
    $execToken=$execLease['release_token'];
    \AdultCore\Release\SourceUpdateMaintenance::begin($installed,$coord,$execToken);
    $execTokenPath=$tmp.'/executable-token';
    file_put_contents($execTokenPath,$execToken);chmod($execTokenPath,0600);
    $executableCli=static function(string $action,bool $confirm=false) use(
        $staticStage,$installed,$coord,$execStage,$staticZip,$staticManifestPath,$staticSigPath,
        $executableZip,$execManifestPath,$execSigPath,$pubPath,$execTokenPath
    ):array{
        $arguments=[
            $action,$installed,$coord,$staticStage,$execStage,$staticZip,$staticManifestPath,$staticSigPath,
            $executableZip,$execManifestPath,$execSigPath,$pubPath,
        ];
        if($confirm){
            $arguments[]='--confirm-source-serving-stopped';
            $arguments[]='--confirm-manual-database-compatibility-review';
        }
        $command=escapeshellarg(PHP_BINARY).' '
            .escapeshellarg($staticStage.'/scripts/source-transition-journal.php').' '
            .implode(' ',array_map('escapeshellarg',$arguments))
            .' < '.escapeshellarg($execTokenPath).' 2>&1';
        $lines=[];$exit=0;exec($command,$lines,$exit);
        return [$exit,implode("\n",$lines)];
    };
    [$execExit,$execOutput]=$executableCli('prepare');
    $check($execExit===0&&str_contains($execOutput,'"state": "prepared_no_source_writes"'),
        'Signed baseline-stage CLI prepares executable replacement journal');
    $execReceipt=file_get_contents($journalPath);
    $reject(static fn()=>\AdultCore\Release\SourceTransitionJournal::review(
        'forward-executable-step',$installed,$coord,$execToken,$staticStage,$execStage,
        $staticZip,$staticJson,$staticSig,$executableZip,$execJson,$execSig,$trusted,true,true
    ),'Mutable repository runtime cannot execute baseline-stage recovery');
    [$execExit,$execOutput]=$executableCli('forward-executable-step');
    $check($execExit===64&&!str_contains($execOutput,$execToken),
        'Executable replacement requires explicit stopped source-serving acknowledgment');
    [$execExit,$execOutput]=$executableCli('forward-executable-step',true);
    $check($execExit===0
        &&str_contains($execOutput,'"forward_executable_step_executed": true')
        &&str_contains($execOutput,'"applied_path": "src/Support/Autoload.php"')
        &&str_contains($execOutput,'"source_transition_fsync_barriers_completed": true')
        &&str_contains($execOutput,'"power_loss_recovery_verified": false')
        &&str_contains($execOutput,'"external_source_serving_stop_verified": false')
        &&hash_file('sha256',$installed.'/src/Support/Autoload.php')===hash_file('sha256',$execStage.'/src/Support/Autoload.php')
        &&file_get_contents($journalPath)===$execReceipt,
        'Immutable baseline tool applies one exact executable replacement and retains recovery state');
    [$execExit,$execOutput]=$executableCli('inspect-interruption');
    $check($execExit===0&&str_contains($execOutput,'"observed_source_state": "ordered_partial"')
        &&str_contains($execOutput,'"applied_operations_observed": 1'),
        'Baseline-stage inspection recognizes interrupted executable prefix');
    [$execExit,$execOutput]=$executableCli('rollback-executable-step',true);
    $check($execExit===0
        &&str_contains($execOutput,'"rollback_executable_step_executed": true')
        &&str_contains($execOutput,'"reversed_path": "src/Support/Autoload.php"')
        &&str_contains($execOutput,'"source_transition_fsync_barriers_completed": true')
        &&str_contains($execOutput,'"power_loss_recovery_verified": false')
        &&hash_file('sha256',$installed.'/src/Support/Autoload.php')===hash_file('sha256',$staticStage.'/src/Support/Autoload.php')
        &&file_get_contents($journalPath)===$execReceipt,
        'Authenticated executable inverse restores the exact signed baseline after interruption');
    foreach(['src/Support/Autoload.php','VERSION'] as $expected){
        [$execExit,$execOutput]=$executableCli('forward-executable-step',true);
        $check($execExit===0&&str_contains($execOutput,'"applied_path": "'.$expected.'"'),
            'Executable transition follows deterministic replacement order with VERSION last');
    }
    [$execExit,$execOutput]=$executableCli('finalize-executable-transition');
    $check($execExit===64,'Executable finalization requires explicit stopped source-serving acknowledgment');
    [$execExit,$execOutput]=$executableCli('finalize-executable-transition',true);
    $check($execExit===0
        &&str_contains($execOutput,'"executable_transition_finalized": true')
        &&str_contains($execOutput,'"replacement_only_transition": true')
        &&str_contains($execOutput,'"publisher_signed_database_contract_unchanged": true')
        &&str_contains($execOutput,'"manual_database_compatibility_review_operator_acknowledged": true')
        &&str_contains($execOutput,'"independent_database_compatibility_review_verified": false')
        &&str_contains($execOutput,'"independent_database_writers_stopped": false')
        &&str_contains($execOutput,'"external_pro_workers_quiesced": false')
        &&str_contains($execOutput,'"candidate_schema_compatibility_verified": false')
        &&str_contains($execOutput,'"source_transition_fsync_barriers_completed": true')
        &&str_contains($execOutput,'"power_loss_recovery_verified": false')
        &&str_contains($execOutput,'"production_ready": false')
        &&!file_exists($journalPath)
        &&(new \AdultCore\Installer\InstallationGate($installed))->status()===\AdultCore\Installer\InstallationGate::SOURCE_UPDATE_MAINTENANCE,
        'Exact executable candidate finalizes without overstating database, worker or host evidence');
    \AdultCore\Release\SourceUpdateMaintenance::end($installed,$coord,$execToken);
    \AdultCore\Release\SourceOperationLease::release($installed,$coord,$execToken);
    $check(file_get_contents($installed.'/VERSION')==="0.8.13-executable-dev\n"
        &&hash_file('sha256',$installed.'/src/Support/Autoload.php')===hash_file('sha256',$execStage.'/src/Support/Autoload.php')
        &&file_get_contents($installed.'/config/license.php')===$customerBefore,
        'Finalized executable replacement reopens only after explicit maintenance end and preserves customer config');

    // The v3 plan represents managed directory creation explicitly, with the
    // fixed protocol mode and inverse bound ahead of its first file addition.
    $topologyZip=$tmp.'/new-directory-candidate.zip';copy($executableZip,$topologyZip);
    $zip=new ZipArchive();
    if($zip->open($topologyZip)!==true)throw new RuntimeException('Topology fixture ZIP missing.');
    $zip->addFromString('VERSION',"0.8.14-topology-dev\n");
    $zip->setExternalAttributesName('VERSION',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->addFromString('src/NewTopology/Example.php',"<?php\n");
    $zip->setExternalAttributesName('src/NewTopology/Example.php',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->close();
    $topologyJson=SourceArchive::manifestJson($topologyZip);
    openssl_sign($topologyJson,$topologySigBytes,$key,OPENSSL_ALGO_SHA256);
    $topologySig=base64_encode($topologySigBytes);$topologyStage=$tmp.'/topology-stage';
    SourceStage::prepare($installed,$topologyZip,$topologyJson,$topologySig,$trusted,$topologyStage);
    $topologyPreflight=SourceUpdatePreflight::inspect(
        $installed,$topologyStage,$executableZip,$execJson,$execSig,
        $topologyZip,$topologyJson,$topologySig,$trusted
    );
    $topologyOperations=array_column($topologyPreflight['transition_plan']['operations'],null,'path');
    $check($topologyPreflight['would_create_directories']===['src/NewTopology']
        &&$topologyPreflight['would_remove_directories']===[]
        &&$topologyOperations['src/NewTopology']['operation']==='create_directory'
        &&$topologyOperations['src/NewTopology']['directory_mode']===0755
        &&$topologyOperations['src/NewTopology']['inverse']==='remove_created_directory'
        &&array_search('src/NewTopology',$topologyPreflight['transition_plan']['rollback_order'],true)
            >array_search('src/NewTopology/Example.php',$topologyPreflight['transition_plan']['rollback_order'],true),
        'Plan v3 binds managed directory creation before its file and reverses file first');

    // File additions and removals are durable only under identical signed
    // directory topology. Exercise an interrupted mixed lifecycle prefix,
    // reverse it exactly, then repeat the full transition and finalize.
    $lifecycleZip=$tmp.'/executable-lifecycle-next.zip';copy($executableZip,$lifecycleZip);
    $zip=new ZipArchive();
    if($zip->open($lifecycleZip)!==true)throw new RuntimeException('Lifecycle fixture ZIP missing.');
    $zip->addFromString('VERSION',"0.8.14-lifecycle-dev\n");
    $zip->setExternalAttributesName('VERSION',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->addFromString('src/Support/LifecycleAdded.php',"<?php\n\ndeclare(strict_types=1);\n");
    $zip->setExternalAttributesName('src/Support/LifecycleAdded.php',ZipArchive::OPSYS_UNIX,0100644<<16);
    if(!$zip->deleteName('src/Support/SiteHealth.php'))
        throw new RuntimeException('Lifecycle removal fixture missing.');
    $zip->close();
    $lifecycleJson=SourceArchive::manifestJson($lifecycleZip);
    openssl_sign($lifecycleJson,$lifecycleSigBytes,$key,OPENSSL_ALGO_SHA256);
    $lifecycleSig=base64_encode($lifecycleSigBytes);$lifecycleStage=$tmp.'/lifecycle-stage';
    SourceStage::prepare($installed,$lifecycleZip,$lifecycleJson,$lifecycleSig,$trusted,$lifecycleStage);
    $lifecyclePreflight=SourceUpdatePreflight::inspect(
        $installed,$lifecycleStage,$executableZip,$execJson,$execSig,
        $lifecycleZip,$lifecycleJson,$lifecycleSig,$trusted
    );
    $lifecycleOperations=array_column($lifecyclePreflight['transition_plan']['operations'],null,'path');
    $check($lifecyclePreflight['would_add']===['src/Support/LifecycleAdded.php']
        &&$lifecyclePreflight['would_remove']===['src/Support/SiteHealth.php']
        &&$lifecycleOperations['src/Support/SiteHealth.php']['operation']==='remove'
        &&$lifecycleOperations['src/Support/SiteHealth.php']['after_sha256']===null
        &&$lifecycleOperations['src/Support/SiteHealth.php']['inverse']==='restore_removed_file',
        'Plan v3 binds exact signed file addition, removal and removed-file inverse');
    $lifecycleRecovery=SourceRollbackReadiness::inspect(
        $installed,$execStage,$lifecycleStage,$executableZip,$execJson,$execSig,
        $lifecycleZip,$lifecycleJson,$lifecycleSig,$trusted
    );
    $check($lifecycleRecovery['runtime_additions']===1
        &&$lifecycleRecovery['runtime_removals']===1
        &&$lifecycleRecovery['transition_plan_sha256']===$lifecyclePreflight['transition_plan_sha256'],
        'Rollback readiness binds same add/remove plan and exact previous stage');
    $lifecycleRehearsal=SourceTransitionRehearsal::inspect(
        $installed,$execStage,$lifecycleStage,$executableZip,$execJson,$execSig,
        $lifecycleZip,$lifecycleJson,$lifecycleSig,$trusted
    );
    $check($lifecycleRehearsal['forward_operations']===3
        &&$lifecycleRehearsal['inverse_operations']===3
        &&$lifecycleRehearsal['candidate_source_verified']===true
        &&$lifecycleRehearsal['baseline_source_restored']===true,
        'Disposable rehearsal applies and reverses complete signed add/remove lifecycle');
    $lifecycleManifestPath=$tmp.'/lifecycle.manifest.json';
    $lifecycleSigPath=$tmp.'/lifecycle.sig';
    file_put_contents($lifecycleManifestPath,$lifecycleJson);chmod($lifecycleManifestPath,0600);
    file_put_contents($lifecycleSigPath,$lifecycleSig);chmod($lifecycleSigPath,0600);
    $lifecycleLease=\AdultCore\Release\SourceOperationLease::acquire($installed,$coord);
    $lifecycleToken=$lifecycleLease['release_token'];
    \AdultCore\Release\SourceUpdateMaintenance::begin($installed,$coord,$lifecycleToken);
    $lifecycleTokenPath=$tmp.'/lifecycle-token';
    file_put_contents($lifecycleTokenPath,$lifecycleToken);chmod($lifecycleTokenPath,0600);
    $lifecycleCli=static function(string $action,bool $confirm=false) use(
        $execStage,$installed,$coord,$lifecycleStage,$executableZip,$execManifestPath,$execSigPath,
        $lifecycleZip,$lifecycleManifestPath,$lifecycleSigPath,$pubPath,$lifecycleTokenPath
    ):array{
        $arguments=[
            $action,$installed,$coord,$execStage,$lifecycleStage,$executableZip,$execManifestPath,$execSigPath,
            $lifecycleZip,$lifecycleManifestPath,$lifecycleSigPath,$pubPath,
        ];
        if($confirm){
            $arguments[]='--confirm-source-serving-stopped';
            $arguments[]='--confirm-manual-database-compatibility-review';
        }
        $command=escapeshellarg(PHP_BINARY).' '
            .escapeshellarg($execStage.'/scripts/source-transition-journal.php').' '
            .implode(' ',array_map('escapeshellarg',$arguments))
            .' < '.escapeshellarg($lifecycleTokenPath).' 2>&1';
        $lines=[];$exit=0;exec($command,$lines,$exit);
        return [$exit,implode("\n",$lines)];
    };
    [$lifecycleExit,$lifecycleOutput]=$lifecycleCli('prepare');
    $check($lifecycleExit===0&&str_contains($lifecycleOutput,'"state": "prepared_no_source_writes"'),
        'Signed baseline-stage CLI prepares executable file lifecycle journal');
    $lifecycleReceipt=file_get_contents($journalPath);
    foreach(['src/Support/LifecycleAdded.php','src/Support/SiteHealth.php'] as $index=>$expected){
        [$lifecycleExit,$lifecycleOutput]=$lifecycleCli('forward-executable-step',true);
        $check($lifecycleExit===0
            &&str_contains($lifecycleOutput,'"applied_path": "'.$expected.'"')
            &&str_contains($lifecycleOutput,'"replacement_only_transition": false')
            &&str_contains($lifecycleOutput,'"source_file_additions": 1')
            &&str_contains($lifecycleOutput,'"source_file_removals": 1')
            &&str_contains($lifecycleOutput,'"source_filesystem_writers_quiesced": false')
            &&file_get_contents($journalPath)===$lifecycleReceipt,
            'One signed executable file lifecycle operation executes at step '.($index+1));
    }
    $check(is_file($installed.'/src/Support/LifecycleAdded.php')
        &&!file_exists($installed.'/src/Support/SiteHealth.php')
        &&str_contains($lifecycleCli('inspect-interruption')[1],'"applied_operations_observed": 2'),
        'Interrupted addition and removal prefix is exactly classifiable');
    foreach(['src/Support/SiteHealth.php','src/Support/LifecycleAdded.php'] as $expected){
        [$lifecycleExit,$lifecycleOutput]=$lifecycleCli('rollback-executable-step',true);
        $check($lifecycleExit===0&&str_contains($lifecycleOutput,'"reversed_path": "'.$expected.'"'),
            'Executable lifecycle inverse restores signed prior state for '.$expected);
    }
    $check(!file_exists($installed.'/src/Support/LifecycleAdded.php')
        &&hash_file('sha256',$installed.'/src/Support/SiteHealth.php')===hash_file('sha256',$execStage.'/src/Support/SiteHealth.php')
        &&file_get_contents($installed.'/VERSION')==="0.8.13-executable-dev\n"
        &&file_get_contents($journalPath)===$lifecycleReceipt,
        'Lifecycle rollback restores removed bytes, deletes addition and retains receipt');
    foreach(['src/Support/LifecycleAdded.php','src/Support/SiteHealth.php','VERSION'] as $expected){
        [$lifecycleExit,$lifecycleOutput]=$lifecycleCli('forward-executable-step',true);
        $check($lifecycleExit===0&&str_contains($lifecycleOutput,'"applied_path": "'.$expected.'"'),
            'Complete lifecycle transition follows signed ordering with VERSION last');
    }
    [$lifecycleExit,$lifecycleOutput]=$lifecycleCli('finalize-executable-transition',true);
    $check($lifecycleExit===0
        &&str_contains($lifecycleOutput,'"executable_transition_finalized": true')
        &&str_contains($lifecycleOutput,'"replacement_only_transition": false')
        &&str_contains($lifecycleOutput,'"signed_directory_topology_unchanged": true')
        &&str_contains($lifecycleOutput,'"source_file_additions": 1')
        &&str_contains($lifecycleOutput,'"source_file_removals": 1')
        &&str_contains($lifecycleOutput,'"source_filesystem_writers_quiesced": false')
        &&!file_exists($journalPath),
        'Exact signed executable file lifecycle candidate finalizes without overstating host evidence');
    \AdultCore\Release\SourceUpdateMaintenance::end($installed,$coord,$lifecycleToken);
    \AdultCore\Release\SourceOperationLease::release($installed,$coord,$lifecycleToken);
    $check(file_get_contents($installed.'/VERSION')==="0.8.14-lifecycle-dev\n"
        &&hash_file('sha256',$installed.'/src/Support/LifecycleAdded.php')===hash_file('sha256',$lifecycleStage.'/src/Support/LifecycleAdded.php')
        &&!file_exists($installed.'/src/Support/SiteHealth.php')
        &&file_get_contents($installed.'/config/license.php')===$customerBefore,
        'Finalized file lifecycle reopens only after explicit maintenance end and preserves customer config');

    // Build a signed baseline with one protocol-owned directory, then move to
    // a candidate that creates a different directory and retires the old one.
    // This exercises real journal prefixes, rollback and VERSION-last commit.
    $directoryBaselineZip=$tmp.'/directory-baseline.zip';copy($lifecycleZip,$directoryBaselineZip);
    $legacyBytes="<?php\n\ndeclare(strict_types=1);\n\nfinal class RetiredDirectoryFixture {}\n";
    $zip=new ZipArchive();
    if($zip->open($directoryBaselineZip)!==true)throw new RuntimeException('Directory baseline ZIP missing.');
    $zip->addFromString('src/RetireFixture/Legacy.php',$legacyBytes);
    $zip->setExternalAttributesName('src/RetireFixture/Legacy.php',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->close();
    $directoryBaselineJson=SourceArchive::manifestJson($directoryBaselineZip);
    openssl_sign($directoryBaselineJson,$directoryBaselineSigBytes,$key,OPENSSL_ALGO_SHA256);
    $directoryBaselineSig=base64_encode($directoryBaselineSigBytes);
    $directoryBaselineStage=$tmp.'/directory-baseline-stage';
    SourceStage::prepare($installed,$directoryBaselineZip,$directoryBaselineJson,
        $directoryBaselineSig,$trusted,$directoryBaselineStage);
    if(!mkdir($installed.'/src/RetireFixture',0755)||!chmod($installed.'/src/RetireFixture',0755)
        ||file_put_contents($installed.'/src/RetireFixture/Legacy.php',$legacyBytes)!==strlen($legacyBytes)
        ||!chmod($installed.'/src/RetireFixture/Legacy.php',0644))
        throw new RuntimeException('Cannot construct installed directory lifecycle baseline.');

    $directoryCandidateZip=$tmp.'/directory-candidate.zip';copy($directoryBaselineZip,$directoryCandidateZip);
    $createdBytes="<?php\n\ndeclare(strict_types=1);\n\nfinal class CreatedDirectoryFixture {}\n";
    $zip=new ZipArchive();
    if($zip->open($directoryCandidateZip)!==true)throw new RuntimeException('Directory candidate ZIP missing.');
    $zip->addFromString('VERSION',"0.8.15-directory-dev\n");
    $zip->setExternalAttributesName('VERSION',ZipArchive::OPSYS_UNIX,0100644<<16);
    if(!$zip->deleteName('src/RetireFixture/Legacy.php'))
        throw new RuntimeException('Directory retirement fixture missing.');
    $zip->addFromString('src/CreatedFixture/Added.php',$createdBytes);
    $zip->setExternalAttributesName('src/CreatedFixture/Added.php',ZipArchive::OPSYS_UNIX,0100644<<16);
    $zip->close();
    $directoryCandidateJson=SourceArchive::manifestJson($directoryCandidateZip);
    openssl_sign($directoryCandidateJson,$directoryCandidateSigBytes,$key,OPENSSL_ALGO_SHA256);
    $directoryCandidateSig=base64_encode($directoryCandidateSigBytes);
    $directoryCandidateStage=$tmp.'/directory-candidate-stage';
    SourceStage::prepare($installed,$directoryCandidateZip,$directoryCandidateJson,
        $directoryCandidateSig,$trusted,$directoryCandidateStage);

    $directoryPreflight=SourceUpdatePreflight::inspect(
        $installed,$directoryCandidateStage,
        $directoryBaselineZip,$directoryBaselineJson,$directoryBaselineSig,
        $directoryCandidateZip,$directoryCandidateJson,$directoryCandidateSig,$trusted
    );
    $directoryPlan=$directoryPreflight['transition_plan'];
    $directoryOperations=array_column($directoryPlan['operations'],null,'path');
    $directoryOrder=array_column($directoryPlan['operations'],'path');
    $check($directoryPlan['schema']==='adult-core-source-transition-plan-v3'
        &&$directoryPreflight['would_create_directories']===['src/CreatedFixture']
        &&$directoryPreflight['would_remove_directories']===['src/RetireFixture']
        &&$directoryOrder===['src/CreatedFixture','src/CreatedFixture/Added.php',
            'src/RetireFixture/Legacy.php','src/RetireFixture','VERSION']
        &&$directoryOperations['src/CreatedFixture']['inverse']==='remove_created_directory'
        &&$directoryOperations['src/RetireFixture']['inverse']==='restore_removed_directory'
        &&$directoryOperations['src/CreatedFixture']['directory_mode']===0755
        &&$directoryOperations['src/RetireFixture']['directory_mode']===0755,
        'Plan v3 orders directory creation parent-first, retirement child-first and VERSION last');
    $directoryReadiness=SourceRollbackReadiness::inspect(
        $installed,$directoryBaselineStage,$directoryCandidateStage,
        $directoryBaselineZip,$directoryBaselineJson,$directoryBaselineSig,
        $directoryCandidateZip,$directoryCandidateJson,$directoryCandidateSig,$trusted
    );
    $check($directoryReadiness['runtime_directory_creations']===1
        &&$directoryReadiness['runtime_directory_removals']===1
        &&$directoryReadiness['transition_plan_sha256']===$directoryPreflight['transition_plan_sha256'],
        'Rollback readiness binds one managed directory creation and retirement');
    $directoryRehearsal=SourceTransitionRehearsal::inspect(
        $installed,$directoryBaselineStage,$directoryCandidateStage,
        $directoryBaselineZip,$directoryBaselineJson,$directoryBaselineSig,
        $directoryCandidateZip,$directoryCandidateJson,$directoryCandidateSig,$trusted
    );
    $directoryCreateInterruption=SourceTransitionRehearsal::inspect(
        $installed,$directoryBaselineStage,$directoryCandidateStage,
        $directoryBaselineZip,$directoryBaselineJson,$directoryBaselineSig,
        $directoryCandidateZip,$directoryCandidateJson,$directoryCandidateSig,$trusted,1
    );
    $directoryRetireInterruption=SourceTransitionRehearsal::inspect(
        $installed,$directoryBaselineStage,$directoryCandidateStage,
        $directoryBaselineZip,$directoryBaselineJson,$directoryBaselineSig,
        $directoryCandidateZip,$directoryCandidateJson,$directoryCandidateSig,$trusted,3
    );
    $check($directoryRehearsal['forward_operations']===5
        &&$directoryRehearsal['inverse_operations']===5
        &&$directoryRehearsal['baseline_source_restored']===true
        &&$directoryCreateInterruption['interrupted_after_operations']===1
        &&$directoryCreateInterruption['baseline_source_restored']===true
        &&$directoryRetireInterruption['interrupted_after_operations']===3
        &&$directoryRetireInterruption['baseline_source_restored']===true,
        'Disposable rehearsal reverses complete and interrupted directory lifecycle prefixes');

    $directoryBaselineManifestPath=$tmp.'/directory-baseline.manifest.json';
    $directoryBaselineSigPath=$tmp.'/directory-baseline.sig';
    $directoryCandidateManifestPath=$tmp.'/directory-candidate.manifest.json';
    $directoryCandidateSigPath=$tmp.'/directory-candidate.sig';
    file_put_contents($directoryBaselineManifestPath,$directoryBaselineJson);chmod($directoryBaselineManifestPath,0600);
    file_put_contents($directoryBaselineSigPath,$directoryBaselineSig);chmod($directoryBaselineSigPath,0600);
    file_put_contents($directoryCandidateManifestPath,$directoryCandidateJson);chmod($directoryCandidateManifestPath,0600);
    file_put_contents($directoryCandidateSigPath,$directoryCandidateSig);chmod($directoryCandidateSigPath,0600);
    $directoryLease=\AdultCore\Release\SourceOperationLease::acquire($installed,$coord);
    $directoryToken=$directoryLease['release_token'];
    \AdultCore\Release\SourceUpdateMaintenance::begin($installed,$coord,$directoryToken);
    $directoryTokenPath=$tmp.'/directory-token';
    file_put_contents($directoryTokenPath,$directoryToken);chmod($directoryTokenPath,0600);
    $directoryCli=static function(string $action,bool $confirm=false) use(
        $directoryBaselineStage,$installed,$coord,$directoryCandidateStage,
        $directoryBaselineZip,$directoryBaselineManifestPath,$directoryBaselineSigPath,
        $directoryCandidateZip,$directoryCandidateManifestPath,$directoryCandidateSigPath,
        $pubPath,$directoryTokenPath
    ):array{
        $arguments=[
            $action,$installed,$coord,$directoryBaselineStage,$directoryCandidateStage,
            $directoryBaselineZip,$directoryBaselineManifestPath,$directoryBaselineSigPath,
            $directoryCandidateZip,$directoryCandidateManifestPath,$directoryCandidateSigPath,$pubPath,
        ];
        if($confirm){
            $arguments[]='--confirm-source-serving-stopped';
            $arguments[]='--confirm-manual-database-compatibility-review';
        }
        $command=escapeshellarg(PHP_BINARY).' '
            .escapeshellarg($directoryBaselineStage.'/scripts/source-transition-journal.php').' '
            .implode(' ',array_map('escapeshellarg',$arguments))
            .' < '.escapeshellarg($directoryTokenPath).' 2>&1';
        $lines=[];$exit=0;exec($command,$lines,$exit);
        return [$exit,implode("\n",$lines)];
    };
    [$directoryExit,$directoryOutput]=$directoryCli('prepare');
    $check($directoryExit===0&&str_contains($directoryOutput,'"state": "prepared_no_source_writes"'),
        'Signed baseline-stage CLI prepares directory lifecycle journal');
    $directoryReceipt=file_get_contents($journalPath);
    foreach(array_slice($directoryOrder,0,4) as $index=>$expected){
        [$directoryExit,$directoryOutput]=$directoryCli('forward-executable-step',true);
        $check($directoryExit===0
            &&str_contains($directoryOutput,'"applied_path": "'.$expected.'"')
            &&str_contains($directoryOutput,'"source_directory_creations": 1')
            &&str_contains($directoryOutput,'"source_directory_removals": 1')
            &&str_contains($directoryOutput,'"signed_directory_topology_unchanged": false')
            &&str_contains($directoryOutput,'"source_filesystem_writers_quiesced": false')
            &&file_get_contents($journalPath)===$directoryReceipt,
            'One signed directory lifecycle operation executes at step '.($index+1));
        if($index===0){
            $check(is_dir($installed.'/src/CreatedFixture')
                &&(fileperms($installed.'/src/CreatedFixture')&07777)===0755
                &&!file_exists($installed.'/src/CreatedFixture/Added.php')
                &&str_contains($directoryCli('inspect-interruption')[1],'"applied_operations_observed": 1'),
                'Empty created directory is a durable ordered transition prefix');
        }
        if($index===2){
            $check(is_dir($installed.'/src/RetireFixture')
                &&!file_exists($installed.'/src/RetireFixture/Legacy.php')
                &&str_contains($directoryCli('inspect-interruption')[1],'"applied_operations_observed": 3'),
                'Empty retired directory remains classifiable before its explicit removal');
        }
    }
    $check(!file_exists($installed.'/src/RetireFixture')
        &&is_file($installed.'/src/CreatedFixture/Added.php'),
        'Forward prefix creates candidate directory bytes and retires baseline directory');
    foreach(array_reverse(array_slice($directoryOrder,0,4)) as $expected){
        [$directoryExit,$directoryOutput]=$directoryCli('rollback-executable-step',true);
        $check($directoryExit===0&&str_contains($directoryOutput,'"reversed_path": "'.$expected.'"'),
            'Directory lifecycle inverse restores signed prior state for '.$expected);
    }
    $check(!file_exists($installed.'/src/CreatedFixture')
        &&is_dir($installed.'/src/RetireFixture')
        &&(fileperms($installed.'/src/RetireFixture')&07777)===0755
        &&hash_file('sha256',$installed.'/src/RetireFixture/Legacy.php')
            ===hash_file('sha256',$directoryBaselineStage.'/src/RetireFixture/Legacy.php')
        &&file_get_contents($installed.'/VERSION')==="0.8.14-lifecycle-dev\n"
        &&file_get_contents($journalPath)===$directoryReceipt,
        'Directory rollback restores baseline directory mode and bytes and retains receipt');
    foreach($directoryOrder as $expected){
        [$directoryExit,$directoryOutput]=$directoryCli('forward-executable-step',true);
        $check($directoryExit===0&&str_contains($directoryOutput,'"applied_path": "'.$expected.'"'),
            'Complete directory lifecycle follows signed ordering through '.$expected);
    }
    [$directoryExit,$directoryOutput]=$directoryCli('finalize-executable-transition',true);
    $check($directoryExit===0
        &&str_contains($directoryOutput,'"executable_transition_finalized": true')
        &&str_contains($directoryOutput,'"signed_directory_topology_unchanged": false')
        &&str_contains($directoryOutput,'"source_directory_creations": 1')
        &&str_contains($directoryOutput,'"source_directory_removals": 1')
        &&str_contains($directoryOutput,'"source_filesystem_writers_quiesced": false')
        &&!file_exists($journalPath),
        'Exact signed directory lifecycle candidate finalizes without overstating writer evidence');
    \AdultCore\Release\SourceUpdateMaintenance::end($installed,$coord,$directoryToken);
    \AdultCore\Release\SourceOperationLease::release($installed,$coord,$directoryToken);
    $check(file_get_contents($installed.'/VERSION')==="0.8.15-directory-dev\n"
        &&is_dir($installed.'/src/CreatedFixture')
        &&(fileperms($installed.'/src/CreatedFixture')&07777)===0755
        &&hash_file('sha256',$installed.'/src/CreatedFixture/Added.php')
            ===hash_file('sha256',$directoryCandidateStage.'/src/CreatedFixture/Added.php')
        &&!file_exists($installed.'/src/RetireFixture')
        &&file_get_contents($installed.'/config/license.php')===$customerBefore,
        'Finalized directory lifecycle reopens only after maintenance end and preserves customer config');
    echo "Passed {$checks} signed runtime source, rollback material and private staging verification checks.\n";
} finally {
    $remove($tmp);
}
