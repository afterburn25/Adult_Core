<?php

declare(strict_types=1);

/** Read-only verification of the signed top-level candidate evidence record. */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\ReleaseSetManifest;

if (PHP_SAPI !== 'cli' || count($argv) !== 13) {
    fwrite(STDERR, "Usage: php scripts/verify-signed-release-set.php source.zip source.zip.sha256 source.manifest.json source.manifest.sig upgrade.zip upgrade.zip.sha256 upgrade.manifest.json upgrade.manifest.sig release-matrix.json trusted-public.pem release-set.json release-set.sig\n");
    exit(64);
}
[, $sourceZip, $sourceChecksumPath, $sourceManifestPath, $sourceSignaturePath,
    $upgradeZip, $upgradeChecksumPath, $upgradeManifestPath, $upgradeSignaturePath,
    $matrixPath, $publicPath, $setManifestPath, $setSignaturePath] = $argv;

$read = static function (string $path, int $maximum): string {
    if (!is_file($path) || is_link($path)) {
        throw new RuntimeException('A signed release-set input is missing or unsafe.');
    }
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > $maximum) {
        throw new RuntimeException('A signed release-set input has an invalid size.');
    }
    $bytes = file_get_contents($path);
    if (!is_string($bytes) || strlen($bytes) !== $size) {
        throw new RuntimeException('A signed release-set input could not be read completely.');
    }
    return $bytes;
};

try {
    $sourceChecksum = $read($sourceChecksumPath, 512);
    $sourceManifest = $read($sourceManifestPath, 262144);
    $sourceSignature = $read($sourceSignaturePath, 8192);
    $upgradeChecksum = $read($upgradeChecksumPath, 512);
    $upgradeManifest = $read($upgradeManifestPath, 262144);
    $upgradeSignature = $read($upgradeSignaturePath, 8192);
    $matrix = $read($matrixPath, 262144);
    $public = $read($publicPath, 8192);
    $setManifest = $read($setManifestPath, 262144);
    $setSignature = $read($setSignaturePath, 8192);
    $data = ReleaseSetManifest::verify(
        $setManifest, $setSignature, $public,
        $sourceZip, $sourceChecksum, $sourceManifest, $sourceSignature,
        $upgradeZip, $upgradeChecksum, $upgradeManifest, $upgradeSignature,
        $matrix
    );
    echo json_encode([
        'schema' => 'adult-core-signed-release-set-verification-v1',
        'version' => $data['version'],
        'source_commit' => $data['source_commit'],
        'artifacts_authenticated' => true,
        'documentation_authenticated' => true,
        'gate_evidence_authenticated' => true,
        'open_gate_count' => $data['gate_evidence']['open_gate_count'],
        'candidate_ready_for_owner_authorization' => $data['authorization']['candidate_ready_for_owner_authorization'],
        'owner_authorized' => false,
        'publication_authorized' => false,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Signed release set NOT VERIFIED: ' . $error->getMessage() . "\n");
    exit(1);
}
