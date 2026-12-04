<?php

declare(strict_types=1);

namespace AdultCore\Theme;

/** Release-bound discovery data for the six Professional Theme source packs. */
final class ProfessionalThemeCatalog
{
    public const THEMES = [
        'midnight-luxury' => [
            'name' => 'Midnight Luxury', 'publisher' => 'adult-core-studio', 'version' => '1.0.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'premium',
            'description' => 'Refined midnight editorial with champagne accents and a generous split presentation.',
            'desktop_layout' => 'editorial-split', 'mobile_layout' => 'stacked-editorial',
            'palette' => ['#080A10', '#161B28', '#E2C18B', '#F7F1E7'],
            'features' => ['Editorial split hero', 'Champagne call to action', 'Quiet luxury spacing'],
        ],
        'neon-nights' => [
            'name' => 'Neon Nights', 'publisher' => 'adult-core-studio', 'version' => '1.0.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'free',
            'description' => 'Electric nightlife framing with cyan and ultraviolet glow around a centered stage.',
            'desktop_layout' => 'neon-stage', 'mobile_layout' => 'stacked-stage',
            'palette' => ['#05040D', '#15102D', '#00E5FF', '#B95CFF'],
            'features' => ['Centered neon stage', 'High-energy glow', 'Compact mobile actions'],
        ],
        'red-velvet' => [
            'name' => 'Red Velvet', 'publisher' => 'adult-core-studio', 'version' => '1.0.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'premium',
            'description' => 'Deep crimson cinema styling with framed content, warm ivory type and dramatic rhythm.',
            'desktop_layout' => 'cinema-panel', 'mobile_layout' => 'stacked-panel',
            'palette' => ['#120607', '#3B0D14', '#B9273E', '#F3DFD1'],
            'features' => ['Cinema-panel hero', 'Crimson feature rails', 'Warm editorial type'],
        ],
        'pink-obsession' => [
            'name' => 'Pink Obsession', 'publisher' => 'adult-core-studio', 'version' => '1.0.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'free',
            'description' => 'Playful rose and magenta cards with rounded geometry and an energetic asymmetric grid.',
            'desktop_layout' => 'playful-grid', 'mobile_layout' => 'stacked-cards',
            'palette' => ['#190A17', '#5B174C', '#FF5DB1', '#FFD3EA'],
            'features' => ['Asymmetric card grid', 'Rounded action language', 'Bright rose contrast'],
        ],
        'monochrome' => [
            'name' => 'Monochrome', 'publisher' => 'adult-core-studio', 'version' => '1.0.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'free',
            'description' => 'Minimal black-and-white gallery system with crisp rules, restrained type and wide whitespace.',
            'desktop_layout' => 'gallery-grid', 'mobile_layout' => 'stacked-gallery',
            'palette' => ['#070707', '#202020', '#E7E7E7', '#FFFFFF'],
            'features' => ['Gallery-first composition', 'Sharp typographic scale', 'Distraction-free palette'],
        ],
        'cyber-afterdark' => [
            'name' => 'Cyber Afterdark', 'publisher' => 'adult-core-studio', 'version' => '1.0.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'premium',
            'description' => 'Futurist console layout with acid-lime signals, cyan detail and angular asymmetric panels.',
            'desktop_layout' => 'asymmetric-console', 'mobile_layout' => 'stacked-console',
            'palette' => ['#050A0C', '#102126', '#B7FF35', '#38E8E1'],
            'features' => ['Console-style asymmetry', 'Signal-color highlights', 'Angular information panels'],
        ],
    ];

    /** @return null|array<string,mixed> */
    public static function find(string $id): ?array
    {
        return isset(self::THEMES[$id]) ? ['id' => $id] + self::THEMES[$id] : null;
    }

    /**
     * @param list<array<string,mixed>> $packages
     * @return list<array<string,mixed>>
     */
    public static function marketplace(array $packages, string $edition): array
    {
        $installed = [];
        foreach ($packages as $package) {
            if (($package['type'] ?? null) === 'theme' && is_string($package['id'] ?? null)) {
                $installed[$package['id']] = $package;
            }
        }
        $result = [];
        foreach (self::THEMES as $id => $theme) {
            $package = $installed[$id] ?? null;
            $state = 'available';
            if (is_array($package)) {
                $state = ($package['enabled'] ?? false) === true ? 'active' : 'installed';
                if (($package['publisher'] ?? null) !== $theme['publisher']
                    || ($package['blocked'] ?? []) !== []) {
                    $state = 'attention';
                } elseif (is_string($package['version'] ?? null)
                    && version_compare($package['version'], $theme['version'], '<')) {
                    $state = 'update_available';
                }
            }
            $result[] = ['id' => $id, 'state' => $state, 'installed' => $package,
                'compatible' => in_array($edition, $theme['editions'], true)] + $theme;
        }
        return $result;
    }

    public static function previewCss(string $root, string $id): ?string
    {
        if (!isset(self::THEMES[$id])) {
            return null;
        }
        // Runtime upgrades intentionally exclude top-level publisher source
        // packs. Keep a release-bound read-only copy under src/ so catalog
        // preview remains available after an authenticated runtime upgrade.
        $directory = $root . '/src/Theme/catalog';
        $path = $directory . '/' . $id . '.css';
        if (!is_dir($directory) || is_link($directory) || !is_file($path) || is_link($path)
            || !is_readable($path) || (filesize($path) ?: 0) > 262144) {
            return null;
        }
        $css = file_get_contents($path);
        if (!is_string($css)) {
            return null;
        }
        try {
            ThemeCssPolicy::validate($css);
        } catch (\RuntimeException) {
            return null;
        }
        return $css;
    }
}
