<?php

declare(strict_types=1);

namespace AdultCore\Package;

use AdultCore\Module\ModuleCompatibility;
use AdultCore\Theme\ThemeAssetProvenance;
use AdultCore\Theme\ThemePackageMetadata;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\Theme\ThemeCssPolicy;
use JsonException;
use PharData;
use Phar;
use RuntimeException;
use Throwable;

/**
 * Verifies an offline-signed, immutable, data-only extension ZIP.
 * No PHP/JS execution, extracted symlinks, URL downloads, or trust-on-first-use.
 */
final class PackageVerifier
{
    public const MAX_ARCHIVE_BYTES = 8_388_608;
    public const MAX_TOTAL_BYTES = 16_777_216;
    public const MAX_ENTRY_BYTES = 4_194_304;
    public const MAX_FILES = 80;

    public function __construct(private readonly string $trustedPublisherDir)
    {
    }

    /** @return array{manifest: array<string, mixed>, files: array<string, string>, signature: string, raw_manifest: string} */
    public function inspect(string $zipFile): array
    {
        if (!class_exists(PharData::class) || !is_file($zipFile) || is_link($zipFile)
            || !is_readable($zipFile) || (filesize($zipFile) ?: 0) > self::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('Package is unavailable, too large, or PHP Phar ZIP support is disabled.');
        }
        try {
            $archive = new PharData($zipFile, 0, null, Phar::ZIP);
        } catch (Throwable) {
            throw new RuntimeException('Package is not a readable ZIP archive.');
        }
        $entries = [];
        $size = 0;
        foreach (new \RecursiveIteratorIterator($archive, \RecursiveIteratorIterator::LEAVES_ONLY) as $info) {
            $prefix = 'phar://' . str_replace('\\', '/', $zipFile) . '/';
            $name = $info->getPathname();
            if (!str_starts_with($name, $prefix)) {
                throw new RuntimeException('Unsafe archive entry.');
            }
            $name = substr($name, strlen($prefix));
            self::assertArchivePath($name);
            if ($info->isLink() || !$info->isFile() || isset($entries[$name])) {
                throw new RuntimeException('Package contains unsupported links or duplicate files.');
            }
            if (count($entries) >= self::MAX_FILES || $info->getSize() > self::MAX_ENTRY_BYTES) {
                throw new RuntimeException('Package exceeds entry limits.');
            }
            $size += $info->getSize();
            if ($size > self::MAX_TOTAL_BYTES) {
                throw new RuntimeException('Package exceeds uncompressed size limit.');
            }
            $data = $info->getContent();
            if (!is_string($data) || strlen($data) !== $info->getSize()) {
                throw new RuntimeException('Could not read archive entry.');
            }
            $entries[$name] = $data;
        }
        if (!isset($entries['package.json'], $entries['package.sig'])) {
            throw new RuntimeException('Signed package manifest is missing.');
        }
        $manifest = $this->verifyManifest($entries['package.json'], $entries['package.sig']);
        $expected = ['package.json', 'package.sig'];
        $files = [];
        foreach ($manifest['files'] as $entry) {
            $path = $entry['path'];
            $zipPath = 'payload/' . $path;
            if (!isset($entries[$zipPath]) || !hash_equals($entry['sha256'], hash('sha256', $entries[$zipPath]))) {
                throw new RuntimeException('Package content differs from the signed file manifest.');
            }
            $expected[] = $zipPath;
            $files[$path] = $entries[$zipPath];
        }
        if (count($entries) !== count($expected) || array_diff(array_keys($entries), $expected) !== []) {
            throw new RuntimeException('Package contains unsigned or unexpected files.');
        }
        $this->validatePackageBytes($manifest, $files);
        return ['manifest' => $manifest, 'files' => $files, 'signature' => $entries['package.sig'], 'raw_manifest' => $entries['package.json']];
    }

    /**
     * Maintainer-only, non-authoritative validation for unsigned candidate bytes.
     *
     * This deliberately performs no publisher-trust or signature check and MUST
     * NOT be used by PackageStore or any install, update, activation or runtime
     * path. It exists only so an offline candidate can be rejected before an
     * authorized external signer is asked to sign its exact package.json bytes.
     *
     * @param array<string,string> $files Exact payload bytes keyed by relative path.
     * @return array<string,mixed>
     */
    public function validateUnsignedCandidate(string $raw, array $files): array
    {
        $manifest = $this->decodeManifest($raw);
        $this->validatePackageBytes($manifest, $files);
        return $manifest;
    }

    /** @return array<string, mixed> */
    public function verifyManifest(string $raw, string $signature): array
    {
        if (strlen($signature) > 2048) {
            throw new RuntimeException('Signature or manifest too large.');
        }
        $data = $this->decodeManifest($raw);
        // No user-uploaded key can implicitly become trusted; administrators provision
        // trust anchors out of band in the nonpublic config/trusted-publishers/ folder.
        $keyFile = $this->trustedPublisherDir . '/' . $data['publisher'] . '.pem';
        if (!is_file($keyFile) || is_link($keyFile) || !is_readable($keyFile)) {
            throw new RuntimeException('Publisher is not trusted on this installation.');
        }
        $key = file_get_contents($keyFile);
        $decoded = base64_decode(trim($signature), true);
        if (!is_string($key) || strlen($key) > 8192 || $decoded === false
            || openssl_verify($raw, $decoded, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Package signature verification failed.');
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private function decodeManifest(string $raw): array
    {
        if (strlen($raw) > 32768) {
            throw new RuntimeException('Signature or manifest too large.');
        }
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Package manifest contains invalid JSON.');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Invalid package manifest.');
        }
        foreach (['id', 'publisher', 'name', 'version', 'minimum_core_version'] as $field) {
            if (!is_string($data[$field] ?? null) || trim($data[$field]) === '' || strlen($data[$field]) > 120) {
                throw new RuntimeException('Invalid package ' . $field . '.');
            }
        }
        if (!preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $data['id'])
            || !preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $data['publisher'])
            || !preg_match('/^\d+\.\d+\.\d+$/D', $data['version'])
            || !preg_match('/^\d+\.\d+\.\d+$/D', $data['minimum_core_version'])
            || !in_array($data['type'] ?? null, ['module', 'theme'], true)) {
            throw new RuntimeException('Invalid package identifier, version or type.');
        }
        if (isset($data['license_sku'])) {
            if ($data['type'] !== 'module' || !is_string($data['license_sku'])
                || !\AdultCore\Licensing\ModuleLicenseManager::sku($data['license_sku'])) {
                throw new RuntimeException('Invalid signed paid-module SKU.');
            }
        }
        foreach (['editions', 'required_capabilities', 'dependencies'] as $field) {
            if (!is_array($data[$field] ?? null) || !array_is_list($data[$field])) {
                throw new RuntimeException('Invalid package field ' . $field . '.');
            }
            foreach ($data[$field] as $item) {
                if (!is_string($item) || !preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $item)) {
                    throw new RuntimeException('Invalid package requirement.');
                }
            }
        }
        if ($data['editions'] === [] || array_diff($data['editions'], ['lite', 'pro']) !== []
            || count(array_unique($data['dependencies'])) !== count($data['dependencies'])) {
            throw new RuntimeException('Invalid edition or dependency list.');
        }
        if (!is_array($data['files'] ?? null) || !array_is_list($data['files']) || count($data['files']) > self::MAX_FILES - 2) {
            throw new RuntimeException('Invalid signed file list.');
        }
        $paths = [];
        foreach ($data['files'] as $file) {
            if (!is_array($file) || !is_string($file['path'] ?? null)
                || !is_string($file['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $file['sha256'])) {
                throw new RuntimeException('Invalid signed file descriptor.');
            }
            self::assertPayloadPath($file['path']);
            if (isset($paths[$file['path']])) {
                throw new RuntimeException('Duplicate signed file paths.');
            }
            $paths[$file['path']] = true;
        }
        DependencyVersions::requirements($data);
        AdminInfoExtension::declared($data);
        ProGuestPackage::declared($data);
        ThemePackageMetadata::fromManifest($data);
        $blueprint = ThemePackageBlueprint::declaration($data);
        if ($blueprint !== null && !isset($paths[ThemePackageBlueprint::PATH])) {
            throw new RuntimeException('Declared signed theme blueprint is absent from the file manifest.');
        }
        $provenance = ThemeAssetProvenance::declaration($data);
        if ($provenance !== null && !isset($paths[ThemeAssetProvenance::PATH])) {
            throw new RuntimeException('Declared signed theme asset provenance is absent from the file manifest.');
        }
        return $data;
    }

    /**
     * @param array<string,mixed> $manifest
     * @param array<string,string> $files
     * @return array<string,mixed> Validated theme blueprint, or an empty array.
     */
    private function validatePackageBytes(array $manifest, array $files): array
    {
        $expected = [];
        $totalBytes = 0;
        foreach ($manifest['files'] as $entry) {
            $path = $entry['path'];
            if (!array_key_exists($path, $files) || !is_string($files[$path])
                || strlen($files[$path]) > self::MAX_ENTRY_BYTES
                || !hash_equals($entry['sha256'], hash('sha256', $files[$path]))) {
                throw new RuntimeException('Package content differs from the signed file manifest.');
            }
            $totalBytes += strlen($files[$path]);
            if ($totalBytes > self::MAX_TOTAL_BYTES) {
                throw new RuntimeException('Package exceeds uncompressed size limit.');
            }
            $expected[$path] = true;
        }
        if (count($files) !== count($expected) || array_diff(array_keys($files), array_keys($expected)) !== []) {
            throw new RuntimeException('Package contains unsigned or unexpected files.');
        }
        if (AdminInfoExtension::declared($manifest)) {
            AdminInfoExtension::decode($files[AdminInfoExtension::PATH], $manifest);
        }
        if (ProGuestPackage::declared($manifest)) {
            ProGuestPackage::validateBytes($files[ProGuestPackage::PATH]);
        }
        if (($manifest['type'] ?? null) !== 'theme') {
            return [];
        }
        if (!isset($files['assets/theme.css'])) {
            throw new RuntimeException('Theme package lacks its signed CSS entrypoint.');
        }
        ThemeCssPolicy::validate($files['assets/theme.css']);
        $blueprint = ThemePackageBlueprint::validatePackage($manifest, $files);
        ThemePackageMetadata::validatePackage($manifest, $files);
        ThemeAssetProvenance::validatePackage($manifest, $files, $blueprint);
        return $blueprint;
    }

    public function verifyInstalled(string $directory): array
    {
        return $this->verifyInstalledPackage($directory)['manifest'];
    }

    /**
     * Return immutable-in-memory bytes only after a fresh signature, exact-file,
     * hash, CSS and blueprint/image recheck of an installed theme generation.
     *
     * @return array{manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>,generation_id:string}
     */
    public function verifyInstalledTheme(string $directory): array
    {
        $package = $this->verifyInstalledPackage($directory);
        if (($package['manifest']['type'] ?? null) !== 'theme') {
            throw new RuntimeException('Installed package is not a theme.');
        }
        return [
            'manifest' => $package['manifest'],
            'blueprint' => $package['blueprint'],
            'files' => $package['files'],
            'generation_id' => $package['generation_id'],
        ];
    }

    /** @return array{manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>,generation_id:string} */
    private function verifyInstalledPackage(string $directory): array
    {
        if (!is_dir($directory) || is_link($directory)
            || !is_file($directory . '/package.json') || !is_file($directory . '/package.sig')) {
            throw new RuntimeException('Installed package is missing or invalid.');
        }
        $raw = file_get_contents($directory . '/package.json');
        $sig = file_get_contents($directory . '/package.sig');
        if (!is_string($raw) || !is_string($sig)) {
            throw new RuntimeException('Installed package metadata unreadable.');
        }
        $manifest = $this->verifyManifest($raw, $sig);
        $expected = ['package.json' => true, 'package.sig' => true];
        $files = [];
        $totalBytes = 0;
        foreach ($manifest['files'] as $file) {
            $expected['payload/' . $file['path']] = true;
            $destination = $directory . '/payload/' . $file['path'];
            clearstatcache(true, $destination);
            $size = @filesize($destination);
            if (!is_file($destination) || is_link($destination) || !is_int($size)
                || $size < 0 || $size > self::MAX_ENTRY_BYTES) {
                throw new RuntimeException('Installed package integrity check failed.');
            }
            $totalBytes += $size;
            if ($totalBytes > self::MAX_TOTAL_BYTES) {
                throw new RuntimeException('Installed package exceeds the signed package size limit.');
            }
            $bytes = @file_get_contents($destination);
            if (!is_string($bytes) || strlen($bytes) !== $size
                || !hash_equals($file['sha256'], hash('sha256', $bytes))) {
                throw new RuntimeException('Installed package integrity check failed.');
            }
            $files[$file['path']] = $bytes;
        }
        $base = rtrim($directory, '/') . '/';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );
        $seen = [];
        foreach ($iterator as $info) {
            if ($info->isLink() || !$info->isFile()) {
                throw new RuntimeException('Unexpected installed package path.');
            }
            $path = substr($info->getPathname(), strlen($base));
            if (!isset($expected[$path]) || isset($seen[$path])) {
                throw new RuntimeException('Installed package contains unsigned files.');
            }
            $seen[$path] = true;
        }
        if (count($seen) !== count($expected)) {
            throw new RuntimeException('Installed package files are missing.');
        }
        // Installed executable/extension files retain their stricter stable-file
        // readers in addition to the shared exact-byte package policy.
        if(AdminInfoExtension::declared($manifest))AdminInfoExtension::read($directory,$manifest);
        if(ProGuestPackage::declared($manifest))ProGuestPackage::read($directory,$manifest);
        $blueprint = $this->validatePackageBytes($manifest, $files);
        return ['manifest' => $manifest, 'blueprint' => $blueprint, 'files' => $files,
            'generation_id' => hash('sha256', $raw . "\0" . $sig)];
    }

    private static function assertArchivePath(string $path): void
    {
        if (strlen($path) > 220 || str_contains($path, '\\') || str_contains($path, "\0")
            || str_starts_with($path, '/') || str_contains($path, '//')
            || preg_match('#(^|/)\.\.?(/|$)#', $path)
            || !preg_match('#^[A-Za-z0-9_./-]+$#D', $path)) {
            throw new RuntimeException('Unsafe archive path.');
        }
        if (!in_array($path, ['package.json', 'package.sig'], true) && !str_starts_with($path, 'payload/')) {
            throw new RuntimeException('Unexpected archive path.');
        }
        if (str_starts_with($path, 'payload/')) {
            self::assertPayloadPath(substr($path, 8));
        }
    }

    private static function assertPayloadPath(string $path): void
    {
        if (strlen($path) > 190 || str_contains($path, '\\') || str_contains($path, "\0")
            || str_starts_with($path, '/') || str_contains($path, '//')
            || preg_match('#(^|/)\.\.?(/|$)#', $path)
            || !preg_match('#^[A-Za-z0-9_./-]+$#D', $path)
            || ($path!==ProGuestPackage::PATH&&!preg_match('/\.(?:css|json|txt|md|png|jpe?g|webp)$/iD', $path))) {
            throw new RuntimeException('Unsafe or unsupported package payload path.');
        }
    }
}
