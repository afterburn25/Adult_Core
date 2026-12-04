<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;
use ZipArchive;

/**
 * Strict offline inventory for a runtime-only Adult Core upgrade ZIP.
 *
 * This artifact is never an installer and never contains customer-owned
 * configuration, packages, themes, storage, tests or general maintainer
 * tooling. It contains only the exact signed runtime selection, including a
 * narrow allowlist of installed Pro worker and remote-recovery entrypoints.
 */
final class UpgradeArchive
{
    private const REQUIRED = [
        'VERSION',
        'public/index.php',
        'public/.htaccess',
        'config/editions/lite.json',
        'config/editions/pro.json',
        'src/Support/Autoload.php',
        'src/Database/release-schema-contract.json',
        'src/Database/release-migration-registry.json',
    ];

    /** @return array{version:string,files:list<array{path:string,sha256:string}>} */
    public static function inventory(string $archivePath): array
    {
        if (!is_file($archivePath) || is_link($archivePath)) {
            throw new RuntimeException('Upgrade ZIP is unavailable or unsafe.');
        }
        $archiveBytes = filesize($archivePath);
        if (!is_int($archiveBytes) || $archiveBytes < 1
            || $archiveBytes > SourceArchive::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('Upgrade ZIP exceeds the offline verification limit.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Upgrade ZIP could not be opened.');
        }
        try {
            $versionIndex = $zip->locateName('VERSION');
            $versionEntry = $versionIndex === false ? false : $zip->statIndex($versionIndex);
            $versionSize = is_array($versionEntry) ? ($versionEntry['size'] ?? null) : null;
            if ($versionIndex === false || !is_int($versionSize)
                || $versionSize < 1 || $versionSize > 128) {
                throw new RuntimeException('Upgrade ZIP version is invalid.');
            }
            $versionBytes = $zip->getFromIndex($versionIndex, 128);
            if (!is_string($versionBytes) || strlen($versionBytes) !== $versionSize) {
                throw new RuntimeException('Upgrade ZIP version is unreadable.');
            }
            $version = is_string($versionBytes) ? trim($versionBytes) : '';
            if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9.-]+)?$/D', $version)) {
                throw new RuntimeException('Upgrade ZIP version is invalid.');
            }
            if ($zip->numFiles < count(self::REQUIRED)
                || $zip->numFiles > SourceArchive::MAX_ENTRIES) {
                throw new RuntimeException('Upgrade ZIP has an invalid number of files.');
            }
            $files = [];
            $pathTree = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $entry = $zip->statIndex($i);
                $name = is_array($entry) ? ($entry['name'] ?? null) : null;
                if (!is_string($name) || !SourceUpdatePreflight::upgradePath($name, $version)
                    || isset($files[$name])) {
                    throw new RuntimeException('Upgrade ZIP contains a non-runtime or duplicate path.');
                }
                SourceArchive::registerPath($pathTree, $name);
                $size = $entry['size'] ?? null;
                if (!is_int($size) || $size < 0 || $size > SourceArchive::MAX_ENTRY_BYTES
                    || $total > SourceArchive::MAX_UNPACKED_BYTES - $size) {
                    throw new RuntimeException('Upgrade ZIP contains an oversized entry.');
                }
                $total += $size;
                $opsys = 0;
                $attributes = 0;
                if (!$zip->getExternalAttributesIndex($i, $opsys, $attributes)) {
                    throw new RuntimeException('Upgrade ZIP file attributes are unreadable.');
                }
                if ($opsys === 3) {
                    $type = ($attributes >> 16) & 0170000;
                    $perms = ($attributes >> 16) & 07777;
                    if (($type !== 0 && $type !== 0100000) || ($perms & 07022) !== 0) {
                        throw new RuntimeException('Upgrade ZIP contains unsafe Unix file permissions.');
                    }
                }
                $stream = $zip->getStream($name);
                if (!is_resource($stream)) {
                    throw new RuntimeException('Upgrade ZIP entry cannot be read.');
                }
                $hash = hash_init('sha256');
                $read = 0;
                try {
                    while (!feof($stream)) {
                        $chunk = fread($stream, 65536);
                        if (!is_string($chunk) || ($chunk === '' && !feof($stream))) {
                            throw new RuntimeException('Upgrade ZIP entry is unreadable.');
                        }
                        $read += strlen($chunk);
                        if ($read > $size) {
                            throw new RuntimeException('Upgrade ZIP entry size mismatch.');
                        }
                        hash_update($hash, $chunk);
                    }
                } finally {
                    fclose($stream);
                }
                if ($read !== $size) {
                    throw new RuntimeException('Upgrade ZIP entry is truncated.');
                }
                $files[$name] = hash_final($hash);
            }
            foreach (self::REQUIRED as $required) {
                if (!isset($files[$required])) {
                    throw new RuntimeException('Upgrade ZIP lacks a required runtime file.');
                }
            }
            foreach (SourceUpdatePreflight::operatorRuntimePaths() as $operatorRuntime) {
                if (SourceUpdatePreflight::upgradePath($operatorRuntime, $version)
                    && !isset($files[$operatorRuntime])) {
                    throw new RuntimeException('Upgrade ZIP lacks a required operator runtime file.');
                }
            }
            ksort($files, SORT_STRING);
            $records = [];
            foreach ($files as $path => $sha256) {
                $records[] = ['path' => $path, 'sha256' => $sha256];
            }
            return ['version' => $version, 'files' => $records];
        } finally {
            $zip->close();
        }
    }

    public static function manifestJson(string $archivePath): string
    {
        $inventory = self::inventory($archivePath);
        return json_encode([
            'format' => 'adult-core-upgrade-v1',
            'version' => $inventory['version'],
            'files' => $inventory['files'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array{version:string,files:list<array{path:string,sha256:string}>} */
    public static function verifiedInventory(
        string $archivePath,
        string $signedManifestJson,
        string $signatureBase64,
        string $trustedPublicKeyPem
    ): array {
        $signed = SignedManifest::verifyFormat(
            $signedManifestJson,
            trim($signatureBase64),
            $trustedPublicKeyPem,
            'adult-core-upgrade-v1'
        );
        $actual = self::inventory($archivePath);
        if ($signed['version'] !== $actual['version']
            || count($signed['files']) !== count($actual['files'])) {
            throw new RuntimeException('Signed upgrade does not match ZIP inventory.');
        }
        $expected = [];
        foreach ($signed['files'] as $record) {
            $expected[$record['path']] = $record['sha256'];
        }
        foreach ($actual['files'] as $record) {
            if (!isset($expected[$record['path']])
                || !hash_equals($expected[$record['path']], $record['sha256'])) {
                throw new RuntimeException('Signed upgrade does not match ZIP contents.');
            }
        }
        return $actual;
    }

    public static function verify(
        string $archivePath,
        string $signedManifestJson,
        string $signatureBase64,
        string $trustedPublicKeyPem
    ): string {
        return self::verifiedInventory(
            $archivePath, $signedManifestJson, $signatureBase64, $trustedPublicKeyPem
        )['version'];
    }

    /**
     * Require the upgrade to be the exact runtime subset of the independently
     * authenticated universal source archive.
     */
    public static function assertExactSourceSubset(array $source, array $upgrade): void
    {
        $version = $source['version'] ?? null;
        if (!is_string($version) || $version !== ($upgrade['version'] ?? null)) {
            throw new RuntimeException('Source and upgrade versions differ.');
        }
        $expected = [];
        foreach ($source['files'] ?? [] as $record) {
            if (SourceUpdatePreflight::upgradePath($record['path'], $version)) {
                $expected[$record['path']] = $record['sha256'];
            }
        }
        $actual = [];
        foreach ($upgrade['files'] ?? [] as $record) {
            $actual[$record['path']] = $record['sha256'];
        }
        ksort($expected, SORT_STRING);
        ksort($actual, SORT_STRING);
        if ($expected !== $actual) {
            throw new RuntimeException('Upgrade is not the exact signed source runtime subset.');
        }
    }
}
