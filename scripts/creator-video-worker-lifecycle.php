<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Creator\CreatorVideoWorkerLifecycle;

$args = array_slice($argv, 1);
if (PHP_SAPI !== 'cli' || count($args) !== 1
    || !in_array($args[0], ['--status', '--request-drain', '--resume'], true)) {
    fwrite(STDERR, "Usage: php scripts/creator-video-worker-lifecycle.php --status|--request-drain|--resume\n");
    exit(64);
}

try {
    $root = dirname(__DIR__);
    $report = match ($args[0]) {
        '--request-drain' => CreatorVideoWorkerLifecycle::requestDrain($root),
        '--resume' => CreatorVideoWorkerLifecycle::resume($root),
        default => CreatorVideoWorkerLifecycle::status($root),
    };
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    if ($args[0] === '--status' && $report['drain_requested'] && !$report['local_worker_quiesced']) exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Creator video worker lifecycle operation failed closed; inspect private storage and supervisor state.\n");
    exit(1);
}
