<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\CommercialReleaseCandidate;

if (PHP_SAPI !== 'cli' || count($argv) !== 18) {
    fwrite(STDERR, "Usage: php scripts/verify-commercial-release-candidate.php source.zip source.zip.sha256 source.manifest.json source.manifest.sig upgrade.zip upgrade.zip.sha256 upgrade.manifest.json upgrade.manifest.sig release-matrix.json publisher-public.pem release-set.json release-set.sig policy.json policy.sig policy-authority.pem pinned-policy-key-sha256 acceptance-directory\n");
    exit(64);
}

$read = static function (string $path, int $limit, bool $private = false): string {
    clearstatcache(true, $path);
    $before = @lstat($path);
    if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
        || $before['nlink'] !== 1 || $before['size'] < 1
        || $before['size'] > $limit || is_link($path)
        || ($private && ($before['mode'] & 0077) !== 0)) {
        throw new RuntimeException('Commercial release input is unsafe.');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) throw new RuntimeException('Commercial release input cannot be read.');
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
                throw new RuntimeException('Commercial release input changed during read.');
            }
        }
        if (!is_string($bytes) || strlen($bytes) !== $before['size']) {
            throw new RuntimeException('Commercial release input length is invalid.');
        }
        return $bytes;
    } finally {
        fclose($handle);
    }
};

try {
    [, $sourceZip, $sourceChecksumPath, $sourceManifestPath, $sourceSignaturePath,
        $upgradeZip, $upgradeChecksumPath, $upgradeManifestPath, $upgradeSignaturePath,
        $matrixPath, $publisherPublicPath, $setManifestPath, $setSignaturePath,
        $policyPath, $policySignaturePath, $policyPublicPath, $policyPin,
        $acceptanceDirectory] = $argv;
    $report = CommercialReleaseCandidate::verify(
        $read($setManifestPath, 262144),
        $read($setSignaturePath, 8192),
        $read($publisherPublicPath, 8192),
        $sourceZip,
        $read($sourceChecksumPath, 512),
        $read($sourceManifestPath, 262144),
        $read($sourceSignaturePath, 8192),
        $upgradeZip,
        $read($upgradeChecksumPath, 512),
        $read($upgradeManifestPath, 262144),
        $read($upgradeSignaturePath, 8192),
        $read($matrixPath, 262144),
        $read($policyPath, 65536, true),
        $read($policySignaturePath, 8192, true),
        $read($policyPublicPath, 8192, true),
        $policyPin,
        $acceptanceDirectory
    );
    echo json_encode(
        $report,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ), "\n";
    fwrite(STDERR, "Artifacts, zero-open matrix, and all ten receipts verified. Owner and publication authorization remain false.\n");
} catch (Throwable) {
    fwrite(STDERR, "Commercial release candidate refused.\n");
    exit(1);
}
