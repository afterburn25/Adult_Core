<?php

declare(strict_types=1);

/** Read-only, offline authenticity and every-entry upgrade verification. */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\UpgradeArchive;

if (PHP_SAPI !== 'cli' || count($argv) !== 5) {
    fwrite(STDERR, "Usage: php scripts/verify-upgrade-release.php upgrade.zip manifest.json manifest.sig trusted-public-key.pem\n");
    exit(64);
}
[, $archive, $manifestPath, $signaturePath, $publicKeyPath] = $argv;
try {
    $values = [];
    foreach ([$manifestPath => 262144, $signaturePath => 8192, $publicKeyPath => 8192] as $path => $max) {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('A detached verification input is missing or unsafe.');
        }
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > $max) {
            throw new RuntimeException('A detached verification input has an invalid size.');
        }
        $bytes = file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            throw new RuntimeException('Could not read a detached verification input.');
        }
        $values[$path] = $bytes;
    }
    $version = UpgradeArchive::verify(
        $archive, $values[$manifestPath], $values[$signaturePath], $values[$publicKeyPath]
    );
    echo "Verified detached runtime upgrade {$version} (all ZIP entries authenticated; no installation performed).\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Upgrade release NOT VERIFIED: ' . $error->getMessage() . "\n");
    exit(1);
}
