<?php

declare(strict_types=1);

namespace AdultCore\Theme;

/**
 * Core-owned public component vocabulary for signed Professional Themes.
 *
 * Publishers select only a signed theme ID and strict blueprint layout. They
 * cannot provide markup, labels, routes, CSS, prices or executable templates.
 */
final class ThemePublicComposition
{
    /** @var array<string,array<string,string>> */
    private const THEMES = [
        'midnight-luxury' => [
            'name' => 'Midnight Temptation', 'family' => 'midnight',
            'navigation' => 'invitation', 'hero' => 'editorial', 'cards' => 'gilded',
            'membership' => 'velvet', 'footer' => 'salon', 'responsive' => 'editorial-stack',
        ],
        'red-velvet' => [
            'name' => 'Red Room', 'family' => 'red-room',
            'navigation' => 'crimson-bar', 'hero' => 'lounge', 'cards' => 'cinema',
            'membership' => 'spotlight', 'footer' => 'curtain', 'responsive' => 'lounge-stack',
        ],
        'neon-nights' => [
            'name' => 'Neon After Hours', 'family' => 'neon',
            'navigation' => 'neon-pills', 'hero' => 'club-stage', 'cards' => 'glow-grid',
            'membership' => 'console', 'footer' => 'ticker', 'responsive' => 'stage-stack',
        ],
        'pink-obsession' => [
            'name' => 'Private Obsession', 'family' => 'obsession',
            'navigation' => 'script-line', 'hero' => 'diary', 'cards' => 'polaroid',
            'membership' => 'ribbon', 'footer' => 'signature', 'responsive' => 'airy-stack',
        ],
        'monochrome' => [
            'name' => 'Beautiful Chaos', 'family' => 'chaos',
            'navigation' => 'torn-strip', 'hero' => 'collage', 'cards' => 'zine',
            'membership' => 'poster', 'footer' => 'sticker', 'responsive' => 'zine-stack',
        ],
        'cyber-afterdark' => [
            'name' => 'Velvet Cinema', 'family' => 'cinema',
            'navigation' => 'marquee', 'hero' => 'screening', 'cards' => 'reel',
            'membership' => 'ticket', 'footer' => 'credits', 'responsive' => 'cinema-stack',
        ],
    ];

    /** @var array<string,array<string,mixed>> */
    private const PAGES = [
        'home' => [
            'kind' => 'home', 'eyebrow' => 'Official creator site',
            'content_heading' => 'Published highlights', 'rail_label' => 'Private by design',
            'rail_text' => 'Explore the information this site owner has chosen to publish.',
            'actions' => ['join', 'signin'], 'body_in_hero' => true,
        ],
        'galleries' => [
            'kind' => 'galleries', 'eyebrow' => 'Published collections',
            'content_heading' => 'Gallery overview', 'rail_label' => 'Published access',
            'rail_text' => 'Only collections explicitly published to this site appear here.',
            'actions' => ['signin', 'join'], 'body_in_hero' => false,
        ],
        'videos' => [
            'kind' => 'videos', 'eyebrow' => 'Published video information',
            'content_heading' => 'Video overview', 'rail_label' => 'Protected viewing',
            'rail_text' => 'Playback remains behind protected account access whenever required.',
            'actions' => ['signin', 'join'], 'body_in_hero' => false,
        ],
        'about' => [
            'kind' => 'about', 'eyebrow' => 'Creator profile',
            'content_heading' => 'About this creator', 'rail_label' => 'Personal introduction',
            'rail_text' => 'Read the profile this creator has chosen to publish.',
            'actions' => ['signin', 'join'], 'body_in_hero' => false,
        ],
        'updates' => [
            'kind' => 'updates', 'eyebrow' => 'Published updates',
            'content_heading' => 'Latest public update', 'rail_label' => 'Public timeline',
            'rail_text' => 'Follow the updates this site owner has made public.',
            'actions' => ['signin', 'join'], 'body_in_hero' => false,
        ],
        'membership' => [
            'kind' => 'membership', 'eyebrow' => 'Membership access',
            'content_heading' => 'Membership information', 'rail_label' => 'Clear information',
            'rail_text' => 'Review the membership details published by this site before continuing.',
            'actions' => ['join', 'signin'], 'body_in_hero' => false,
        ],
        'contact' => [
            'kind' => 'contact', 'eyebrow' => 'Contact and support',
            'content_heading' => 'Published contact information', 'rail_label' => 'Support routes',
            'rail_text' => 'Contact the site or use the protected workflow to report content.',
            'actions' => ['report', 'signin'], 'body_in_hero' => false,
        ],
        'legal_safety' => [
            'kind' => 'legal', 'eyebrow' => 'Safety and legal',
            'content_heading' => 'Published policy information', 'rail_label' => '18+ and informed',
            'rail_text' => 'Review privacy, terms, support and reporting information for this site.',
            'actions' => ['report', 'signin'], 'body_in_hero' => false,
        ],
    ];

    /**
     * @param null|array<string,mixed> $blueprintPage
     * @return null|array{theme:array<string,string>,page:array<string,mixed>,blueprint_id:string,schema:string,profile:?string,sections:list<array<string,mixed>>}
     */
    public static function resolve(string $themeId, string $pageId, string $layout, ?array $blueprintPage = null): ?array
    {
        if (!isset(self::PAGES[$pageId])
            || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $themeId) !== 1
            || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $layout) !== 1) {
            return null;
        }
        $theme = self::THEMES[$themeId] ?? [
            'name' => 'Professional Theme', 'family' => 'foundation',
            'navigation' => 'foundation', 'hero' => 'foundation', 'cards' => 'foundation',
            'membership' => 'foundation', 'footer' => 'foundation', 'responsive' => 'foundation-stack',
        ];
        $v2 = null;
        if ($blueprintPage !== null) {
            $v2 = ThemeBlueprintV2::presentation($pageId, $blueprintPage);
            if ($v2 === null) return null;
        }
        return [
            'theme' => $theme,
            'page' => self::PAGES[$pageId],
            'blueprint_id' => ($themeId . '-' . $pageId . '-' . ($v2 === null ? 'v1' : 'v2')),
            'schema' => $v2 === null ? 'v1' : 'v2',
            'profile' => $v2['profile'] ?? null,
            'sections' => $v2['sections'] ?? [],
        ];
    }

    /** @return list<string> */
    public static function stableThemeIds(): array
    {
        return array_keys(self::THEMES);
    }

    /** @return null|array{theme_id:string,theme:array<string,string>} */
    public static function credentialIdentity(string $themeId): ?array
    {
        if (!isset(self::THEMES[$themeId])) return null;
        return ['theme_id' => $themeId, 'theme' => self::THEMES[$themeId]];
    }
}
