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
    private const DESKTOP_LAYOUTS = [
        'editorial-split', 'neon-stage', 'cinema-panel',
        'playful-grid', 'gallery-grid', 'asymmetric-console',
    ];
    private const MOBILE_LAYOUTS = [
        'stacked-editorial', 'stacked-stage', 'stacked-panel',
        'stacked-cards', 'stacked-gallery', 'stacked-console',
    ];

    /** @param array<string,mixed> $manifest
     * @return null|array{description:string,access:string,desktop_layout:string,mobile_layout:string,palette:list<string>,features:list<string>}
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
        return [
            'description' => trim($description), 'access' => $access,
            'desktop_layout' => $desktop, 'mobile_layout' => $mobile,
            'palette' => array_values($palette), 'features' => array_values($features),
        ];
    }
}
