<?php

declare(strict_types=1);

namespace AdultCore\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Offline SOURCE-ONLY rehearsal in a freshly allocated private temporary tree.
 *
 * Copies the independently signed baseline, applies the authenticated
 * transition plan to that disposable copy, validates all candidate bytes,
 * reverses the plan and validates the entire original baseline again.
 *
 * This NEVER writes the installed site, either signed stage, the database,
 * the operator lease or any maintenance marker. It is not activation,
 * database rollback, crash recovery, or production authorization.
 */
final class SourceTransitionRehearsal
{
    private const MAX_SCAN_ENTRIES = 5000;

    /** @return array<string,mixed> */
    public static function inspect(
        string $installedRoot,
        string $previousStage,
        string $candidateStage,
        string $previousZip,
        string $previousManifest,
        string $previousSignature,
        string $candidateZip,
        string $candidateManifest,
        string $candidateSignature,
        string $trustedPublicKey,
        ?int $simulateInterruptAfter = null
    ): array {
        // Authentication and installed-baseline integrity come FIRST.
        $baseline = SourceRollbackReadiness::inspect(
            $installedRoot, $previousStage, $candidateStage,
            $previousZip, $previousManifest, $previousSignature,
            $candidateZip, $candidateManifest, $candidateSignature, $trustedPublicKey
        );
        $preflight = SourceUpdatePreflight::inspect(
            $installedRoot, $candidateStage,
            $previousZip, $previousManifest, $previousSignature,
            $candidateZip, $candidateManifest, $candidateSignature, $trustedPublicKey
        );
        if (!hash_equals($baseline['transition_plan_sha256'], $preflight['transition_plan_sha256'])
            || $preflight['ready_for_activation'] !== false
            || $baseline['ready_for_activation'] !== false) {
            throw new RuntimeException('Signed rehearsal source plan is inconsistent.');
        }
        $prior = self::runtimeMap(SourceArchive::verifiedInventory(
            $previousZip, $previousManifest, $previousSignature, $trustedPublicKey
        )['files']);
        $next = self::runtimeMap(SourceArchive::verifiedInventory(
            $candidateZip, $candidateManifest, $candidateSignature, $trustedPublicKey
        )['files']);
        $plan = $preflight['transition_plan'];
        if (($plan['source_only'] ?? null) !== true
            || ($plan['execution_authorized'] ?? null) !== false
            || ($plan['rollback_order'] ?? null) !== array_reverse(array_column($plan['operations'], 'path'))
            || ($plan['operations'][count($plan['operations']) - 1]['path'] ?? null) !== 'VERSION') {
            throw new RuntimeException('Signed rehearsal plan has an invalid transition order.');
        }

        // An interruption can only occur after one or more source writes
        // but BEFORE the signed final VERSION marker. No partial run may
        // report the candidate inventory as fully deployed.
        $plannedCount = count($plan['operations']);
        if ($simulateInterruptAfter !== null
            && ($simulateInterruptAfter < 1 || $simulateInterruptAfter >= $plannedCount)) {
            throw new RuntimeException('Interruption point must precede VERSION source commit.');
        }

        $site = realpath($installedRoot);
        $old = realpath($previousStage);
        $new = realpath($candidateStage);
        if ($site === false || $old === false || $new === false) {
            throw new RuntimeException('Signed rehearsal input directory is missing.');
        }
        $parent = realpath(sys_get_temp_dir());
        if ($parent === false || $parent === '/' || !is_dir($parent)) {
            throw new RuntimeException('Private rehearsal temporary parent is missing.');
        }
        $scratch = $parent . '/ac-source-rehearsal-' . bin2hex(random_bytes(16));
        if (!@mkdir($scratch, 0700)) {
            throw new RuntimeException('Cannot allocate disposable source rehearsal.');
        }
        try {
            if (!chmod($scratch, 0700)) {
                throw new RuntimeException('Cannot secure source rehearsal directory.');
            }
            // Only runtime files, never web installer, customer config, modules
            // or the original signed stages, enter the disposable copy.
            foreach ($prior as $path => $sha) {
                self::copySigned($old . '/' . $path, $scratch, $path, $sha, null);
            }
            self::verifyInventory($scratch, $prior);
            $applied = [];
            foreach ($plan['operations'] as $operation) {
                $path = $operation['path'];
                $directoryOperation=in_array($operation['operation'],['create_directory','remove_directory'],true);
                $removal = $operation['operation'] === 'remove';
                if (!$directoryOperation && (($removal && (isset($next[$path]) || $operation['after_sha256'] !== null))
                    || (!$removal && (!isset($next[$path])
                        || !is_string($operation['after_sha256'])
                        || !hash_equals($next[$path], $operation['after_sha256']))))) {
                    throw new RuntimeException('Candidate operation does not match signed source.');
                }
                if ($operation['operation'] === 'create_directory') {
                    RehearsalSourceMutation::createDirectory($scratch,$path);
                } elseif ($operation['operation'] === 'remove_directory') {
                    RehearsalSourceMutation::removeDirectory($scratch,$path);
                } elseif ($operation['operation'] === 'add') {
                    if (isset($prior[$path]) || $operation['before_sha256'] !== null
                        || file_exists($scratch . '/' . $path)
                        || is_link($scratch . '/' . $path)) {
                        throw new RuntimeException('Source rehearsal addition conflicts with baseline.');
                    }
                    self::copySigned($new . '/' . $path, $scratch, $path, $next[$path], null);
                } elseif ($operation['operation'] === 'replace') {
                    if (!isset($prior[$path])
                        || !hash_equals($prior[$path], (string)$operation['before_sha256'])) {
                        throw new RuntimeException('Source rehearsal replacement differs from baseline.');
                    }
                    self::verifyFile($scratch . '/' . $path, $prior[$path]);
                    self::copySigned($new . '/' . $path, $scratch, $path, $next[$path], $prior[$path]);
                } elseif ($operation['operation'] === 'remove') {
                    if (!isset($prior[$path]) || $operation['before_sha256'] === null
                        || !hash_equals($prior[$path], (string)$operation['before_sha256'])) {
                        throw new RuntimeException('Source rehearsal removal differs from baseline.');
                    }
                    RehearsalSourceMutation::remove($scratch,$path,$prior[$path]);
                } else {
                    throw new RuntimeException('Unexpected signed source operation.');
                }
                $applied[] = $path;
                if ($simulateInterruptAfter !== null && count($applied) === $simulateInterruptAfter) {
                    break; // Simulated crash: a disposable copy only.
                }
            }
            $intermediate = $prior;
            $intermediateDirectories=array_fill_keys(self::runtimeDirectories($prior),true);
            $operationByPath=array_column($plan['operations'],null,'path');
            foreach ($applied as $path) {
                $operation=$operationByPath[$path];
                if($operation['operation']==='create_directory')$intermediateDirectories[$path]=true;
                elseif($operation['operation']==='remove_directory')unset($intermediateDirectories[$path]);
                elseif (isset($next[$path])) $intermediate[$path] = $next[$path];
                else unset($intermediate[$path]);
            }
            self::verifyInventory($scratch, $intermediate,array_keys($intermediateDirectories));
            if ($simulateInterruptAfter === null) {
                self::verifyInventory($scratch, $next,self::runtimeDirectories($next));
            } elseif (!hash_equals($prior['VERSION'], $intermediate['VERSION'])) {
                throw new RuntimeException('Interrupted source rehearsal advanced VERSION prematurely.');
            }
            // Only undo operations actually applied. Preserve the exact
            // inverse ordering from the authenticated signed plan.
            $operations = $operationByPath;
            $rollbackPaths = $simulateInterruptAfter === null
                ? $plan['rollback_order']
                : array_values(array_intersect($plan['rollback_order'], $applied));
            foreach ($rollbackPaths as $path) {
                $operation = $operations[$path] ?? null;
                if (!is_array($operation)) {
                    throw new RuntimeException('Rehearsal rollback operation is missing.');
                }
                if ($operation['inverse']==='remove_created_directory'
                    &&$operation['operation']==='create_directory') {
                    RehearsalSourceMutation::removeDirectory($scratch,$path);
                } elseif ($operation['inverse']==='restore_removed_directory'
                    &&$operation['operation']==='remove_directory') {
                    RehearsalSourceMutation::createDirectory($scratch,$path);
                } elseif ($operation['inverse'] === 'remove_added_file'
                    && !isset($prior[$path]) && $operation['operation'] === 'add') {
                    self::verifyFile($scratch . '/' . $path, $next[$path]);
                    RehearsalSourceMutation::remove($scratch,$path,$next[$path]);
                } elseif ($operation['inverse'] === 'restore_baseline_file'
                    && $operation['operation'] === 'replace' && isset($prior[$path])) {
                    self::verifyFile($scratch . '/' . $path, $next[$path]);
                    self::copySigned($old . '/' . $path, $scratch, $path, $prior[$path], $next[$path]);
                } elseif ($operation['inverse'] === 'restore_removed_file'
                    && $operation['operation'] === 'remove' && isset($prior[$path])
                    && !isset($next[$path]) && !file_exists($scratch.'/'.$path)
                    && !is_link($scratch.'/'.$path)) {
                    self::copySigned($old.'/'.$path,$scratch,$path,$prior[$path],null);
                } else {
                    throw new RuntimeException('Rehearsal rollback inverse is inconsistent.');
                }
            }
            self::verifyInventory($scratch, $prior,self::runtimeDirectories($prior));
            // Do not report success if the actual installed source drifted
            // during the offline exercise. This does not freeze live writes.
            $rechecked = SourceUpdatePreflight::inspect(
                $installedRoot, $candidateStage,
                $previousZip, $previousManifest, $previousSignature,
                $candidateZip, $candidateManifest, $candidateSignature, $trustedPublicKey
            );
            if (!hash_equals($preflight['transition_plan_sha256'], $rechecked['transition_plan_sha256'])) {
                throw new RuntimeException('Installed source changed during rehearsal.');
            }
            return [
                'schema' => 'adult-core-source-transition-rehearsal-v1',
                'read_only_installed' => true,
                'disposable_source_copy_only' => true,
                'signed_source_plan_sha256' => $preflight['transition_plan_sha256'],
                'baseline_version' => $preflight['installed_version'],
                'candidate_version' => $preflight['candidate_version'],
                'forward_files_verified' => $simulateInterruptAfter === null ? count($next) : 0,
                'reversed_files_verified' => count($prior),
                'forward_operations' => count($applied),
                'inverse_operations' => count($rollbackPaths),
                'interruption_simulated' => $simulateInterruptAfter !== null,
                'interrupted_after_operations' => $simulateInterruptAfter,
                'interrupted_before_version_commit' => $simulateInterruptAfter !== null,
                'intermediate_source_verified' => true,
                'candidate_source_verified' => $simulateInterruptAfter === null,
                'baseline_source_restored' => true,
                'installed_source_rechecked' => true,
                'database_writers_quiesced' => false,
                'database_rollback_verified' => false,
                'production_host_verified' => false,
                'ready_for_activation' => false,
                'rollback_implemented' => false,
            ];
        } finally {
            self::deleteDisposable($scratch);
        }
    }


    /**
     * Reconstruct an authenticated observed transition prefix in an isolated
     * copy and reverse it. No installed runtime or signed stage is modified.
     * The caller (journal) owns the source maintenance lock throughout.
     */
    public static function rehearseObserved(
        string $installedRoot, string $previousStage, string $candidateStage,
        string $oldZip, string $oldManifest, string $oldSignature,
        string $newZip, string $newManifest, string $newSignature,
        string $trustedKey, array $expectedObservation
    ): array {
        $observe = static fn() => SourceUpdatePreflight::inspectInterrupted(
            $installedRoot,$candidateStage,$oldZip,$oldManifest,$oldSignature,
            $newZip,$newManifest,$newSignature,$trustedKey
        );
        $observed = $observe();
        if ($observed !== $expectedObservation) {
            throw new RuntimeException('Observed source changed before recovery rehearsal.');
        }
        $old = realpath($previousStage);
        $new = realpath($candidateStage);
        $site = realpath($installedRoot);
        if ($old === false || $new === false || $site === false
            || is_link($previousStage) || is_link($candidateStage)
            || $old === $new || $old === $site || $new === $site
            || str_starts_with($old,$site.'/') || str_starts_with($site,$old.'/')
            || str_starts_with($old,$new.'/') || str_starts_with($new,$old.'/')) {
            throw new RuntimeException('Recovery rehearsal requires independent private stages.');
        }
        $verified = SourceStageVerifier::verify(
            $previousStage,$oldZip,$oldManifest,$oldSignature,$trustedKey
        );
        if ($verified['stage_verified'] !== true || $verified['ready_for_install'] !== false) {
            throw new RuntimeException('Recovery baseline stage not verified.');
        }
        $prior = self::runtimeMap(SourceArchive::verifiedInventory(
            $oldZip,$oldManifest,$oldSignature,$trustedKey)['files']);
        $next = self::runtimeMap(SourceArchive::verifiedInventory(
            $newZip,$newManifest,$newSignature,$trustedKey)['files']);
        $plan=ExecutableSourceRollback::filePlan(
            SourceArchive::verifiedInventory($oldZip,$oldManifest,$oldSignature,$trustedKey)['files'],
            SourceArchive::verifiedInventory($newZip,$newManifest,$newSignature,$trustedKey)['files']
        );
        $operations=array_column($plan,null,'path');
        $inverse = $observed['inverse_review_order'];
        $mixed = $prior;
        $mixedDirectories=array_fill_keys(self::runtimeDirectories($prior),true);
        foreach ($inverse as $path) {
            $operation=$operations[$path]??null;
            if(!is_array($operation))throw new RuntimeException('Unknown recovery operation.');
            if($operation['operation']==='create_directory')$mixedDirectories[$path]=true;
            elseif($operation['operation']==='remove_directory')unset($mixedDirectories[$path]);
            elseif (isset($next[$path])) $mixed[$path] = $next[$path];
            elseif (isset($prior[$path])) unset($mixed[$path]);
            else throw new RuntimeException('Unknown recovery operation.');
        }
        $parent = realpath(sys_get_temp_dir());
        if ($parent === false || $parent === '/' || $parent === $site
            || str_starts_with($parent,$site.'/') || $parent === $old || $parent === $new
            || str_starts_with($parent,$old.'/') || str_starts_with($parent,$new.'/')) {
            throw new RuntimeException('Recovery rehearsal temporary parent is unsafe.');
        }
        $scratch = $parent.'/ac-source-recovery-'.bin2hex(random_bytes(16));
        if (!@mkdir($scratch,0700)) throw new RuntimeException('Cannot allocate recovery rehearsal.');
        try {
            if (!chmod($scratch,0700)) throw new RuntimeException('Cannot secure recovery rehearsal.');
            foreach ($mixed as $path=>$sha) {
                $stage = in_array($path,$inverse,true) ? $new : $old;
                self::copySigned($stage.'/'.$path,$scratch,$path,$sha,null);
            }
            self::ensureDirectories($scratch,array_keys($mixedDirectories));
            self::verifyInventory($scratch,$mixed,array_keys($mixedDirectories));
            foreach ($inverse as $path) {
                $operation=$operations[$path];
                if($operation['operation']==='create_directory'){
                    RehearsalSourceMutation::removeDirectory($scratch,$path);
                }elseif($operation['operation']==='remove_directory'){
                    RehearsalSourceMutation::createDirectory($scratch,$path);
                }elseif (isset($next[$path])) self::verifyFile($scratch.'/'.$path,$next[$path]);
                if(in_array($operation['operation'],['create_directory','remove_directory'],true)){
                    continue;
                }elseif (isset($prior[$path],$next[$path])) {
                    self::copySigned($old.'/'.$path,$scratch,$path,$prior[$path],$next[$path]);
                } elseif (isset($next[$path])) {
                    RehearsalSourceMutation::remove($scratch,$path,$next[$path]);
                } elseif (isset($prior[$path]) && !file_exists($scratch.'/'.$path)
                    && !is_link($scratch.'/'.$path)) {
                    self::copySigned($old.'/'.$path,$scratch,$path,$prior[$path],null);
                } else {
                    throw new RuntimeException('Unknown recovery inverse operation.');
                }
            }
            self::verifyInventory($scratch,$prior,self::runtimeDirectories($prior));
            if ($observe() !== $observed) {
                throw new RuntimeException('Observed source changed during recovery rehearsal.');
            }
            return [
                'disposable_recovery_rehearsal_passed'=>true,
                'inverse_operations_rehearsed'=>count($inverse),
                'baseline_files_verified_after_rehearsal'=>count($prior),
                'installed_source_rechecked'=>true,
            ];
        } finally { self::deleteDisposable($scratch); }
    }

    /** @param list<array{path:string,sha256:string}> $records
     * @return array<string,string> */
    private static function runtimeMap(array $records): array
    {
        $map = [];
        foreach ($records as $entry) {
            if (SourceUpdatePreflight::runtimePath($entry['path'])) {
                $map[$entry['path']] = $entry['sha256'];
            }
        }
        ksort($map, SORT_STRING);
        return $map;
    }

    private static function verifyFile(string $path, string $sha): int
    {
        $file = SourceStageVerifier::inspectPrivateFile($path, SourceArchive::MAX_ENTRY_BYTES);
        if (!hash_equals($sha, $file['sha256'])) {
            throw new RuntimeException('Rehearsal file differs from independently signed source.');
        }
        return $file['size'];
    }

    private static function copySigned(
        string $source, string $root, string $relative, string $expected, ?string $before
    ): void {
        RehearsalSourceMutation::write($source,$root,$relative,$expected,$before);
    }

    /** @param array<string,string> $expected @param ?list<string> $expectedDirectoryList */
    private static function verifyInventory(
        string $root, array $expected, ?array $expectedDirectoryList=null
    ): void
    {
        $directories = $expectedDirectoryList===null
            ? [] : array_fill_keys($expectedDirectoryList,true);
        $bytes = 0;
        foreach ($expected as $relative => $sha) {
            $parts = explode('/', $relative);
            array_pop($parts);
            $components = [];
            foreach ($parts as $part) {
                $components[] = $part;
                if($expectedDirectoryList===null)$directories[implode('/', $components)] = true;
            }
            $size = self::verifyFile($root . '/' . $relative, $sha);
            if ($bytes > SourceArchive::MAX_UNPACKED_BYTES - $size) {
                throw new RuntimeException('Rehearsed source exceeds signed archive size limit.');
            }
            $bytes += $size;
        }
        $seen = [];
        $seenDirectories = [];
        $count = 0;
        $tree = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($tree as $entry) {
            if (++$count > self::MAX_SCAN_ENTRIES || $entry->isLink()) {
                throw new RuntimeException('Rehearsed source contains excessive entries or a symlink.');
            }
            $relative = substr($entry->getPathname(), strlen($root) + 1);
            if ($entry->isDir()) {
                if (!isset($directories[$relative])) {
                    throw new RuntimeException('Rehearsed source includes unsigned directory.');
                }
                $seenDirectories[$relative] = true;
            } elseif (!$entry->isFile() || !isset($expected[$relative]) || isset($seen[$relative])) {
                throw new RuntimeException('Rehearsed source includes an unexpected file.');
            } else {
                $seen[$relative] = true;
            }
        }
        if (count($seen) !== count($expected)) {
            throw new RuntimeException('Rehearsed source file inventory is incomplete.');
        }
        if (count($seenDirectories) !== count($directories)) {
            throw new RuntimeException('Rehearsed source directory inventory is incomplete.');
        }
    }

    /** @param array<string,string> $files @return list<string> */
    private static function runtimeDirectories(array $files):array
    {
        $directories=[];
        foreach(array_keys($files) as $relative){
            $parts=explode('/',$relative);array_pop($parts);$prefix=[];
            foreach($parts as $part){$prefix[]=$part;$directories[implode('/',$prefix)]=true;}
        }
        $out=array_keys($directories);sort($out,SORT_STRING);return $out;
    }

    /** @param list<string> $directories */
    private static function ensureDirectories(string $root,array $directories):void
    {
        usort($directories,static fn(string $a,string $b):int=>
            (substr_count($a,'/')<=>substr_count($b,'/'))?:strcmp($a,$b));
        foreach($directories as $relative){
            $path=$root.'/'.$relative;
            if(!file_exists($path)&&!is_link($path))
                RehearsalSourceMutation::createDirectory($root,$relative);
        }
    }

    private static function deleteDisposable(string $root): void
    {
        if (is_link($root)) {
            throw new RuntimeException('Disposable rehearsal root unexpectedly changed.');
        }
        if (!is_dir($root)) return;
        $tree = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($tree as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                if (!rmdir($entry->getPathname())) {
                    throw new RuntimeException('Cannot remove disposable rehearsal directory.');
                }
            } elseif (!unlink($entry->getPathname())) {
                throw new RuntimeException('Cannot remove disposable rehearsal file.');
            }
        }
        if (!rmdir($root)) {
            throw new RuntimeException('Cannot remove disposable rehearsal root.');
        }
    }
}
