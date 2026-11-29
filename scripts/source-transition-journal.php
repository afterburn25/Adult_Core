<?php

declare(strict_types=1);

/** CLI-only prepared source transaction journal; never applies source changes. */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\SourceTransitionJournal;

if (PHP_SAPI !== 'cli' || count($argv) !== 13) {
    fwrite(STDERR, "Usage: php scripts/source-transition-journal.php prepare|inspect|cancel installed-root coordination-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem < /private/lease-token\n");
    exit(64);
}
[, $action, $root, $coord, $oldStage, $newStage, $oldZip, $oldManifestPath, $oldSigPath,
    $newZip, $newManifestPath, $newSigPath, $keyPath] = $argv;
try {
    foreach ([
        $oldManifestPath => 262144, $oldSigPath => 8192,
        $newManifestPath => 262144, $newSigPath => 8192, $keyPath => 8192,
    ] as $path => $maxSize) {
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Signed rollback input is missing or unsafe.');
        }
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > $maxSize) {
            throw new RuntimeException('Signed rollback input has an invalid size.');
        }
    }
    $oldJson = file_get_contents($oldManifestPath);
    $oldSig = file_get_contents($oldSigPath);
    $newJson = file_get_contents($newManifestPath);
    $newSig = file_get_contents($newSigPath);
    $key = file_get_contents($keyPath);
    if (!is_string($oldJson) || !is_string($oldSig)
        || !is_string($newJson) || !is_string($newSig) || !is_string($key)) {
        throw new RuntimeException('Signed rollback verification input cannot be read.');
    }
    $token=trim((string)stream_get_contents(STDIN,80));
    if (preg_match('/^[a-f0-9]{64}$/D',$token)!==1) throw new RuntimeException('Lease token required via STDIN.');
    $report = SourceTransitionJournal::review(
        $action, $root, $coord, $token, $oldStage, $newStage,
        $oldZip, $oldJson, $oldSig,
        $newZip, $newJson, $newSig, $key
    );
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    fwrite(STDERR, "Prepared journal operation only; no source execution or rollback performed.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Source transaction journal REFUSED: " . $error->getMessage() . "\n");
    exit(1);
}
