<?php

declare(strict_types=1);

/**
 * Build a runtime-only upgrade ZIP from an independently signed universal
 * Adult Core source ZIP. This does not install, activate or authorize it.
 */
$root = dirname(__DIR__);
require_once $root . '/src/Support/Autoload.php';

use AdultCore\Release\SourceArchive;
use AdultCore\Release\SourceUpdatePreflight;
use AdultCore\Release\UpgradeArchive;

if (PHP_SAPI !== 'cli' || count($argv) !== 6 || !class_exists(ZipArchive::class)) {
    fwrite(STDERR, "Usage: php scripts/build-upgrade-release.php source.zip source.manifest.json source.manifest.sig trusted-public-key.pem /absolute/path/upgrade.zip\n");
    exit(64);
}
[, $sourceZip, $manifestPath, $signaturePath, $publicKeyPath, $dest] = $argv;

$read = static function (string $path, int $maximum): string {
    if (!is_file($path) || is_link($path)) {
        throw new RuntimeException('A signed source input is missing or unsafe.');
    }
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > $maximum) {
        throw new RuntimeException('A signed source input has an invalid size.');
    }
    $bytes = file_get_contents($path);
    if (!is_string($bytes) || strlen($bytes) !== $size) {
        throw new RuntimeException('A signed source input could not be read completely.');
    }
    return $bytes;
};

$sourceRoot = realpath($root);
$parent = realpath(dirname($dest));
if ($sourceRoot === false || $parent === false || !str_ends_with($dest, '.zip')
    || $dest === '' || $dest[0] !== '/'
    || $parent === $sourceRoot || str_starts_with($parent, $sourceRoot . '/')
    || $dest !== $parent . '/' . basename($dest)
    || file_exists($dest) || is_link($dest)
    || file_exists($dest . '.sha256') || is_link($dest . '.sha256')) {
    fwrite(STDERR, "Choose new upgrade ZIP and checksum destinations outside the Adult_Core source and web root.\n");
    exit(64);
}

$work = $parent . '/.ac-upgrade-build-' . bin2hex(random_bytes(16));
if (!@mkdir($work, 0700) || !chmod($work, 0700)) {
    fwrite(STDERR, "Could not create private upgrade build directory.\n");
    exit(1);
}
$tempZip = $work . '/upgrade.zip';
$tempHash = $work . '/upgrade.sha256';
$zip = new ZipArchive();
$source = new ZipArchive();
$zipOpen = false;
$sourceOpen = false;
$published = [];
try {
    $manifest = $read($manifestPath, 262144);
    $signature = $read($signaturePath, 8192);
    $public = $read($publicKeyPath, 8192);
    if (!is_file($sourceZip) || is_link($sourceZip)) {
        throw new RuntimeException('Signed source ZIP is missing or unsafe.');
    }
    $sourceHashBefore = hash_file('sha256', $sourceZip);
    if (!is_string($sourceHashBefore)) {
        throw new RuntimeException('Signed source ZIP could not be hashed.');
    }
    $sourceInventory = SourceArchive::verifiedInventory(
        $sourceZip, $manifest, $signature, $public
    );
    $expected = [];
    foreach ($sourceInventory['files'] as $record) {
        if (SourceUpdatePreflight::upgradePath($record['path'], $sourceInventory['version'])) {
            $expected[$record['path']] = $record['sha256'];
        }
    }
    ksort($expected, SORT_STRING);
    if ($source->open($sourceZip, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Signed source ZIP could not be reopened.');
    }
    $sourceOpen = true;
    if ($zip->open($tempZip, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Could not open private upgrade archive.');
    }
    $zipOpen = true;
    $zipEpoch = 315532800; // 1980-01-01T00:00:00Z (the ZIP timestamp floor).
    foreach ($expected as $name => $digest) {
        $bytes = $source->getFromName($name);
        if (!is_string($bytes) || !hash_equals($digest, hash('sha256', $bytes))) {
            throw new RuntimeException('Signed source changed while selecting upgrade files.');
        }
        if (!$zip->addFromString($name, $bytes)) {
            throw new RuntimeException('Could not add a signed runtime file to the upgrade ZIP.');
        }
        $index = $zip->locateName($name);
        if ($index === false
            || !$zip->setCompressionIndex($index, ZipArchive::CM_STORE)
            || !$zip->setMtimeIndex($index, $zipEpoch)
            || !$zip->setExternalAttributesIndex(
                $index, ZipArchive::OPSYS_UNIX, 0100644 << 16
            )) {
            throw new RuntimeException('Could not normalize reproducible upgrade archive metadata.');
        }
    }
    $source->close();
    $sourceOpen = false;
    if (!$zip->close()) {
        throw new RuntimeException('Could not finish the upgrade archive.');
    }
    $zipOpen = false;

    $upgradeInventory = UpgradeArchive::inventory($tempZip);
    UpgradeArchive::assertExactSourceSubset($sourceInventory, $upgradeInventory);
    $sourceHashAfter = hash_file('sha256', $sourceZip);
    if (!is_string($sourceHashAfter) || !hash_equals($sourceHashBefore, $sourceHashAfter)) {
        throw new RuntimeException('Signed source ZIP changed during upgrade construction.');
    }
    // Authenticate the source again after all reads, not just its pathname.
    SourceArchive::verifiedInventory($sourceZip, $manifest, $signature, $public);

    $hash = hash_file('sha256', $tempZip);
    if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
        throw new RuntimeException('Could not hash the completed upgrade ZIP.');
    }
    $checksum = $hash . '  ' . basename($dest) . "\n";
    if (file_put_contents($tempHash, $checksum, LOCK_EX) !== strlen($checksum)) {
        throw new RuntimeException('Could not write the upgrade checksum.');
    }
    foreach ([$dest . '.sha256' => $tempHash, $dest => $tempZip] as $output => $input) {
        if (!@link($input, $output)) {
            throw new RuntimeException('Upgrade destination already exists or cannot be published exclusively.');
        }
        $published[$output] = $input;
    }
    echo "Authenticated runtime upgrade built: {$dest}\nSHA-256: {$hash}\n";
} catch (Throwable $error) {
    if ($sourceOpen) $source->close();
    if ($zipOpen) $zip->close();
    foreach ($published as $output => $input) {
        clearstatcache(true, $output);
        $named = @lstat($output);
        $ours = @lstat($input);
        if (is_array($named) && is_array($ours)
            && $named['dev'] === $ours['dev'] && $named['ino'] === $ours['ino']) {
            @unlink($output);
        }
    }
    fwrite(STDERR, 'Upgrade release failed: ' . $error->getMessage() . "\n");
    $failed = true;
} finally {
    @unlink($tempZip);
    @unlink($tempHash);
    @rmdir($work);
}
if (!empty($failed)) exit(1);
