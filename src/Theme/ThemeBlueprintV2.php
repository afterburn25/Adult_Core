<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use RuntimeException;

/**
 * Strict page-composition vocabulary for signed Theme Blueprint v2 packages.
 *
 * Every accepted value is an inert enum or an existing signed slot role. The
 * package cannot provide text, markup, CSS, routes, URLs or executable code.
 */
final class ThemeBlueprintV2
{
    public const SCHEMA = 'adult-core-theme-blueprint-v2';
    public const DECLARATION_SCHEMA = 'theme-blueprint-v2';
    public const MAX_SECTIONS = 7;

    /** @var array<string,list<string>> */
    private const PROFILES = [
        'home' => ['showcase', 'editorial'],
        'galleries' => ['catalog', 'masonry'],
        'videos' => ['streaming', 'cinema'],
        'about' => ['profile', 'editorial'],
        'updates' => ['journal', 'feed'],
        'membership' => ['access', 'comparison'],
        'contact' => ['support', 'direct'],
        'legal_safety' => ['policy', 'safety'],
        'signin' => ['protected'],
        'member_dashboard' => ['protected'],
    ];

    /** @var array<string,list<string>> */
    private const COMPONENT_VARIANTS = [
        'hero' => ['split', 'centered', 'cinematic', 'collage'],
        'owner-content' => ['panel', 'editorial', 'timeline', 'cards'],
        'highlights' => ['grid', 'rail', 'strip'],
        'callout' => ['banner', 'poster', 'ticket'],
        'safety-links' => ['compact', 'stacked'],
        'gallery-collections' => ['luxury-rail', 'crimson-masonry', 'neon-grid', 'polaroid-grid', 'zine-wall', 'cinema-reel'],
        'video-feature' => ['invitation-screen', 'red-screen', 'neon-stage', 'diary-screen', 'zine-feature', 'private-screening'],
        'video-collections' => ['gilded-row', 'cinema-grid', 'glow-grid', 'soft-grid', 'torn-grid', 'reel-grid'],
        'biography' => ['editorial-portrait', 'lounge-profile', 'club-profile', 'polaroid-profile', 'zine-profile', 'cinema-profile'],
        'social-links' => ['minimal-links', 'lounge-links', 'neon-links', 'script-links', 'sticker-links', 'credits-links'],
        'update-journal' => ['editorial-journal', 'crimson-feed', 'neon-feed', 'diary-pages', 'zine-feed', 'screening-log'],
        'membership-comparison' => ['gilded-plans', 'spotlight-plans', 'neon-plans', 'ribbon-plans', 'poster-plans', 'ticket-plans'],
        'support-contact' => ['concierge', 'lounge-support', 'neon-support', 'personal-note', 'zine-contact', 'box-office'],
    ];

    /** @var array<string,list<string>> */
    private const COMPONENT_TOKENS = [
        'hero' => ['page_eyebrow', 'page_title', 'page_body', 'site_name', 'theme_name'],
        'owner-content' => ['content_heading', 'page_body'],
        'highlights' => ['content_heading', 'published_highlights'],
        'callout' => ['content_heading', 'safety_summary', 'site_name'],
        'safety-links' => ['safety_summary'],
        'gallery-collections' => ['content_heading', 'published_catalog'],
        'video-feature' => ['content_heading', 'published_catalog'],
        'video-collections' => ['content_heading', 'published_catalog'],
        'biography' => ['content_heading', 'page_body', 'site_name'],
        'social-links' => ['content_heading', 'published_social_links'],
        'update-journal' => ['content_heading', 'published_updates'],
        'membership-comparison' => ['content_heading', 'published_membership'],
        'support-contact' => ['content_heading', 'page_body', 'safety_summary', 'site_name'],
    ];

    /** @var array<string,list<string>> */
    private const PAGE_COMPONENTS = [
        'home' => [
            'hero', 'owner-content', 'highlights', 'gallery-collections',
            'video-feature', 'video-collections', 'biography', 'update-journal',
            'membership-comparison', 'callout',
        ],
        'galleries' => ['hero', 'owner-content', 'highlights', 'gallery-collections', 'callout'],
        'videos' => ['hero', 'owner-content', 'highlights', 'video-feature', 'video-collections', 'callout'],
        'about' => ['hero', 'owner-content', 'biography', 'social-links', 'callout'],
        'updates' => ['hero', 'owner-content', 'highlights', 'update-journal', 'callout'],
        'membership' => ['hero', 'owner-content', 'membership-comparison', 'callout'],
        'contact' => ['hero', 'owner-content', 'support-contact', 'social-links', 'callout', 'safety-links'],
        'legal_safety' => ['hero', 'owner-content', 'safety-links'],
        'signin' => [],
        'member_dashboard' => [],
    ];

    /** @var array<string,list<string>> */
    private const COMPONENT_ACTIONS = [
        'hero' => ['join', 'signin', 'galleries', 'videos', 'about', 'updates', 'contact'],
        'owner-content' => [],
        'highlights' => [],
        'callout' => ['join', 'signin', 'report', 'support', 'contact'],
        'safety-links' => ['report', 'privacy', 'terms', 'support'],
        'gallery-collections' => ['galleries', 'signin', 'join'],
        'video-feature' => ['videos', 'signin', 'join'],
        'video-collections' => ['videos', 'signin', 'join'],
        'biography' => ['about', 'join', 'signin'],
        'social-links' => ['about', 'updates', 'contact', 'support'],
        'update-journal' => ['updates', 'signin', 'join'],
        'membership-comparison' => ['join', 'signin'],
        'support-contact' => ['report', 'support', 'signin'],
    ];

    /**
     * @param mixed $value
     * @param array<string,mixed> $manifest
     * @param list<string> $slotIds
     */
    public static function validatePages(mixed $value, array $manifest, array $slotIds): void
    {
        if (!is_array($value) || !array_is_list($value)
            || count($value) !== count(ThemePackageBlueprint::REQUIRED_PAGES)) {
            throw new RuntimeException('Signed Theme Blueprint v2 must contain the exact required pages.');
        }
        $seen = [];
        $usedSlots = [];
        foreach ($value as $page) {
            if (!is_array($page) || array_is_list($page)) {
                throw new RuntimeException('Invalid signed Theme Blueprint v2 page.');
            }
            self::assertExactKeys($page, ['id', 'layout', 'profile', 'sections', 'slots'], 'Theme Blueprint v2 page');
            $id = $page['id'] ?? null;
            $layout = $page['layout'] ?? null;
            if (!is_string($id) || !isset(ThemePackageBlueprint::REQUIRED_PAGES[$id])
                || isset($seen[$id]) || !is_string($layout)) {
                throw new RuntimeException('Unknown or duplicate signed Theme Blueprint v2 page.');
            }
            self::validateLayout($id, $layout, $manifest);
            $pageSlots = self::pageSlots($page['slots'] ?? null, $slotIds);
            foreach ($pageSlots as $slot) $usedSlots[$slot] = true;
            self::validateComposition($id, $page['profile'] ?? null, $page['sections'] ?? null, $pageSlots, $slotIds);
            $seen[$id] = true;
        }
        $pageIds = array_keys($seen);
        $requiredPages = array_keys(ThemePackageBlueprint::REQUIRED_PAGES);
        sort($pageIds, SORT_STRING);
        sort($requiredPages, SORT_STRING);
        $used = array_keys($usedSlots);
        sort($used, SORT_STRING);
        sort($slotIds, SORT_STRING);
        if ($pageIds !== $requiredPages || $used !== $slotIds) {
            throw new RuntimeException('Theme Blueprint v2 pages or slot assignments are incomplete.');
        }
    }

    /**
     * Canonical page data for the core renderer. Invalid or caller-forged data
     * fails closed instead of becoming markup, CSS or a route.
     *
     * @param mixed $value
     * @return null|array{profile:string,sections:list<array<string,mixed>>,slots:list<string>,declared_slots:list<string>}
     */
    public static function presentation(string $pageId, mixed $value): ?array
    {
        if (!is_array($value) || array_is_list($value)) return null;
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        if ($keys === ['profile', 'sections', 'slots']) {
            $declaredSlots = array_keys(ThemePackageBlueprint::REQUIRED_SLOTS);
        } elseif ($keys === ['declared_slots', 'profile', 'sections', 'slots']) {
            $declaredSlots = self::declaredSlots($value['declared_slots'] ?? null);
            if ($declaredSlots === null) return null;
        } else return null;
        try {
            $pageSlots = self::pageSlots(
                $value['slots'] ?? null,
                $declaredSlots,
            );
            self::validateComposition(
                $pageId,
                $value['profile'] ?? null,
                $value['sections'] ?? null,
                $pageSlots,
                $declaredSlots,
            );
        } catch (RuntimeException) {
            return null;
        }
        return ['profile'=>$value['profile'],'sections'=>$value['sections'],'slots'=>$pageSlots,
            'declared_slots'=>$declaredSlots];
    }

    /** @param array<string,mixed> $blueprint
     * @return null|array{profile:string,sections:list<array<string,mixed>>,slots:list<string>,declared_slots:list<string>}
     */
    public static function pagePresentation(array $blueprint, string $pageId): ?array
    {
        if (($blueprint['schema'] ?? null) !== self::SCHEMA) return null;
        foreach (($blueprint['pages'] ?? []) as $page) {
            if (is_array($page) && ($page['id'] ?? null) === $pageId) {
                return self::presentation($pageId, [
                    'profile' => $page['profile'] ?? null,
                    'sections' => $page['sections'] ?? null,
                    'slots' => $page['slots'] ?? null,
                    'declared_slots' => array_values(array_filter(array_map(
                        static fn(mixed $slot): mixed => is_array($slot) ? ($slot['role'] ?? null) : null,
                        is_array($blueprint['slots'] ?? null) ? $blueprint['slots'] : [],
                    ), 'is_string')),
                ]);
            }
        }
        return null;
    }

    /** @param array<string,mixed> $manifest */
    private static function validateLayout(string $id, string $layout, array $manifest): void
    {
        if ($id === 'home') {
            if (!in_array($layout, [
                'editorial-split', 'neon-stage', 'cinema-panel',
                'playful-grid', 'gallery-grid', 'asymmetric-console',
            ], true) || $layout !== ($manifest['theme_catalog']['desktop_layout'] ?? null)) {
                throw new RuntimeException('Theme Blueprint v2 home layout must match signed catalog metadata.');
            }
            return;
        }
        if ($layout !== ThemePackageBlueprint::REQUIRED_PAGES[$id]) {
            throw new RuntimeException('Invalid signed Theme Blueprint v2 page layout.');
        }
    }

    /** @param mixed $value @param list<string> $slotIds @return list<string> */
    private static function pageSlots(mixed $value, array $slotIds): array
    {
        if (!is_array($value) || !array_is_list($value)
            || count($value) > count(ThemePackageBlueprint::slotDefinitions(self::SCHEMA))
            || count(array_unique($value, SORT_REGULAR)) !== count($value)) {
            throw new RuntimeException('Invalid signed Theme Blueprint v2 page slots.');
        }
        foreach ($value as $slot) {
            if (!is_string($slot) || !in_array($slot, $slotIds, true)) {
                throw new RuntimeException('Theme Blueprint v2 page references an unknown slot.');
            }
        }
        return $value;
    }

    /** @param mixed $sections @param null|list<string> $pageSlots @param null|list<string> $declaredSlots */
    private static function validateComposition(
        string $pageId,
        mixed $profile,
        mixed $sections,
        ?array $pageSlots,
        ?array $declaredSlots = null,
    ): void
    {
        if (!isset(self::PROFILES[$pageId]) || !in_array($profile, self::PROFILES[$pageId], true)
            || !is_array($sections) || !array_is_list($sections)) {
            throw new RuntimeException('Invalid signed Theme Blueprint v2 page profile.');
        }
        $protected = in_array($pageId, ['signin', 'member_dashboard'], true);
        if ($protected) {
            if ($profile !== 'protected' || $sections !== []) {
                throw new RuntimeException('Credential and member Theme Blueprint v2 pages cannot define publisher components.');
            }
            return;
        }
        if (count($sections) < 2 || count($sections) > self::MAX_SECTIONS) {
            throw new RuntimeException('Theme Blueprint v2 page section count is invalid.');
        }
        $ids = [];
        $components = [];
        foreach ($sections as $index => $section) {
            if (!is_array($section) || array_is_list($section)) {
                throw new RuntimeException('Invalid signed Theme Blueprint v2 section.');
            }
            self::assertExactKeys($section,
                ['actions', 'asset_key', 'component', 'id', 'text_tokens', 'variant'],
                'Theme Blueprint v2 section');
            $id = $section['id'] ?? null;
            $component = $section['component'] ?? null;
            if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{1,31}$/D', $id) !== 1
                || isset($ids[$id]) || !is_string($component)
                || !in_array($component, self::PAGE_COMPONENTS[$pageId], true)
                || isset($components[$component])) {
                throw new RuntimeException('Unknown, duplicate or disallowed Theme Blueprint v2 component.');
            }
            if ($index === 0 && $component !== 'hero') {
                throw new RuntimeException('Theme Blueprint v2 public pages must begin with the core hero component.');
            }
            $variant = $section['variant'] ?? null;
            if (!is_string($variant) || !in_array($variant, self::COMPONENT_VARIANTS[$component] ?? [], true)) {
                throw new RuntimeException('Invalid Theme Blueprint v2 component variant.');
            }
            self::validateAssetKey($section['asset_key'] ?? null, $pageSlots, $declaredSlots);
            self::validateTokens($component, $section['text_tokens'] ?? null);
            self::validateActions($component, $section['actions'] ?? null);
            $ids[$id] = true;
            $components[$component] = true;
        }
        $contentAnchors = match ($pageId) {
            'galleries' => ['owner-content', 'gallery-collections'],
            'videos' => ['owner-content', 'video-feature', 'video-collections'],
            'about' => ['owner-content', 'biography'],
            'updates' => ['owner-content', 'update-journal'],
            'membership' => ['owner-content', 'membership-comparison'],
            'contact' => ['owner-content', 'support-contact'],
            'home' => [
                'owner-content', 'highlights', 'gallery-collections',
                'video-feature', 'video-collections', 'biography',
                'update-journal', 'membership-comparison',
            ],
            default => ['owner-content'],
        };
        $hasContentAnchor = false;
        foreach ($contentAnchors as $contentAnchor) {
            if (isset($components[$contentAnchor])) {
                $hasContentAnchor = true;
                break;
            }
        }
        if (!isset($components['hero']) || !$hasContentAnchor
            || ($pageId === 'legal_safety' && !isset($components['safety-links']))) {
            throw new RuntimeException('Theme Blueprint v2 page omits a required core component.');
        }
    }

    /** @param null|list<string> $pageSlots @param null|list<string> $declaredSlots */
    private static function validateAssetKey(mixed $value, ?array $pageSlots, ?array $declaredSlots): void
    {
        if ($value === null) return;
        if (!is_string($value) || ThemePackageBlueprint::slotDefinition($value) === null
            || ($declaredSlots !== null && !in_array($value, $declaredSlots, true))
            || ($pageSlots !== null && !in_array($value, $pageSlots, true))) {
            throw new RuntimeException('Theme Blueprint v2 section asset key is not an allowed signed slot role.');
        }
    }

    /** @return null|list<string> */
    private static function declaredSlots(mixed $value): ?array
    {
        $definitions = ThemePackageBlueprint::slotDefinitions(self::SCHEMA);
        if (!is_array($value) || !array_is_list($value)
            || count($value) < count(ThemePackageBlueprint::REQUIRED_SLOTS)
            || count($value) > count($definitions)
            || count(array_unique($value, SORT_REGULAR)) !== count($value)) return null;
        foreach ($value as $role) if (!is_string($role) || !isset($definitions[$role])) return null;
        if (array_diff(array_keys(ThemePackageBlueprint::REQUIRED_SLOTS), $value) !== []) return null;
        return $value;
    }

    private static function validateTokens(string $component, mixed $value): void
    {
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > 5
            || count(array_unique($value, SORT_REGULAR)) !== count($value)) {
            throw new RuntimeException('Invalid Theme Blueprint v2 text tokens.');
        }
        foreach ($value as $token) {
            if (!is_string($token) || !in_array($token, self::COMPONENT_TOKENS[$component] ?? [], true)) {
                throw new RuntimeException('Theme Blueprint v2 text token is not allowed for its component.');
            }
        }
        $required = match ($component) {
            'hero' => ['page_eyebrow', 'page_title'],
            'owner-content' => ['content_heading', 'page_body'],
            'highlights' => ['published_highlights'],
            'safety-links' => ['safety_summary'],
            'gallery-collections', 'video-feature', 'video-collections' => ['published_catalog'],
            'biography', 'support-contact' => ['page_body'],
            'social-links' => ['published_social_links'],
            'update-journal' => ['published_updates'],
            'membership-comparison' => ['published_membership'],
            default => [],
        };
        if (array_diff($required, $value) !== []) {
            throw new RuntimeException('Theme Blueprint v2 component omits a required server text token.');
        }
    }

    private static function validateActions(string $component, mixed $value): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 3
            || count(array_unique($value, SORT_REGULAR)) !== count($value)) {
            throw new RuntimeException('Invalid Theme Blueprint v2 actions.');
        }
        foreach ($value as $action) {
            if (!is_string($action) || !in_array($action, self::COMPONENT_ACTIONS[$component] ?? [], true)) {
                throw new RuntimeException('Theme Blueprint v2 action is not a core-owned route ID.');
            }
        }
    }

    /** @param array<string,mixed> $value @param list<string> $expected */
    private static function assertExactKeys(array $value, array $expected, string $label): void
    {
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($keys !== $expected) throw new RuntimeException('Invalid ' . $label . ' fields.');
    }
}
