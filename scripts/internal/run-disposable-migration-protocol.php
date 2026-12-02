<?php

declare(strict_types=1);

/**
 * Internal child-process worker for disposable rehearsal and the durable
 * migration journal. Journaled requests add token-MAC and exact-receipt
 * binding; disposable requests retain their name-restricted confirmation.
 *
 * It intentionally does not load the installed Adult Core autoloader. The
 * authenticated candidate stage supplies every AdultCore dependency used by
 * the migration, keeping candidate classes out of the trusted parent process.
 */

const AC_WORKER_MAX_REQUEST_BYTES = 2097152;
const AC_WORKER_MAX_FILES = 2000;
const AC_WORKER_MAX_SOURCE_BYTES = 8388608;
const AC_JOURNALED_WORKER_LOCK = 'adult_core_journaled_migration_worker_v1';
const AC_WORKER_DISABLED_FUNCTIONS = [
    'exec', 'system', 'passthru', 'shell_exec', 'proc_open', 'popen',
    'pcntl_exec', 'pcntl_fork', 'dl', 'putenv', 'mail',
    'chmod', 'chown', 'chgrp', 'unlink', 'rename', 'copy', 'mkdir',
    'rmdir', 'touch', 'symlink', 'link', 'file_put_contents', 'tempnam',
    'tmpfile', 'fopen', 'fsockopen', 'pfsockopen', 'stream_socket_client',
    'stream_socket_server', 'curl_init', 'curl_exec', 'curl_multi_exec',
    'socket_create', 'socket_create_pair', 'socket_connect', 'socket_send',
    'socket_sendmsg', 'socket_sendto', 'socket_write',
];

try {
    acAssertWorkerExecutionProfile();
    if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
        throw new RuntimeException('Invalid worker invocation.');
    }
    $requestPath = $argv[1];
    $requestStat = is_string($requestPath) ? @lstat($requestPath) : false;
    if (!is_array($requestStat) || is_link($requestPath) || !is_file($requestPath)
        || ($requestStat['mode'] & 0777) !== 0600 || ($requestStat['nlink'] ?? 0) !== 1
        || ($requestStat['size'] ?? 0) < 1
        || ($requestStat['size'] ?? 0) > AC_WORKER_MAX_REQUEST_BYTES) {
        throw new RuntimeException('Unsafe worker request.');
    }
    $raw = file_get_contents($requestPath);
    $request = is_string($raw) ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : null;
    $journaled = is_array($request)
        && ($request['format'] ?? null) === 'adult-core-journaled-migration-worker-v1';
    $keyNames = [
        'format', 'confirmation', 'installed_root', 'candidate_stage',
        'database', 'phase', 'protocol', 'source_inventory',
    ];
    if ($journaled) {
        $keyNames = [
            'format', 'installed_root', 'candidate_stage', 'database', 'phase',
            'protocol', 'source_inventory', 'journal_sha256', 'authorization_mac',
        ];
    }
    $keys = array_fill_keys($keyNames, true);
    if (!is_array($request) || array_is_list($request) || count($request) !== count($keys)
        || array_diff_key($keys, $request) !== []
        || (!$journaled
            && (($request['format'] ?? null) !== 'adult-core-disposable-migration-worker-v1'
                || ($request['confirmation'] ?? null) !== 'YES_THIS_IS_A_DISPOSABLE_DATABASE'))
        || !is_string($request['installed_root'] ?? null)
        || !is_string($request['candidate_stage'] ?? null)
        || !is_string($request['database'] ?? null)
        || preg_match($journaled ? '/^[A-Za-z0-9_]{1,64}$/D'
            : '/^(?:adultcore|ac)_(?:ci|test|rehearsal)(?:_[a-z0-9_]+)?$/D',
            $request['database']) !== 1
        || !in_array($request['phase'] ?? null, [
            'forward', 'forward_interruption', 'verify_forward',
            'rollback', 'rollback_interruption', 'verify_rollback',
        ], true)
        || !is_array($request['protocol'] ?? null) || array_is_list($request['protocol'])
        || !is_array($request['source_inventory'] ?? null)
        || !array_is_list($request['source_inventory'])
        || count($request['source_inventory']) < 1
        || count($request['source_inventory']) > AC_WORKER_MAX_FILES) {
        throw new RuntimeException('Invalid worker request.');
    }
    if ($journaled) {
        if (!is_string($request['journal_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $request['journal_sha256']) !== 1
            || !is_string($request['authorization_mac'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $request['authorization_mac']) !== 1) {
            throw new RuntimeException('Invalid journaled worker authorization.');
        }
        $token = fgets(STDIN, 66);
        if (!is_string($token)
            || preg_match('/^([a-f0-9]{64})\n$/D', $token, $tokenMatch) !== 1) {
            throw new RuntimeException('Journaled worker token is unavailable.');
        }
        $authorized = $request;
        unset($authorized['authorization_mac']);
        $canonical = json_encode($authorized, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!hash_equals(
            $request['authorization_mac'],
            hash_hmac('sha256', $canonical, hex2bin($tokenMatch[1]))
        )) {
            throw new RuntimeException('Journaled worker authorization is invalid.');
        }
        $journalPath = $request['installed_root'].'/storage/.source-migration-journal';
        $journalStat = @lstat($journalPath);
        if (!is_array($journalStat) || is_link($journalPath) || !is_file($journalPath)
            || ($journalStat['mode'] & 0777) !== 0600 || ($journalStat['nlink'] ?? 0) !== 1
            || ($journalStat['size'] ?? 0) < 1 || ($journalStat['size'] ?? 0) > 4096
            || !hash_equals($request['journal_sha256'], hash_file('sha256', $journalPath))) {
            throw new RuntimeException('Journaled worker receipt binding is invalid.');
        }
        $token = str_repeat('0', strlen($token));
        $tokenMatch = [];
        unset($authorized, $canonical, $journalStat, $journalPath);
    }

    $root = realpath($request['installed_root']);
    $stage = realpath($request['candidate_stage']);
    if ($root === false || $stage === false || is_link($request['installed_root'])
        || is_link($request['candidate_stage']) || !is_dir($root) || !is_dir($stage)
        || (fileperms($stage) & 0777) !== 0500) {
        throw new RuntimeException('Unsafe worker roots.');
    }

    $expectedFiles = [];
    $expectedDirectories = [];
    foreach ($request['source_inventory'] as $record) {
        if (!is_array($record) || array_is_list($record) || count($record) !== 2
            || !is_string($record['path'] ?? null)
            || preg_match('#^src/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$#D', $record['path']) !== 1
            || !is_string($record['sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $record['sha256']) !== 1
            || isset($expectedFiles[$record['path']])) {
            throw new RuntimeException('Invalid candidate source inventory.');
        }
        $expectedFiles[$record['path']] = $record['sha256'];
        $directory = dirname($record['path']);
        while ($directory !== '.' && $directory !== '') {
            $expectedDirectories[$directory] = true;
            $directory = dirname($directory);
        }
    }
    if (!isset($expectedFiles['src/Support/Autoload.php'])) {
        throw new RuntimeException('Candidate source autoloader is absent.');
    }
    $observed = [];
    $observedDirectories = $journaled ? ['src' => true] : [];
    $scanRoot = $journaled ? $stage.'/src' : $stage;
    if (!is_dir($scanRoot) || is_link($scanRoot)) {
        throw new RuntimeException('Candidate source root is unsafe.');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($scanRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        $relative = str_replace('\\', '/', substr($path, strlen($stage) + 1));
        if ($item->isLink()) {
            throw new RuntimeException('Candidate stage contains an unsafe entry.');
        }
        $stat = lstat($path);
        if ($item->isDir()) {
            if (!is_array($stat) || !isset($expectedDirectories[$relative])
                || ($stat['mode'] & 0777) !== 0500) {
                throw new RuntimeException('Candidate stage contains an unsafe directory.');
            }
            $observedDirectories[$relative] = true;
            continue;
        }
        if (!$item->isFile()) {
            throw new RuntimeException('Candidate stage contains an unsafe entry.');
        }
        if (!isset($expectedFiles[$relative])) {
            throw new RuntimeException('Candidate stage contains an unexpected file.');
        }
        if (!is_array($stat) || ($stat['mode'] & 0777) !== 0400
            || ($stat['nlink'] ?? 0) !== 1 || ($stat['size'] ?? 0) < 1
            || ($stat['size'] ?? 0) > AC_WORKER_MAX_SOURCE_BYTES
            || !hash_equals($expectedFiles[$relative], hash_file('sha256', $path))) {
            throw new RuntimeException('Candidate stage differs from authenticated inventory.');
        }
        $observed[$relative] = true;
    }
    if (count($observed) !== count($expectedFiles)
        || count($observedDirectories) !== count($expectedDirectories)) {
        throw new RuntimeException('Candidate stage is incomplete.');
    }

    $protocolKeys = array_fill_keys([
        'id', 'path', 'class', 'sha256', 'forward',
        'verify_forward', 'rollback', 'verify_rollback',
    ], true);
    $protocol = $request['protocol'];
    if (count($protocol) !== count($protocolKeys) || array_diff_key($protocolKeys, $protocol) !== []
        || !is_string($protocol['id'] ?? null)
        || preg_match('/^[a-z0-9][a-z0-9_.-]{0,79}$/D', $protocol['id']) !== 1
        || !is_string($protocol['path'] ?? null) || !isset($expectedFiles[$protocol['path']])
        || !is_string($protocol['class'] ?? null)
        || preg_match('/^AdultCore\\\\[A-Za-z0-9]+(?:\\\\[A-Za-z0-9]+)*$/D', $protocol['class']) !== 1
        || !hash_equals($expectedFiles[$protocol['path']], hash_file('sha256', $stage.'/'.$protocol['path']))) {
        throw new RuntimeException('Invalid migration protocol.');
    }
    foreach (['forward', 'verify_forward', 'rollback', 'verify_rollback'] as $field) {
        if (!is_string($protocol[$field] ?? null)
            || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,79}$/D', $protocol[$field]) !== 1) {
            throw new RuntimeException('Incomplete migration protocol.');
        }
    }

    $configPath = $root.'/config/database.php';
    if (is_link($configPath) || !is_file($configPath) || !is_readable($configPath)
        || (filesize($configPath) ?: 0) > 65536) {
        throw new RuntimeException('Database configuration is unsafe.');
    }
    $config = (static function (string $path): mixed { return require $path; })($configPath);
    if (!is_array($config) || ($config['driver'] ?? null) !== 'mysql') {
        throw new RuntimeException('Database configuration is invalid.');
    }
    foreach (['host', 'database', 'username', 'password', 'port'] as $field) {
        if (!isset($config[$field]) || (!is_string($config[$field]) && $field !== 'port')) {
            throw new RuntimeException('Database configuration is invalid.');
        }
    }
    $host = $config['host'];
    $database = $config['database'];
    $port = (int) $config['port'];
    if ($database !== $request['database']
        || preg_match('/^(?:[a-zA-Z0-9][a-zA-Z0-9._-]*|\[[a-fA-F0-9:]+\])$/D', $host) !== 1
        || $port < 1 || $port > 65535) {
        throw new RuntimeException('Database configuration does not match rehearsal target.');
    }
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
        $config['username'],
        $config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]
    );
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $database || $pdo->inTransaction()) {
        throw new RuntimeException('Worker database selection is invalid.');
    }
    if ($journaled) {
        $workerLock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $workerLock->execute([AC_JOURNALED_WORKER_LOCK]);
        $workerLockAcquired = $workerLock->fetchColumn();
        $workerLock->closeCursor();
        if ((string) $workerLockAcquired !== '1') {
            throw new RuntimeException('Journaled migration worker mutex is unavailable.');
        }
        $workerLockOwner = $pdo->prepare(
            'SELECT IS_USED_LOCK(?) = CONNECTION_ID()'
        );
        $workerLockOwner->execute([AC_JOURNALED_WORKER_LOCK]);
        $workerLockHeld = $workerLockOwner->fetchColumn();
        $workerLockOwner->closeCursor();
        if ((string) $workerLockHeld !== '1') {
            throw new RuntimeException('Journaled migration worker mutex ownership was lost.');
        }
        unset($workerLock, $workerLockAcquired, $workerLockOwner, $workerLockHeld);
        $ready = "AC_JOURNALED_WORKER_READY\n";
        if (fwrite(STDOUT, $ready) !== strlen($ready) || !fflush(STDOUT)) {
            throw new RuntimeException('Journaled migration worker readiness cannot be reported.');
        }
        $go = fgets(STDIN, 4);
        $tail = stream_get_contents(STDIN, 1);
        if ($go !== "GO\n" || $tail !== '' || !feof(STDIN)) {
            throw new RuntimeException('Journaled migration parent did not release the ready worker.');
        }
        unset($ready, $go, $tail);
    }
    unset($config);

    // The trusted prelude needs the request and installed database config.
    // Candidate code does not: after PDO is established, permanently tighten
    // this process to the authenticated read-only candidate source stage.
    if (ini_set('open_basedir', $stage) === false
        || !hash_equals($stage, (string) ini_get('open_basedir'))) {
        throw new RuntimeException('Candidate filesystem scope cannot be restricted.');
    }

    require $stage.'/src/Support/Autoload.php';
    $class = $protocol['class'];
    if (!class_exists($class)) {
        throw new RuntimeException('Candidate migration class cannot be loaded.');
    }
    $reflection = new ReflectionClass($class);
    $expectedClassFile = realpath($stage.'/'.$protocol['path']);
    if ($expectedClassFile === false || $reflection->getFileName() !== $expectedClassFile
        || !$reflection->isFinal()) {
        throw new RuntimeException('Candidate migration class origin is invalid.');
    }
    foreach (['forward', 'verify_forward', 'rollback', 'verify_rollback'] as $field) {
        $method = $reflection->getMethod($protocol[$field]);
        acAssertWorkerMethod($method);
    }

    $phase = $request['phase'];
    if (in_array($phase, ['forward', 'forward_interruption'], true)) {
        [$class, $protocol['forward']]($pdo);
        acAssertWorkerIdle($pdo);
        acAssertWorkerLedger($pdo, $protocol['id'], 1);
        if ($phase === 'forward_interruption') {
            // Deliberately disappear after the auto-committed forward boundary.
            // A fresh child must classify the committed state before recovery.
            exit(75);
        }
        [$class, $protocol['verify_forward']]($pdo);
    } elseif ($phase === 'verify_forward') {
        acAssertWorkerLedger($pdo, $protocol['id'], 1);
        [$class, $protocol['verify_forward']]($pdo);
    } elseif (in_array($phase, ['rollback', 'rollback_interruption'], true)) {
        [$class, $protocol['rollback']]($pdo);
        acAssertWorkerIdle($pdo);
        acAssertWorkerLedger($pdo, $protocol['id'], 0);
        if ($phase === 'rollback_interruption') {
            // Deliberately disappear after the auto-committed inverse boundary.
            // A fresh child must verify the restored state.
            exit(76);
        }
        [$class, $protocol['verify_rollback']]($pdo);
    } else {
        acAssertWorkerLedger($pdo, $protocol['id'], 0);
        [$class, $protocol['verify_rollback']]($pdo);
    }
    acAssertWorkerIdle($pdo);
    exit(0);
} catch (Throwable $failure) {
    // Candidate output and database/config details must never cross the worker
    // boundary. Codes 10-16 identify only fixed execution-profile invariants.
    $code = $failure->getCode();
    exit(is_int($code) && $code >= 10 && $code <= 16 ? $code : 1);
}

function acAssertWorkerExecutionProfile(): void
{
    if (PHP_OS_FAMILY !== 'Linux' || PHP_SAPI !== 'cli') {
        throw new RuntimeException('Migration worker requires the Linux execution profile.', 10);
    }
    $status = @file_get_contents('/proc/self/status');
    if (!is_string($status) || preg_match('/^NoNewPrivs:\s+1$/m', $status) !== 1) {
        throw new RuntimeException('Migration worker can acquire new privileges.', 11);
    }
    if (preg_match('/^Uid:\s+\d+\s+([1-9][0-9]*)\s+/m', $status) !== 1) {
        throw new RuntimeException('Migration worker must not execute as root.', 12);
    }
    foreach (['CapInh', 'CapPrm', 'CapEff', 'CapAmb'] as $field) {
        if (preg_match('/^'.preg_quote($field, '/').':\s+0+$/m', $status) !== 1) {
            throw new RuntimeException('Migration worker retained active Linux capabilities.', 13);
        }
    }
    if (preg_match('/^CapBnd:\s+[a-fA-F0-9]+$/m', $status) !== 1) {
        throw new RuntimeException('Migration worker capability bounding set is unreadable.', 13);
    }
    $ffi = ini_get('ffi.enable');
    if (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)
        || filter_var(ini_get('allow_url_include'), FILTER_VALIDATE_BOOL)
        || filter_var(ini_get('enable_dl'), FILTER_VALIDATE_BOOL)
        || !in_array($ffi, [false, '0'], true)) {
        throw new RuntimeException('Migration worker PHP network/runtime profile is unsafe.', 14);
    }
    $disabled = array_fill_keys(array_filter(array_map(
        'trim', explode(',', (string) ini_get('disable_functions'))
    )), true);
    foreach (AC_WORKER_DISABLED_FUNCTIONS as $function) {
        if (!isset($disabled[$function]) || function_exists($function)) {
            throw new RuntimeException('Migration worker process/write primitive is available.', 15);
        }
    }
    $ffiUsable = false;
    if (class_exists('FFI', false)) {
        try {
            FFI::cdef('int getpid(void);');
            $ffiUsable = true;
        } catch (Throwable) {
            // Required: the class may remain discoverable while calls are disabled.
        }
    }
    if ($ffiUsable) {
        throw new RuntimeException('Migration worker native-call bridge is available.', 16);
    }
}

function acAssertWorkerMethod(ReflectionMethod $method): void
{
    $parameters = $method->getParameters();
    $parameterType = $parameters[0]->getType() ?? null;
    $returnType = $method->getReturnType();
    if (!$method->isPublic() || !$method->isStatic() || count($parameters) !== 1
        || !$parameterType instanceof ReflectionNamedType || $parameterType->isBuiltin()
        || $parameterType->getName() !== PDO::class || $parameterType->allowsNull()
        || !$returnType instanceof ReflectionNamedType || $returnType->getName() !== 'void') {
        throw new RuntimeException('Candidate migration method signature is invalid.');
    }
}

function acAssertWorkerIdle(PDO $pdo): void
{
    if (!$pdo->inTransaction()) {
        return;
    }
    try {
        $pdo->rollBack();
    } catch (Throwable) {
        // The invariant failure remains authoritative.
    }
    throw new RuntimeException('Candidate migration left a transaction open.');
}

function acAssertWorkerLedger(PDO $pdo, string $id, int $expected): void
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
    $statement->execute([$id]);
    if ((int) $statement->fetchColumn() !== $expected) {
        throw new RuntimeException('Candidate migration ledger transition is invalid.');
    }
}
