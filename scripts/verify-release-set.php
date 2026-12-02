<?php

declare(strict_types=1);

/** Read-only verification of one complete source/install + upgrade pair. */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\SourceArchive;
use AdultCore\Release\UpgradeArchive;

if (PHP_SAPI !== 'cli' || count($argv) !== 10) {
    fwrite(STDERR, "Usage: php scripts/verify-release-set.php source.zip source.zip.sha256 source.manifest.json source.manifest.sig upgrade.zip upgrade.zip.sha256 upgrade.manifest.json upgrade.manifest.sig trusted-public-key.pem\n");
    exit(64);
}
[, $sourceZip, $sourceChecksum, $sourceManifestPath, $sourceSignaturePath,
    $upgradeZip, $upgradeChecksum, $upgradeManifestPath, $upgradeSignaturePath,
    $publicKeyPath] = $argv;

$read = static function (string $path, int $maximum): string {
    if (!is_file($path) || is_link($path)) {
        throw new RuntimeException('A release-set verification input is missing or unsafe.');
    }
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > $maximum) {
        throw new RuntimeException('A release-set verification input has an invalid size.');
    }
    $bytes = file_get_contents($path);
    if (!is_string($bytes) || strlen($bytes) !== $size) {
        throw new RuntimeException('A release-set verification input could not be read completely.');
    }
    return $bytes;
};

try {
    $sourceManifest = $read($sourceManifestPath, 262144);
    $sourceSignature = $read($sourceSignaturePath, 8192);
    $upgradeManifest = $read($upgradeManifestPath, 262144);
    $upgradeSignature = $read($upgradeSignaturePath, 8192);
    $public = $read($publicKeyPath, 8192);
    if (!is_file($sourceZip) || is_link($sourceZip)
        || !is_file($upgradeZip) || is_link($upgradeZip)) {
        throw new RuntimeException('A release-set ZIP is missing or unsafe.');
    }
    $sourceHash = hash_file('sha256', $sourceZip);
    $upgradeHash = hash_file('sha256', $upgradeZip);
    if (!is_string($sourceHash) || !is_string($upgradeHash)
        || $read($sourceChecksum, 512) !== $sourceHash . '  ' . basename($sourceZip) . "\n"
        || $read($upgradeChecksum, 512) !== $upgradeHash . '  ' . basename($upgradeZip) . "\n") {
        throw new RuntimeException('A release-set checksum is invalid.');
    }
    $source = SourceArchive::verifiedInventory(
        $sourceZip, $sourceManifest, $sourceSignature, $public
    );
    $upgrade = UpgradeArchive::verifiedInventory(
        $upgradeZip, $upgradeManifest, $upgradeSignature, $public
    );
    UpgradeArchive::assertExactSourceSubset($source, $upgrade);
    if (!is_string($source['source_commit'] ?? null)
        || !preg_match('/^[a-f0-9]{40}$/D', $source['source_commit'])) {
        throw new RuntimeException('Release set lacks an authenticated source commit.');
    }
    echo json_encode([
        'schema' => 'adult-core-release-set-verification-v1',
        'version' => $source['version'],
        'source_commit' => $source['source_commit'],
        'source_checksum_verified' => true,
        'source_signature_verified' => true,
        'upgrade_checksum_verified' => true,
        'upgrade_signature_verified' => true,
        'upgrade_exact_runtime_subset' => true,
        'production_ready' => false,
        'owner_authorized' => false,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Release set NOT VERIFIED: ' . $error->getMessage() . "\n");
    exit(1);
}
