<?php

declare(strict_types=1);

namespace AdultCore\Release;

use AdultCore\Database\ProvisioningLock;
use PDO;
use RuntimeException;

/**
 * Durable intent receipt for a signed, migration-bearing source transition.
 *
 * This class deliberately does not execute candidate PHP or SQL. It records
 * the exact authenticated plan and clean installed ledger while the existing
 * source lease, HTTP maintenance barrier, source-transition journal and
 * cooperating database mutex are all held. A future executor must advance
 * this receipt durably before invoking any auto-committing migration method.
 */
final class MigrationActivationJournal
{
    private const FILE = '/storage/.source-migration-journal';
    private const LIMIT = 4096;

    /** @return array<string,mixed> */
    public static function manage(
        string $action,
        string $installedRoot,
        string $coordinationRoot,
        #[\SensitiveParameter] string $releaseToken,
        PDO $pdo,
        string $previousStage,
        string $candidateStage,
        string $baselineZip,
        string $baselineManifest,
        string $baselineSignature,
        string $candidateZip,
        string $candidateManifest,
        string $candidateSignature,
        string $trustedPublicKeyPem
    ): array {
        if (PHP_SAPI !== 'cli' || !in_array($action, ['prepare', 'inspect', 'cancel'], true)) {
            throw new RuntimeException('Unknown or non-console migration journal operation.');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $releaseToken) !== 1
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->inTransaction()) {
            throw new RuntimeException('Migration journal requires an owned lease and idle MySQL connection.');
        }
        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || is_link($installedRoot) || !is_dir($root)) {
            throw new RuntimeException('Migration journal site root is unsafe.');
        }

        // Authenticate the immutable source receipt through its owning API
        // before taking our own snapshot. No migration intent may float free
        // of the exact signed VERSION-last source plan it accompanies.
        $sourceReview = SourceTransitionJournal::review(
            'inspect', $root, $coordinationRoot, $releaseToken,
            $previousStage, $candidateStage,
            $baselineZip, $baselineManifest, $baselineSignature,
            $candidateZip, $candidateManifest, $candidateSignature,
            $trustedPublicKeyPem
        );

        $guard = SourceHttpRequestLock::exclusive($root);
        $databaseLock = null;
        try {
            SourceUpdateMaintenance::assertOwnedMarker(
                $root, $coordinationRoot, $releaseToken
            );
            self::assertSourcePlan(
                $root, $previousStage, $candidateStage,
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem, $sourceReview
            );
            $sourceJournalSha256 = self::sourceJournalDigest(
                $root, $releaseToken, $sourceReview
            );
            $path = $root.self::FILE;
            $present = file_exists($path) || is_link($path);
            if (($action === 'prepare') === $present) {
                throw new RuntimeException('Migration journal already exists or is missing.');
            }

            $databaseLock = ProvisioningLock::acquire($pdo);
            $databaseLock->assertHeld();
            $plan = SignedCandidateDbContract::inspectInstalled(
                $root, $pdo,
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            );
            $protocols = $plan['candidate_migration_implementations'] ?? null;
            $migrationIds = $plan['new_declared_migrations'] ?? null;
            if (!is_array($protocols) || !array_is_list($protocols) || $protocols === []
                || !is_array($migrationIds) || !array_is_list($migrationIds)
                || array_column($protocols, 'id') !== $migrationIds
                || ($plan['migration_registry_authenticated'] ?? null) !== true
                || ($plan['candidate_migration_methods_verified'] ?? null) !== true
                || ($plan['candidate_migration_rollback_declared'] ?? null) !== true
                || ($plan['candidate_only_migrations_absent'] ?? null) !== true) {
                throw new RuntimeException('Signed candidate lacks a complete unapplied migration protocol.');
            }
            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            if (!is_string($database) || $database === '' || strlen($database) > 64) {
                throw new RuntimeException('Migration journal database selection is invalid.');
            }
            $ledger = InstalledMigrationLedger::inspect($root, $pdo);
            if (!hash_equals(
                (string) ($plan['installed_migration_ledger_sha256'] ?? ''),
                $ledger['migration_ledger_sha256']
            )) {
                throw new RuntimeException('Installed migration ledger changed during journal preparation.');
            }
            if (($plan['baseline_version'] ?? null) !== $sourceReview['baseline_version']
                || ($plan['candidate_version'] ?? null) !== $sourceReview['candidate_version']) {
                throw new RuntimeException('Database migration plan does not match the source transition receipt.');
            }
            $databaseLock->assertHeld();

            $canonicalPlan = [
                'baseline_version' => $plan['baseline_version'],
                'candidate_version' => $plan['candidate_version'],
                'baseline_schema_revision' => $plan['baseline_schema_revision'],
                'candidate_schema_revision' => $plan['candidate_schema_revision'],
                'migration_protocols' => $protocols,
            ];
            $planSha256 = hash('sha256', json_encode(
                $canonicalPlan, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ));

            $stored = null;
            if ($present) {
                $stored = self::read($path);
            }
            $createdUtc = $action === 'prepare'
                ? gmdate('Y-m-d\TH:i:s\Z')
                : self::createdUtc($stored);
            $record = [
                'schema' => 'adult-core-migration-activation-journal-v1',
                'state' => 'prepared_no_database_writes',
                'site_sha256' => hash('sha256', $root),
                'database_name_sha256' => hash('sha256', $database),
                'baseline_version' => $plan['baseline_version'],
                'candidate_version' => $plan['candidate_version'],
                'baseline_schema_revision' => $plan['baseline_schema_revision'],
                'candidate_schema_revision' => $plan['candidate_schema_revision'],
                'migration_count' => count($migrationIds),
                'migration_ids_sha256' => hash('sha256', json_encode(
                    $migrationIds, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                )),
                'migration_plan_sha256' => $planSha256,
                'baseline_migration_ledger_sha256' => $ledger['migration_ledger_sha256'],
                'baseline_table_inventory_sha256' => $ledger['innodb_table_inventory_sha256'],
                'source_transition_journal_sha256' => $sourceJournalSha256,
                'next_migration_index' => 0,
                'database_execution_authorized' => false,
                'created_utc' => $createdUtc,
            ];
            $record['owner_mac'] = self::mac($record, $releaseToken);
            $bytes = json_encode(
                $record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            )."\n";

            if ($action === 'prepare') {
                self::create($path, $bytes);
            } elseif (!is_array($stored) || !hash_equals($bytes, $stored['bytes'])) {
                throw new RuntimeException(
                    'Migration journal differs from the reverified signed plan and baseline ledger.'
                );
            }

            SourceUpdateMaintenance::assertOwnedMarker(
                $root, $coordinationRoot, $releaseToken
            );
            self::assertSourcePlan(
                $root, $previousStage, $candidateStage,
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem, $sourceReview
            );
            if (!hash_equals(
                $sourceJournalSha256,
                self::sourceJournalDigest($root, $releaseToken, $sourceReview)
            )) {
                throw new RuntimeException('Source transition journal changed during migration review.');
            }
            $databaseLock->assertHeld();

            if ($action === 'cancel') {
                SourceFilesystemDurability::syncDirectory(dirname($path));
                if (!unlink($path) || file_exists($path) || is_link($path)) {
                    throw new RuntimeException('Cannot cancel clean prepared migration journal.');
                }
                SourceFilesystemDurability::syncDirectory(dirname($path));
            }

            return [
                'schema' => 'adult-core-migration-activation-journal-v1',
                'state' => $action === 'cancel'
                    ? 'cancelled_without_database_writes'
                    : 'prepared_no_database_writes',
                'migration_ids' => $migrationIds,
                'migration_plan_sha256' => $planSha256,
                'source_transition_journal_sha256' => $sourceJournalSha256,
                'baseline_migration_ledger_sha256' => $ledger['migration_ledger_sha256'],
                'baseline_table_inventory_sha256' => $ledger['innodb_table_inventory_sha256'],
                'source_transition_journal_authenticated' => true,
                'signed_migration_plan_authenticated' => true,
                'owned_source_maintenance_verified' => true,
                'cooperating_database_lock_held' => true,
                'migration_intent_durably_recorded' => $action !== 'cancel',
                'migration_journal_removed' => $action === 'cancel',
                'database_migrations_executed' => false,
                'database_execution_authorized' => false,
                'database_rollback_verified' => false,
                'independent_database_writers_quiesced' => false,
                'source_activation_authorized' => false,
                'power_loss_recovery_verified' => false,
                'production_ready' => false,
            ];
        } finally {
            try {
                if ($databaseLock !== null) {
                    $databaseLock->release();
                }
            } finally {
                fclose($guard);
            }
        }
    }

    /** @param array<string,mixed> $sourceReview */
    private static function assertSourcePlan(
        string $root,
        string $previousStage,
        string $candidateStage,
        string $baselineZip,
        string $baselineManifest,
        string $baselineSignature,
        string $candidateZip,
        string $candidateManifest,
        string $candidateSignature,
        string $trustedPublicKeyPem,
        array $sourceReview
    ): void {
        $fresh = SourceRollbackReadiness::inspect(
            $root, $previousStage, $candidateStage,
            $baselineZip, $baselineManifest, $baselineSignature,
            $candidateZip, $candidateManifest, $candidateSignature,
            $trustedPublicKeyPem
        );
        if (($fresh['previous_version'] ?? null) !== ($sourceReview['baseline_version'] ?? null)
            || ($fresh['candidate_version'] ?? null) !== ($sourceReview['candidate_version'] ?? null)
            || ($fresh['transition_plan_sha256'] ?? null) !==
                ($sourceReview['transition_plan_sha256'] ?? null)) {
            throw new RuntimeException('Signed source plan changed during migration journal review.');
        }
    }

    /** @param array<string,mixed> $sourceReview */
    private static function sourceJournalDigest(
        string $root,
        #[\SensitiveParameter] string $releaseToken,
        array $sourceReview
    ): string {
        foreach (['baseline_version', 'candidate_version', 'transition_plan_sha256'] as $field) {
            if (!is_string($sourceReview[$field] ?? null)) {
                throw new RuntimeException('Authenticated source transition report is incomplete.');
            }
        }
        $record = [
            'schema' => 'adult-core-source-transition-journal-v1',
            'state' => 'prepared_no_source_writes',
            'site_sha256' => hash('sha256', $root),
            'baseline_version' => $sourceReview['baseline_version'],
            'candidate_version' => $sourceReview['candidate_version'],
            'transition_plan_sha256' => $sourceReview['transition_plan_sha256'],
            'execution_authorized' => false,
        ];
        $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $record['owner_mac'] = hash_hmac('sha256', $encoded, hex2bin($releaseToken));
        $expected = json_encode(
            $record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        )."\n";
        $path = $root.'/storage/.source-transition-journal';
        $actual = SourceStageVerifier::inspectPrivateFile($path, 4096, true)['bytes'];
        if (!hash_equals($expected, $actual)) {
            throw new RuntimeException('Source transition receipt is not bound to this migration plan.');
        }
        return hash('sha256', $actual);
    }

    /** @param array<string,mixed> $record */
    private static function mac(array $record, #[\SensitiveParameter] string $releaseToken): string
    {
        return hash_hmac('sha256', json_encode(
            $record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ), hex2bin($releaseToken));
    }

    /** @return array{bytes:string,data:array<string,mixed>} */
    private static function read(string $path): array
    {
        $bytes = SourceStageVerifier::inspectPrivateFile($path, self::LIMIT, true)['bytes'];
        try {
            $data = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Migration journal JSON is invalid.');
        }
        if (!is_array($data) || array_is_list($data) || count($data) !== 18
            || array_keys($data) !== [
                'schema', 'state', 'site_sha256', 'database_name_sha256',
                'baseline_version', 'candidate_version', 'baseline_schema_revision',
                'candidate_schema_revision', 'migration_count', 'migration_ids_sha256',
                'migration_plan_sha256',
                'baseline_migration_ledger_sha256', 'baseline_table_inventory_sha256',
                'source_transition_journal_sha256', 'next_migration_index',
                'database_execution_authorized', 'created_utc', 'owner_mac',
            ]) {
            throw new RuntimeException('Migration journal structure is invalid.');
        }
        return ['bytes' => $bytes, 'data' => $data];
    }

    /** @param ?array{bytes:string,data:array<string,mixed>} $stored */
    private static function createdUtc(?array $stored): string
    {
        $created = $stored['data']['created_utc'] ?? null;
        if (!is_string($created)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $created) !== 1) {
            throw new RuntimeException('Migration journal creation time is invalid.');
        }
        return $created;
    }

    private static function create(string $path, string $bytes): void
    {
        SourceFilesystemDurability::syncDirectory(dirname($path));
        $mask = umask(0077);
        try {
            $handle = @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot create exclusive migration journal.');
        }
        try {
            if (!chmod($path, 0600) || fwrite($handle, $bytes) !== strlen($bytes)
                || !fflush($handle) || !fsync($handle)) {
                throw new RuntimeException('Incomplete migration journal retained for recovery.');
            }
        } finally {
            fclose($handle);
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
        $stored = self::read($path);
        if (!hash_equals($bytes, $stored['bytes'])) {
            throw new RuntimeException('Migration journal changed after durable publication.');
        }
    }
}
