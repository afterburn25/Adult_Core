<?php

declare(strict_types=1);

namespace AdultCore\Release;

use AdultCore\Database\ProvisioningLock;
use PDO;
use RuntimeException;

/**
 * Durable intent receipt for a signed, migration-bearing source transition.
 *
 * Preparation records the exact authenticated plan and clean installed ledger
 * while the source lease, HTTP maintenance barrier, source-transition journal
 * and cooperating database mutex are held. Explicit one-operation advancement
 * persists every intent/result boundary around isolated candidate workers.
 */
final class MigrationActivationJournal
{
    private const FILE = '/storage/.source-migration-journal';
    private const WORKER_REQUEST = '/storage/.source-migration-worker-request';
    private const WORKER_LOCK = 'adult_core_journaled_migration_worker_v1';
    private const WORKER_REQUEST_LIMIT = 2097152;
    private const LIMIT = 4096;
    private const DYNAMIC_STATES = [
        'forward_intent_recorded', 'forward_committed_unverified',
        'forward_ambiguous_partial_ddl',
        'forward_verified', 'all_forward_verified',
        'rollback_intent_recorded', 'rollback_committed_unverified',
        'rollback_ambiguous_partial_ddl',
        'rollback_verified', 'restored_baseline',
        'candidate_finalization_intent',
        'candidate_source_receipt_released',
    ];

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
            self::assertWorkerQuiescent($pdo);
            if (file_exists($root.self::WORKER_REQUEST)
                || is_link($root.self::WORKER_REQUEST)) {
                throw new RuntimeException(
                    'A migration-worker request requires explicit authenticated advancement recovery.'
                );
            }
            $stored = $present ? self::read($path) : null;
            if (is_array($stored)
                && ($stored['data']['state'] ?? null) !== 'prepared_no_database_writes') {
                $plan = SignedCandidateDbContract::compare(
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
                    || ($plan['candidate_migration_rollback_declared'] ?? null) !== true) {
                    throw new RuntimeException('Signed candidate migration protocol changed during recovery.');
                }
                $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
                if (!is_string($database) || $database === '' || strlen($database) > 64) {
                    throw new RuntimeException('Migration journal database selection is invalid.');
                }
                $ledger = InstalledMigrationLedger::inspect($root, $pdo);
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
                self::validateDynamicRecord(
                    $stored['data'], $releaseToken, $root, $database, $plan,
                    $migrationIds, $planSha256, $sourceJournalSha256, $pdo
                );
                $state = $stored['data']['state'];
                if ($action === 'cancel') {
                    if ($state !== 'restored_baseline'
                        || $stored['data']['next_migration_index'] !== 0
                        || !hash_equals(
                            $stored['data']['baseline_migration_ledger_sha256'],
                            $ledger['migration_ledger_sha256']
                        )
                        || !hash_equals(
                            $stored['data']['baseline_table_inventory_sha256'],
                            $ledger['innodb_table_inventory_sha256']
                        )) {
                        throw new RuntimeException(
                            'Only a freshly verified baseline migration journal may be cancelled.'
                        );
                    }
                    self::unsealCandidateStage($candidateStage);
                    SourceStageVerifier::verify(
                        $candidateStage, $candidateZip, $candidateManifest,
                        $candidateSignature, $trustedPublicKeyPem
                    );
                    self::remove($path);
                }
                SourceUpdateMaintenance::assertOwnedMarker(
                    $root, $coordinationRoot, $releaseToken
                );
                $databaseLock->assertHeld();
                return self::report(
                    $action === 'cancel' ? 'cancelled_after_verified_rollback' : $state,
                    $migrationIds, $planSha256, $sourceJournalSha256,
                    $stored['data']['baseline_migration_ledger_sha256'],
                    $stored['data']['baseline_table_inventory_sha256'],
                    $action === 'cancel', $stored['data']['next_migration_index']
                );
            }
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

    /**
     * Advance exactly one authenticated migration boundary, or classify one
     * interrupted boundary in a fresh isolated worker. Source activation is
     * deliberately outside this API.
     * @return array<string,mixed>
     */
    public static function advance(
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
        string $trustedPublicKeyPem,
        bool $sourceServingStopped,
        bool $databaseWritersStopped
    ): array {
        if (PHP_SAPI !== 'cli'
            || !in_array($action, [
                'begin-forward', 'forward-one', 'recover-forward', 'abort-forward',
                'begin-rollback', 'rollback-one', 'recover-rollback',
                'reclassify-ambiguity',
            ], true)
            || !$sourceServingStopped || !$databaseWritersStopped) {
            throw new RuntimeException(
                'Journaled migration advancement requires explicit stopped source-serving and database-writer acknowledgments.'
            );
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $releaseToken) !== 1
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->inTransaction()) {
            throw new RuntimeException('Journaled migration advancement requires an owned lease and idle MySQL connection.');
        }
        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || is_link($installedRoot) || !is_dir($root)) {
            throw new RuntimeException('Journaled migration site root is unsafe.');
        }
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
            if (!file_exists($path) && !is_link($path)) {
                throw new RuntimeException('Migration journal is missing; no automatic execution recovery.');
            }
            $databaseLock = ProvisioningLock::acquire($pdo);
            $databaseLock->assertHeld();
            $plan = SignedCandidateDbContract::compare(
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
                || ($plan['candidate_migration_rollback_declared'] ?? null) !== true) {
                throw new RuntimeException('Signed candidate lacks a complete journaled migration protocol.');
            }
            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            if (!is_string($database)
                || preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database) !== 1) {
                throw new RuntimeException('Journaled migration database selection is invalid.');
            }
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
            $stored = self::read($path);
            self::assertWorkerQuiescent($pdo);
            self::validateDynamicRecord(
                $stored['data'], $releaseToken, $root, $database, $plan,
                $migrationIds, $planSha256, $sourceJournalSha256, $pdo, true
            );
            $orphanRequestRecovered = self::clearOrphanWorkerRequest(
                $root, $path, $stored['data'], $releaseToken
            );
            $inventory = SourceArchive::verifiedInventory(
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            );
            $sourceInventory = array_values(array_filter(
                $inventory['files'],
                static fn(array $file): bool => str_starts_with($file['path'], 'src/')
            ));
            if ($sourceInventory === [] || count($sourceInventory) > 2000) {
                throw new RuntimeException('Signed candidate worker source inventory is invalid.');
            }
            SourceStageVerifier::verify(
                $candidateStage, $candidateZip, $candidateManifest,
                $candidateSignature, $trustedPublicKeyPem
            );
            self::sealCandidateStage($candidateStage);
            SourceStageVerifier::verify(
                $candidateStage, $candidateZip, $candidateManifest,
                $candidateSignature, $trustedPublicKeyPem
            );

            $record = $stored['data'];
            $state = $record['state'];
            $next = $record['next_migration_index'];
            $protocol = null;
            $finalState = null;
            $finalNext = $next;
            $finalPersisted = false;
            $freshVerifierCompleted = false;
            $methodExecuted = false;
            $ambiguityDetected = false;
            $ambiguityResolved = false;

            if ($action === 'begin-forward') {
                if (!in_array($state, [
                    'prepared_no_database_writes', 'forward_verified',
                    'rollback_verified', 'restored_baseline',
                ], true) || $next >= count($protocols)) {
                    throw new RuntimeException('No clean next migration is eligible for durable forward intent.');
                }
                $protocol = $protocols[$next];
                $record = self::transition($path, $record, $releaseToken,
                    'forward_intent_recorded', $next, true);
                $finalState = 'forward_intent_recorded';
                $finalPersisted = true;
            } elseif ($action === 'forward-one') {
                if (!in_array($state, [
                    'prepared_no_database_writes', 'forward_verified',
                    'rollback_verified', 'restored_baseline',
                ], true) || $next >= count($protocols)) {
                    throw new RuntimeException('No clean next migration is eligible for forward advancement.');
                }
                $protocol = $protocols[$next];
                $record = self::transition($path, $record, $releaseToken,
                    'forward_intent_recorded', $next, true);
                self::runWorker(
                    $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                    'forward_interruption', $path, $record, $releaseToken
                );
                $methodExecuted = true;
                $record = self::transition($path, $record, $releaseToken,
                    'forward_committed_unverified', $next, true);
                self::runWorker(
                    $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                    'verify_forward', $path, $record, $releaseToken
                );
                $freshVerifierCompleted = true;
                $finalNext = $next + 1;
                $finalState = $finalNext === count($protocols)
                    ? 'all_forward_verified' : 'forward_verified';
            } elseif ($action === 'recover-forward') {
                if (!in_array($state, [
                    'forward_intent_recorded', 'forward_committed_unverified',
                ], true) || $next >= count($protocols)) {
                    throw new RuntimeException('No interrupted forward migration is eligible for classification.');
                }
                $protocol = $protocols[$next];
                $forwardVerified = self::tryVerifier(
                    $pdo, $root, $candidateStage, $database, $protocol,
                    $sourceInventory, 'verify_forward', $path, $record, $releaseToken
                );
                if (!$forwardVerified) {
                    $rollbackVerified = self::tryVerifier(
                        $pdo, $root, $candidateStage, $database, $protocol,
                        $sourceInventory, 'verify_rollback', $path, $record, $releaseToken
                    );
                    if (!$rollbackVerified) {
                        $record = self::transition(
                            $path, $record, $releaseToken,
                            'forward_ambiguous_partial_ddl', $next, true
                        );
                        $finalState = 'forward_ambiguous_partial_ddl';
                        $finalPersisted = true;
                        $freshVerifierCompleted = true;
                        $ambiguityDetected = true;
                    } elseif ($state === 'forward_committed_unverified') {
                        throw new RuntimeException(
                            'Committed forward method is fully absent; retain recovery state for reviewed handling.'
                        );
                    }
                    if (!$ambiguityDetected) {
                        self::runWorker(
                            $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                            'forward_interruption', $path, $record, $releaseToken
                        );
                        $methodExecuted = true;
                        $record = self::transition($path, $record, $releaseToken,
                            'forward_committed_unverified', $next, true);
                        self::runWorker(
                            $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                            'verify_forward', $path, $record, $releaseToken
                        );
                    }
                }
                if (!$ambiguityDetected) {
                    $freshVerifierCompleted = true;
                    $finalNext = $next + 1;
                    $finalState = $finalNext === count($protocols)
                        ? 'all_forward_verified' : 'forward_verified';
                }
            } elseif ($action === 'abort-forward') {
                if (!in_array($state, [
                    'forward_intent_recorded', 'forward_committed_unverified',
                ], true) || $next >= count($protocols)) {
                    throw new RuntimeException('No interrupted forward migration is eligible for authenticated rollback.');
                }
                $protocol = $protocols[$next];
                if (self::tryVerifier(
                    $pdo, $root, $candidateStage, $database, $protocol,
                    $sourceInventory, 'verify_rollback', $path, $record, $releaseToken
                )) {
                    $freshVerifierCompleted = true;
                    $finalNext = $next;
                    $finalState = $finalNext === 0 ? 'restored_baseline' : 'rollback_verified';
                } else {
                    $record = self::transition($path, $record, $releaseToken,
                        'rollback_intent_recorded', $next + 1, true);
                    self::runWorker(
                        $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                        'rollback_interruption', $path, $record, $releaseToken
                    );
                    $methodExecuted = true;
                    $record = self::transition($path, $record, $releaseToken,
                        'rollback_committed_unverified', $next + 1, true);
                    self::runWorker(
                        $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                        'verify_rollback', $path, $record, $releaseToken
                    );
                    $freshVerifierCompleted = true;
                    $finalNext = $next;
                    $finalState = $finalNext === 0 ? 'restored_baseline' : 'rollback_verified';
                }
            } elseif ($action === 'begin-rollback') {
                if (!in_array($state, [
                    'all_forward_verified', 'forward_verified', 'rollback_verified',
                ], true) || $next < 1) {
                    throw new RuntimeException('No verified migration is eligible for durable rollback intent.');
                }
                $protocol = $protocols[$next - 1];
                $record = self::transition($path, $record, $releaseToken,
                    'rollback_intent_recorded', $next, true);
                $finalState = 'rollback_intent_recorded';
                $finalPersisted = true;
            } elseif ($action === 'rollback-one') {
                if (!in_array($state, [
                    'all_forward_verified', 'forward_verified', 'rollback_verified',
                ], true) || $next < 1) {
                    throw new RuntimeException('No verified migration is eligible for rollback advancement.');
                }
                $protocol = $protocols[$next - 1];
                $record = self::transition($path, $record, $releaseToken,
                    'rollback_intent_recorded', $next, true);
                self::runWorker(
                    $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                    'rollback_interruption', $path, $record, $releaseToken
                );
                $methodExecuted = true;
                $record = self::transition($path, $record, $releaseToken,
                    'rollback_committed_unverified', $next, true);
                self::runWorker(
                    $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                    'verify_rollback', $path, $record, $releaseToken
                );
                $freshVerifierCompleted = true;
                $finalNext = $next - 1;
                $finalState = $finalNext === 0 ? 'restored_baseline' : 'rollback_verified';
            } elseif ($action === 'recover-rollback') {
                if (!in_array($state, [
                    'rollback_intent_recorded', 'rollback_committed_unverified',
                ], true) || $next < 1) {
                    throw new RuntimeException('No interrupted rollback is eligible for classification.');
                }
                $protocol = $protocols[$next - 1];
                $rollbackVerified = self::tryVerifier(
                    $pdo, $root, $candidateStage, $database, $protocol,
                    $sourceInventory, 'verify_rollback', $path, $record, $releaseToken
                );
                if (!$rollbackVerified) {
                    $forwardVerified = self::tryVerifier(
                        $pdo, $root, $candidateStage, $database, $protocol,
                        $sourceInventory, 'verify_forward', $path, $record, $releaseToken
                    );
                    if (!$forwardVerified) {
                        $record = self::transition(
                            $path, $record, $releaseToken,
                            'rollback_ambiguous_partial_ddl', $next, true
                        );
                        $finalState = 'rollback_ambiguous_partial_ddl';
                        $finalPersisted = true;
                        $freshVerifierCompleted = true;
                        $ambiguityDetected = true;
                    } elseif ($state === 'rollback_committed_unverified') {
                        throw new RuntimeException(
                            'Committed rollback method is fully applied; retain recovery state for reviewed handling.'
                        );
                    }
                    if (!$ambiguityDetected) {
                        self::runWorker(
                            $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                            'rollback_interruption', $path, $record, $releaseToken
                        );
                        $methodExecuted = true;
                        $record = self::transition($path, $record, $releaseToken,
                            'rollback_committed_unverified', $next, true);
                        self::runWorker(
                            $pdo, $root, $candidateStage, $database, $protocol, $sourceInventory,
                            'verify_rollback', $path, $record, $releaseToken
                        );
                    }
                }
                if (!$ambiguityDetected) {
                    $freshVerifierCompleted = true;
                    $finalNext = $next - 1;
                    $finalState = $finalNext === 0 ? 'restored_baseline' : 'rollback_verified';
                }
            } else {
                if (!in_array($state, [
                    'forward_ambiguous_partial_ddl', 'rollback_ambiguous_partial_ddl',
                ], true)) {
                    throw new RuntimeException('No quarantined ambiguous migration is eligible for reclassification.');
                }
                $forwardAmbiguity = $state === 'forward_ambiguous_partial_ddl';
                $protocol = $protocols[$forwardAmbiguity ? $next : $next - 1];
                $forwardVerified = self::tryVerifier(
                    $pdo, $root, $candidateStage, $database, $protocol,
                    $sourceInventory, 'verify_forward', $path, $record, $releaseToken
                );
                $rollbackVerified = self::tryVerifier(
                    $pdo, $root, $candidateStage, $database, $protocol,
                    $sourceInventory, 'verify_rollback', $path, $record, $releaseToken
                );
                $freshVerifierCompleted = true;
                if ($forwardVerified === $rollbackVerified) {
                    if (!$forwardVerified) {
                        $finalState = $state;
                        $finalPersisted = true;
                        $ambiguityDetected = true;
                    } else {
                        throw new RuntimeException(
                            'Both signed migration verifiers succeeded; retain ambiguous recovery state.'
                        );
                    }
                } elseif ($forwardVerified) {
                    $finalNext = $forwardAmbiguity ? $next + 1 : $next;
                    $finalState = $finalNext === count($protocols)
                        ? 'all_forward_verified' : 'forward_verified';
                    $ambiguityResolved = true;
                } else {
                    $finalNext = $forwardAmbiguity ? $next : $next - 1;
                    $finalState = $finalNext === 0 ? 'restored_baseline' : 'rollback_verified';
                    $ambiguityResolved = true;
                }
            }

            if (!$finalPersisted) {
                $record = self::transition(
                    $path, $record, $releaseToken, $finalState, $finalNext,
                    $finalState !== 'restored_baseline'
                );
            }
            self::validateDynamicRecord(
                $record, $releaseToken, $root, $database, $plan,
                $migrationIds, $planSha256, $sourceJournalSha256, $pdo, true
            );
            SourceStageVerifier::verify(
                $candidateStage, $candidateZip, $candidateManifest,
                $candidateSignature, $trustedPublicKeyPem
            );
            SourceUpdateMaintenance::assertOwnedMarker(
                $root, $coordinationRoot, $releaseToken
            );
            self::assertSourcePlan(
                $root, $previousStage, $candidateStage,
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem, $sourceReview
            );
            $databaseLock->assertHeld();
            return self::report(
                $finalState, $migrationIds, $planSha256, $sourceJournalSha256,
                $record['baseline_migration_ledger_sha256'],
                $record['baseline_table_inventory_sha256'], false, $finalNext
            ) + [
                'migration_boundary_action' => $action,
                'migration_id' => $protocol['id'],
                'migration_method_executed_this_action' => $methodExecuted,
                'fresh_isolated_verifier_completed' => $freshVerifierCompleted,
                'orphan_worker_request_recovered' => $orphanRequestRecovered,
                'ambiguous_partial_ddl_detected_this_action' => $ambiguityDetected,
                'ambiguity_resolved_by_signed_verifier' => $ambiguityResolved,
                'source_serving_stop_operator_acknowledged' => true,
                'database_writer_stop_operator_acknowledged' => true,
                'candidate_stage_read_only' => true,
                'database_migrations_executed' => true,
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

    /**
     * Advance or reverse exactly one signed source operation after every
     * candidate migration has been freshly verified. The immutable source
     * receipt and the authenticated migration journal remain present, so an
     * interrupted process is recovered from the observed signed plan prefix.
     *
     * @return array<string,mixed>
     */
    public static function coordinateSource(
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
        string $trustedPublicKeyPem,
        bool $sourceServingStopped,
        bool $databaseWritersStopped,
        bool $proWorkersStopped
    ): array {
        $mutating = in_array($action, [
            'forward-source-one', 'rollback-source-one',
        ], true);
        if (PHP_SAPI !== 'cli'
            || !in_array($action, [
                'inspect-source', 'forward-source-one', 'rollback-source-one',
            ], true)
            || ($mutating && (!$sourceServingStopped
                || !$databaseWritersStopped || !$proWorkersStopped))) {
            throw new RuntimeException(
                'Coordinated source advancement requires explicit stopped source-serving, database-writer and Pro-worker acknowledgments.'
            );
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $releaseToken) !== 1
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->inTransaction()) {
            throw new RuntimeException(
                'Coordinated source advancement requires an owned lease and idle MySQL connection.'
            );
        }
        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || is_link($installedRoot)
            || !is_dir($root)) {
            throw new RuntimeException('Coordinated source site root is unsafe.');
        }

        // The source journal API authenticates the immutable receipt and
        // classifies the exact baseline/candidate plan prefix without
        // requiring installed source to remain at either endpoint.
        $sourceReview = SourceTransitionJournal::review(
            'inspect-interruption', $root, $coordinationRoot, $releaseToken,
            $previousStage, $candidateStage,
            $baselineZip, $baselineManifest, $baselineSignature,
            $candidateZip, $candidateManifest, $candidateSignature,
            $trustedPublicKeyPem
        );
        self::assertBaselineSourceCoordinator($previousStage);

        $guard = SourceHttpRequestLock::exclusive($root);
        $databaseLock = null;
        try {
            SourceUpdateMaintenance::assertOwnedMarker(
                $root, $coordinationRoot, $releaseToken
            );
            $sourceJournalSha256 = self::sourceJournalDigest(
                $root, $releaseToken, $sourceReview
            );
            $path = $root.self::FILE;
            if (!file_exists($path) && !is_link($path)) {
                throw new RuntimeException(
                    'Migration journal is missing; source activation is not authorized.'
                );
            }
            $databaseLock = ProvisioningLock::acquire($pdo);
            $databaseLock->assertHeld();
            self::assertWorkerQuiescent($pdo);
            $workerRequestPresent = file_exists($root.self::WORKER_REQUEST)
                || is_link($root.self::WORKER_REQUEST);
            if (!$mutating && $workerRequestPresent) {
                throw new RuntimeException(
                    'A migration-worker request must be recovered before source activation.'
                );
            }

            $plan = SignedCandidateDbContract::compare(
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            );
            $protocols = $plan['candidate_migration_implementations'] ?? null;
            $migrationIds = $plan['new_declared_migrations'] ?? null;
            if (!is_array($protocols) || !array_is_list($protocols)
                || $protocols === []
                || !is_array($migrationIds) || !array_is_list($migrationIds)
                || array_column($protocols, 'id') !== $migrationIds
                || ($plan['migration_registry_authenticated'] ?? null) !== true
                || ($plan['candidate_migration_methods_verified'] ?? null) !== true
                || ($plan['candidate_migration_rollback_declared'] ?? null) !== true) {
                throw new RuntimeException(
                    'Signed candidate lacks a complete journaled migration protocol.'
                );
            }
            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            if (!is_string($database)
                || preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database) !== 1) {
                throw new RuntimeException(
                    'Coordinated source database selection is invalid.'
                );
            }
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
            $stored = self::read($path);
            self::validateDynamicRecord(
                $stored['data'], $releaseToken, $root, $database, $plan,
                $migrationIds, $planSha256, $sourceJournalSha256, $pdo, true
            );
            if ($stored['data']['state'] !== 'all_forward_verified'
                || $stored['data']['next_migration_index'] !== count($migrationIds)
                || $stored['data']['database_execution_authorized'] !== true) {
                throw new RuntimeException(
                    'Every signed database migration must be verified before source activation.'
                );
            }
            $orphanRequestRecovered = $mutating
                ? self::clearOrphanWorkerRequest(
                    $root, $path, $stored['data'], $releaseToken
                ) : false;

            $oldInventory = SourceArchive::verifiedInventory(
                $baselineZip, $baselineManifest, $baselineSignature,
                $trustedPublicKeyPem
            );
            $newInventory = SourceArchive::verifiedInventory(
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            );
            SourceStageVerifier::verify(
                $previousStage, $baselineZip, $baselineManifest,
                $baselineSignature, $trustedPublicKeyPem
            );
            SourceStageVerifier::verify(
                $candidateStage, $candidateZip, $candidateManifest,
                $candidateSignature, $trustedPublicKeyPem
            );
            if ($mutating) {
                self::sealCandidateStage($previousStage);
                self::sealCandidateStage($candidateStage);
                SourceStageVerifier::verify(
                    $previousStage, $baselineZip, $baselineManifest,
                    $baselineSignature, $trustedPublicKeyPem
                );
                SourceStageVerifier::verify(
                    $candidateStage, $candidateZip, $candidateManifest,
                    $candidateSignature, $trustedPublicKeyPem
                );
                $candidateSourceInventory = array_values(array_filter(
                    $newInventory['files'],
                    static fn(array $file): bool => str_starts_with(
                        $file['path'], 'src/'
                    )
                ));
                if ($candidateSourceInventory === []
                    || count($candidateSourceInventory) > 2000) {
                    throw new RuntimeException(
                        'Signed candidate verifier source inventory is invalid.'
                    );
                }
                // Re-run every signed forward postcondition immediately
                // before each source mutation. The durable all-forward state
                // is necessary, but it is not treated as evidence that the
                // live database stayed unchanged between operator commands.
                foreach ($protocols as $protocol) {
                    self::runWorker(
                        $pdo, $root, $candidateStage, $database, $protocol,
                        $candidateSourceInventory, 'verify_forward', $path,
                        $stored['data'], $releaseToken
                    );
                }
            }
            $filePlan = ExecutableSourceRollback::filePlan(
                $oldInventory['files'], $newInventory['files']
            );
            $beforeCount = $sourceReview['applied_operations_observed'] ?? null;
            $planned = $sourceReview['planned_operations'] ?? null;
            if (!is_int($beforeCount) || !is_int($planned)
                || $planned !== count($filePlan)
                || !in_array($sourceReview['observed_source_state'] ?? null, [
                    'baseline', 'ordered_partial', 'candidate',
                ], true)) {
                throw new RuntimeException(
                    'Authenticated source transition prefix is invalid.'
                );
            }

            $changedPath = null;
            $operationExecuted = false;
            if ($action === 'forward-source-one') {
                if ($beforeCount < $planned) {
                    $changedPath = ExecutableSourceRollback::forwardOne(
                        $root, $candidateStage,
                        $oldInventory['files'], $newInventory['files'], $sourceReview
                    );
                    $operationExecuted = true;
                }
            } elseif ($action === 'rollback-source-one') {
                if ($beforeCount > 0) {
                    $changedPath = ExecutableSourceRollback::reverseOne(
                        $root, $previousStage,
                        $oldInventory['files'], $newInventory['files'], $sourceReview
                    );
                    $operationExecuted = true;
                }
            }

            $after = $operationExecuted ? SourceUpdatePreflight::inspectInterrupted(
                $root, $candidateStage,
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            ) : $sourceReview;
            if ($operationExecuted) {
                $after['baseline_version'] = $sourceReview['baseline_version'];
                $after['candidate_version'] = $sourceReview['candidate_version'];
            }
            if (($after['transition_plan_sha256'] ?? null)
                    !== ($sourceReview['transition_plan_sha256'] ?? null)
                || !is_int($after['applied_operations_observed'] ?? null)
                || ($operationExecuted && $after['applied_operations_observed']
                    !== $beforeCount + ($action === 'forward-source-one' ? 1 : -1))) {
                throw new RuntimeException(
                    'Coordinated source prefix changed unexpectedly; retain maintenance.'
                );
            }
            if ($operationExecuted) {
                $expectedInverse = $action === 'forward-source-one'
                    ? array_merge([$changedPath], $sourceReview['inverse_review_order'])
                    : array_slice($sourceReview['inverse_review_order'], 1);
                if (($after['inverse_review_order'] ?? null) !== $expectedInverse) {
                    throw new RuntimeException(
                        'Coordinated source inverse order changed unexpectedly; retain maintenance.'
                    );
                }
            }

            SourceUpdateMaintenance::assertOwnedMarker(
                $root, $coordinationRoot, $releaseToken
            );
            if (!hash_equals(
                $sourceJournalSha256,
                self::sourceJournalDigest($root, $releaseToken, $after)
            ) || !hash_equals($stored['bytes'], self::read($path)['bytes'])) {
                throw new RuntimeException(
                    'Activation journals changed during coordinated source advancement.'
                );
            }
            self::validateDynamicRecord(
                $stored['data'], $releaseToken, $root, $database, $plan,
                $migrationIds, $planSha256, $sourceJournalSha256, $pdo, true
            );
            $databaseLock->assertHeld();

            $sourceState = $after['observed_source_state'];
            $candidateVerified = $sourceState === 'candidate'
                && $after['applied_operations_observed'] === $planned;
            $baselineVerified = $sourceState === 'baseline'
                && $after['applied_operations_observed'] === 0;
            return self::report(
                'all_forward_verified', $migrationIds, $planSha256,
                $sourceJournalSha256,
                $stored['data']['baseline_migration_ledger_sha256'],
                $stored['data']['baseline_table_inventory_sha256'], false,
                count($migrationIds)
            ) + [
                'source_boundary_action' => $action,
                'source_path_changed' => $changedPath,
                'source_operation_executed_this_action' => $operationExecuted,
                'fresh_database_forward_verifiers_completed' => $mutating,
                'orphan_worker_request_recovered' => $orphanRequestRecovered,
                'observed_source_state' => $sourceState,
                'applied_source_operations' => $after['applied_operations_observed'],
                'planned_source_operations' => $planned,
                'candidate_source_verified' => $candidateVerified,
                'baseline_source_verified' => $baselineVerified,
                'source_activation_authorized_under_maintenance' => true,
                'candidate_activated_under_maintenance' => $candidateVerified
                    && $mutating,
                'database_rollback_permitted' => $baselineVerified,
                'source_transition_journal_retained' => true,
                'migration_journal_retained' => true,
                'maintenance_retained' => true,
                'baseline_stage_read_only' => $mutating,
                'candidate_stage_read_only' => $mutating,
                'source_serving_stop_operator_acknowledged' => $mutating,
                'database_writer_stop_operator_acknowledged' => $mutating,
                'pro_worker_stop_operator_acknowledged' => $mutating,
                'external_source_serving_stop_verified' => false,
                'independent_database_writers_quiesced' => false,
                'external_pro_workers_quiesced' => false,
                'source_filesystem_writers_quiesced' => false,
                'source_transition_fsync_barriers_completed' => true,
                'power_loss_recovery_verified' => false,
                'source_activation_authorized' => false,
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

    /**
     * Retire both recovery journals in a crash-resumable order only after the
     * exact signed candidate source and every database postcondition are
     * freshly verified. HTTP maintenance and the private lease remain active.
     *
     * @return array<string,mixed>
     */
    public static function finalizeCandidate(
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
        string $trustedPublicKeyPem,
        bool $sourceServingStopped,
        bool $databaseWritersStopped,
        bool $proWorkersStopped,
        bool $candidateFinalizationConfirmed
    ): array {
        if (PHP_SAPI !== 'cli' || !in_array($action, [
            'begin-candidate-finalization',
            'release-candidate-source-receipt',
            'finalize-candidate',
        ], true)
            || !$sourceServingStopped || !$databaseWritersStopped
            || !$proWorkersStopped || !$candidateFinalizationConfirmed) {
            throw new RuntimeException(
                'Candidate finalization requires explicit stopped source-serving, database-writer and Pro-worker acknowledgments plus candidate-finalization confirmation.'
            );
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $releaseToken) !== 1
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->inTransaction()) {
            throw new RuntimeException(
                'Candidate finalization requires an owned lease and idle MySQL connection.'
            );
        }
        $root = realpath($installedRoot);
        if ($root === false || $root === '/' || is_link($installedRoot)
            || !is_dir($root)) {
            throw new RuntimeException('Candidate finalization site root is unsafe.');
        }
        self::assertBaselineSourceCoordinator($previousStage);

        $guard = SourceHttpRequestLock::exclusive($root);
        $databaseLock = null;
        try {
            SourceUpdateMaintenance::assertOwnedMarker(
                $root, $coordinationRoot, $releaseToken
            );
            $path = $root.self::FILE;
            if (!file_exists($path) && !is_link($path)) {
                throw new RuntimeException(
                    'Migration journal is missing; candidate finalization is either complete or unauthorized.'
                );
            }
            $stored = self::read($path);
            $recordSourceDigest = $stored['data']['source_transition_journal_sha256'] ?? null;
            if (!is_string($recordSourceDigest)
                || preg_match('/^[a-f0-9]{64}$/D', $recordSourceDigest) !== 1) {
                throw new RuntimeException(
                    'Candidate finalization source-journal binding is invalid.'
                );
            }

            $databaseLock = ProvisioningLock::acquire($pdo);
            $databaseLock->assertHeld();
            self::assertWorkerQuiescent($pdo);
            $plan = SignedCandidateDbContract::compare(
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            );
            $protocols = $plan['candidate_migration_implementations'] ?? null;
            $migrationIds = $plan['new_declared_migrations'] ?? null;
            if (!is_array($protocols) || !array_is_list($protocols)
                || $protocols === []
                || !is_array($migrationIds) || !array_is_list($migrationIds)
                || array_column($protocols, 'id') !== $migrationIds
                || ($plan['migration_registry_authenticated'] ?? null) !== true
                || ($plan['candidate_migration_methods_verified'] ?? null) !== true
                || ($plan['candidate_migration_rollback_declared'] ?? null) !== true) {
                throw new RuntimeException(
                    'Signed candidate lacks a complete finalizable migration protocol.'
                );
            }
            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            if (!is_string($database)
                || preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database) !== 1) {
                throw new RuntimeException(
                    'Candidate finalization database selection is invalid.'
                );
            }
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
            self::validateDynamicRecord(
                $stored['data'], $releaseToken, $root, $database, $plan,
                $migrationIds, $planSha256, $recordSourceDigest, $pdo, true
            );
            $state = $stored['data']['state'];
            if (!in_array($state, [
                'all_forward_verified', 'candidate_finalization_intent',
                'candidate_source_receipt_released',
            ], true)) {
                throw new RuntimeException(
                    'Migration journal is not eligible for candidate finalization.'
                );
            }
            $orphanRequestRecovered = self::clearOrphanWorkerRequest(
                $root, $path, $stored['data'], $releaseToken
            );

            $oldInventory = SourceArchive::verifiedInventory(
                $baselineZip, $baselineManifest, $baselineSignature,
                $trustedPublicKeyPem
            );
            $newInventory = SourceArchive::verifiedInventory(
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            );
            SourceStageVerifier::verify(
                $previousStage, $baselineZip, $baselineManifest,
                $baselineSignature, $trustedPublicKeyPem
            );
            SourceStageVerifier::verify(
                $candidateStage, $candidateZip, $candidateManifest,
                $candidateSignature, $trustedPublicKeyPem
            );
            self::sealCandidateStage($previousStage);
            self::sealCandidateStage($candidateStage);
            SourceStageVerifier::verify(
                $previousStage, $baselineZip, $baselineManifest,
                $baselineSignature, $trustedPublicKeyPem
            );
            SourceStageVerifier::verify(
                $candidateStage, $candidateZip, $candidateManifest,
                $candidateSignature, $trustedPublicKeyPem
            );

            $observed = SourceUpdatePreflight::inspectInterrupted(
                $root, $candidateStage,
                $baselineZip, $baselineManifest, $baselineSignature,
                $candidateZip, $candidateManifest, $candidateSignature,
                $trustedPublicKeyPem
            );
            $observed['baseline_version'] = $plan['baseline_version'];
            $observed['candidate_version'] = $plan['candidate_version'];
            $filePlan = ExecutableSourceRollback::filePlan(
                $oldInventory['files'], $newInventory['files']
            );
            if (($observed['observed_source_state'] ?? null) !== 'candidate'
                || ($observed['applied_operations_observed'] ?? null) !== count($filePlan)
                || ($observed['planned_operations'] ?? null) !== count($filePlan)) {
                throw new RuntimeException(
                    'Only the complete exact signed candidate source may finalize.'
                );
            }
            $expectedSourceBytes = self::expectedSourceJournalBytes(
                $root, $releaseToken, $observed
            );
            if (!hash_equals($recordSourceDigest, hash('sha256', $expectedSourceBytes))) {
                throw new RuntimeException(
                    'Candidate finalization no longer matches its source receipt.'
                );
            }
            $sourcePath = $root.'/storage/.source-transition-journal';
            $sourcePresent = file_exists($sourcePath) || is_link($sourcePath);
            if ($sourcePresent) {
                $actualSourceBytes = SourceStageVerifier::inspectPrivateFile(
                    $sourcePath, 4096, true
                )['bytes'];
                if (!hash_equals($expectedSourceBytes, $actualSourceBytes)) {
                    throw new RuntimeException(
                        'Candidate finalization source receipt changed.'
                    );
                }
            } elseif ($state === 'all_forward_verified') {
                throw new RuntimeException(
                    'Candidate source receipt disappeared before durable finalization intent.'
                );
            }
            if ($state === 'candidate_source_receipt_released' && $sourcePresent) {
                throw new RuntimeException(
                    'Candidate finalization state contradicts a retained source receipt.'
                );
            }
            $completionPath = $root.SourceCandidateFinalizationReceipt::FILE;
            $completionPresent = file_exists($completionPath)
                || is_link($completionPath);
            if ($state === 'all_forward_verified' && $completionPresent) {
                throw new RuntimeException(
                    'Candidate completion receipt appeared before durable finalization intent.'
                );
            }
            if ($state === 'candidate_source_receipt_released'
                && !$completionPresent) {
                throw new RuntimeException(
                    'Candidate source receipt was released without its completion handoff.'
                );
            }

            $candidateSourceInventory = array_values(array_filter(
                $newInventory['files'],
                static fn(array $file): bool => str_starts_with(
                    $file['path'], 'src/'
                )
            ));
            if ($candidateSourceInventory === []
                || count($candidateSourceInventory) > 2000) {
                throw new RuntimeException(
                    'Signed candidate finalization source inventory is invalid.'
                );
            }
            foreach ($protocols as $protocol) {
                self::runWorker(
                    $pdo, $root, $candidateStage, $database, $protocol,
                    $candidateSourceInventory, 'verify_forward', $path,
                    $stored['data'], $releaseToken
                );
            }

            $record = $stored['data'];
            if ($state === 'all_forward_verified') {
                $record = self::transition(
                    $path, $record, $releaseToken,
                    'candidate_finalization_intent', count($migrationIds), true
                );
                $state = 'candidate_finalization_intent';
            }
            $completionEvidence = [
                'baseline_version' => $plan['baseline_version'],
                'candidate_version' => $plan['candidate_version'],
                'migration_plan_sha256' => $planSha256,
                'source_transition_journal_sha256' => $recordSourceDigest,
                'transition_plan_sha256' => $observed['transition_plan_sha256'],
            ];
            SourceCandidateFinalizationReceipt::publishOrInspect(
                $root, $releaseToken, $completionEvidence
            );
            if ($action === 'begin-candidate-finalization') {
                if ($state !== 'candidate_finalization_intent') {
                    throw new RuntimeException(
                        'Candidate finalization intent has already advanced.'
                    );
                }
                return self::candidateFinalizationReport(
                    'candidate_finalization_intent', $migrationIds,
                    $planSha256, $recordSourceDigest, $orphanRequestRecovered,
                    false, false, false
                );
            }
            if ($state === 'candidate_finalization_intent') {
                if (file_exists($sourcePath) || is_link($sourcePath)) {
                    self::removeExactSourceReceipt(
                        $sourcePath, $expectedSourceBytes
                    );
                }
                $record = self::transition(
                    $path, $record, $releaseToken,
                    'candidate_source_receipt_released', count($migrationIds), true
                );
                $state = 'candidate_source_receipt_released';
            }
            if ($state !== 'candidate_source_receipt_released'
                || file_exists($sourcePath) || is_link($sourcePath)) {
                throw new RuntimeException(
                    'Candidate source receipt release did not reach its durable recovery boundary.'
                );
            }
            if ($action === 'release-candidate-source-receipt') {
                return self::candidateFinalizationReport(
                    'candidate_source_receipt_released', $migrationIds,
                    $planSha256, $recordSourceDigest, $orphanRequestRecovered,
                    true, false, false
                );
            }
            self::validateDynamicRecord(
                $record, $releaseToken, $root, $database, $plan,
                $migrationIds, $planSha256, $recordSourceDigest, $pdo, true
            );
            SourceUpdateMaintenance::assertOwnedMarker(
                $root, $coordinationRoot, $releaseToken
            );
            $databaseLock->assertHeld();
            self::remove($path);

            return self::candidateFinalizationReport(
                'candidate_finalized_under_maintenance', $migrationIds,
                $planSha256, $recordSourceDigest, $orphanRequestRecovered,
                true, true, true
            );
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

    /** @param list<string> $migrationIds @return array<string,mixed> */
    private static function candidateFinalizationReport(
        string $state,
        array $migrationIds,
        string $planSha256,
        string $sourceJournalSha256,
        bool $orphanRequestRecovered,
        bool $sourceRemoved,
        bool $migrationRemoved,
        bool $readyForExitReview
    ): array {
        return [
            'schema' => 'adult-core-migration-activation-journal-v1',
            'state' => $state,
            'migration_ids' => $migrationIds,
            'migration_plan_sha256' => $planSha256,
            'source_transition_journal_sha256' => $sourceJournalSha256,
            'candidate_source_verified' => true,
            'fresh_database_forward_verifiers_completed' => true,
            'orphan_worker_request_recovered' => $orphanRequestRecovered,
            'candidate_finalization_intent_durably_recorded' => true,
            'candidate_completion_receipt_retained' => true,
            'source_transition_journal_removed' => $sourceRemoved,
            'migration_journal_removed' => $migrationRemoved,
            'candidate_finalized_under_maintenance' => $migrationRemoved,
            'maintenance_retained' => true,
            'lease_retained' => true,
            'ready_for_explicit_maintenance_exit_review' => $readyForExitReview,
            'source_serving_stop_operator_acknowledged' => true,
            'database_writer_stop_operator_acknowledged' => true,
            'pro_worker_stop_operator_acknowledged' => true,
            'candidate_finalization_operator_confirmed' => true,
            'external_source_serving_stop_verified' => false,
            'independent_database_writers_quiesced' => false,
            'external_pro_workers_quiesced' => false,
            'source_filesystem_writers_quiesced' => false,
            'power_loss_recovery_verified' => false,
            'source_activation_authorized' => false,
            'owner_authorized' => false,
            'publication_authorized' => false,
            'production_ready' => false,
        ];
    }

    private static function assertBaselineSourceCoordinator(string $previousStage): void
    {
        $coordinator = (new \ReflectionClass(self::class))->getFileName();
        $journal = (new \ReflectionClass(SourceTransitionJournal::class))->getFileName();
        $executor = (new \ReflectionClass(ExecutableSourceRollback::class))->getFileName();
        if (!is_string($coordinator) || !is_string($journal) || !is_string($executor)
            || realpath($coordinator) !== realpath(
                $previousStage.'/src/Release/MigrationActivationJournal.php'
            )
            || realpath($journal) !== realpath(
                $previousStage.'/src/Release/SourceTransitionJournal.php'
            )
            || realpath($executor) !== realpath(
                $previousStage.'/src/Release/ExecutableSourceRollback.php'
            )) {
            throw new RuntimeException(
                'Source activation must run from the independently verified baseline stage.'
            );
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
        $expected = self::expectedSourceJournalBytes(
            $root, $releaseToken, $sourceReview
        );
        $path = $root.'/storage/.source-transition-journal';
        $actual = SourceStageVerifier::inspectPrivateFile($path, 4096, true)['bytes'];
        if (!hash_equals($expected, $actual)) {
            throw new RuntimeException('Source transition receipt is not bound to this migration plan.');
        }
        return hash('sha256', $actual);
    }

    /** @param array<string,mixed> $sourceReview */
    private static function expectedSourceJournalBytes(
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
        return $expected;
    }

    private static function removeExactSourceReceipt(
        string $path, string $expectedBytes
    ): void {
        $actual = SourceStageVerifier::inspectPrivateFile(
            $path, 4096, true
        )['bytes'];
        if (!hash_equals($expectedBytes, $actual)) {
            throw new RuntimeException(
                'Cannot remove a changed candidate source receipt.'
            );
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
        if (!unlink($path) || file_exists($path) || is_link($path)) {
            throw new RuntimeException(
                'Cannot durably release candidate source receipt.'
            );
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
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

    /**
     * @param array<string,mixed> $record
     * @param array<string,mixed> $plan
     * @param list<string> $migrationIds
     */
    private static function validateDynamicRecord(
        array $record,
        #[\SensitiveParameter] string $releaseToken,
        string $root,
        string $database,
        array $plan,
        array $migrationIds,
        string $planSha256,
        string $sourceJournalSha256,
        PDO $pdo,
        bool $allowPrepared = false
    ): void {
        $state = $record['state'] ?? null;
        $next = $record['next_migration_index'] ?? null;
        $authorized = $record['database_execution_authorized'] ?? null;
        $allowed = self::DYNAMIC_STATES;
        if ($allowPrepared) {
            $allowed[] = 'prepared_no_database_writes';
        }
        $withoutMac = $record;
        $ownerMac = $withoutMac['owner_mac'] ?? null;
        unset($withoutMac['owner_mac']);
        if (($record['schema'] ?? null) !== 'adult-core-migration-activation-journal-v1'
            || !is_string($state) || !in_array($state, $allowed, true)
            || !is_int($next) || $next < 0 || $next > count($migrationIds)
            || !is_bool($authorized)
            || !is_string($ownerMac)
            || preg_match('/^[a-f0-9]{64}$/D', $ownerMac) !== 1
            || !hash_equals(self::mac($withoutMac, $releaseToken), $ownerMac)
            || ($record['site_sha256'] ?? null) !== hash('sha256', $root)
            || ($record['database_name_sha256'] ?? null) !== hash('sha256', $database)
            || ($record['baseline_version'] ?? null) !== ($plan['baseline_version'] ?? null)
            || ($record['candidate_version'] ?? null) !== ($plan['candidate_version'] ?? null)
            || ($record['baseline_schema_revision'] ?? null) !== ($plan['baseline_schema_revision'] ?? null)
            || ($record['candidate_schema_revision'] ?? null) !== ($plan['candidate_schema_revision'] ?? null)
            || ($record['migration_count'] ?? null) !== count($migrationIds)
            || ($record['migration_ids_sha256'] ?? null) !== hash('sha256', json_encode(
                $migrationIds, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ))
            || ($record['migration_plan_sha256'] ?? null) !== $planSha256
            || ($record['source_transition_journal_sha256'] ?? null) !== $sourceJournalSha256
            || !is_string($record['baseline_migration_ledger_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $record['baseline_migration_ledger_sha256']) !== 1
            || !is_string($record['baseline_table_inventory_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $record['baseline_table_inventory_sha256']) !== 1
            || !is_string($record['created_utc'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $record['created_utc']) !== 1) {
            throw new RuntimeException('Migration journal no longer matches its signed plan, database or owner.');
        }
        if (($state === 'prepared_no_database_writes'
                && ($next !== 0 || $authorized))
            || ($state === 'restored_baseline' && ($next !== 0 || $authorized))
            || ($state === 'all_forward_verified'
                && ($next !== count($migrationIds) || !$authorized))
            || (in_array($state, [
                'candidate_finalization_intent',
                'candidate_source_receipt_released',
            ], true) && ($next !== count($migrationIds) || !$authorized))
            || (in_array($state, [
                'forward_intent_recorded', 'forward_committed_unverified', 'forward_verified',
                'forward_ambiguous_partial_ddl',
                'rollback_intent_recorded', 'rollback_committed_unverified', 'rollback_verified',
                'rollback_ambiguous_partial_ddl',
            ], true) && !$authorized)
            || ($state === 'forward_verified' && ($next < 1 || $next >= count($migrationIds)))
            || ($state === 'rollback_verified' && ($next < 1 || $next >= count($migrationIds)))
            || (str_starts_with($state, 'forward_')
                && $state !== 'forward_verified' && $next >= count($migrationIds))
            || (str_starts_with($state, 'rollback_')
                && $state !== 'rollback_verified' && $next < 1)) {
            throw new RuntimeException('Migration journal state transition is invalid.');
        }
        if (in_array($state, ['prepared_no_database_writes', 'restored_baseline'], true)) {
            $ledger = InstalledMigrationLedger::inspect($root, $pdo);
            if (!hash_equals(
                $record['baseline_migration_ledger_sha256'],
                $ledger['migration_ledger_sha256']
            ) || !hash_equals(
                $record['baseline_table_inventory_sha256'],
                $ledger['innodb_table_inventory_sha256']
            )) {
                throw new RuntimeException('Migration journal baseline evidence changed.');
            }
        }
        $allLedgerRows = $pdo->query(
            'SELECT version, applied_at FROM ac_schema_migrations ORDER BY BINARY version LIMIT 501'
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($allLedgerRows) || count($allLedgerRows) > 500) {
            throw new RuntimeException('Migration journal ledger exceeds safe recovery bounds.');
        }
        $baselineRows = [];
        foreach ($allLedgerRows as $row) {
            $version = $row['version'] ?? null;
            $applied = $row['applied_at'] ?? null;
            if (!is_string($version) || !is_string($applied)) {
                throw new RuntimeException('Migration journal ledger changed during recovery review.');
            }
            if (!in_array($version, $migrationIds, true)) {
                $baselineRows[] = [$version, $applied];
            }
        }
        if (!hash_equals(
            $record['baseline_migration_ledger_sha256'],
            hash('sha256', json_encode(
                $baselineRows, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ))
        )) {
            throw new RuntimeException('Non-candidate migration ledger changed during journal execution.');
        }

        $ambiguousForward = in_array($state, [
            'forward_intent_recorded', 'forward_committed_unverified',
            'forward_ambiguous_partial_ddl',
        ], true);
        $ambiguousRollback = in_array($state, [
            'rollback_intent_recorded', 'rollback_committed_unverified',
            'rollback_ambiguous_partial_ddl',
        ], true);
        foreach ($migrationIds as $index => $id) {
            $statement = $pdo->prepare(
                'SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?'
            );
            $statement->execute([$id]);
            $count = (int) $statement->fetchColumn();
            if ($count < 0 || $count > 1) {
                throw new RuntimeException('Candidate migration ledger multiplicity is invalid.');
            }
            if ($ambiguousForward) {
                $valid = $index < $next ? $count === 1
                    : ($index === $next ? in_array($count, [0, 1], true) : $count === 0);
            } elseif ($ambiguousRollback) {
                $target = $next - 1;
                $valid = $index < $target ? $count === 1
                    : ($index === $target ? in_array($count, [0, 1], true) : $count === 0);
            } else {
                $valid = $index < $next ? $count === 1 : $count === 0;
            }
            if (!$valid) {
                throw new RuntimeException('Candidate migration ledger contradicts the durable journal prefix.');
            }
        }
    }

    /** @param list<string> $migrationIds @return array<string,mixed> */
    private static function report(
        string $state,
        array $migrationIds,
        string $planSha256,
        string $sourceJournalSha256,
        string $baselineLedgerSha256,
        string $baselineTableSha256,
        bool $removed,
        int $next
    ): array {
        $rolledBack = in_array($state, [
            'rollback_verified', 'restored_baseline',
            'cancelled_after_verified_rollback',
        ], true);
        $quarantined = in_array($state, [
            'forward_ambiguous_partial_ddl', 'rollback_ambiguous_partial_ddl',
        ], true);
        $executed = !in_array($state, [
            'prepared_no_database_writes', 'cancelled_without_database_writes',
        ], true) && ($state !== 'forward_intent_recorded' || $next > 0);
        return [
            'schema' => 'adult-core-migration-activation-journal-v1',
            'state' => $state,
            'migration_ids' => $migrationIds,
            'next_migration_index' => $next,
            'migration_plan_sha256' => $planSha256,
            'source_transition_journal_sha256' => $sourceJournalSha256,
            'baseline_migration_ledger_sha256' => $baselineLedgerSha256,
            'baseline_table_inventory_sha256' => $baselineTableSha256,
            'source_transition_journal_authenticated' => true,
            'signed_migration_plan_authenticated' => true,
            'owned_source_maintenance_verified' => true,
            'cooperating_database_lock_held' => true,
            'migration_intent_durably_recorded' => !$removed,
            'migration_journal_removed' => $removed,
            'database_migrations_executed' => $executed,
            'database_execution_authorized' => !$removed
                && !in_array($state, ['restored_baseline'], true),
            'database_rollback_verified' => $rolledBack,
            'ambiguous_partial_ddl_quarantined' => $quarantined,
            'automatic_migration_execution_permitted' => !$quarantined,
            'manual_database_repair_authorized' => false,
            'independent_database_writers_quiesced' => false,
            'source_activation_authorized' => false,
            'power_loss_recovery_verified' => false,
            'production_ready' => false,
        ];
    }

    /** @param array<string,mixed> $record @return array<string,mixed> */
    private static function transition(
        string $path,
        array $record,
        #[\SensitiveParameter] string $releaseToken,
        string $state,
        int $next,
        bool $authorized
    ): array {
        if (!in_array($state, self::DYNAMIC_STATES, true)) {
            throw new RuntimeException('Unknown migration journal transition.');
        }
        $record['state'] = $state;
        $record['next_migration_index'] = $next;
        $record['database_execution_authorized'] = $authorized;
        unset($record['owner_mac']);
        $record['owner_mac'] = self::mac($record, $releaseToken);
        $bytes = json_encode(
            $record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        )."\n";
        self::replace($path, $bytes);
        return $record;
    }

    private static function replace(string $path, string $bytes): void
    {
        $pending = $path.'.pending';
        if (file_exists($pending) || is_link($pending)) {
            throw new RuntimeException('Unexplained pending migration journal update requires recovery.');
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
        $mask = umask(0077);
        try {
            $handle = @fopen($pending, 'x+b');
        } finally {
            umask($mask);
        }
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot create pending migration journal update.');
        }
        try {
            if (!chmod($pending, 0600) || fwrite($handle, $bytes) !== strlen($bytes)
                || !fflush($handle) || !fsync($handle)) {
                throw new RuntimeException('Incomplete pending migration journal retained for recovery.');
            }
        } finally {
            fclose($handle);
        }
        if (!rename($pending, $path)) {
            throw new RuntimeException('Cannot atomically publish migration journal transition.');
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
        if (!hash_equals($bytes, self::read($path)['bytes'])) {
            throw new RuntimeException('Migration journal changed after durable transition publication.');
        }
    }

    private static function remove(string $path): void
    {
        SourceFilesystemDurability::syncDirectory(dirname($path));
        if (!unlink($path) || file_exists($path) || is_link($path)) {
            throw new RuntimeException('Cannot remove verified migration journal.');
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
    }

    private static function sealCandidateStage(string $stage): void
    {
        $root = realpath($stage);
        if ($root === false || $root !== $stage || is_link($stage) || !is_dir($root)) {
            throw new RuntimeException('Candidate migration stage is unsafe.');
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if ($item->isLink() || (!$item->isFile() && !$item->isDir())
                || !chmod($path, $item->isDir() ? 0500 : 0400)) {
                throw new RuntimeException('Cannot seal authenticated candidate stage read-only.');
            }
        }
        if (!chmod($root, 0500)) {
            throw new RuntimeException('Cannot seal candidate stage root read-only.');
        }
    }

    private static function unsealCandidateStage(string $stage): void
    {
        $root = realpath($stage);
        if ($root === false || $root !== $stage || is_link($stage) || !is_dir($root)) {
            throw new RuntimeException('Candidate migration stage is unsafe.');
        }
        if (!chmod($root, 0700)) {
            throw new RuntimeException('Cannot reopen candidate stage root for controlled cleanup.');
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if ($item->isLink() || (!$item->isFile() && !$item->isDir())
                || !chmod($path, $item->isDir() ? 0700 : 0600)) {
                throw new RuntimeException('Cannot reopen authenticated candidate stage safely.');
            }
        }
    }

    /**
     * A verifier's fixed status-1 refusal means the asserted postcondition is
     * false. Execution-profile and parent-side failures remain fatal.
     *
     * @param array<string,mixed> $protocol
     * @param list<array{path:string,sha256:string}> $sourceInventory
     * @param array<string,mixed> $record
     */
    private static function tryVerifier(
        PDO $pdo,
        string $root,
        string $candidateStage,
        string $database,
        array $protocol,
        array $sourceInventory,
        string $phase,
        string $journalPath,
        array $record,
        #[\SensitiveParameter] string $releaseToken
    ): bool {
        if (!in_array($phase, ['verify_forward', 'verify_rollback'], true)) {
            throw new RuntimeException('Unknown migration verifier phase.');
        }
        try {
            self::runWorker(
                $pdo, $root, $candidateStage, $database, $protocol,
                $sourceInventory, $phase, $journalPath, $record, $releaseToken
            );
            return true;
        } catch (RuntimeException $failure) {
            if ($failure->getMessage()
                === 'Journaled candidate migration protocol was refused (status 1).') {
                return false;
            }
            throw $failure;
        }
    }

    /**
     * Prove that no independently connected journal worker still owns its
     * connection-scoped mutex. The temporary acquisition is released before
     * any child is launched.
     */
    private static function assertWorkerQuiescent(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->inTransaction()) {
            throw new RuntimeException('Migration-worker quiescence requires an idle MySQL connection.');
        }
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $acquire->execute([self::WORKER_LOCK]);
        $acquired = $acquire->fetchColumn();
        $acquire->closeCursor();
        if ((string) $acquired !== '1') {
            throw new RuntimeException(
                'Journaled migration worker is still active; retain recovery state.'
            );
        }
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([self::WORKER_LOCK]);
        $released = $release->fetchColumn();
        $release->closeCursor();
        if ((string) $released !== '1') {
            throw new RuntimeException('Migration-worker quiescence probe could not be released.');
        }
    }

    /**
     * Authenticate a crash-retained fixed request against the exact current
     * journal before removing it. Only advance() performs this recovery.
     *
     * @param array<string,mixed> $record
     */
    private static function clearOrphanWorkerRequest(
        string $root,
        string $journalPath,
        array $record,
        #[\SensitiveParameter] string $releaseToken
    ): bool {
        $path = $root.self::WORKER_REQUEST;
        if (!file_exists($path) && !is_link($path)) {
            return false;
        }
        $stored = self::readWorkerRequest($path);
        try {
            $request = json_decode($stored['bytes'], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Orphan migration-worker request JSON is invalid.');
        }
        $expectedKeys = [
            'format', 'installed_root', 'candidate_stage', 'database', 'phase',
            'protocol', 'source_inventory', 'journal_sha256', 'authorization_mac',
        ];
        $authorizationMac = is_array($request)
            ? ($request['authorization_mac'] ?? null) : null;
        $authorized = $request;
        if (is_array($authorized)) {
            unset($authorized['authorization_mac']);
        }
        $current = self::read($journalPath);
        if (!is_array($request) || array_is_list($request)
            || array_keys($request) !== $expectedKeys
            || ($request['format'] ?? null) !== 'adult-core-journaled-migration-worker-v1'
            || ($request['installed_root'] ?? null) !== $root
            || !is_string($request['candidate_stage'] ?? null)
            || !is_string($request['database'] ?? null)
            || !in_array($request['phase'] ?? null, [
                'forward_interruption', 'verify_forward',
                'rollback_interruption', 'verify_rollback',
            ], true)
            || !is_array($request['protocol'] ?? null)
            || !is_array($request['source_inventory'] ?? null)
            || !is_string($request['journal_sha256'] ?? null)
            || !hash_equals(hash('sha256', $current['bytes']), $request['journal_sha256'])
            || $current['data'] !== $record
            || !is_string($authorizationMac)
            || preg_match('/^[a-f0-9]{64}$/D', $authorizationMac) !== 1
            || !is_array($authorized)
            || !hash_equals(
                hash_hmac('sha256', json_encode(
                    $authorized, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                ), hex2bin($releaseToken)),
                $authorizationMac
            )) {
            throw new RuntimeException(
                'Orphan migration-worker request does not authenticate the current journal.'
            );
        }
        self::removeWorkerRequest($path, $stored['bytes']);
        return true;
    }

    /** @return array{bytes:string,stat:array<string,mixed>} */
    private static function readWorkerRequest(string $path): array
    {
        $safe = static fn(mixed $stat): bool => is_array($stat)
            && (($stat['mode'] ?? 0) & 0170000) === 0100000
            && (($stat['mode'] ?? 0) & 0777) === 0600
            && ($stat['nlink'] ?? 0) === 1
            && ($stat['size'] ?? 0) >= 1
            && ($stat['size'] ?? 0) <= self::WORKER_REQUEST_LIMIT;
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!$safe($before) || is_link($path)) {
            throw new RuntimeException('Migration-worker request custody is unsafe.');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot open migration-worker request.');
        }
        try {
            $opened = fstat($handle);
            if (!$safe($opened)
                || $opened['dev'] !== $before['dev']
                || $opened['ino'] !== $before['ino']) {
                throw new RuntimeException('Migration-worker request changed before reading.');
            }
            $bytes = '';
            while (!feof($handle)) {
                $chunk = fread(
                    $handle,
                    min(65536, self::WORKER_REQUEST_LIMIT - strlen($bytes) + 1)
                );
                if (!is_string($chunk) || ($chunk === '' && !feof($handle))) {
                    throw new RuntimeException('Migration-worker request cannot be read.');
                }
                $bytes .= $chunk;
                if (strlen($bytes) > self::WORKER_REQUEST_LIMIT
                    || strlen($bytes) > $opened['size']) {
                    throw new RuntimeException('Migration-worker request exceeded verified size.');
                }
            }
            $after = fstat($handle);
            clearstatcache(true, $path);
            $named = @lstat($path);
            foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
                if (!$safe($after) || !$safe($named)
                    || ($after[$field] ?? null) !== ($opened[$field] ?? null)
                    || ($named[$field] ?? null) !== ($opened[$field] ?? null)) {
                    throw new RuntimeException('Migration-worker request changed while reading.');
                }
            }
            if (strlen($bytes) !== $opened['size']) {
                throw new RuntimeException('Migration-worker request read was incomplete.');
            }
            return ['bytes' => $bytes, 'stat' => $opened];
        } finally {
            fclose($handle);
        }
    }

    private static function publishWorkerRequest(string $path, string $bytes): void
    {
        if (strlen($bytes) < 1 || strlen($bytes) > self::WORKER_REQUEST_LIMIT) {
            throw new RuntimeException('Journaled migration request exceeds its fixed bound.');
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
        $mask = umask(0077);
        try {
            $handle = @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot exclusively create journaled migration request.');
        }
        try {
            $offset = 0;
            while ($offset < strlen($bytes)) {
                $written = fwrite($handle, substr($bytes, $offset));
                if (!is_int($written) || $written < 1) {
                    throw new RuntimeException('Cannot write complete journaled migration request.');
                }
                $offset += $written;
            }
            if (!chmod($path, 0600) || !fflush($handle) || !fsync($handle)) {
                throw new RuntimeException('Cannot durably publish journaled migration request.');
            }
        } finally {
            fclose($handle);
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
        if (!hash_equals($bytes, self::readWorkerRequest($path)['bytes'])) {
            throw new RuntimeException('Journaled migration request changed after publication.');
        }
    }

    private static function removeWorkerRequest(string $path, string $expectedBytes): void
    {
        if (!hash_equals($expectedBytes, self::readWorkerRequest($path)['bytes'])) {
            throw new RuntimeException('Migration-worker request changed before removal.');
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
        if (!unlink($path) || file_exists($path) || is_link($path)) {
            throw new RuntimeException('Cannot remove verified migration-worker request.');
        }
        SourceFilesystemDurability::syncDirectory(dirname($path));
    }

    /**
     * @param array<string,mixed> $protocol
     * @param list<array{path:string,sha256:string}> $sourceInventory
     * @param array<string,mixed> $record
     */
    private static function runWorker(
        PDO $pdo,
        string $root,
        string $candidateStage,
        string $database,
        array $protocol,
        array $sourceInventory,
        string $phase,
        string $journalPath,
        array $record,
        #[\SensitiveParameter] string $releaseToken
    ): void {
        if (!function_exists('proc_open')
            || !in_array($phase, [
                'forward_interruption', 'verify_forward',
                'rollback_interruption', 'verify_rollback',
            ], true)) {
            throw new RuntimeException('Journaled isolated migration worker is unavailable.');
        }
        if (PHP_OS_FAMILY !== 'Linux') {
            throw new RuntimeException('Journaled migration worker requires Linux hardening.');
        }
        self::assertWorkerQuiescent($pdo);
        $setpriv = '/usr/bin/setpriv';
        $setprivStat = @lstat($setpriv);
        if (!is_array($setprivStat) || is_link($setpriv) || !is_file($setpriv)
            || !is_executable($setpriv) || ($setprivStat['mode'] & 0022) !== 0
            || ($setprivStat['uid'] ?? -1) !== 0) {
            throw new RuntimeException('Trusted Linux setpriv launcher is unavailable.');
        }
        $worker = dirname(__DIR__, 2).'/scripts/internal/run-disposable-migration-protocol.php';
        if (is_link($worker) || !is_file($worker) || !is_readable($worker)) {
            throw new RuntimeException('Trusted journaled migration worker is unavailable.');
        }
        $journalBytes = self::read($journalPath)['bytes'];
        $expectedBytes = json_encode(
            $record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        )."\n";
        if (!hash_equals($expectedBytes, $journalBytes)) {
            throw new RuntimeException('Migration journal changed before worker launch.');
        }
        $request = [
            'format' => 'adult-core-journaled-migration-worker-v1',
            'installed_root' => $root,
            'candidate_stage' => $candidateStage,
            'database' => $database,
            'phase' => $phase,
            'protocol' => $protocol,
            'source_inventory' => $sourceInventory,
            'journal_sha256' => hash('sha256', $journalBytes),
        ];
        $request['authorization_mac'] = hash_hmac('sha256', json_encode(
            $request, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ), hex2bin($releaseToken));
        $bytes = json_encode(
            $request, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        )."\n";
        $requestPath = $root.self::WORKER_REQUEST;
        self::publishWorkerRequest($requestPath, $bytes);
        $process = null;
        $pipes = [];
        $exitCode = -1;
        try {
            $command = [
                $setpriv, '--no-new-privs', '--inh-caps=-all', '--ambient-caps=-all',
                PHP_BINARY,
                '-d', 'allow_url_fopen=0', '-d', 'allow_url_include=0',
                '-d', 'enable_dl=0', '-d', 'ffi.enable=0',
                '-d', 'disable_classes=FFI', '-d', 'display_errors=0',
                '-d', 'log_errors=0', '-d', 'memory_limit=128M',
                '-d', 'disable_functions='.implode(',', [
                    'exec','system','passthru','shell_exec','proc_open','popen',
                    'pcntl_exec','pcntl_fork','dl','putenv','mail','chmod','chown',
                    'chgrp','unlink','rename','copy','mkdir','rmdir','touch','symlink',
                    'link','file_put_contents','tempnam','tmpfile','fopen','fsockopen',
                    'pfsockopen','stream_socket_client','stream_socket_server','curl_init',
                    'curl_exec','curl_multi_exec','socket_create','socket_create_pair',
                    'socket_connect','socket_send','socket_sendmsg','socket_sendto','socket_write',
                ]),
                $worker, $requestPath,
            ];
            $null = '/dev/null';
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['file', $null, 'ab'],
            ];
            $descriptorPaths = glob('/proc/self/fd/[0-9]*');
            if (!is_array($descriptorPaths)) {
                throw new RuntimeException('Cannot inventory inherited migration-worker descriptors.');
            }
            $inheritedCount = 0;
            foreach ($descriptorPaths as $descriptorPath) {
                $descriptor = (int) basename($descriptorPath);
                if ($descriptor <= 2) {
                    continue;
                }
                $descriptorTarget = @readlink($descriptorPath);
                if (!is_string($descriptorTarget)) {
                    continue;
                }
                if ($descriptor > 4096) {
                    throw new RuntimeException('Migration-worker inherited descriptor number is unsafe.');
                }
                if (++$inheritedCount > 128) {
                    throw new RuntimeException('Migration-worker inherited descriptor bound exceeded.');
                }
                // proc_open maps each stable parent descriptor to /dev/null
                // in the child before exec. This prevents the child from
                // retaining the parent's PDO socket or request-lock flock.
                $descriptors[$descriptor] = ['file', $null, 'r'];
            }
            ksort($descriptors);
            $process = proc_open(
                $command, $descriptors, $pipes, null, null, ['bypass_shell' => true]
            );
            if (!is_resource($process)
                || !isset($pipes[0], $pipes[1])
                || !is_resource($pipes[0]) || !is_resource($pipes[1])) {
                throw new RuntimeException('Cannot start journaled migration worker.');
            }
            if (fwrite($pipes[0], $releaseToken."\n") !== 65) {
                throw new RuntimeException('Cannot authorize journaled migration worker.');
            }
            if (!stream_set_blocking($pipes[1], false)) {
                throw new RuntimeException('Cannot inspect journaled migration worker readiness.');
            }
            $readyExpected = "AC_JOURNALED_WORKER_READY\n";
            $readyObserved = '';
            $readyDeadline = microtime(true) + 30;
            do {
                $chunk = fread($pipes[1], 8192);
                if (!is_string($chunk)) {
                    throw new RuntimeException('Cannot read journaled migration worker readiness.');
                }
                $readyObserved .= $chunk;
                if (strlen($readyObserved) > strlen($readyExpected)
                    || ($readyObserved !== ''
                        && !str_starts_with($readyExpected, $readyObserved))) {
                    throw new RuntimeException('Journaled migration worker emitted invalid readiness.');
                }
                if (hash_equals($readyExpected, $readyObserved)) {
                    break;
                }
                $status = proc_get_status($process);
                if (!is_array($status)) {
                    throw new RuntimeException('Cannot inspect journaled migration worker startup.');
                }
                if (!$status['running']) {
                    $startupExit = (int) $status['exitcode'];
                    if ($startupExit >= 10 && $startupExit <= 16) {
                        throw new RuntimeException(
                            'Journaled migration worker execution profile was refused (invariant '
                            .$startupExit.').'
                        );
                    }
                    throw new RuntimeException(
                        'Journaled migration worker failed before readiness (status '
                        .$startupExit.').'
                    );
                }
                if (microtime(true) >= $readyDeadline) {
                    throw new RuntimeException('Journaled migration worker readiness timed out.');
                }
                usleep(25000);
            } while (true);
            if (fwrite($pipes[0], "GO\n") !== 3 || !fflush($pipes[0])) {
                throw new RuntimeException('Cannot release ready journaled migration worker.');
            }
            fclose($pipes[0]);
            unset($pipes[0]);
            $deadline = microtime(true) + 60;
            do {
                do {
                    $discarded = fread($pipes[1], 8192);
                    if (!is_string($discarded)) {
                        throw new RuntimeException('Cannot drain journaled migration worker output.');
                    }
                } while ($discarded !== '');
                $status = proc_get_status($process);
                if (!is_array($status)) {
                    throw new RuntimeException('Cannot inspect journaled migration worker.');
                }
                if (!$status['running']) {
                    $exitCode = (int) $status['exitcode'];
                    break;
                }
                if (microtime(true) >= $deadline) {
                    proc_terminate($process);
                    usleep(250000);
                    $status = proc_get_status($process);
                    if (is_array($status) && $status['running']) {
                        proc_terminate($process, 9);
                    }
                    throw new RuntimeException('Journaled migration worker exceeded its time bound.');
                }
                usleep(50000);
            } while (true);
            while (($discarded = fread($pipes[1], 8192)) !== '') {
                if (!is_string($discarded)) {
                    throw new RuntimeException('Cannot finish draining journaled migration worker output.');
                }
            }
            fclose($pipes[1]);
            unset($pipes[1]);
            $closed = proc_close($process);
            $process = null;
            if ($exitCode < 0) {
                $exitCode = $closed;
            }
        } finally {
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            if (isset($pipes[1]) && is_resource($pipes[1])) {
                fclose($pipes[1]);
            }
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            self::removeWorkerRequest($requestPath, $bytes);
        }
        self::assertWorkerQuiescent($pdo);
        if (!hash_equals($journalBytes, self::read($journalPath)['bytes'])) {
            throw new RuntimeException('Migration journal changed while isolated worker ran.');
        }
        $expected = in_array($phase, [
            'forward_interruption', 'rollback_interruption',
        ], true) ? ($phase === 'forward_interruption' ? 75 : 76) : 0;
        if ($exitCode !== $expected) {
            if ($exitCode >= 10 && $exitCode <= 16) {
                throw new RuntimeException(
                    'Journaled migration worker execution profile was refused (invariant '.$exitCode.').'
                );
            }
            throw new RuntimeException(
                'Journaled candidate migration protocol was refused (status '.$exitCode.').'
            );
        }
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
