<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use RuntimeException;

/**
 * Strict, signed presentation metadata for data-only theme packages.
 *
 * The metadata may describe a catalog card, but it cannot add executable
 * templates, remote assets, prices, checkout behavior or runtime authority.
 */
final class ThemePackageMetadata
{
    private const PREVIEW_VARIANTS = ['desktop', 'tablet', 'mobile', 'backgrounds_only'];
    private const DESKTOP_LAYOUTS = [
        'editorial-split', 'neon-stage', 'cinema-panel',
        'playful-grid', 'gallery-grid', 'asymmetric-console',
    ];
    private const MOBILE_LAYOUTS = [
        'stacked-editorial', 'stacked-stage', 'stacked-panel',
        'stacked-cards', 'stacked-gallery', 'stacked-console',
    ];

    /** @param array<string,mixed> $manifest
     * @return null|array{description:string,access:string,desktop_layout:string,mobile_layout:string,palette:list<string>,features:list<string>,previews?:array<string,array{path:string,sha256:string}>}
     */
    public static function fromManifest(array $manifest): ?array
    {
        $metadata = $manifest['theme_catalog'] ?? null;
        if ($metadata === null) {
            return null;
        }
        if (($manifest['type'] ?? null) !== 'theme' || !is_array($metadata) || array_is_list($metadata)) {
            throw new RuntimeException('Invalid signed theme catalog metadata.');
        }
        $keys = array_keys($metadata);
        $expected = ['access', 'description', 'desktop_layout', 'features', 'mobile_layout', 'palette'];
        if (array_key_exists('previews', $metadata)) $expected[] = 'previews';
        sort($keys, SORT_STRING);
        if ($keys !== $expected) {
            throw new RuntimeException('Invalid signed theme catalog metadata.');
        }
        $description = $metadata['description'] ?? null;
        $access = $metadata['access'] ?? null;
        $desktop = $metadata['desktop_layout'] ?? null;
        $mobile = $metadata['mobile_layout'] ?? null;
        if (!is_string($description) || strlen(trim($description)) < 20 || strlen($description) > 240
            || !is_string($access) || !in_array($access, ['free', 'premium'], true)
            || !is_string($desktop) || !in_array($desktop, self::DESKTOP_LAYOUTS, true)
            || !is_string($mobile) || !in_array($mobile, self::MOBILE_LAYOUTS, true)) {
            throw new RuntimeException('Invalid signed theme catalog description or layout.');
        }
        $palette = $metadata['palette'] ?? null;
        if (!is_array($palette) || !array_is_list($palette) || count($palette) !== 4) {
            throw new RuntimeException('Signed theme catalog palette must contain four colors.');
        }
        foreach ($palette as $color) {
            if (!is_string($color) || preg_match('/^#[0-9a-fA-F]{6}$/D', $color) !== 1) {
                throw new RuntimeException('Invalid signed theme catalog color.');
            }
        }
        $features = $metadata['features'] ?? null;
        if (!is_array($features) || !array_is_list($features) || count($features) < 2 || count($features) > 4) {
            throw new RuntimeException('Signed theme catalog features are invalid.');
        }
        foreach ($features as $feature) {
            if (!is_string($feature) || trim($feature) === '' || strlen($feature) > 80
                || preg_match('/[\x00-\x1F\x7F]/', $feature)) {
                throw new RuntimeException('Invalid signed theme catalog feature.');
            }
        }
        $result = [
            'description' => trim($description), 'access' => $access,
            'desktop_layout' => $desktop, 'mobile_layout' => $mobile,
            'palette' => array_values($palette), 'features' => array_values($features),
        ];
        if (array_key_exists('previews', $metadata)) {
            $result['previews'] = self::previews($metadata['previews']);
        }
        return $result;
    }

    /**
     * Recheck the signed descriptor binding and decoded image policy after all
     * exact package bytes have passed the manifest hash verification.
     *
     * @param array<string,mixed> $manifest
     * @param array<string,string> $files
     */
    public static function validatePackage(array $manifest, array $files): void
    {
        $metadata = self::fromManifest($manifest);
        $previews = $metadata['previews'] ?? null;
        if (!is_array($previews)) return;
        $descriptors = [];
        foreach (($manifest['files'] ?? []) as $file) {
            if (is_array($file) && is_string($file['path'] ?? null) && is_string($file['sha256'] ?? null)) {
                $descriptors[$file['path']] = $file['sha256'];
            }
        }
        foreach ($previews as $reference) {
            $path = $reference['path'];
            $bytes = $files[$path] ?? null;
            if (!is_string($bytes) || !isset($descriptors[$path])
                || !hash_equals($reference['sha256'], $descriptors[$path])
                || !hash_equals($reference['sha256'], hash('sha256', $bytes))) {
                throw new RuntimeException('Signed theme preview does not match its package file descriptor.');
            }
            ThemeImagePolicy::inspect($bytes, 'background', $path);
        }
    }

    /** @param array<string,mixed> $manifest @return null|array{path:string,sha256:string} */
    public static function previewReference(array $manifest, string $variant): ?array
    {
        if (!in_array($variant, self::PREVIEW_VARIANTS, true)) return null;
        $metadata = self::fromManifest($manifest);
        $reference = $metadata['previews'][$variant] ?? null;
        return is_array($reference) ? $reference : null;
    }

    /** @return array<string,array{path:string,sha256:string}> */
    private static function previews(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new RuntimeException('Signed theme previews are invalid.');
        }
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        $expected = self::PREVIEW_VARIANTS;
        sort($expected, SORT_STRING);
        if ($keys !== $expected) throw new RuntimeException('Signed theme previews must declare every fixed viewport.');
        $normalized = [];
        $seen = [];
        foreach (self::PREVIEW_VARIANTS as $variant) {
            $reference = $value[$variant] ?? null;
            if (!is_array($reference) || array_is_list($reference)) {
                throw new RuntimeException('Invalid signed theme preview reference.');
            }
            $referenceKeys = array_keys($reference);
            sort($referenceKeys, SORT_STRING);
            if ($referenceKeys !== ['path', 'sha256']) throw new RuntimeException('Invalid signed theme preview reference.');
            $path = $reference['path'] ?? null;
            $sha256 = $reference['sha256'] ?? null;
            if (!is_string($path) || preg_match('#^assets/previews/[A-Za-z0-9_.-]+\.(?:png|jpe?g|webp)$#iD', $path) !== 1
                || !is_string($sha256) || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1 || isset($seen[$path])) {
                throw new RuntimeException('Invalid or duplicate signed theme preview asset.');
            }
            $seen[$path] = true;
            $normalized[$variant] = ['path' => $path, 'sha256' => $sha256];
        }
        return $normalized;
    }
}
