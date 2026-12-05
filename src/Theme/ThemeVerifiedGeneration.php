<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use AdultCore\Package\PackageStore;

/**
 * Opaque capability created only after fresh installed-generation verification.
 * Ordinary blueprint arrays cannot create or substitute this identity.
 */
final class ThemeVerifiedGeneration
{
    /** @param array<string,mixed> $blueprint */
    private function __construct(
        private readonly string $themeId,
        private readonly string $generationId,
        private readonly array $blueprint,
    ) {}

    /** @param list<string> $capabilities */
    public static function active(string $root, string $edition, array $capabilities): ?self
    {
        $registryPath = $root . '/storage/packages/registry.json';
        if (!is_file($registryPath) || is_link($registryPath)) return null;
        $registry = json_decode((string)file_get_contents($registryPath), true, 12);
        $id = is_array($registry) ? ($registry['selected_theme'] ?? null) : null;
        if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1) return null;
        $package = (new PackageStore($root))->runnableThemeGeneration($id, $edition, $capabilities);
        return self::fromPackage($id, $package);
    }

    /** @param list<string> $capabilities */
    public static function preview(string $root, string $themeId, string $edition, array $capabilities): ?self
    {
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $themeId) !== 1) return null;
        $package = (new PackageStore($root))->previewableThemeGeneration($themeId, $edition, $capabilities);
        return self::fromPackage($themeId, $package);
    }

    public function themeId(): string { return $this->themeId; }
    public function generationId(): string { return $this->generationId; }

    /** @return array<string,mixed> */
    public function blueprint(): array { return $this->blueprint; }

    /** @param null|array<string,mixed> $package */
    private static function fromPackage(string $themeId, ?array $package): ?self
    {
        if ($package === null
            || !is_array($package['blueprint'] ?? null)
            || !is_string($package['generation_id'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $package['generation_id']) !== 1
            || ($package['manifest']['id'] ?? null) !== $themeId) return null;
        return new self($themeId, $package['generation_id'], $package['blueprint']);
    }
}
