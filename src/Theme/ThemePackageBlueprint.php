<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use JsonException;
use RuntimeException;

/**
 * Strict v1/v2 contract for signed, data-only theme blueprints.
 *
 * This class describes inert page/slot data only. It deliberately has no
 * renderer, route, template language, URL field, free-form CSS or executable
 * extension point.
 */
final class ThemePackageBlueprint
{
    public const PATH = 'theme.json';
    public const SCHEMA = 'adult-core-theme-blueprint-v1';
    public const DECLARATION_SCHEMA = 'theme-blueprint-v1';
    public const MAX_BYTES = 65_536;
    private const MAX_TOTAL_ASSET_PIXELS = 96_000_000;

    /** @var array<string,string> */
    public const REQUIRED_PAGES = [
        'home' => 'professional-home',
        'galleries' => 'gallery-catalog',
        'videos' => 'video-catalog',
        'about' => 'creator-profile',
        'updates' => 'updates-feed',
        'membership' => 'membership-offers',
        'contact' => 'contact-support',
        'signin' => 'member-access',
        'member_dashboard' => 'member-dashboard',
        'legal_safety' => 'legal-safety',
    ];

    /** @var array<string,array{type:string,cardinality:string}> */
    public const REQUIRED_SLOTS = [
        'hero_background' => ['type' => 'background', 'cardinality' => 'single'],
        'hero_cutout_primary' => ['type' => 'creator_cutout', 'cardinality' => 'single'],
        'hero_cutout_secondary' => ['type' => 'creator_cutout', 'cardinality' => 'single'],
        'about_cutout' => ['type' => 'creator_cutout', 'cardinality' => 'single'],
        'section_backgrounds' => ['type' => 'background', 'cardinality' => 'list'],
        'gallery_preview_backgrounds' => ['type' => 'background', 'cardinality' => 'list'],
        'membership_banner_backgrounds' => ['type' => 'background', 'cardinality' => 'list'],
        'gallery_banner_background' => ['type' => 'background', 'cardinality' => 'single'],
        'membership_banner_background' => ['type' => 'background', 'cardinality' => 'single'],
        'callout_cutout' => ['type' => 'creator_cutout', 'cardinality' => 'single'],
        'footer_background_optional' => ['type' => 'background', 'cardinality' => 'single'],
    ];

    /**
     * Optional v2-only artwork layers. Role names are the category vocabulary:
     * packages cannot invent layer kinds, URLs or renderer instructions.
     *
     * @var array<string,array{type:string,cardinality:string,category:string}>
     */
    public const OPTIONAL_V2_SLOTS = [
        'decorative_overlays' => ['type' => 'background', 'cardinality' => 'list', 'category' => 'decorative-overlay'],
        'lighting_overlays' => ['type' => 'background', 'cardinality' => 'list', 'category' => 'lighting-overlay'],
        'texture_overlays' => ['type' => 'background', 'cardinality' => 'list', 'category' => 'texture'],
        'theme_decorations' => ['type' => 'background', 'cardinality' => 'list', 'category' => 'decoration'],
        'section_transitions' => ['type' => 'background', 'cardinality' => 'list', 'category' => 'section-transition'],
    ];

    private const HOME_LAYOUTS = [
        'editorial-split', 'neon-stage', 'cinema-panel',
        'playful-grid', 'gallery-grid', 'asymmetric-console',
    ];
    private const ALIGNMENTS = ['start', 'center', 'end'];
    private const SHADOWS = ['none', 'soft', 'strong'];
    private const GLOWS = ['none', 'soft', 'strong'];
    private const OUTLINES = ['none', 'light', 'dark', 'accent'];
    private const CONTRACT_ONLY_IDS = [
        'midnight-luxury', 'neon-nights', 'red-velvet',
        'pink-obsession', 'monochrome', 'cyber-afterdark',
    ];

    /** @param array<string,mixed> $manifest
     * @return null|array{schema:string,path:string,asset_mode:string}
     */
    public static function declaration(array $manifest): ?array
    {
        if (!array_key_exists('theme_blueprint', $manifest)) {
            return null;
        }
        $declaration = $manifest['theme_blueprint'];
        if (($manifest['type'] ?? null) !== 'theme' || !is_array($declaration) || array_is_list($declaration)) {
            throw new RuntimeException('Invalid signed theme blueprint declaration.');
        }
        self::assertExactKeys($declaration, ['asset_mode', 'path', 'schema'], 'theme blueprint declaration');
        if (!in_array($declaration['schema'] ?? null,
                [self::DECLARATION_SCHEMA, ThemeBlueprintV2::DECLARATION_SCHEMA], true)
            || ($declaration['path'] ?? null) !== self::PATH
            || !in_array($declaration['asset_mode'] ?? null, ['packaged', 'contract-only-empty'], true)) {
            throw new RuntimeException('Invalid signed theme blueprint declaration.');
        }
        if ($declaration['asset_mode'] === 'contract-only-empty'
            && (($manifest['publisher'] ?? null) !== 'adult-core-studio'
                || !in_array($manifest['id'] ?? null, self::CONTRACT_ONLY_IDS, true))) {
            throw new RuntimeException('Contract-only empty blueprints are restricted to the six release-bound source packs.');
        }
        if ($declaration['asset_mode'] === 'packaged') {
            $capabilities = $manifest['required_capabilities'] ?? null;
            if (!is_array($capabilities) || !in_array('fileinfo', $capabilities, true)
                || !in_array('image_normalization', $capabilities, true)) {
                throw new RuntimeException('Packaged theme artwork must declare its decoded image host requirements.');
            }
        }
        return $declaration;
    }

    /** @param array<string,mixed> $manifest @param array<string,string> $files
     * @return array<string,mixed>
     */
    public static function validatePackage(array $manifest, array $files): array
    {
        $declaration = self::declaration($manifest);
        if ($declaration === null) {
            if (array_key_exists(self::PATH, $files)) {
                throw new RuntimeException('Theme blueprint bytes require an explicit signed declaration.');
            }
            return [];
        }
        $bytes = $files[self::PATH] ?? null;
        if (!is_string($bytes)) {
            throw new RuntimeException('Declared signed theme blueprint is missing.');
        }
        return self::decode($bytes, $manifest, $files);
    }

    /** @param array<string,mixed> $manifest @param array<string,string> $files
     * @return array<string,mixed>
     */
    public static function decode(string $bytes, array $manifest, array $files): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES || str_contains($bytes, "\0")) {
            throw new RuntimeException('Signed theme blueprint is empty, oversized or contains invalid bytes.');
        }
        try {
            $blueprint = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Signed theme blueprint contains invalid JSON.');
        }
        if (!is_array($blueprint) || array_is_list($blueprint)) {
            throw new RuntimeException('Invalid signed theme blueprint.');
        }
        self::assertExactKeys($blueprint, ['pages', 'schema', 'slots'], 'theme blueprint');
        $schema = $blueprint['schema'] ?? null;
        if (!in_array($schema, [self::SCHEMA, ThemeBlueprintV2::SCHEMA], true)) {
            throw new RuntimeException('Unsupported signed theme blueprint schema.');
        }
        $declaration = self::declaration($manifest);
        if ($declaration === null) {
            throw new RuntimeException('Signed theme blueprint was not declared by the package.');
        }
        $expectedDeclaration = $schema === ThemeBlueprintV2::SCHEMA
            ? ThemeBlueprintV2::DECLARATION_SCHEMA : self::DECLARATION_SCHEMA;
        if ($declaration['schema'] !== $expectedDeclaration) {
            throw new RuntimeException('Signed theme blueprint declaration and document schema differ.');
        }
        $slots = self::validateSlots($blueprint['slots'] ?? null, $declaration['asset_mode'], $files, $schema);
        if ($schema === ThemeBlueprintV2::SCHEMA) {
            ThemeBlueprintV2::validatePages($blueprint['pages'] ?? null, $manifest, array_keys($slots));
        } else {
            self::validatePages($blueprint['pages'] ?? null, $manifest, array_keys($slots));
        }
        return $blueprint;
    }

    /** @param array<string,mixed> $blueprint
     * @return null|array{profile:string,sections:list<array<string,mixed>>,slots:list<string>,declared_slots:list<string>}
     */
    public static function pagePresentation(array $blueprint, string $pageId): ?array
    {
        return ThemeBlueprintV2::pagePresentation($blueprint, $pageId);
    }

    /**
     * Resolve the fixed public logical-key vocabulary from an already
     * validated signed blueprint. No package path is accepted from a caller.
     *
     * @param array<string,mixed> $blueprint
     * @return array<string,array{path:string,type:string,demo:bool,public_default:bool}>
     */
    public static function assetCatalog(array $blueprint, bool $preview = false): array
    {
        $definitions = self::slotDefinitions($blueprint['schema'] ?? null);
        $catalog = [];
        foreach (($blueprint['slots'] ?? []) as $slot) {
            if (!is_array($slot) || array_is_list($slot)) continue;
            $role = $slot['role'] ?? null;
            if (!is_string($role) || !isset($definitions[$role])) continue;
            $definition = $definitions[$role];
            if ($definition['cardinality'] === 'single') {
                $asset = self::assetReference($slot['asset'] ?? null);
                if ($asset !== null && ($preview || $asset['public_default'])) {
                    $key = ($asset['demo'] ? 'demo-' : '') . $role;
                    $catalog[$key] = ['type' => $definition['type'], 'category' => self::artworkCategory($role)] + $asset;
                }
                continue;
            }
            foreach (($slot['assets'] ?? []) as $index => $value) {
                $asset = self::assetReference($value);
                if ($asset === null || (!$preview && !$asset['public_default'])) continue;
                $key = ($asset['demo'] ? 'demo-' : '') . $role . '-' . ($index + 1);
                $catalog[$key] = ['type' => $definition['type'], 'category' => self::artworkCategory($role)] + $asset;
            }
        }
        return $catalog;
    }

    /** @param mixed $value @param array<string,string> $files
     * @return array<string,array<string,mixed>>
     */
    private static function validateSlots(mixed $value, string $assetMode, array $files, string $schema): array
    {
        $definitions = self::slotDefinitions($schema);
        $maximum = count($definitions);
        if (!is_array($value) || !array_is_list($value)
            || count($value) < count(self::REQUIRED_SLOTS) || count($value) > $maximum) {
            throw new RuntimeException('Signed theme blueprint must contain the exact required image slots.');
        }
        $result = [];
        $referencedAssets = [];
        $validatedAssetTypes = [];
        $decodedPixels = 0;
        foreach ($value as $slot) {
            if (!is_array($slot) || array_is_list($slot)) {
                throw new RuntimeException('Invalid signed theme blueprint slot.');
            }
            $role = $slot['role'] ?? null;
            if (!is_string($role) || !isset($definitions[$role]) || isset($result[$role])) {
                throw new RuntimeException('Unknown or duplicate signed theme blueprint slot role.');
            }
            $definition = $definitions[$role];
            $assetKey = $definition['cardinality'] === 'list' ? 'assets' : 'asset';
            self::assertExactKeys($slot, [$assetKey, 'effects', 'id', 'layer', 'responsive', 'role', 'type'], 'theme blueprint slot');
            if (($slot['id'] ?? null) !== $role || ($slot['type'] ?? null) !== $definition['type']) {
                throw new RuntimeException('Signed theme blueprint slot ID, role or type mismatch.');
            }
            self::validateLayer($slot['layer'] ?? null);
            self::validateResponsive($slot['responsive'] ?? null);
            self::validateEffects($slot['effects'] ?? null);
            $assets = [];
            if ($definition['cardinality'] === 'list') {
                if (!is_array($slot['assets'] ?? null) || !array_is_list($slot['assets']) || count($slot['assets']) > 8) {
                    throw new RuntimeException('Invalid signed theme blueprint asset list.');
                }
                foreach ($slot['assets'] as $asset) {
                    if (self::assetReference($asset) === null) {
                        throw new RuntimeException('Invalid signed theme blueprint asset reference.');
                    }
                    $assets[] = $asset;
                }
            } else {
                $asset = $slot['asset'] ?? null;
                if ($asset !== null && self::assetReference($asset) === null) {
                    throw new RuntimeException('Invalid signed theme blueprint asset reference.');
                }
                if ($asset !== null) {
                    $assets[] = $asset;
                }
            }
            $assetPaths = array_map(static fn(mixed $asset): string => self::assetReference($asset)['path'], $assets);
            if (count(array_unique($assetPaths)) !== count($assetPaths)) {
                throw new RuntimeException('Duplicate signed theme blueprint asset reference.');
            }
            foreach ($assets as $assetValue) {
                $asset = self::assetReference($assetValue);
                if ($asset === null) throw new RuntimeException('Invalid signed theme blueprint asset reference.');
                if ($asset['demo'] && ($definition['type'] !== 'creator_cutout' || $asset['public_default'])) {
                    throw new RuntimeException('Demo theme artwork must be a preview-only creator cutout.');
                }
                $path = $asset['path'];
                $validationKey = $definition['type'] . "\0" . $path;
                if (!isset($validatedAssetTypes[$validationKey])) {
                    $metadata = self::validateAsset($path, $definition['type'], $files);
                    $validatedAssetTypes[$validationKey] = true;
                    if (!isset($referencedAssets[$path])) {
                        $decodedPixels += $metadata['width'] * $metadata['height'];
                        if ($decodedPixels > self::MAX_TOTAL_ASSET_PIXELS) {
                            throw new RuntimeException('Signed theme blueprint artwork exceeds the decoded pixel budget.');
                        }
                    }
                }
                $referencedAssets[$path] = true;
            }
            $result[$role] = $slot;
        }
        $keys = array_keys($result);
        $required = array_keys(self::REQUIRED_SLOTS);
        if (array_diff($required, $keys) !== []) {
            throw new RuntimeException('Signed theme blueprint image-slot vocabulary is incomplete.');
        }
        if ($assetMode === 'contract-only-empty' && $referencedAssets !== []) {
            throw new RuntimeException('Contract-only source blueprints may not claim packaged artwork.');
        }
        if ($assetMode === 'packaged') {
            foreach (['hero_background', 'gallery_banner_background', 'membership_banner_background'] as $role) {
                if (($result[$role]['asset'] ?? null) === null) {
                    throw new RuntimeException('Packaged theme blueprint lacks a required environment background.');
                }
            }
            foreach (['section_backgrounds', 'gallery_preview_backgrounds', 'membership_banner_backgrounds'] as $role) {
                if (($result[$role]['assets'] ?? []) === []) {
                    throw new RuntimeException('Packaged theme blueprint lacks a required background collection.');
                }
            }
        }
        return $result;
    }

    /** @return array<string,array{type:string,cardinality:string}> */
    public static function slotDefinitions(mixed $schema): array
    {
        if ($schema === ThemeBlueprintV2::SCHEMA) {
            /** @var array<string,array{type:string,cardinality:string}> $definitions */
            $definitions = self::REQUIRED_SLOTS + self::OPTIONAL_V2_SLOTS;
            return $definitions;
        }
        return self::REQUIRED_SLOTS;
    }

    /** @return null|array{type:string,cardinality:string} */
    public static function slotDefinition(string $role): ?array
    {
        /** @var null|array{type:string,cardinality:string} $definition */
        $definition = (self::REQUIRED_SLOTS + self::OPTIONAL_V2_SLOTS)[$role] ?? null;
        return $definition;
    }

    public static function artworkCategory(string $role): string
    {
        if (isset(self::OPTIONAL_V2_SLOTS[$role])) return self::OPTIONAL_V2_SLOTS[$role]['category'];
        return match ($role) {
            'gallery_preview_backgrounds' => 'gallery-placeholder',
            'membership_banner_backgrounds', 'membership_banner_background' => 'membership-banner',
            default => str_contains($role, 'cutout') ? 'creator-cutout' : 'environment-background',
        };
    }

    /** @param mixed $value @param array<string,mixed> $manifest @param list<string> $slotIds */
    private static function validatePages(mixed $value, array $manifest, array $slotIds): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value) !== count(self::REQUIRED_PAGES)) {
            throw new RuntimeException('Signed theme blueprint must contain the exact required pages.');
        }
        $seen = [];
        $usedSlots = [];
        foreach ($value as $page) {
            if (!is_array($page) || array_is_list($page)) {
                throw new RuntimeException('Invalid signed theme blueprint page.');
            }
            self::assertExactKeys($page, ['id', 'layout', 'slots'], 'theme blueprint page');
            $id = $page['id'] ?? null;
            $layout = $page['layout'] ?? null;
            if (!is_string($id) || !isset(self::REQUIRED_PAGES[$id]) || isset($seen[$id]) || !is_string($layout)) {
                throw new RuntimeException('Unknown or duplicate signed theme blueprint page.');
            }
            if ($id === 'home') {
                if (!in_array($layout, self::HOME_LAYOUTS, true)
                    || $layout !== ($manifest['theme_catalog']['desktop_layout'] ?? null)) {
                    throw new RuntimeException('Theme blueprint home layout must match signed catalog metadata.');
                }
            } elseif ($layout !== self::REQUIRED_PAGES[$id]) {
                throw new RuntimeException('Invalid signed theme blueprint page layout.');
            }
            $pageSlots = $page['slots'] ?? null;
            if (!is_array($pageSlots) || !array_is_list($pageSlots) || count($pageSlots) > count(self::REQUIRED_SLOTS)
                || count(array_unique($pageSlots, SORT_REGULAR)) !== count($pageSlots)) {
                throw new RuntimeException('Invalid signed theme blueprint page slots.');
            }
            foreach ($pageSlots as $slot) {
                if (!is_string($slot) || !in_array($slot, $slotIds, true)) {
                    throw new RuntimeException('Theme blueprint page references an unknown slot.');
                }
                $usedSlots[$slot] = true;
            }
            $seen[$id] = true;
        }
        $pageIds = array_keys($seen);
        $requiredPages = array_keys(self::REQUIRED_PAGES);
        sort($pageIds, SORT_STRING);
        sort($requiredPages, SORT_STRING);
        $used = array_keys($usedSlots);
        sort($used, SORT_STRING);
        sort($slotIds, SORT_STRING);
        if ($pageIds !== $requiredPages || $used !== $slotIds) {
            throw new RuntimeException('Theme blueprint pages or slot assignments are incomplete.');
        }
    }

    private static function validateLayer(mixed $layer): void
    {
        if (!is_array($layer) || array_is_list($layer)) {
            throw new RuntimeException('Invalid signed theme blueprint layer.');
        }
        self::assertExactKeys($layer, ['locked', 'z_index'], 'theme blueprint layer');
        if (!is_bool($layer['locked'] ?? null) || !is_int($layer['z_index'] ?? null)
            || $layer['z_index'] < -100 || $layer['z_index'] > 100) {
            throw new RuntimeException('Invalid signed theme blueprint layer values.');
        }
    }

    private static function validateResponsive(mixed $responsive): void
    {
        if (!is_array($responsive) || array_is_list($responsive)) {
            throw new RuntimeException('Invalid signed theme blueprint responsive settings.');
        }
        self::assertExactKeys($responsive, ['desktop', 'mobile', 'tablet'], 'theme blueprint responsive settings');
        foreach (['desktop', 'tablet', 'mobile'] as $breakpoint) {
            $transform = $responsive[$breakpoint] ?? null;
            if (!is_array($transform) || array_is_list($transform)) {
                throw new RuntimeException('Invalid signed theme blueprint breakpoint transform.');
            }
            self::assertExactKeys($transform, ['alignment', 'scale', 'visible', 'x', 'y'], 'theme blueprint breakpoint transform');
            if (!is_int($transform['x'] ?? null) || $transform['x'] < -100 || $transform['x'] > 200
                || !is_int($transform['y'] ?? null) || $transform['y'] < -100 || $transform['y'] > 200
                || !is_int($transform['scale'] ?? null) || $transform['scale'] < 10 || $transform['scale'] > 300
                || !in_array($transform['alignment'] ?? null, self::ALIGNMENTS, true)
                || !is_bool($transform['visible'] ?? null)) {
                throw new RuntimeException('Invalid signed theme blueprint breakpoint values.');
            }
        }
    }

    private static function validateEffects(mixed $effects): void
    {
        if (!is_array($effects) || array_is_list($effects)) {
            throw new RuntimeException('Invalid signed theme blueprint effects.');
        }
        self::assertExactKeys($effects, ['glow', 'opacity', 'outline', 'shadow'], 'theme blueprint effects');
        if (!in_array($effects['shadow'] ?? null, self::SHADOWS, true)
            || !in_array($effects['glow'] ?? null, self::GLOWS, true)
            || !in_array($effects['outline'] ?? null, self::OUTLINES, true)
            || !is_int($effects['opacity'] ?? null) || $effects['opacity'] < 0 || $effects['opacity'] > 100) {
            throw new RuntimeException('Invalid signed theme blueprint effects values.');
        }
    }

    /** @param array<string,string> $files @return array{mime:string,width:int,height:int,sha256:string} */
    private static function validateAsset(string $asset, string $type, array $files): array
    {
        if (strlen($asset) > 160 || !str_starts_with($asset, 'assets/')
            || str_contains($asset, '\\') || str_contains($asset, '//')
            || preg_match('#(^|/)\.\.?(/|$)#', $asset)
            || preg_match('#^[A-Za-z0-9_./-]+$#D', $asset) !== 1
            || preg_match($type === 'creator_cutout' ? '/\.(?:png|webp)$/iD' : '/\.(?:png|jpe?g|webp)$/iD', $asset) !== 1
            || !array_key_exists($asset, $files)) {
            throw new RuntimeException('Invalid, remote or unsigned signed theme blueprint asset reference.');
        }
        return ThemeImagePolicy::inspect($files[$asset], $type, $asset);
    }

    /** @return null|array{path:string,demo:bool,public_default:bool} */
    public static function assetReference(mixed $value): ?array
    {
        if (is_string($value)) {
            return ['path' => $value, 'demo' => false, 'public_default' => true];
        }
        if (!is_array($value) || array_is_list($value)) return null;
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        if ($keys !== ['demo', 'path', 'public_default'] || !is_string($value['path'] ?? null)
            || !is_bool($value['demo'] ?? null) || !is_bool($value['public_default'] ?? null)
            || ($value['demo'] && $value['public_default'])) {
            return null;
        }
        return ['path' => $value['path'], 'demo' => $value['demo'], 'public_default' => $value['public_default']];
    }

    /** @param array<string,mixed> $value @param list<string> $expected */
    private static function assertExactKeys(array $value, array $expected, string $label): void
    {
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($keys !== $expected) {
            throw new RuntimeException('Invalid ' . $label . ' fields.');
        }
    }
}
