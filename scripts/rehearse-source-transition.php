<?php

declare(strict_types=1);

/**
 * Offline signed source transaction rehearsal. NO LIVE UPDATE OR ROLLBACK.
 * The installed site and verified source stages are never written.
 */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\SourceTransitionRehearsal;

if (PHP_SAPI !== 'cli' || !in_array(count($argv), [11,12], true)
    || (count($argv) === 12
        && preg_match('/^--simulate-interrupt-after=([1-9][0-9]{0,3})$/D', $argv[11]) !== 1)) {
    fwrite(STDERR, "Usage: php scripts/rehearse-source-transition.php installed-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem [--simulate-interrupt-after=N]\n");
    exit(64);
}
[, $root, $previousStage, $candidateStage, $previousZip, $previousManifestPath,
    $previousSignaturePath, $candidateZip, $candidateManifestPath,
    $candidateSignaturePath, $trustedKeyPath] = $argv;
try {
    $read = static function(string $path, int $limit): string {
        clearstatcache(true, $path);
        $info = @lstat($path);
        if (!is_array($info) || ($info['mode'] & 0170000) !== 0100000
            || $info['size'] < 1 || $info['size'] > $limit) {
            throw new RuntimeException('Detached signed release input is missing or unsafe.');
        }
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) !== $info['size']) {
            throw new RuntimeException('Detached signed release input changed during read.');
        }
        return $bytes;
    };
    $oldManifest = $read($previousManifestPath, 262144);
    $oldSig = $read($previousSignaturePath, 8192);
    $newManifest = $read($candidateManifestPath, 262144);
    $newSig = $read($candidateSignaturePath, 8192);
    $key = $read($trustedKeyPath, 8192);

    $interruptAfter = count($argv) === 12
        ? (int) substr($argv[11], strlen('--simulate-interrupt-after=')) : null;
    $result = SourceTransitionRehearsal::inspect(
        $root, $previousStage, $candidateStage,
        $previousZip, $oldManifest, $oldSig,
        $candidateZip, $newManifest, $newSig, $key,
        $interruptAfter
    );
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    fwrite(STDERR, "Source plan rehearsed on disposable private copy only. NO activation, deployment or live rollback.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Offline signed source rehearsal REFUSED: " . $error->getMessage() . "\n");
    exit(1);
}
