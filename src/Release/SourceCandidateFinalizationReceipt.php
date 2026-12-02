<?php

declare(strict_types=1);

namespace AdultCore\Release;

use AdultCore\Installer\AtomicFile;
use RuntimeException;

/** Durable MAC-bound handoff from candidate finalization to maintenance exit. */
final class SourceCandidateFinalizationReceipt
{
    public const FILE = '/storage/.source-candidate-finalized';
    private const LIMIT = 4096;

    /** @param array<string,string> $evidence @return array<string,mixed> */
    public static function publishOrInspect(
        string $root,
        #[\SensitiveParameter] string $releaseToken,
        array $evidence
    ): array {
        self::assertToken($releaseToken);
        foreach ([
            'baseline_version', 'candidate_version', 'migration_plan_sha256',
            'source_transition_journal_sha256', 'transition_plan_sha256',
        ] as $field) {
            if (!is_string($evidence[$field] ?? null)
                || ($field !== 'baseline_version' && $field !== 'candidate_version'
                    && preg_match('/^[a-f0-9]{64}$/D', $evidence[$field]) !== 1)) {
                throw new RuntimeException(
                    'Candidate finalization completion evidence is invalid.'
                );
            }
        }
        if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?$/D',
                $evidence['baseline_version']) !== 1
            || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?$/D',
                $evidence['candidate_version']) !== 1) {
            throw new RuntimeException(
                'Candidate finalization completion versions are invalid.'
            );
        }
        $path = $root.self::FILE;
        $present = file_exists($path) || is_link($path);
        if ($present) {
            $record = self::inspect($root, $releaseToken);
            foreach ($evidence as $field => $value) {
                if (($record[$field] ?? null) !== $value) {
                    throw new RuntimeException(
                        'Candidate finalization completion receipt changed.'
                    );
                }
            }
            return $record;
        }

        $record = [
            'schema' => 'adult-core-candidate-finalization-v1',
            'site_sha256' => hash('sha256', $root),
            'baseline_version' => $evidence['baseline_version'],
            'candidate_version' => $evidence['candidate_version'],
            'migration_plan_sha256' => $evidence['migration_plan_sha256'],
            'source_transition_journal_sha256' =>
                $evidence['source_transition_journal_sha256'],
            'transition_plan_sha256' => $evidence['transition_plan_sha256'],
            'created_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $record['owner_mac'] = self::mac($record, $releaseToken);
        $bytes = json_encode(
            $record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        )."\n";
        // Publish through a separately fsynced temporary inode. A process loss
        // before rename leaves the final pathname absent, so the durable
        // migration intent can safely retry; a process loss after rename is
        // recovered by the exact MAC/evidence inspection above.
        SourceFilesystemDurability::syncDirectory(dirname($path));
        AtomicFile::write($path, $bytes);
        SourceFilesystemDurability::syncDirectory(dirname($path));
        $stored = self::inspect($root, $releaseToken);
        foreach ($evidence as $field => $value) {
            if (($stored[$field] ?? null) !== $value) {
                throw new RuntimeException(
                    'Published candidate finalization receipt changed.'
                );
            }
        }
        return $stored;
    }

    /** @return array<string,mixed> */
    public static function inspect(
        string $root,
        #[\SensitiveParameter] string $releaseToken
    ): array {
        self::assertToken($releaseToken);
        $path = $root.self::FILE;
        $bytes = SourceStageVerifier::inspectPrivateFile(
            $path, self::LIMIT, true
        )['bytes'];
        try {
            $record = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException(
                'Candidate finalization completion receipt JSON is invalid.'
            );
        }
        if (!is_array($record) || array_is_list($record)
            || array_keys($record) !== [
                'schema', 'site_sha256', 'baseline_version', 'candidate_version',
                'migration_plan_sha256', 'source_transition_journal_sha256',
                'transition_plan_sha256', 'created_utc', 'owner_mac',
            ]) {
            throw new RuntimeException(
                'Candidate finalization completion receipt structure is invalid.'
            );
        }
        $withoutMac = $record;
        $ownerMac = $withoutMac['owner_mac'] ?? null;
        unset($withoutMac['owner_mac']);
        if (($record['schema'] ?? null) !== 'adult-core-candidate-finalization-v1'
            || ($record['site_sha256'] ?? null) !== hash('sha256', $root)
            || !is_string($ownerMac)
            || preg_match('/^[a-f0-9]{64}$/D', $ownerMac) !== 1
            || !hash_equals(self::mac($withoutMac, $releaseToken), $ownerMac)
            || !is_string($record['created_utc'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',
                $record['created_utc']) !== 1) {
            throw new RuntimeException(
                'Candidate finalization completion receipt is not owned by this site and lease.'
            );
        }
        foreach ([
            'migration_plan_sha256', 'source_transition_journal_sha256',
            'transition_plan_sha256',
        ] as $field) {
            if (!is_string($record[$field] ?? null)
                || preg_match('/^[a-f0-9]{64}$/D', $record[$field]) !== 1) {
                throw new RuntimeException(
                    'Candidate finalization completion digest is invalid.'
                );
            }
        }
        foreach (['baseline_version', 'candidate_version'] as $field) {
            if (!is_string($record[$field] ?? null)
                || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?$/D',
                    $record[$field]) !== 1) {
                throw new RuntimeException(
                    'Candidate finalization completion version is invalid.'
                );
            }
        }
        return $record;
    }

    public static function remove(
        string $root,
        #[\SensitiveParameter] string $releaseToken
    ): void {
        self::inspect($root, $releaseToken);
        $path = $root.self::FILE;
        SourceFilesystemDurability::syncDirectory(dirname($path));
        if (!unlink($path) || file_exists($path) || is_link($path)) {
            throw new RuntimeException(
                'Cannot remove candidate finalization completion receipt.'
            );
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
    }

    /** @param array<string,mixed> $record */
    private static function mac(
        array $record,
        #[\SensitiveParameter] string $releaseToken
    ): string {
        return hash_hmac('sha256', json_encode(
            $record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ), hex2bin($releaseToken));
    }

    private static function assertToken(
        #[\SensitiveParameter] string $releaseToken
    ): void {
        if (preg_match('/^[a-f0-9]{64}$/D', $releaseToken) !== 1) {
            throw new RuntimeException(
                'Candidate finalization completion token is invalid.'
            );
        }
    }
}
