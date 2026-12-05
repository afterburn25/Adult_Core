<?php

declare(strict_types=1);

namespace AdultCore\Theme;

/** Opaque in-process authorization issued only from a complete verified blueprint projection. */
final class ThemePresentationAuthorization
{
    /** @param array<string,mixed> $page */
    private function __construct(
        private readonly string $themeId,
        private readonly string $generationId,
        private readonly string $pageId,
        private readonly array $page,
    ) {}

    public static function issue(ThemeVerifiedGeneration $generation, string $pageId): ?self
    {
        $verifiedBlueprint = $generation->blueprint();
        if (($verifiedBlueprint['schema'] ?? null) !== ThemeBlueprintV2::SCHEMA) return null;
        $page = ThemePackageBlueprint::pagePresentation($verifiedBlueprint, $pageId);
        return $page === null ? null : new self(
            $generation->themeId(), $generation->generationId(), $pageId, $page,
        );
    }

    /** @return null|array<string,mixed> */
    public function page(string $themeId, string $generationId, string $pageId): ?array
    {
        return $themeId === $this->themeId
            && hash_equals($this->generationId, $generationId)
            && $pageId === $this->pageId ? $this->page : null;
    }
}
