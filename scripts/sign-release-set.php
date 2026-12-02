<?php

declare(strict_types=1);

/** OFFLINE signing of the complete source/install + upgrade evidence set. */
$rootPath = dirname(__DIR__);
require $rootPath . '/src/Support/Autoload.php';

use AdultCore\Release\ReleaseSetManifest;

if (PHP_SAPI !== 'cli' || count($argv) !== 14) {
    fwrite(STDERR, "Usage: php scripts/sign-release-set.php source.zip source.zip.sha256 source.manifest.json source.manifest.sig upgrade.zip upgrade.zip.sha256 upgrade.manifest.json upgrade.manifest.sig release-matrix.json trusted-public.pem private-key.pem release-set.json release-set.sig\n");
    exit(64);
}
[, $sourceZip, $sourceChecksumPath, $sourceManifestPath, $sourceSignaturePath,
    $upgradeZip, $upgradeChecksumPath, $upgradeManifestPath, $upgradeSignaturePath,
    $matrixPath, $publicPath, $privatePath, $outputManifest, $outputSignature] = $argv;

$read = static function (string $path, int $maximum): string {
    if (!is_file($path) || is_link($path)) {
        throw new RuntimeException('A release-set signing input is missing or unsafe.');
    }
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > $maximum) {
        throw new RuntimeException('A release-set signing input has an invalid size.');
    }
    $bytes = file_get_contents($path);
    if (!is_string($bytes) || strlen($bytes) !== $size) {
        throw new RuntimeException('A release-set signing input could not be read completely.');
    }
    return $bytes;
};

$root = realpath($rootPath);
$created = [];
try {
    if ($root === false || $outputManifest === $outputSignature) {
        throw new RuntimeException('Unsafe release-set signing boundary.');
    }
    $keyReal = realpath($privatePath);
    if ($keyReal === false || is_link($privatePath) || !is_file($keyReal)
        || $keyReal === $root || str_starts_with($keyReal, $root . '/')) {
        throw new RuntimeException('Signing key must be outside the source tree.');
    }
    foreach ([$outputManifest, $outputSignature] as $output) {
        $parent = realpath(dirname($output));
        if ($output === '' || $output[0] !== '/' || $parent === false
            || $parent === $root || str_starts_with($parent, $root . '/')
            || $output !== $parent . '/' . basename($output)
            || file_exists($output) || is_link($output)) {
            throw new RuntimeException('Release-set outputs must be new files outside the source tree.');
        }
    }
    $sourceChecksum = $read($sourceChecksumPath, 512);
    $sourceManifest = $read($sourceManifestPath, 262144);
    $sourceSignature = $read($sourceSignaturePath, 8192);
    $upgradeChecksum = $read($upgradeChecksumPath, 512);
    $upgradeManifest = $read($upgradeManifestPath, 262144);
    $upgradeSignature = $read($upgradeSignaturePath, 8192);
    $matrix = $read($matrixPath, 262144);
    $public = $read($publicPath, 8192);

    clearstatcache(true, $keyReal);
    $before = @lstat($keyReal);
    $safe = static fn($stat): bool => is_array($stat)
        && ($stat['mode'] & 0170000) === 0100000 && ($stat['mode'] & 0077) === 0
        && $stat['size'] > 0 && $stat['size'] <= 16384;
    if (!$safe($before)) {
        throw new RuntimeException('Signing key must be a bounded owner-only file (chmod 600).');
    }
    $input = @fopen($keyReal, 'rb');
    if (!is_resource($input)) throw new RuntimeException('Signing key cannot be opened.');
    try {
        $opened = fstat($input);
        if (!$safe($opened) || $opened['dev'] !== $before['dev']
            || $opened['ino'] !== $before['ino']) {
            throw new RuntimeException('Signing key changed before reading.');
        }
        $rawKey = stream_get_contents($input, 16385);
        $after = fstat($input);
        clearstatcache(true, $keyReal);
        $named = @lstat($keyReal);
        if (!$safe($after) || !$safe($named) || $named['dev'] !== $opened['dev']
            || $named['ino'] !== $opened['ino'] || $after['size'] !== $opened['size']
            || $after['mtime'] !== $opened['mtime'] || $after['ctime'] !== $opened['ctime']
            || !is_string($rawKey) || strlen($rawKey) !== $opened['size']) {
            throw new RuntimeException('Signing key changed while reading.');
        }
    } finally {
        fclose($input);
    }
    $private = openssl_pkey_get_private($rawKey);
    unset($rawKey);
    if ($private === false) throw new RuntimeException('Signing key is unreadable or invalid.');
    $details = openssl_pkey_get_details($private);
    if (!is_array($details) || !is_string($details['key'] ?? null)
        || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
        || ($details['bits'] ?? 0) < 2048) {
        throw new RuntimeException('Release signing requires an RSA key of at least 2048 bits.');
    }
    $manifest = ReleaseSetManifest::create(
        $sourceZip, $sourceChecksum, $sourceManifest, $sourceSignature,
        $upgradeZip, $upgradeChecksum, $upgradeManifest, $upgradeSignature,
        $matrix, $public
    );
    if (!openssl_sign($manifest, $signatureBytes, $private, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Release-set signing failed.');
    }
    $signature = base64_encode($signatureBytes) . "\n";
    ReleaseSetManifest::verify(
        $manifest, $signature, $public,
        $sourceZip, $sourceChecksum, $sourceManifest, $sourceSignature,
        $upgradeZip, $upgradeChecksum, $upgradeManifest, $upgradeSignature,
        $matrix
    );
    foreach ([$outputManifest => $manifest, $outputSignature => $signature] as $path => $bytes) {
        $handle = @fopen($path, 'x');
        if (!is_resource($handle)) throw new RuntimeException('Could not create release-set output.');
        $created[] = $path;
        try {
            if (fwrite($handle, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Could not finish release-set output.');
            }
        } finally {
            fclose($handle);
        }
    }
    echo "Signed complete release-set manifest created; owner/publication authorization remains separate.\n";
} catch (Throwable $error) {
    foreach ($created as $path) @unlink($path);
    fwrite(STDERR, 'Release-set signing refused: ' . $error->getMessage() . "\n");
    exit(1);
}
