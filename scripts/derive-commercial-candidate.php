<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\CommercialCandidateIdentity;

if (PHP_SAPI !== 'cli' || count($argv) !== 13) {
    fwrite(STDERR, "Usage: php scripts/derive-commercial-candidate.php source.zip source.zip.sha256 source.manifest.json source.manifest.sig upgrade.zip upgrade.zip.sha256 upgrade.manifest.json upgrade.manifest.sig release-matrix.json publisher-public.pem release-set.json release-set.sig\n");
    exit(64);
}

$read = static function (string $path, int $limit): string {
    clearstatcache(true, $path);
    $before = @lstat($path);
    if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
        || $before['nlink'] !== 1 || $before['size'] < 1
        || $before['size'] > $limit || is_link($path)) {
        throw new RuntimeException('Commercial candidate input is unsafe.');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) throw new RuntimeException('Commercial candidate input cannot be read.');
    try {
        $opened = fstat($handle);
        $bytes = stream_get_contents($handle, $limit + 1);
        $after = fstat($handle);
        clearstatcache(true, $path);
        $named = @lstat($path);
        foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
            if (!is_array($opened) || !is_array($after) || !is_array($named)
                || $before[$field] !== $opened[$field]
                || $opened[$field] !== $after[$field]
                || $after[$field] !== $named[$field]) {
                throw new RuntimeException('Commercial candidate input changed during read.');
            }
        }
        if (!is_string($bytes) || strlen($bytes) !== $before['size']) {
            throw new RuntimeException('Commercial candidate input length is invalid.');
        }
        return $bytes;
    } finally {
        fclose($handle);
    }
};

try {
    [, $sourceZip, $sourceChecksumPath, $sourceManifestPath, $sourceSignaturePath,
        $upgradeZip, $upgradeChecksumPath, $upgradeManifestPath, $upgradeSignaturePath,
        $matrixPath, $publicPath, $setManifestPath, $setSignaturePath] = $argv;
    $derived = CommercialCandidateIdentity::verifyAndDerive(
        $read($setManifestPath, 262144),
        $read($setSignaturePath, 8192),
        $read($publicPath, 8192),
        $sourceZip,
        $read($sourceChecksumPath, 512),
        $read($sourceManifestPath, 262144),
        $read($sourceSignaturePath, 8192),
        $upgradeZip,
        $read($upgradeChecksumPath, 512),
        $read($upgradeManifestPath, 262144),
        $read($upgradeSignaturePath, 8192),
        $read($matrixPath, 262144)
    );
    echo $derived['candidate_json'];
} catch (Throwable) {
    fwrite(STDERR, "Commercial candidate derivation refused.\n");
    exit(1);
}
