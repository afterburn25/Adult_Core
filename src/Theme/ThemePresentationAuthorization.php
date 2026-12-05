<?php

declare(strict_types=1);

namespace AdultCore\Theme;

/** Opaque in-process authorization issued only from a complete verified blueprint projection. */
final class ThemePresentationAuthorization
{
    /** @param array<string,mixed> $page */
    private function __construct(private readonly string $pageId, private readonly array $page) {}

    /** @param array<string,mixed> $verifiedBlueprint */
    public static function issue(array $verifiedBlueprint, string $pageId): ?self
    {
        if (($verifiedBlueprint['schema'] ?? null) !== ThemeBlueprintV2::SCHEMA) return null;
        $page = ThemePackageBlueprint::pagePresentation($verifiedBlueprint, $pageId);
        return $page === null ? null : new self($pageId, $page);
    }

    /** @return null|array<string,mixed> */
    public function page(string $pageId): ?array
    {
        return $pageId === $this->pageId ? $this->page : null;
    }
}
