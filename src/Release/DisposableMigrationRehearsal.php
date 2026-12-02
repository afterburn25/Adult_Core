<?php

declare(strict_types=1);

namespace AdultCore\Release;

use AdultCore\Database\ProvisioningLock;
use PDO;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Executes an authenticated candidate migration protocol only against a
 * caller-confirmed disposable MySQL/MariaDB database.
 *
 * This is maintainer rehearsal evidence, not a production updater. Candidate
 * PHP is intentionally executed, the cooperating provisioning mutex is only
 * advisory, and no source activation or crash-recovery claim is made.
 */
final class DisposableMigrationRehearsal
{
    public const CONFIRMATION = 'YES_THIS_IS_A_DISPOSABLE_DATABASE';
    private const MAX_TABLES = 128;
    private const MAX_ROWS_PER_TABLE = 10000;
    private const MAX_SNAPSHOT_BYTES = 33554432;
    private const MAX_SOURCE_BYTES = 1048576;

    /**
     * @return array<string,mixed>
     */
    public static function rehearse(
        string $installedRoot,
        PDO $pdo,
        string $confirmation,
        string $baselineZip,
        string $baselineManifest,
        string $baselineSignature,
        string $candidateZip,
        string $candidateManifest,
        string $candidateSignature,
        string $trustedPublicKeyPem
    ): array {
        if (!hash_equals(self::CONFIRMATION, $confirmation)) {
            throw new RuntimeException('Disposable migration rehearsal confirmation is missing.');
        }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $pdo->inTransaction()) {
            throw new RuntimeException('Disposable migration rehearsal requires an idle MySQL connection.');
        }
        $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($database)
            || preg_match('/^(?:adultcore|ac)_(?:ci|test|rehearsal)(?:_[a-z0-9_]+)?$/D', $database) !== 1) {
            throw new RuntimeException('Disposable migration rehearsal database name is unsafe.');
        }

        $plan = SignedCandidateDbContract::inspectInstalled(
            $installedRoot,
            $pdo,
            $baselineZip,
            $baselineManifest,
            $baselineSignature,
            $candidateZip,
            $candidateManifest,
            $candidateSignature,
            $trustedPublicKeyPem
        );
        $entries = $plan['candidate_migration_implementations'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || $entries === []) {
            throw new RuntimeException('Signed candidate has no migration protocol to rehearse.');
        }
        $inventory = SourceArchive::verifiedInventory(
            $candidateZip, $candidateManifest, $candidateSignature, $trustedPublicKeyPem
        );
        $archiveFiles = [];
        foreach ($inventory['files'] as $file) {
            $archiveFiles[$file['path']] = $file['sha256'];
        }

        $lock = ProvisioningLock::acquire($pdo);
        $privateDirectory = null;
        $loaded = [];
        try {
            $lock->assertHeld();
            $privateDirectory = sys_get_temp_dir().'/adult-core-migration-rehearsal-'.bin2hex(random_bytes(12));
            if (!mkdir($privateDirectory, 0700) || !chmod($privateDirectory, 0700)) {
                throw new RuntimeException('Cannot create private migration rehearsal directory.');
            }
            clearstatcache(true, $privateDirectory);
            if ((fileperms($privateDirectory) & 0777) !== 0700 || is_link($privateDirectory)) {
                throw new RuntimeException('Private migration rehearsal directory permissions are unsafe.');
            }
            foreach ($entries as $index => $entry) {
                if (!is_array($entry) || !is_string($entry['path'] ?? null)
                    || !is_string($entry['class'] ?? null) || !is_string($entry['sha256'] ?? null)
                    || !isset($archiveFiles[$entry['path']])) {
                    throw new RuntimeException('Authenticated migration rehearsal plan is invalid.');
                }
                $source = self::archiveSource(
                    $candidateZip, $entry['path'], $archiveFiles[$entry['path']], $entry['sha256']
                );
                $path = $privateDirectory.'/migration-'.$index.'.php';
                if (file_put_contents($path, $source, LOCK_EX) !== strlen($source)
                    || !chmod($path, 0600)) {
                    throw new RuntimeException('Cannot materialize authenticated migration source privately.');
                }
                clearstatcache(true, $path);
                $stat = lstat($path);
                if (!is_array($stat) || is_link($path) || !is_file($path)
                    || ($stat['mode'] & 0777) !== 0600 || ($stat['nlink'] ?? 0) !== 1) {
                    throw new RuntimeException('Private migration rehearsal source permissions are unsafe.');
                }
                $loaded[] = self::loadProtocol($path, $entry);
                $lock->assertHeld();
            }

            $lock->assertHeld();
            $before = self::snapshot($pdo, $database);
            $attempted = [];
            try {
                foreach ($loaded as $protocol) {
                    $attempted[] = $protocol;
                    self::invoke($protocol, 'forward', $pdo);
                    $lock->assertHeld();
                    self::assertLedgerCount($pdo, $protocol['id'], 1);
                    self::invoke($protocol, 'verify_forward', $pdo);
                    $lock->assertHeld();
                }
                $forward = self::snapshot($pdo, $database);
                if (hash_equals($before['sha256'], $forward['sha256'])) {
                    throw new RuntimeException('Candidate migration forward protocol made no observable database change.');
                }
                foreach (array_reverse($loaded) as $protocol) {
                    self::invoke($protocol, 'rollback', $pdo);
                    $lock->assertHeld();
                    self::assertLedgerCount($pdo, $protocol['id'], 0);
                    self::invoke($protocol, 'verify_rollback', $pdo);
                    $lock->assertHeld();
                }
                $restored = self::snapshot($pdo, $database);
                if (!hash_equals($before['sha256'], $restored['sha256'])) {
                    throw new RuntimeException('Candidate migration rollback did not restore exact disposable database state.');
                }
            } catch (Throwable $failure) {
                $cleanupFailure = self::rollbackAttempted($attempted, $pdo, $lock);
                $restoredAfterFailure = false;
                try {
                    $restoredAfterFailure = hash_equals(
                        $before['sha256'], self::snapshot($pdo, $database)['sha256']
                    );
                } catch (Throwable) {
                    // Preserve the primary failure and report unsafe cleanup below.
                }
                if ($cleanupFailure !== null || !$restoredAfterFailure) {
                    throw new RuntimeException(
                        'Disposable migration rehearsal failed and exact cleanup was not proven.',
                        0,
                        $cleanupFailure ?? $failure
                    );
                }
                throw new RuntimeException(
                    'Disposable migration rehearsal refused the candidate: '.$failure->getMessage(),
                    0,
                    $failure
                );
            }

            return [
                'schema' => 'adult-core-disposable-migration-rehearsal-v1',
                'disposable_database_confirmed' => true,
                'database_name_sha256' => hash('sha256', strtolower($database)),
                'signed_release_plan_authenticated' => true,
                'installed_baseline_ledger_verified' => true,
                'candidate_version' => $plan['candidate_version'],
                'migration_ids' => array_column($loaded, 'id'),
                'authenticated_candidate_sources_loaded' => true,
                'forward_methods_executed' => count($loaded),
                'forward_verification_methods_executed' => count($loaded),
                'rollback_methods_executed' => count($loaded),
                'rollback_verification_methods_executed' => count($loaded),
                'baseline_database_state_sha256' => $before['sha256'],
                'forward_database_state_sha256' => $forward['sha256'],
                'restored_database_state_sha256' => $restored['sha256'],
                'exact_database_state_restored' => true,
                'cooperating_database_lock_held_during_rehearsal' => true,
                'disposable_migrations_executed' => true,
                'candidate_dependency_process_isolated' => false,
                'crash_recovery_verified' => false,
                'independent_database_writers_quiesced' => false,
                'source_activation_authorized' => false,
                'production_ready' => false,
            ];
        } finally {
            if (is_string($privateDirectory) && is_dir($privateDirectory)) {
                foreach (glob($privateDirectory.'/*') ?: [] as $path) {
                    if (is_file($path) && !is_link($path)) {
                        unlink($path);
                    }
                }
                rmdir($privateDirectory);
            }
            $lock->release();
        }
    }

    /** @param array<string,mixed> $entry @return array<string,string> */
    private static function loadProtocol(string $path, array $entry): array
    {
        $class = $entry['class'];
        if (class_exists($class, false)) {
            throw new RuntimeException('Candidate migration class is already loaded in the rehearsal process.');
        }
        require $path;
        if (!class_exists($class, false)) {
            throw new RuntimeException('Authenticated migration source did not declare its bound class.');
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->getFileName() !== $path || !$reflection->isFinal()) {
            throw new RuntimeException('Authenticated migration class origin or declaration is invalid.');
        }
        $protocol = ['id' => $entry['id'], 'class' => $class];
        foreach (['forward', 'verify_forward', 'rollback', 'verify_rollback'] as $field) {
            if (!is_string($entry[$field] ?? null)) {
                throw new RuntimeException('Candidate migration rehearsal protocol is incomplete.');
            }
            $method = $reflection->getMethod($entry[$field]);
            self::assertMethodSignature($method);
            $protocol[$field] = $entry[$field];
        }
        return $protocol;
    }

    private static function assertMethodSignature(ReflectionMethod $method): void
    {
        $parameters = $method->getParameters();
        $parameterType = $parameters[0]->getType() ?? null;
        $returnType = $method->getReturnType();
        if (!$method->isPublic() || !$method->isStatic() || count($parameters) !== 1
            || !$parameterType instanceof ReflectionNamedType || $parameterType->isBuiltin()
            || $parameterType->getName() !== PDO::class || $parameterType->allowsNull()
            || !$returnType instanceof ReflectionNamedType || $returnType->getName() !== 'void') {
            throw new RuntimeException('Candidate migration method must be public static (PDO): void.');
        }
    }

    /** @param array<string,string> $protocol */
    private static function invoke(array $protocol, string $field, PDO $pdo): void
    {
        $callable = [$protocol['class'], $protocol[$field]];
        $callable($pdo);
        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable) {
                // The invariant failure below remains authoritative.
            }
            throw new RuntimeException('Candidate migration method left a database transaction open.');
        }
    }

    /** @param list<array<string,string>> $attempted */
    private static function rollbackAttempted(
        array $attempted, PDO $pdo, ProvisioningLock $lock
    ): ?Throwable
    {
        $first = null;
        foreach (array_reverse($attempted) as $protocol) {
            try {
                self::invoke($protocol, 'rollback', $pdo);
                $lock->assertHeld();
                self::assertLedgerCount($pdo, $protocol['id'], 0);
                self::invoke($protocol, 'verify_rollback', $pdo);
                $lock->assertHeld();
            } catch (Throwable $failure) {
                $first ??= $failure;
            }
        }
        return $first;
    }

    private static function assertLedgerCount(PDO $pdo, string $id, int $expected): void
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $statement->execute([$id]);
        if ((int) $statement->fetchColumn() !== $expected) {
            throw new RuntimeException('Candidate migration ledger transition is invalid.');
        }
    }

    /** @return array{sha256:string} */
    private static function snapshot(PDO $pdo, string $database): array
    {
        $statement = $pdo->prepare(
            'SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES '
            .'WHERE TABLE_SCHEMA=? ORDER BY BINARY TABLE_NAME'
        );
        $statement->execute([$database]);
        $tables = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($tables) || count($tables) > self::MAX_TABLES) {
            throw new RuntimeException('Disposable migration rehearsal table inventory exceeds safe bounds.');
        }
        $state = ['objects' => [], 'rows' => [], 'triggers' => [], 'routines' => [], 'events' => []];
        foreach ($tables as $table) {
            $name = $table['TABLE_NAME'] ?? null;
            $type = $table['TABLE_TYPE'] ?? null;
            if (!is_string($name) || !is_string($type) || strlen($name) > 64) {
                throw new RuntimeException('Disposable database contains an invalid table inventory.');
            }
            $quoted = '`'.str_replace('`', '``', $name).'`';
            $create = $pdo->query('SHOW CREATE '.($type === 'VIEW' ? 'VIEW ' : 'TABLE ').$quoted)
                ->fetch(PDO::FETCH_ASSOC);
            if (!is_array($create)) {
                throw new RuntimeException('Disposable database schema cannot be snapshotted.');
            }
            $state['objects'][] = [$name, $type, array_values($create)];
            if ($type !== 'BASE TABLE') {
                continue;
            }
            $rows = $pdo->query('SELECT * FROM '.$quoted)->fetchAll(PDO::FETCH_ASSOC);
            if (!is_array($rows) || count($rows) > self::MAX_ROWS_PER_TABLE) {
                throw new RuntimeException('Disposable migration rehearsal row inventory exceeds safe bounds.');
            }
            $encodedRows = [];
            foreach ($rows as $row) {
                $encoded = [];
                foreach ($row as $column => $value) {
                    $encoded[] = [$column, $value === null ? null : base64_encode((string) $value)];
                }
                $encodedRows[] = hash('sha256', json_encode(
                    $encoded, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                ));
            }
            sort($encodedRows, SORT_STRING);
            $state['rows'][] = [$name, $encodedRows];
        }
        foreach ([
            'triggers' => ['information_schema.TRIGGERS', 'TRIGGER_NAME', [
                'TRIGGER_NAME','EVENT_MANIPULATION','EVENT_OBJECT_TABLE','ACTION_STATEMENT',
                'ACTION_TIMING','SQL_MODE','CHARACTER_SET_CLIENT','COLLATION_CONNECTION',
            ]],
            'routines' => ['information_schema.ROUTINES', 'ROUTINE_NAME', [
                'ROUTINE_NAME','ROUTINE_TYPE','DATA_TYPE','ROUTINE_DEFINITION','SQL_MODE',
            ]],
            'events' => ['information_schema.EVENTS', 'EVENT_NAME', [
                'EVENT_NAME','EVENT_DEFINITION','EVENT_TYPE','EXECUTE_AT','INTERVAL_VALUE',
                'INTERVAL_FIELD','STATUS','SQL_MODE',
            ]],
        ] as $key => [$source, $order, $columns]) {
            $query = 'SELECT '.implode(',', $columns).' FROM '.$source
                .' WHERE '.($key === 'triggers' ? 'TRIGGER_SCHEMA' : ($key === 'routines' ? 'ROUTINE_SCHEMA' : 'EVENT_SCHEMA'))
                .'=? ORDER BY BINARY '.$order;
            $objectStatement = $pdo->prepare($query);
            $objectStatement->execute([$database]);
            $records = $objectStatement->fetchAll(PDO::FETCH_ASSOC);
            if (!is_array($records) || count($records) > self::MAX_TABLES) {
                throw new RuntimeException('Disposable database object inventory exceeds safe bounds.');
            }
            $state[$key] = $records;
        }
        $canonical = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($canonical) > self::MAX_SNAPSHOT_BYTES) {
            throw new RuntimeException('Disposable migration rehearsal snapshot exceeds safe bounds.');
        }
        return ['sha256' => hash('sha256', $canonical)];
    }

    private static function archiveSource(
        string $zipPath, string $path, string $archiveHash, string $canonicalHash
    ): string {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Signed migration rehearsal archive is unreadable.');
        }
        try {
            $stat = $zip->statName($path);
            if (!is_array($stat) || !is_int($stat['size'] ?? null)
                || $stat['size'] < 1 || $stat['size'] > self::MAX_SOURCE_BYTES) {
                throw new RuntimeException('Signed migration rehearsal source is missing or oversized.');
            }
            $source = $zip->getFromName($path);
        } finally {
            $zip->close();
        }
        if (!is_string($source) || !hash_equals($archiveHash, hash('sha256', $source))) {
            throw new RuntimeException('Signed migration rehearsal source differs from authenticated inventory.');
        }
        $canonical = str_replace("\r\n", "\n", $source);
        if (str_contains($canonical, "\r")
            || !hash_equals($canonicalHash, hash('sha256', $canonical))) {
            throw new RuntimeException('Signed migration rehearsal source identity is invalid.');
        }
        return $source;
    }
}
