<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * Persistent PREPARED transaction receipt for an unchanged signed baseline.
 * Explicit static steps can mutate a restricted signed runtime prefix. An
 * immutable, independently verified baseline-stage tool may also add, replace
 * or remove executable runtime files and fixed-protocol managed directories
 * one operation at a time when the signed database contract is unchanged. An
 * eligible candidate may finalize and release the receipt while maintenance
 * remains held. Cancellation requires fresh verification of the same baseline,
 * both stages and exact plan.
 */
final class SourceTransitionJournal
{
    private const FILE = '/storage/.source-transition-journal';

    /** @return array<string,mixed> */
    public static function review(
        string $action, string $installedRoot, string $coordination,
        #[\SensitiveParameter] string $token,
        string $previousStage, string $candidateStage,
        string $oldZip, string $oldManifest, string $oldSignature,
        string $newZip, string $newManifest, string $newSignature,
        string $trustedKey, bool $sourceServingStopped = false,
        bool $databaseCompatibilityReviewed = false
    ): array {
        if (!in_array($action, ['prepare','inspect','cancel','inspect-interruption','rehearse-interruption',
            'rollback-static-step','forward-static-step','finalize-static-transition',
            'rollback-executable-step','forward-executable-step','finalize-executable-transition'], true)) {
            throw new RuntimeException('Unknown journal operation.');
        }
        if(in_array($action,['rollback-static-step','forward-static-step','finalize-static-transition',
            'rollback-executable-step','forward-executable-step','finalize-executable-transition'],true)
            &&(PHP_SAPI!=='cli'||!$sourceServingStopped))
            throw new RuntimeException('Explicit stopped source-serving acknowledgment required.');
        if(in_array($action,['rollback-executable-step','forward-executable-step',
            'finalize-executable-transition'],true)&&!$databaseCompatibilityReviewed)
            throw new RuntimeException('Explicit manual database compatibility review acknowledgment required.');
        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || is_link($installedRoot)) {
            throw new RuntimeException('Unsafe journal site root.');
        }
        $guard = SourceHttpRequestLock::exclusive($root);
        try {
            SourceUpdateMaintenance::assertOwnedMarker($root,$coordination,$token);
            $path = $root.self::FILE;
            $present = file_exists($path) || is_link($path);
            if (($action === 'prepare') === $present) {
                throw new RuntimeException('Journal already exists or is missing; no automatic recovery.');
            }
            if (in_array($action, ['inspect-interruption','rehearse-interruption','rollback-static-step',
                'forward-static-step','finalize-static-transition','rollback-executable-step',
                'forward-executable-step','finalize-executable-transition'], true)) {
                // A prepared receipt can bind a recognizable mixed runtime to
                // its original plan, but does not prove which process wrote it.
                $old = realpath($previousStage);
                $new = realpath($candidateStage);
                if ($old === false || $new === false || is_link($previousStage)
                    || is_link($candidateStage) || $old === $root || $new === $root
                    || $old === $new || str_starts_with($old,$root.'/')
                    || str_starts_with($root,$old.'/') || str_starts_with($new,$root.'/')
                    || str_starts_with($root,$new.'/') || str_starts_with($new,$old.'/')
                    || str_starts_with($old,$new.'/')) {
                    throw new RuntimeException('Recovery stages must be separate from installed source and each other.');
                }
                $prior = SourceStageVerifier::verify(
                    $previousStage,$oldZip,$oldManifest,$oldSignature,$trustedKey
                );
                $observed = SourceUpdatePreflight::inspectInterrupted(
                    $root,$candidateStage,$oldZip,$oldManifest,$oldSignature,
                    $newZip,$newManifest,$newSignature,$trustedKey
                );
                if ($prior['stage_verified'] !== true || $prior['ready_for_install'] !== false) {
                    throw new RuntimeException('Previous signed recovery stage could not be verified.');
                }
                $candidate = SourceArchive::verifiedInventory($newZip,$newManifest,$newSignature,$trustedKey);
                $report = [
                    'previous_version'=>$prior['version'],
                    'candidate_version'=>$candidate['version'],
                    'transition_plan_sha256'=>$observed['transition_plan_sha256'],
                ];
            } else {
                $report = SourceRollbackReadiness::inspect($root,$previousStage,$candidateStage,
                    $oldZip,$oldManifest,$oldSignature,$newZip,$newManifest,$newSignature,$trustedKey);
            }
            $record = [
                'schema'=>'adult-core-source-transition-journal-v1',
                'state'=>'prepared_no_source_writes',
                'site_sha256'=>hash('sha256',$root),
                'baseline_version'=>$report['previous_version'],
                'candidate_version'=>$report['candidate_version'],
                'transition_plan_sha256'=>$report['transition_plan_sha256'],
                'execution_authorized'=>false,
            ];
            $encoded = json_encode($record,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $record['owner_mac']=hash_hmac('sha256',$encoded,hex2bin($token));
            $bytes=json_encode($record,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
            if ($action==='prepare') {
                SourceFilesystemDurability::syncDirectory(dirname($path));
                $mask=umask(0077);
                try { $handle=@fopen($path,'x+b'); } finally { umask($mask); }
                if (!is_resource($handle)) throw new RuntimeException('Cannot create exclusive source journal.');
                try {
                    if (!chmod($path,0600)||fwrite($handle,$bytes)!==strlen($bytes)
                        ||!fflush($handle)||(function_exists('fsync')&&!fsync($handle))) {
                        throw new RuntimeException('Incomplete journal retained for manual recovery.');
                    }
                } finally { fclose($handle); }
                SourceFilesystemDurability::syncDirectory(dirname($path));
                // Reopen the durable receipt using the same private-file
                // rules as recovery before reporting a successful prepare.
                $stored=SourceStageVerifier::inspectPrivateFile($path,4096,true)['bytes'];
                if (!hash_equals($bytes,$stored)) {
                    throw new RuntimeException('Prepared source journal changed; retained for manual recovery.');
                }
            } else {
                $stored=SourceStageVerifier::inspectPrivateFile($path,4096,true)['bytes'];
                if (!hash_equals($bytes,$stored)) {
                    throw new RuntimeException('Source journal does not match reverified baseline, stages and lease.');
                }
                if ($action==='cancel') {
                    SourceFilesystemDurability::syncDirectory(dirname($path));
                    if (!unlink($path)) {
                        throw new RuntimeException('Cannot cancel prepared source journal.');
                    }
                    SourceFilesystemDurability::syncDirectory(dirname($path));
                }
            }
            if (in_array($action, ['inspect-interruption','rehearse-interruption','rollback-static-step',
                'forward-static-step','finalize-static-transition','rollback-executable-step',
                'forward-executable-step','finalize-executable-transition'], true)) {
                if (in_array($action,['rollback-executable-step','forward-executable-step',
                    'finalize-executable-transition'],true)) {
                    self::assertBaselineRecoveryTool($old);
                    $oldInventory=SourceArchive::verifiedInventory($oldZip,$oldManifest,$oldSignature,$trustedKey);
                    $newInventory=SourceArchive::verifiedInventory($newZip,$newManifest,$newSignature,$trustedKey);
                    $dbReview=self::assertExecutableContract($oldZip,$oldManifest,$oldSignature,
                        $newZip,$newManifest,$newSignature,$trustedKey);
                    $filePlan=ExecutableSourceRollback::filePlan(
                        $oldInventory['files'],$newInventory['files']
                    );
                    $replacementOnly=count(array_filter($filePlan,
                        static fn(array $operation):bool=>$operation['operation']!=='replace'))===0;
                    $additionCount=count(array_filter($filePlan,
                        static fn(array $operation):bool=>$operation['operation']==='add'));
                    $removalCount=count(array_filter($filePlan,
                        static fn(array $operation):bool=>$operation['operation']==='remove'));
                    $directoryCreationCount=count(array_filter($filePlan,
                        static fn(array $operation):bool=>$operation['operation']==='create_directory'));
                    $directoryRemovalCount=count(array_filter($filePlan,
                        static fn(array $operation):bool=>$operation['operation']==='remove_directory'));
                    $directoryTopologyUnchanged=$directoryCreationCount===0&&$directoryRemovalCount===0;
                    if ($action==='finalize-executable-transition') {
                        if(($observed['observed_source_state']??null)!=='candidate'
                            ||!is_int($observed['applied_operations_observed']??null)
                            ||!is_int($observed['planned_operations']??null)
                            ||$observed['applied_operations_observed']!==$observed['planned_operations']
                            ||$observed['planned_operations']!==count($filePlan))
                            throw new RuntimeException('Only the complete exact signed executable candidate may finalize.');
                        SourceUpdateMaintenance::assertOwnedMarker($root,$coordination,$token);
                        if(!hash_equals($bytes,SourceStageVerifier::inspectPrivateFile($path,4096,true)['bytes']))
                            throw new RuntimeException('Prepared receipt changed during executable finalization; retain maintenance.');
                        SourceFilesystemDurability::syncDirectory(dirname($path));
                        if(!unlink($path)||file_exists($path)||is_link($path))
                            throw new RuntimeException('Cannot release completed executable transition receipt; retain maintenance.');
                        SourceFilesystemDurability::syncDirectory(dirname($path));
                        $observed['journal_authenticated']=true;
                        $observed['read_only']=false;
                        return $observed+[
                            'executable_transition_finalized'=>true,
                            'candidate_source_verified'=>true,
                            'replacement_only_transition'=>$replacementOnly,
                            'signed_directory_topology_unchanged'=>$directoryTopologyUnchanged,
                            'source_file_additions'=>$additionCount,
                            'source_file_removals'=>$removalCount,
                            'source_directory_creations'=>$directoryCreationCount,
                            'source_directory_removals'=>$directoryRemovalCount,
                            'source_filesystem_writers_quiesced'=>false,
                            'publisher_signed_database_contract_unchanged'=>true,
                            'database_sensitive_source_changes'=>[],
                            'interrupted_before_version_commit'=>false,
                            'prepared_receipt_retained'=>false,
                            'maintenance_retained'=>true,
                            'source_serving_stop_operator_acknowledged'=>true,
                            'external_source_serving_stop_verified'=>false,
                            'independent_database_writers_stopped'=>false,
                            'external_pro_workers_quiesced'=>false,
                            'candidate_schema_compatibility_verified'=>false,
                            'manual_database_compatibility_review_operator_acknowledged'=>true,
                            'independent_database_compatibility_review_verified'=>false,
                            'database_migrations_executed'=>false,
                            'database_rollback_verified'=>false,
                            'source_transition_fsync_barriers_completed'=>true,
                            'power_loss_recovery_verified'=>false,
                            'production_ready'=>false,
                        ];
                    }
                    if ($action==='forward-executable-step') {
                        $count=$observed['applied_operations_observed'];
                        $applied=ExecutableSourceRollback::forwardOne(
                            $root,$new,$oldInventory['files'],$newInventory['files'],$observed
                        );
                        $after=SourceUpdatePreflight::inspectInterrupted($root,$candidateStage,
                            $oldZip,$oldManifest,$oldSignature,$newZip,$newManifest,$newSignature,$trustedKey);
                        if($after['transition_plan_sha256']!==$observed['transition_plan_sha256']
                            ||$after['applied_operations_observed']!==$count+1
                            ||$after['inverse_review_order']!==array_merge([$applied],$observed['inverse_review_order']))
                            throw new RuntimeException('Executable forward prefix changed unexpectedly; retain maintenance.');
                        self::assertReceiptUnchanged($root,$coordination,$token,$path,$bytes,'executable forward step');
                        $after['journal_authenticated']=true;
                        $after['read_only']=false;
                        return $after+[
                            'forward_executable_step_executed'=>true,'applied_path'=>$applied,
                            'replacement_only_transition'=>$replacementOnly,
                            'signed_directory_topology_unchanged'=>$directoryTopologyUnchanged,
                            'source_file_additions'=>$additionCount,
                            'source_file_removals'=>$removalCount,
                            'source_directory_creations'=>$directoryCreationCount,
                            'source_directory_removals'=>$directoryRemovalCount,
                            'source_filesystem_writers_quiesced'=>false,
                            'publisher_signed_database_contract_unchanged'=>true,
                            'database_sensitive_source_changes'=>$dbReview['db_sensitive_source_changes'],
                            'prepared_receipt_retained'=>true,'maintenance_retained'=>true,
                            'source_serving_stop_operator_acknowledged'=>true,
                            'external_source_serving_stop_verified'=>false,
                            'independent_database_writers_stopped'=>false,
                            'external_pro_workers_quiesced'=>false,
                            'manual_database_compatibility_review_operator_acknowledged'=>true,
                            'independent_database_compatibility_review_verified'=>false,
                            'source_transition_fsync_barriers_completed'=>true,
                            'power_loss_recovery_verified'=>false,
                            'production_ready'=>false,
                        ];
                    }
                    if ($action==='rollback-executable-step') {
                        $count=$observed['applied_operations_observed'];
                        $reversed=ExecutableSourceRollback::reverseOne(
                            $root,$old,$oldInventory['files'],$newInventory['files'],$observed
                        );
                        $after=SourceUpdatePreflight::inspectInterrupted($root,$candidateStage,
                            $oldZip,$oldManifest,$oldSignature,$newZip,$newManifest,$newSignature,$trustedKey);
                        if($after['transition_plan_sha256']!==$observed['transition_plan_sha256']
                            ||$after['applied_operations_observed']!==$count-1
                            ||$after['inverse_review_order']!==array_slice($observed['inverse_review_order'],1))
                            throw new RuntimeException('Executable rollback prefix changed unexpectedly; retain maintenance.');
                        self::assertReceiptUnchanged($root,$coordination,$token,$path,$bytes,'executable rollback step');
                        $after['journal_authenticated']=true;
                        $after['read_only']=false;
                        return $after+[
                            'rollback_executable_step_executed'=>true,'reversed_path'=>$reversed,
                            'replacement_only_transition'=>$replacementOnly,
                            'signed_directory_topology_unchanged'=>$directoryTopologyUnchanged,
                            'source_file_additions'=>$additionCount,
                            'source_file_removals'=>$removalCount,
                            'source_directory_creations'=>$directoryCreationCount,
                            'source_directory_removals'=>$directoryRemovalCount,
                            'source_filesystem_writers_quiesced'=>false,
                            'publisher_signed_database_contract_unchanged'=>true,
                            'database_sensitive_source_changes'=>$dbReview['db_sensitive_source_changes'],
                            'prepared_receipt_retained'=>true,'maintenance_retained'=>true,
                            'source_serving_stop_operator_acknowledged'=>true,
                            'external_source_serving_stop_verified'=>false,
                            'independent_database_writers_stopped'=>false,
                            'external_pro_workers_quiesced'=>false,
                            'manual_database_compatibility_review_operator_acknowledged'=>true,
                            'independent_database_compatibility_review_verified'=>false,
                            'source_transition_fsync_barriers_completed'=>true,
                            'power_loss_recovery_verified'=>false,
                            'production_ready'=>false,
                        ];
                    }
                }
                if ($action==='finalize-static-transition') {
                    $dbReview=SignedCandidateDbContract::compare($oldZip,$oldManifest,$oldSignature,
                        $newZip,$newManifest,$newSignature,$trustedKey);
                    if($dbReview['manual_database_compatibility_review_required']!==false)
                        throw new RuntimeException('Static finalization requires unchanged application and database contract.');
                    if(($observed['observed_source_state']??null)!=='candidate'
                        ||!is_int($observed['applied_operations_observed']??null)
                        ||!is_int($observed['planned_operations']??null)
                        ||$observed['applied_operations_observed']!==$observed['planned_operations'])
                        throw new RuntimeException('Only the complete exact signed static candidate may finalize.');
                    SourceUpdateMaintenance::assertOwnedMarker($root,$coordination,$token);
                    if(!hash_equals($bytes,SourceStageVerifier::inspectPrivateFile($path,4096,true)['bytes']))
                        throw new RuntimeException('Prepared receipt changed during static finalization; retain maintenance.');
                    SourceFilesystemDurability::syncDirectory(dirname($path));
                    if(!unlink($path)||file_exists($path)||is_link($path))
                        throw new RuntimeException('Cannot release completed static transition receipt; retain maintenance.');
                    SourceFilesystemDurability::syncDirectory(dirname($path));
                    $observed['journal_authenticated']=true;
                    $observed['read_only']=false;
                    return $observed+[
                        'static_transition_finalized'=>true,
                        'candidate_source_verified'=>true,
                        'interrupted_before_version_commit'=>false,
                        'prepared_receipt_retained'=>false,
                        'maintenance_retained'=>true,
                        'static_serving_stop_operator_acknowledged'=>true,
                        'external_static_serving_stop_verified'=>false,
                        'database_migrations_executed'=>false,
                        'database_rollback_verified'=>false,
                        'source_transition_fsync_barriers_completed'=>true,
                        'power_loss_recovery_verified'=>false,
                        'production_ready'=>false,
                    ];
                }
                if ($action==='forward-static-step') {
                    $oldInventory=SourceArchive::verifiedInventory($oldZip,$oldManifest,$oldSignature,$trustedKey);
                    $newInventory=SourceArchive::verifiedInventory($newZip,$newManifest,$newSignature,$trustedKey);
                    $dbReview=SignedCandidateDbContract::compare($oldZip,$oldManifest,$oldSignature,$newZip,$newManifest,$newSignature,$trustedKey);
                    if($dbReview['manual_database_compatibility_review_required']!==false)
                        throw new RuntimeException('Static forward step requires unchanged application and database contract.');
                    $count=$observed['applied_operations_observed'];
                    $applied=StaticSourceRollback::forwardOne($root,$new,$oldInventory['files'],$newInventory['files'],$observed);
                    $after=SourceUpdatePreflight::inspectInterrupted($root,$candidateStage,$oldZip,$oldManifest,$oldSignature,
                        $newZip,$newManifest,$newSignature,$trustedKey);
                    if($after['transition_plan_sha256']!==$observed['transition_plan_sha256']
                        ||$after['applied_operations_observed']!==$count+1
                        ||$after['inverse_review_order']!==array_merge([$applied],$observed['inverse_review_order']))
                        throw new RuntimeException('Forward prefix changed unexpectedly; retain maintenance.');
                    SourceUpdateMaintenance::assertOwnedMarker($root,$coordination,$token);
                    if(!hash_equals($bytes,SourceStageVerifier::inspectPrivateFile($path,4096,true)['bytes']))
                        throw new RuntimeException('Prepared receipt changed during forward step; retain maintenance.');
                    $after['journal_authenticated']=true;
                    $after['read_only']=false;
                    return $after+[
                        'forward_static_step_executed'=>true,'applied_path'=>$applied,
                        'prepared_receipt_retained'=>true,'maintenance_retained'=>true,
                        'static_serving_stop_operator_acknowledged'=>true,
                        'external_static_serving_stop_verified'=>false,'production_ready'=>false,
                        'source_transition_fsync_barriers_completed'=>true,
                        'power_loss_recovery_verified'=>false,
                    ];
                }
                if ($action==='rollback-static-step') {
                    $oldInventory=SourceArchive::verifiedInventory($oldZip,$oldManifest,$oldSignature,$trustedKey);
                    $newInventory=SourceArchive::verifiedInventory($newZip,$newManifest,$newSignature,$trustedKey);
                    $dbReview=SignedCandidateDbContract::compare($oldZip,$oldManifest,$oldSignature,$newZip,$newManifest,$newSignature,$trustedKey);
                    if($dbReview['manual_database_compatibility_review_required']!==false)
                        throw new RuntimeException('Static rollback requires unchanged application and database contract.');
                    $count=$observed['applied_operations_observed'];
                    $reversed=StaticSourceRollback::reverseOne($root,$old,$oldInventory['files'],$newInventory['files'],$observed);
                    $after=SourceUpdatePreflight::inspectInterrupted($root,$candidateStage,$oldZip,$oldManifest,$oldSignature,
                        $newZip,$newManifest,$newSignature,$trustedKey);
                    if($after['transition_plan_sha256']!==$observed['transition_plan_sha256']
                        ||$after['applied_operations_observed']!==$count-1
                        ||$after['inverse_review_order']!==array_slice($observed['inverse_review_order'],1))
                        throw new RuntimeException('Rollback prefix changed unexpectedly; retain maintenance.');
                    SourceUpdateMaintenance::assertOwnedMarker($root,$coordination,$token);
                    if(!hash_equals($bytes,SourceStageVerifier::inspectPrivateFile($path,4096,true)['bytes']))
                        throw new RuntimeException('Prepared receipt changed during rollback; retain maintenance.');
                    $after['journal_authenticated']=true;
                    $after['read_only']=false;
                    return $after+[
                        'rollback_static_step_executed'=>true,'reversed_path'=>$reversed,
                        'prepared_receipt_retained'=>true,'maintenance_retained'=>true,
                        'static_serving_stop_operator_acknowledged'=>true,
                        'external_static_serving_stop_verified'=>false,'production_ready'=>false,
                        'source_transition_fsync_barriers_completed'=>true,
                        'power_loss_recovery_verified'=>false,
                    ];
                }
                if ($action === 'rehearse-interruption') {
                    $rehearsal = SourceTransitionRehearsal::rehearseObserved(
                        $root,$previousStage,$candidateStage,$oldZip,$oldManifest,$oldSignature,
                        $newZip,$newManifest,$newSignature,$trustedKey,$observed
                    );
                    $observed += $rehearsal;
                }
                SourceUpdateMaintenance::assertOwnedMarker($root,$coordination,$token);
                $rechecked=SourceStageVerifier::inspectPrivateFile($path,4096,true)['bytes'];
                if (!hash_equals($bytes,$rechecked)) {
                    throw new RuntimeException('Prepared recovery journal changed during inspection.');
                }
                $observed['journal_authenticated']=true;
                $observed['previous_source_stage_verified']=true;
                $observed['baseline_version']=$report['previous_version'];
                $observed['candidate_version']=$report['candidate_version'];
                $observed['journal_state']='prepared_no_source_writes';
                $observed['journal_modified']=false;
                $observed['source_files_changed_by_inspection']=false;
                return $observed;
            }
            unset($record['owner_mac']);
            $record['state']=$action==='cancel'?'cancelled_without_source_writes':'prepared_no_source_writes';
            $record['source_files_changed']=false;
            $record['ready_for_activation']=false;
            $record['source_transition_fsync_barriers_completed']=true;
            $record['power_loss_recovery_verified']=false;
            return $record;
        } finally { fclose($guard); }
    }

    private static function assertBaselineRecoveryTool(string $previousStage): void
    {
        $journal=(new \ReflectionClass(self::class))->getFileName();
        $executor=(new \ReflectionClass(ExecutableSourceRollback::class))->getFileName();
        if(!is_string($journal)||!is_string($executor)
            ||realpath($journal)!==realpath($previousStage.'/src/Release/SourceTransitionJournal.php')
            ||realpath($executor)!==realpath($previousStage.'/src/Release/ExecutableSourceRollback.php')) {
            throw new RuntimeException('Executable transition must run from the independently verified baseline stage.');
        }
    }

    /** @return array<string,mixed> */
    private static function assertExecutableContract(
        string $oldZip,string $oldManifest,string $oldSignature,
        string $newZip,string $newManifest,string $newSignature,string $trustedKey
    ):array {
        $review=SignedCandidateDbContract::compare($oldZip,$oldManifest,$oldSignature,
            $newZip,$newManifest,$newSignature,$trustedKey);
        if(($review['declared_database_contract_changed']??null)!==false
            ||($review['new_declared_migrations']??null)!==[]
            ||($review['db_sensitive_source_changes']??null)!==[]
            ||($review['baseline_schema_revision']??null)!==($review['candidate_schema_revision']??null)) {
            throw new RuntimeException('Executable transition requires an unchanged signed database contract and no database-sensitive source changes.');
        }
        return $review;
    }

    private static function assertReceiptUnchanged(
        string $root,string $coordination,string $token,string $path,string $bytes,string $operation
    ):void {
        SourceUpdateMaintenance::assertOwnedMarker($root,$coordination,$token);
        if(!hash_equals($bytes,SourceStageVerifier::inspectPrivateFile($path,4096,true)['bytes']))
            throw new RuntimeException('Prepared receipt changed during '.$operation.'; retain maintenance.');
    }
}
