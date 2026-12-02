<?php

declare(strict_types=1);

/**
 * OFFLINE maintainer signing only. The private key and outputs must remain
 * outside the application tree.
 */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\UpgradeArchive;

if (PHP_SAPI !== 'cli' || count($argv) !== 5) {
    fwrite(STDERR, "Usage: php scripts/sign-upgrade-release.php upgrade.zip private-key.pem manifest.json manifest.sig\n");
    exit(64);
}
[, $archive, $privatePath, $manifestPath, $signaturePath] = $argv;
$root = realpath(dirname(__DIR__));
$created = [];
try {
    if ($root === false || $manifestPath === $signaturePath
        || is_link($privatePath) || !is_file($privatePath)) {
        throw new RuntimeException('Unsafe signing input.');
    }
    $keyReal = realpath($privatePath);
    if ($keyReal === false || $keyReal === $root || str_starts_with($keyReal, $root . '/')) {
        throw new RuntimeException('Signing key must be outside the source tree.');
    }
    foreach ([$manifestPath, $signaturePath] as $output) {
        $dir = realpath(dirname($output));
        if ($output === '' || $output[0] !== '/' || $dir === false
            || $dir === $root || str_starts_with($dir, $root . '/')
            || file_exists($output) || is_link($output)) {
            throw new RuntimeException('Detached signature outputs must be new files outside the source tree.');
        }
    }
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
    $manifest = UpgradeArchive::manifestJson($archive);
    if (!openssl_sign($manifest, $signatureBytes, $private, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Upgrade release signing failed.');
    }
    $signature = base64_encode($signatureBytes) . "\n";
    UpgradeArchive::verify($archive, $manifest, $signature, $details['key']);
    foreach ([$manifestPath => $manifest, $signaturePath => $signature] as $path => $content) {
        $handle = @fopen($path, 'x');
        if (!is_resource($handle)) {
            throw new RuntimeException('Could not create detached upgrade signature output.');
        }
        $created[] = $path;
        try {
            if (fwrite($handle, $content) !== strlen($content)) {
                throw new RuntimeException('Could not finish detached upgrade signature output.');
            }
        } finally {
            fclose($handle);
        }
    }
    echo "Detached upgrade manifest and signature created. Keep the signing key private.\n";
} catch (Throwable $error) {
    foreach ($created as $path) @unlink($path);
    fwrite(STDERR, 'Upgrade release signing refused: ' . $error->getMessage() . "\n");
    exit(1);
}
