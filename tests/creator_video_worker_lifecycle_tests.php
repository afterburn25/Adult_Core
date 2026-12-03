<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoWorkerLifecycle;

$root = sys_get_temp_dir() . '/ac-worker-lifecycle-' . bin2hex(random_bytes(8));
$storage = $root . '/storage';
if (!mkdir($storage, 0700, true) || !chmod($storage, 0700)) {
    throw new RuntimeException('Cannot create private worker lifecycle fixture.');
}
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$reject = static function (callable $call, string $message): void {
    try { $call(); } catch (Throwable) { return; }
    throw new RuntimeException($message);
};
try {
    $initial = CreatorVideoWorkerLifecycle::status($root);
    $check($initial === [
        'schema' => 'adult-core-creator-video-worker-lifecycle-v1',
        'drain_requested' => false,
        'drain_marker_valid' => false,
        'local_worker_running' => false,
        'local_worker_quiesced' => false,
        'queued_jobs_drained' => false,
        'database_writes_quiesced' => false,
        'external_workers_quiesced' => false,
        'production_ready' => false,
    ], 'Idle status must not claim a requested or proven drain.');
    $check(!file_exists($storage.'/.creator-video-worker.lock'),
        'Read-only status must not create the worker lifetime lock.');

    $worker = CreatorVideoWorkerLifecycle::begin($root);
    $active = CreatorVideoWorkerLifecycle::status($root);
    $check($active['local_worker_running'] && !$active['local_worker_quiesced'],
        'Held worker lifetime lock must report active and not quiesced.');
    $requested = CreatorVideoWorkerLifecycle::requestDrain($root);
    $check($requested['drain_requested'] && $requested['drain_marker_valid']
        && $requested['local_worker_running'] && !$requested['local_worker_quiesced'],
        'Drain request must not report quiescence before active work exits.');
    $reject(static fn() => CreatorVideoWorkerLifecycle::begin($root),
        'Drain marker must refuse a new creator video execution.');
    $reject(static fn() => CreatorVideoWorkerLifecycle::resume($root),
        'Resume must refuse while the worker lifetime lock is held.');
    fclose($worker);

    $drained = CreatorVideoWorkerLifecycle::status($root);
    $check($drained['local_worker_quiesced'] && !$drained['local_worker_running']
        && !$drained['queued_jobs_drained'] && !$drained['database_writes_quiesced']
        && !$drained['external_workers_quiesced'] && !$drained['production_ready'],
        'Released local worker may be locally quiesced without broader readiness claims.');
    $same = CreatorVideoWorkerLifecycle::requestDrain($root);
    $check($same === $drained, 'Repeated valid drain request must be idempotent.');
    $resumed = CreatorVideoWorkerLifecycle::resume($root);
    $check(!$resumed['drain_requested'] && !$resumed['local_worker_running']
        && !$resumed['local_worker_quiesced'], 'Resume must remove only an idle valid marker.');

    $marker = $storage . '/.creator-video-worker-drain.json';
    file_put_contents($marker, "{\"broken\":true}\n");
    chmod($marker, 0600);
    $invalid = CreatorVideoWorkerLifecycle::status($root);
    $check($invalid['drain_requested'] && !$invalid['drain_marker_valid']
        && !$invalid['local_worker_quiesced'], 'Malformed marker must block without certifying quiescence.');
    $reject(static fn() => CreatorVideoWorkerLifecycle::requestDrain($root),
        'Malformed drain marker must not be overwritten.');
    $reject(static fn() => CreatorVideoWorkerLifecycle::resume($root),
        'Malformed drain marker must require manual review.');
    unlink($marker);

    $lines = [];
    $exit = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/creator-video-worker-lifecycle.php')
        . ' --status 2>&1', $lines, $exit);
    $report = json_decode(implode("\n", $lines), true, 8, JSON_THROW_ON_ERROR);
    $check($exit === 0 && $report['schema'] === 'adult-core-creator-video-worker-lifecycle-v1',
        'Lifecycle CLI must emit the fail-closed status schema.');

    $service = file_get_contents(dirname(__DIR__) . '/examples/pro-worker/adult-core-creator-video.service');
    $timer = file_get_contents(dirname(__DIR__) . '/examples/pro-worker/adult-core-creator-video.timer');
    $check(is_string($service) && str_contains($service, 'User=adult-core')
        && str_contains($service, 'ConditionPathExists=!/srv/adult-core/storage/.creator-video-worker-drain.json')
        && str_contains($service, 'ExecStart=/usr/bin/php /srv/adult-core/scripts/process-creator-video.php --once')
        && str_contains($service, 'NoNewPrivileges=yes') && str_contains($service, 'ProtectSystem=strict')
        && str_contains($service, 'ReadWritePaths=/srv/adult-core/storage'),
        'Systemd service template must preserve one-job execution, drain and hardening boundaries.');
    $check(is_string($timer) && str_contains($timer, 'OnUnitInactiveSec=30s')
        && str_contains($timer, 'Persistent=no')
        && str_contains($timer, 'Unit=adult-core-creator-video.service'),
        'Systemd timer template must avoid overlapping or catch-up job bursts.');
} finally {
    foreach (array_reverse(glob($storage . '/*') ?: []) as $path) @unlink($path);
    foreach (array_reverse(glob($storage . '/.*') ?: []) as $path) {
        if (!in_array(basename($path), ['.', '..'], true)) @unlink($path);
    }
    @rmdir($storage);
    @rmdir($root);
}

echo "Passed creator video worker drain, quiescence, tamper and CLI checks.\n";
