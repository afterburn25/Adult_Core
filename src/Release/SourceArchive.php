<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;
use ZipArchive;

/**
 * Strict, offline inventory of a unified Lite/Pro source distribution ZIP.
 * Does not unpack, execute, install, activate, or contact any license server.
 */
final class SourceArchive
{
    public const MAX_ARCHIVE_BYTES = 64 * 1024 * 1024;
    public const MAX_UNPACKED_BYTES = 128 * 1024 * 1024;
    public const MAX_ENTRY_BYTES = 16 * 1024 * 1024;
    public const MAX_ENTRIES = 2000;

    private const REQUIRED = [
        'VERSION',
        'public/index.php',
        'public/.htaccess',
        'install/index.php',
        'config/editions/lite.json',
        'config/editions/pro.json',
        'src/Support/Autoload.php',
    ];

    /**
     * @return array{version:string,source_commit:?string,files:list<array{path:string,sha256:string}>}
     */
    public static function inventory(string $archivePath): array
    {
        if (!is_file($archivePath) || is_link($archivePath)) {
            throw new RuntimeException('Release ZIP is unavailable or unsafe.');
        }
        $archiveBytes = filesize($archivePath);
        if (!is_int($archiveBytes) || $archiveBytes < 1 || $archiveBytes > self::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('Release ZIP exceeds the offline verification limit.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Release ZIP could not be opened.');
        }
        try {
            if ($zip->numFiles < count(self::REQUIRED) || $zip->numFiles > self::MAX_ENTRIES) {
                throw new RuntimeException('Release ZIP has an invalid number of files.');
            }
            $files = [];
            $pathTree = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $entry = $zip->statIndex($i);
                $name = is_array($entry) ? ($entry['name'] ?? null) : null;
                if (!is_string($name) || !self::safePath($name)
                    || isset($files[$name])) {
                    throw new RuntimeException('Release ZIP contains an unsafe or duplicate path.');
                }
                self::registerPath($pathTree, $name);
                $size = $entry['size'] ?? null;
                if (!is_int($size) || $size < 0 || $size > self::MAX_ENTRY_BYTES
                    || $total > self::MAX_UNPACKED_BYTES - $size) {
                    throw new RuntimeException('Release ZIP contains an oversized entry.');
                }
                $total += $size;
                // Unix ZIP external file-type bits must describe a normal file.
                // In particular, symlinks must never be signed for installation.
                $opsys = 0;
                $attributes = 0;
                if (!$zip->getExternalAttributesIndex($i, $opsys, $attributes)) {
                    throw new RuntimeException('Release ZIP file attributes are unreadable.');
                }
                if ($opsys === 3) {
                    $type = ($attributes >> 16) & 0170000;
                    $perms = ($attributes >> 16) & 07777;
                    if (($type !== 0 && $type !== 0100000) || ($perms & 07022) !== 0) {
                        throw new RuntimeException('Release ZIP contains unsafe Unix file permissions.');
                    }
                }
                $stream = $zip->getStream($name);
                if (!is_resource($stream)) {
                    throw new RuntimeException('Release ZIP entry cannot be read.');
                }
                $hash = hash_init('sha256');
                $read = 0;
                try {
                    while (!feof($stream)) {
                        $chunk = fread($stream, 65536);
                        if (!is_string($chunk) || ($chunk === '' && !feof($stream))) {
                            throw new RuntimeException('Release ZIP entry is unreadable.');
                        }
                        $read += strlen($chunk);
                        if ($read > $size) {
                            throw new RuntimeException('Release ZIP entry size mismatch.');
                        }
                        hash_update($hash, $chunk);
                    }
                } finally {
                    fclose($stream);
                }
                if ($read !== $size) {
                    throw new RuntimeException('Release ZIP entry is truncated.');
                }
                $files[$name] = hash_final($hash);
            }
            foreach (self::REQUIRED as $required) {
                if (!isset($files[$required])) {
                    throw new RuntimeException('Release ZIP lacks required unified source files.');
                }
            }
            $versionBytes = $zip->getFromName('VERSION');
            $version = is_string($versionBytes) ? trim($versionBytes) : '';
            if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9.-]+)?$/D', $version)) {
                throw new RuntimeException('Release ZIP version is invalid.');
            }
            $sourceCommit = null;
            if (isset($files['SOURCE_COMMIT'])) {
                $commitBytes = $zip->getFromName('SOURCE_COMMIT');
                if (!is_string($commitBytes)
                    || !preg_match('/^[a-f0-9]{40}\n$/D', $commitBytes)) {
                    throw new RuntimeException('Release ZIP source commit is invalid.');
                }
                $sourceCommit = substr($commitBytes, 0, 40);
            }
            ksort($files, SORT_STRING);
            $records = [];
            foreach ($files as $path => $sha256) {
                $records[] = ['path' => $path, 'sha256' => $sha256];
            }
            return [
                'version' => $version,
                'source_commit' => $sourceCommit,
                'files' => $records,
            ];
        } finally {
            $zip->close();
        }
    }

    public static function manifestJson(string $archivePath): string
    {
        $inventory = self::inventory($archivePath);
        $manifest = [
            'format' => 'adult-core-release-v1',
            'version' => $inventory['version'],
            'files' => $inventory['files'],
        ];
        if ($inventory['source_commit'] !== null) {
            $manifest = [
                'format' => $manifest['format'],
                'version' => $manifest['version'],
                'source_commit' => $inventory['source_commit'],
                'files' => $manifest['files'],
            ];
        }
        return json_encode(
            $manifest,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /**
     * Only an independently trusted public key validates this detached
     * signature. A valid manifest alone does not authorize an update.
     */
    public static function verify(
        string $archivePath,
        string $signedManifestJson,
        string $signatureBase64,
        string $trustedPublicKeyPem
    ): string {
        return self::verifiedInventory($archivePath, $signedManifestJson, $signatureBase64, $trustedPublicKeyPem)['version'];
    }

    /** @return array{version:string,source_commit:?string,files:list<array{path:string,sha256:string}>} */
    public static function verifiedInventory(
        string $archivePath,
        string $signedManifestJson,
        string $signatureBase64,
        string $trustedPublicKeyPem
    ): array {
        // Verify authenticity FIRST, before trusting any declared digest/path.
        $signed = SignedManifest::verify($signedManifestJson, trim($signatureBase64), $trustedPublicKeyPem);
        $actual = self::inventory($archivePath);
        if ($signed['version'] !== $actual['version']
            || ($signed['source_commit'] ?? null) !== $actual['source_commit']
            || count($signed['files']) !== count($actual['files'])) {
            throw new RuntimeException('Signed release does not match ZIP inventory.');
        }
        $expected = [];
        foreach ($signed['files'] as $record) {
            $expected[$record['path']] = $record['sha256'];
        }
        foreach ($actual['files'] as $record) {
            if (!isset($expected[$record['path']])
                || !hash_equals($expected[$record['path']], $record['sha256'])) {
                throw new RuntimeException('Signed release does not match ZIP contents.');
            }
        }
        return $actual;
    }

    /**
     * Reject file/directory conflicts and inconsistent case in every path
     * component, regardless of entry ordering or destination filesystem.
     * @param array<string,array{path:string,file:bool}> $tree
     */
    public static function registerPath(array &$tree, string $path): void
    {
        if (!self::safePath($path)) throw new RuntimeException('Unsafe release path.');
        $parts = explode('/', $path);
        $prefix = '';
        foreach ($parts as $i => $part) {
            $prefix = $prefix === '' ? $part : $prefix . '/' . $part;
            $key = strtolower($prefix);
            $file = $i === count($parts) - 1;
            if (isset($tree[$key])) {
                if ($tree[$key]['path'] !== $prefix || $tree[$key]['file'] || $file) {
                    throw new RuntimeException('Release contains conflicting file or directory paths.');
                }
            } else {
                $tree[$key] = ['path' => $prefix, 'file' => $file];
            }
        }
    }

    private static function safePath(string $path): bool
    {
        if (strlen($path) > 200
            || !preg_match('#^(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+$#D', $path)
            || in_array('.', explode('/', $path), true)
            || in_array('..', explode('/', $path), true)
            || preg_match('#(?:^|/)(?:storage|private|vendor|\.git)(?:/|$)#i', $path) === 1
            || preg_match('#(?:^|/)\.env(?:\..*)?$#i', $path) === 1
            || (preg_match('#^config/[^/]+\.php$#i', $path) === 1
                && !in_array($path,['config/verification.example.php','config/media-scan.example.php','config/creator-video-scan.example.php','config/payment-adapter.example.php','config/backup-remote.example.php'],true))
            || preg_match('/\.(?:pem|key|log|pyc|pyo)$/iD', $path) === 1) {
            return false;
        }
        // The signed ZIP is itself a deployable source artifact. Do not
        // permit a malicious public tree even when the ZIP manifest is
        // correctly signed; extraction can precede installer host checks.
        // Customer-owned .well-known challenges may exist on the host, but
        // must never be shipped as publisher source.
        if (strncasecmp($path, 'public/', 7) === 0) {
            if (!str_starts_with($path, 'public/')) return false;
            $relative = substr($path, 7);
            $parts = explode('/', $relative);
            foreach ($parts as $part) {
                if (str_starts_with($part, '.') && $relative !== '.htaccess') {
                    return false;
                }
            }
            if (in_array(strtolower($parts[0]), [
                'config', 'storage', 'install', 'src', 'scripts', 'tests',
            ], true)) {
                return false;
            }
            if (preg_match('/\\.(?:php[0-9]*|phtml|phar|pht|phps|cgi|pl|sh|env|ini|sql|log|bak|pem|key)$/iD', $relative) === 1
                && !in_array($relative, ['index.php', 'router.php'], true)) {
                return false;
            }
            $base = basename($relative);
            if (preg_match('/^(?:composer\\.(?:json|lock)|license(?:[._-].*)?|app-key(?:[._-].*)?|database(?:[._-].*)?)$/iD', $base) === 1) {
                return false;
            }
        }
        return true;
    }
}
