<?php

declare(strict_types=1);

namespace AdultCore\Theme;

/** Release-bound discovery data for the six Professional Theme source packs. */
final class ProfessionalThemeCatalog
{
    public const THEMES = [
        'midnight-luxury' => [
            'name' => 'Midnight Temptation', 'publisher' => 'adult-core-studio', 'version' => '1.4.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'premium',
            'description' => 'Luxury black, champagne gold and deep velvet red with an intimate VIP editorial presentation.',
            'desktop_layout' => 'editorial-split', 'mobile_layout' => 'stacked-editorial',
            'palette' => ['#070609', '#42121D', '#D8B56A', '#F7EEDC'],
            'features' => ['VIP editorial hero', 'Champagne call to action', 'Velvet-red atmosphere'],
        ],
        'neon-nights' => [
            'name' => 'Neon After Hours', 'publisher' => 'adult-core-studio', 'version' => '1.4.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'free',
            'description' => 'Purple, magenta, neon pink and electric blue frame a high-energy after-hours club stage.',
            'desktop_layout' => 'neon-stage', 'mobile_layout' => 'stacked-stage',
            'palette' => ['#090516', '#27104A', '#FF24B8', '#35C9FF'],
            'features' => ['Centered club stage', 'Electric neon glow', 'Compact mobile actions'],
        ],
        'red-velvet' => [
            'name' => 'Red Room', 'publisher' => 'adult-core-studio', 'version' => '1.4.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'premium',
            'description' => 'Dark crimson, burgundy and black shape a provocative cinematic lounge with dramatic rhythm.',
            'desktop_layout' => 'cinema-panel', 'mobile_layout' => 'stacked-panel',
            'palette' => ['#120607', '#3B0D14', '#B9273E', '#F3DFD1'],
            'features' => ['Cinematic lounge hero', 'Crimson feature rails', 'Warm editorial type'],
        ],
        'pink-obsession' => [
            'name' => 'Private Obsession', 'publisher' => 'adult-core-studio', 'version' => '1.4.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'free',
            'description' => 'Soft blush, rose, cream and satin pink create a personal, intimate glamour presentation.',
            'desktop_layout' => 'playful-grid', 'mobile_layout' => 'stacked-cards',
            'palette' => ['#FFF5F1', '#EEC7C8', '#B74769', '#5C2235'],
            'features' => ['Intimate editorial grid', 'Soft rounded actions', 'Satin rose atmosphere'],
        ],
        'monochrome' => [
            'name' => 'Beautiful Chaos', 'publisher' => 'adult-core-studio', 'version' => '1.4.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'free',
            'description' => 'Black, red and white collide with distressed textures in a punk-grunge gallery composition.',
            'desktop_layout' => 'gallery-grid', 'mobile_layout' => 'stacked-gallery',
            'palette' => ['#070707', '#B91423', '#E7E3DE', '#FFFFFF'],
            'features' => ['Collage-first composition', 'Distressed visual rhythm', 'Punk red contrast'],
        ],
        'cyber-afterdark' => [
            'name' => 'Velvet Cinema', 'publisher' => 'adult-core-studio', 'version' => '1.4.0', 'minimum_core_version' => '0.8.6',
            'editions' => ['lite', 'pro'], 'access' => 'premium',
            'description' => 'Dark burgundy, navy, black and gold frame a premium private-screening experience.',
            'desktop_layout' => 'asymmetric-console', 'mobile_layout' => 'stacked-console',
            'palette' => ['#080A12', '#30101D', '#C9A65A', '#F2E5CF'],
            'features' => ['Private-screening hero', 'Gold cinematic highlights', 'Premium viewing panels'],
        ],
    ];

    /** @return null|array<string,mixed> */
    public static function find(string $id): ?array
    {
        return isset(self::THEMES[$id]) ? ['id' => $id] + self::THEMES[$id] : null;
    }

    /**
     * Return a blocker only when a release-bound Professional Theme ID is
     * claimed by a different publisher. Unknown theme IDs remain available
     * to independently trusted third-party publishers.
     */
    public static function publisherBlockReason(string $type,string $id,string $publisher):?string
    {
        if ($type!=='theme'||!isset(self::THEMES[$id])) return null;
        $expected=self::THEMES[$id]['publisher'];
        return hash_equals($expected,$publisher)
            ?null
            :'Professional Theme identifier '.$id.' is reserved for publisher '.$expected.'.';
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
