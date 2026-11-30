<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * Persistent PREPARED transaction receipt for an unchanged signed baseline.
 * No application file is changed. Cancellation requires fresh verification
 * of the same baseline, both stages and exact plan, under owned maintenance.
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
        string $trustedKey
    ): array {
        if (!in_array($action, ['prepare','inspect','cancel'], true)) {
            throw new RuntimeException('Unknown journal operation.');
        }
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
            $report = SourceRollbackReadiness::inspect($root,$previousStage,$candidateStage,
                $oldZip,$oldManifest,$oldSignature,$newZip,$newManifest,$newSignature,$trustedKey);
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
                $mask=umask(0077);
                try { $handle=@fopen($path,'x+b'); } finally { umask($mask); }
                if (!is_resource($handle)) throw new RuntimeException('Cannot create exclusive source journal.');
                try {
                    if (!chmod($path,0600)||fwrite($handle,$bytes)!==strlen($bytes)
                        ||!fflush($handle)||(function_exists('fsync')&&!fsync($handle))) {
                        throw new RuntimeException('Incomplete journal retained for manual recovery.');
                    }
                } finally { fclose($handle); }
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
                if ($action==='cancel' && !unlink($path)) {
                    throw new RuntimeException('Cannot cancel prepared source journal.');
                }
            }
            unset($record['owner_mac']);
            $record['state']=$action==='cancel'?'cancelled_without_source_writes':'prepared_no_source_writes';
            $record['source_files_changed']=false;
            $record['ready_for_activation']=false;
            return $record;
        } finally { fclose($guard); }
    }
}
