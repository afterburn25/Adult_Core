<?php

declare(strict_types=1);

namespace AdultCore\Release;

use AdultCore\Database\ProvisioningLock;
use PDO;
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
    private const MAX_SOURCE_BYTES = 8388608;
    private const MAX_SOURCE_FILES = 2000;
    private const WORKER_TIMEOUT_SECONDS = 60;
    private const WORKER_DISABLED_FUNCTIONS = [
        'exec', 'system', 'passthru', 'shell_exec', 'proc_open', 'popen',
        'pcntl_exec', 'pcntl_fork', 'dl', 'putenv', 'mail',
        'chmod', 'chown', 'chgrp', 'unlink', 'rename', 'copy', 'mkdir',
        'rmdir', 'touch', 'symlink', 'link', 'file_put_contents', 'tempnam',
        'tmpfile', 'fopen', 'fsockopen', 'pfsockopen', 'stream_socket_client',
        'stream_socket_server', 'curl_init', 'curl_exec', 'curl_multi_exec',
        'socket_create', 'socket_create_pair', 'socket_connect', 'socket_send',
        'socket_sendmsg', 'socket_sendto', 'socket_write',
    ];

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
        $sourceInventory = [];
        foreach ($inventory['files'] as $file) {
            $archiveFiles[$file['path']] = $file['sha256'];
            if (str_starts_with($file['path'], 'src/')) {
                $sourceInventory[] = $file;
            }
        }
        if (count($sourceInventory) < 1 || count($sourceInventory) > self::MAX_SOURCE_FILES
            || !isset($archiveFiles['src/Support/Autoload.php'])) {
            throw new RuntimeException('Signed candidate source inventory is incomplete or oversized.');
        }

        $lock = ProvisioningLock::acquire($pdo);
        $privateDirectory = null;
        $candidateStage = null;
        $protocols = [];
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
            $candidateStage = $privateDirectory.'/candidate';
            self::stageCandidateSources($candidateZip, $candidateStage, $sourceInventory);
            self::lockCandidateStage($candidateStage);
            self::verifyCandidateStage($candidateStage, $sourceInventory);
            foreach ($entries as $entry) {
                if (!is_array($entry) || !is_string($entry['path'] ?? null)
                    || !is_string($entry['class'] ?? null) || !is_string($entry['sha256'] ?? null)
                    || !isset($archiveFiles[$entry['path']])) {
                    throw new RuntimeException('Authenticated migration rehearsal plan is invalid.');
                }
                $protocols[] = $entry;
            }

            $lock->assertHeld();
            $before = self::snapshot($pdo, $database);
            $attempted = [];
            try {
                foreach ($protocols as $protocol) {
                    $attempted[] = $protocol;
                    self::runIsolatedProtocol(
                        $installedRoot, $candidateStage, $database,
                        $protocol, $sourceInventory, 'forward'
                    );
                    $lock->assertHeld();
                    self::assertLedgerCount($pdo, $protocol['id'], 1);
                    self::verifyCandidateStage($candidateStage, $sourceInventory);
                }
                $forward = self::snapshot($pdo, $database);
                if (hash_equals($before['sha256'], $forward['sha256'])) {
                    throw new RuntimeException('Candidate migration forward protocol made no observable database change.');
                }
                foreach (array_reverse($protocols) as $protocol) {
                    self::runIsolatedProtocol(
                        $installedRoot, $candidateStage, $database,
                        $protocol, $sourceInventory, 'rollback'
                    );
                    $lock->assertHeld();
                    self::assertLedgerCount($pdo, $protocol['id'], 0);
                    self::verifyCandidateStage($candidateStage, $sourceInventory);
                }
                $restored = self::snapshot($pdo, $database);
                if (!hash_equals($before['sha256'], $restored['sha256'])) {
                    throw new RuntimeException('Candidate migration rollback did not restore exact disposable database state.');
                }

                // Repeat from the exact baseline, but deliberately terminate
                // the final forward worker after its auto-committed method and
                // ledger transition, before verify_forward can run. Recovery
                // must use fresh authenticated rollback workers.
                $attempted = [];
                $lastProtocol = count($protocols) - 1;
                foreach ($protocols as $index => $protocol) {
                    $attempted[] = $protocol;
                    self::runIsolatedProtocol(
                        $installedRoot, $candidateStage, $database,
                        $protocol, $sourceInventory,
                        $index === $lastProtocol ? 'forward_interruption' : 'forward'
                    );
                    $lock->assertHeld();
                    self::assertLedgerCount($pdo, $protocol['id'], 1);
                    self::verifyCandidateStage($candidateStage, $sourceInventory);
                }
                $interruptedProtocol = $protocols[$lastProtocol];
                self::runIsolatedProtocol(
                    $installedRoot, $candidateStage, $database,
                    $interruptedProtocol, $sourceInventory, 'verify_forward'
                );
                $lock->assertHeld();
                self::assertLedgerCount($pdo, $interruptedProtocol['id'], 1);
                self::verifyCandidateStage($candidateStage, $sourceInventory);
                $interrupted = self::snapshot($pdo, $database);
                if (hash_equals($before['sha256'], $interrupted['sha256'])) {
                    throw new RuntimeException('Interrupted migration forward boundary was not observable.');
                }
                foreach (array_reverse($protocols) as $index => $protocol) {
                    self::runIsolatedProtocol(
                        $installedRoot, $candidateStage, $database,
                        $protocol, $sourceInventory,
                        $index === 0 ? 'rollback_interruption' : 'rollback'
                    );
                    $lock->assertHeld();
                    self::assertLedgerCount($pdo, $protocol['id'], 0);
                    self::verifyCandidateStage($candidateStage, $sourceInventory);
                    if ($index === 0) {
                        self::runIsolatedProtocol(
                            $installedRoot, $candidateStage, $database,
                            $protocol, $sourceInventory, 'verify_rollback'
                        );
                        $lock->assertHeld();
                        self::assertLedgerCount($pdo, $protocol['id'], 0);
                        self::verifyCandidateStage($candidateStage, $sourceInventory);
                    }
                }
                $restoredAfterInterruption = self::snapshot($pdo, $database);
                if (!hash_equals($before['sha256'], $restoredAfterInterruption['sha256'])) {
                    throw new RuntimeException(
                        'Fresh rollback workers did not restore exact state after forward-worker interruption.'
                    );
                }
            } catch (Throwable $failure) {
                $cleanupFailure = self::rollbackAttempted(
                    $attempted, $installedRoot, $candidateStage, $database,
                    $sourceInventory, $pdo, $lock
                );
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
                'migration_ids' => array_column($protocols, 'id'),
                'authenticated_candidate_sources_loaded' => true,
                'candidate_source_stage_verified_before_and_after' => true,
                'forward_methods_executed' => count($protocols),
                'forward_verification_methods_executed' => count($protocols),
                'rollback_methods_executed' => count($protocols),
                'rollback_verification_methods_executed' => count($protocols),
                'baseline_database_state_sha256' => $before['sha256'],
                'forward_database_state_sha256' => $forward['sha256'],
                'restored_database_state_sha256' => $restored['sha256'],
                'exact_database_state_restored' => true,
                'interrupted_forward_database_state_sha256' => $interrupted['sha256'],
                'post_interruption_restored_state_sha256' => $restoredAfterInterruption['sha256'],
                'worker_process_interruption_recovery_verified' => true,
                'fresh_forward_verification_worker_after_interruption' => true,
                'rollback_worker_process_interruption_recovery_verified' => true,
                'fresh_rollback_verification_worker_after_interruption' => true,
                'cooperating_database_lock_held_during_rehearsal' => true,
                'disposable_migrations_executed' => true,
                'candidate_dependency_process_isolated' => true,
                'candidate_linux_execution_profile_verified' => true,
                'candidate_non_root_execution_verified' => true,
                'candidate_no_new_privileges_verified' => true,
                'candidate_linux_active_capability_sets_empty' => true,
                'candidate_linux_bounding_set_eliminated' => false,
                'candidate_process_and_file_write_primitives_disabled' => true,
                'candidate_url_wrappers_disabled' => true,
                'candidate_filesystem_scope_restricted_to_signed_stage' => true,
                'candidate_source_stage_read_only' => true,
                'candidate_os_sandbox_verified' => false,
                'power_loss_recovery_verified' => false,
                'crash_recovery_verified' => false,
                'independent_database_writers_quiesced' => false,
                'source_activation_authorized' => false,
                'production_ready' => false,
            ];
        } finally {
            try {
                if (is_string($privateDirectory) && is_dir($privateDirectory)) {
                    self::makePrivateTreeWritable($privateDirectory);
                    self::removePrivateTree($privateDirectory);
                }
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $attempted
     * @param list<array{path:string,sha256:string}> $sourceInventory
     */
    private static function rollbackAttempted(
        array $attempted,
        string $installedRoot,
        string $candidateStage,
        string $database,
        array $sourceInventory,
        PDO $pdo,
        ProvisioningLock $lock
    ): ?Throwable
    {
        $first = null;
        foreach (array_reverse($attempted) as $protocol) {
            try {
                self::runIsolatedProtocol(
                    $installedRoot, $candidateStage, $database,
                    $protocol, $sourceInventory, 'rollback'
                );
                $lock->assertHeld();
                self::assertLedgerCount($pdo, $protocol['id'], 0);
                self::verifyCandidateStage($candidateStage, $sourceInventory);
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

    /** @param list<array{path:string,sha256:string}> $sourceInventory */
    private static function stageCandidateSources(
        string $zipPath, string $stage, array $sourceInventory
    ): void {
        if (file_exists($stage) || is_link($stage)
            || !mkdir($stage, 0700) || !chmod($stage, 0700)) {
            throw new RuntimeException('Cannot create isolated candidate source stage.');
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Signed migration rehearsal archive is unreadable.');
        }
        try {
            foreach ($sourceInventory as $record) {
                $path = $record['path'];
                if (!str_starts_with($path, 'src/')
                    || preg_match('#^src/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$#D', $path) !== 1) {
                    throw new RuntimeException('Signed candidate source path is invalid.');
                }
                $stat = $zip->statName($path);
                if (!is_array($stat) || !is_int($stat['size'] ?? null)
                    || $stat['size'] < 1 || $stat['size'] > self::MAX_SOURCE_BYTES) {
                    throw new RuntimeException('Signed candidate source is missing or oversized.');
                }
                $source = $zip->getFromName($path);
                if (!is_string($source)
                    || !hash_equals($record['sha256'], hash('sha256', $source))) {
                    throw new RuntimeException('Signed candidate source differs from authenticated inventory.');
                }
                $destination = $stage.'/'.$path;
                $directory = dirname($destination);
                $parts = explode('/', substr($directory, strlen($stage) + 1));
                $cursor = $stage;
                foreach ($parts as $part) {
                    if ($part === '') {
                        continue;
                    }
                    $cursor .= '/'.$part;
                    if (!is_dir($cursor)
                        && (!mkdir($cursor, 0700) || !chmod($cursor, 0700))) {
                        throw new RuntimeException('Cannot create isolated candidate source directory.');
                    }
                    if (is_link($cursor) || !is_dir($cursor)) {
                        throw new RuntimeException('Isolated candidate source directory is unsafe.');
                    }
                }
                if (file_put_contents($destination, $source, LOCK_EX) !== strlen($source)
                    || !chmod($destination, 0600)) {
                    throw new RuntimeException('Cannot materialize isolated candidate source.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** @param list<array{path:string,sha256:string}> $sourceInventory */
    private static function verifyCandidateStage(string $stage, array $sourceInventory): void
    {
        $root = realpath($stage);
        if ($root === false || $root !== $stage || is_link($stage) || !is_dir($root)
            || (fileperms($root) & 0777) !== 0500) {
            throw new RuntimeException('Isolated candidate source stage is unsafe.');
        }
        $expectedFiles = [];
        $expectedDirectories = [];
        foreach ($sourceInventory as $record) {
            $expectedFiles[$record['path']] = $record['sha256'];
            $directory = dirname($record['path']);
            while ($directory !== '.' && $directory !== '') {
                $expectedDirectories[$directory] = true;
                $directory = dirname($directory);
            }
        }
        $observedFiles = [];
        $observedDirectories = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
            if ($item->isLink()) {
                throw new RuntimeException('Isolated candidate source stage contains a link.');
            }
            $stat = lstat($path);
            if (!is_array($stat)) {
                throw new RuntimeException('Isolated candidate source stage has unsafe custody.');
            }
            if ($item->isDir()) {
                if (!isset($expectedDirectories[$relative]) || ($stat['mode'] & 0777) !== 0500) {
                    throw new RuntimeException('Isolated candidate source stage contains an unsafe directory.');
                }
                $observedDirectories[$relative] = true;
                continue;
            }
            if (!$item->isFile() || !isset($expectedFiles[$relative])
                || ($stat['nlink'] ?? 0) !== 1 || ($stat['mode'] & 0777) !== 0400
                || ($stat['size'] ?? 0) < 1
                || ($stat['size'] ?? 0) > self::MAX_SOURCE_BYTES
                || !hash_equals($expectedFiles[$relative], hash_file('sha256', $path))) {
                throw new RuntimeException('Isolated candidate source stage differs from signed inventory.');
            }
            $observedFiles[$relative] = true;
        }
        if (count($observedFiles) !== count($expectedFiles)
            || count($observedDirectories) !== count($expectedDirectories)) {
            throw new RuntimeException('Isolated candidate source stage is incomplete.');
        }
    }

    private static function lockCandidateStage(string $stage): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($stage, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if ($item->isLink() || (!$item->isFile() && !$item->isDir())
                || !chmod($path, $item->isDir() ? 0500 : 0400)) {
                throw new RuntimeException('Cannot lock authenticated candidate source stage read-only.');
            }
        }
        if (!chmod($stage, 0500)) {
            throw new RuntimeException('Cannot lock candidate source stage root read-only.');
        }
    }

    /**
     * @param array<string,mixed> $protocol
     * @param list<array{path:string,sha256:string}> $sourceInventory
     */
    private static function runIsolatedProtocol(
        string $installedRoot,
        string $candidateStage,
        string $database,
        array $protocol,
        array $sourceInventory,
        string $phase
    ): void {
        if (!function_exists('proc_open')
            || !in_array($phase, [
                'forward', 'forward_interruption', 'verify_forward',
                'rollback', 'rollback_interruption', 'verify_rollback',
            ], true)) {
            throw new RuntimeException('Isolated migration worker is unavailable.');
        }
        $setpriv = self::trustedSetprivBinary();
        self::verifyCandidateStage($candidateStage, $sourceInventory);
        $worker = dirname(__DIR__, 2).'/scripts/internal/run-disposable-migration-protocol.php';
        if (is_link($worker) || !is_file($worker) || !is_readable($worker)) {
            throw new RuntimeException('Trusted isolated migration worker is unavailable.');
        }
        $request = [
            'format' => 'adult-core-disposable-migration-worker-v1',
            'confirmation' => self::CONFIRMATION,
            'installed_root' => realpath($installedRoot),
            'candidate_stage' => $candidateStage,
            'database' => $database,
            'phase' => $phase,
            'protocol' => $protocol,
            'source_inventory' => $sourceInventory,
        ];
        if (!is_string($request['installed_root'])) {
            throw new RuntimeException('Installed root disappeared before migration rehearsal.');
        }
        $bytes = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $requestPath = dirname($candidateStage).'/worker-request-'.bin2hex(random_bytes(8)).'.json';
        if (file_put_contents($requestPath, $bytes, LOCK_EX) !== strlen($bytes)
            || !chmod($requestPath, 0600)) {
            throw new RuntimeException('Cannot publish private isolated migration request.');
        }
        clearstatcache(true, $requestPath);
        $requestStat = lstat($requestPath);
        if (!is_array($requestStat) || is_link($requestPath)
            || ($requestStat['mode'] & 0777) !== 0600 || ($requestStat['nlink'] ?? 0) !== 1) {
            @unlink($requestPath);
            throw new RuntimeException('Private isolated migration request custody is unsafe.');
        }

        $process = null;
        $exitCode = -1;
        try {
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $command = [
                $setpriv,
                '--no-new-privs',
                '--inh-caps=-all',
                '--ambient-caps=-all',
                PHP_BINARY,
                '-d', 'allow_url_fopen=0',
                '-d', 'allow_url_include=0',
                '-d', 'enable_dl=0',
                '-d', 'ffi.enable=0',
                '-d', 'disable_classes=FFI',
                '-d', 'display_errors=0',
                '-d', 'log_errors=0',
                '-d', 'memory_limit=128M',
                '-d', 'disable_functions='.implode(',', self::WORKER_DISABLED_FUNCTIONS),
                $worker,
                $requestPath,
            ];
            $process = proc_open(
                $command,
                [
                    0 => ['file', $null, 'rb'],
                    1 => ['file', $null, 'ab'],
                    2 => ['file', $null, 'ab'],
                ],
                $pipes,
                null,
                null,
                ['bypass_shell' => true]
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start isolated migration worker.');
            }
            $deadline = microtime(true) + self::WORKER_TIMEOUT_SECONDS;
            do {
                $status = proc_get_status($process);
                if (!is_array($status)) {
                    throw new RuntimeException('Cannot inspect isolated migration worker.');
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
                    throw new RuntimeException('Isolated migration worker exceeded its time bound.');
                }
                usleep(50000);
            } while (true);
            $closed = proc_close($process);
            $process = null;
            if ($exitCode < 0) {
                $exitCode = $closed;
            }
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            @unlink($requestPath);
        }
        self::verifyCandidateStage($candidateStage, $sourceInventory);
        $expectedExitCode = match ($phase) {
            'forward_interruption' => 75,
            'rollback_interruption' => 76,
            default => 0,
        };
        if ($exitCode !== $expectedExitCode) {
            if ($exitCode >= 10 && $exitCode <= 16) {
                throw new RuntimeException(
                    'Isolated migration worker execution profile was refused (invariant '.$exitCode.').'
                );
            }
            throw new RuntimeException(
                'Isolated candidate migration protocol was refused (status '.$exitCode.').'
            );
        }
    }

    private static function trustedSetprivBinary(): string
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            throw new RuntimeException('Disposable migration rehearsal requires Linux worker hardening.');
        }
        $path = '/usr/bin/setpriv';
        $stat = @lstat($path);
        if (!is_array($stat) || is_link($path) || !is_file($path) || !is_executable($path)
            || ($stat['mode'] & 0022) !== 0 || ($stat['uid'] ?? -1) !== 0) {
            throw new RuntimeException('Trusted Linux setpriv launcher is unavailable.');
        }
        return $path;
    }

    private static function removePrivateTree(string $path): void
    {
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $item) {
            $child = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                self::removePrivateTree($child);
            } elseif (!unlink($child)) {
                throw new RuntimeException('Cannot remove private migration rehearsal file.');
            }
        }
        if (!rmdir($path)) {
            throw new RuntimeException('Cannot remove private migration rehearsal directory.');
        }
    }

    private static function makePrivateTreeWritable(string $path): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $child = $item->getPathname();
            if ($item->isLink() || (!$item->isFile() && !$item->isDir())
                || !chmod($child, $item->isDir() ? 0700 : 0600)) {
                throw new RuntimeException('Cannot restore private rehearsal cleanup permissions.');
            }
        }
        if (!chmod($path, 0700)) {
            throw new RuntimeException('Cannot restore private rehearsal root permissions.');
        }
    }
}
