<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use AdultCore\Package\PackageStore;
use RuntimeException;

/** Resolves only freshly verified signed CSS/artwork, never executable template code. */
final class ThemeAssets
{
    public function __construct(private readonly string $root) {}

    /** @param list<string> $capabilities */
    public function css(string $edition, array $capabilities): ?string
    {
        $registryPath = $this->root . '/storage/packages/registry.json';
        if (!is_file($registryPath) || is_link($registryPath)) {
            return null;
        }
        $registry = json_decode((string) file_get_contents($registryPath), true, 12);
        if (!is_array($registry)) {
            return null;
        }
        $id = $registry['selected_theme'] ?? null;
        if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1
            || !($registry['themes'][$id]['enabled'] ?? false)) {
            return null;
        }
        if (!(new PackageStore($this->root))->isRunnable('theme', $id, $edition, $capabilities)) {
            return null;
        }
        return $this->readCss($id);
    }

    /** @param list<string> $capabilities */
    public function previewCss(string $id, string $edition, array $capabilities): ?string
    {
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1
            || !(new PackageStore($this->root))->isPreviewableTheme($id, $edition, $capabilities)) {
            return null;
        }
        return $this->readCss($id);
    }

    /** @param list<string> $capabilities
     * @return null|array{bytes:string,mime:string,width:int,height:int,sha256:string}
     */
    public function asset(string $key, string $edition, array $capabilities): ?array
    {
        $package = $this->activeGeneration($edition, $capabilities);
        return $package === null ? null : $this->readAsset($package, $key, false);
    }

    /**
     * Return only the currently selected, enabled and freshly verified signed
     * theme generation. Consumers still resolve artwork through the bounded
     * blueprint catalog; this method never grants a caller-supplied path.
     *
     * @param list<string> $capabilities
     * @return null|array{id:string,manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>}
     */
    public function activeGeneration(string $edition, array $capabilities): ?array
    {
        $registryPath = $this->root . '/storage/packages/registry.json';
        if (!is_file($registryPath) || is_link($registryPath)) return null;
        $registry = json_decode((string)file_get_contents($registryPath), true, 12);
        $id = is_array($registry) ? ($registry['selected_theme'] ?? null) : null;
        if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1) return null;
        $package = (new PackageStore($this->root))->runnableThemeGeneration($id, $edition, $capabilities);
        return $package === null ? null : ['id' => $id] + $package;
    }

    /** @param list<string> $capabilities
     * @return null|array{bytes:string,mime:string,width:int,height:int,sha256:string}
     */
    public function previewAsset(string $id, string $key, string $edition, array $capabilities): ?array
    {
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1) return null;
        $package = (new PackageStore($this->root))->previewableThemeGeneration($id, $edition, $capabilities);
        return $package === null ? null : $this->readAsset($package, $key, true);
    }

    /** @param list<string> $capabilities
     * @return null|array{bytes:string,mime:string,width:int,height:int,sha256:string}
     */
    public function catalogPreviewAsset(string $id, string $variant, string $edition, array $capabilities): ?array
    {
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1
            || !in_array($variant, ['desktop', 'tablet', 'mobile', 'backgrounds_only'], true)) return null;
        try {
            $package = (new PackageStore($this->root))->previewableThemeGeneration($id, $edition, $capabilities);
            if ($package === null) return null;
            $reference = ThemePackageMetadata::previewReference($package['manifest'], $variant);
            $bytes = $reference === null ? null : ($package['files'][$reference['path']] ?? null);
            if (!is_string($bytes) || !hash_equals($reference['sha256'], hash('sha256', $bytes))) return null;
            return ['bytes' => $bytes] + ThemeImagePolicy::inspect($bytes, 'background', $reference['path']);
        } catch (\Throwable) {
            return null;
        }
    }

    private function readCss(string $id): ?string
    {
        $cssPath = $this->root . '/storage/packages/themes/' . $id . '/payload/assets/theme.css';
        if (!is_file($cssPath) || is_link($cssPath) || filesize($cssPath) > 262144) {
            return null;
        }
        // The caller performs a fresh signature and all-file integrity check.
        return file_get_contents($cssPath) ?: null;
    }

    /** @param array{manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>} $package
     * @return null|array{bytes:string,mime:string,width:int,height:int,sha256:string}
     */
    private function readAsset(array $package, string $key, bool $preview): ?array
    {
        if (preg_match('/^[a-z][a-z0-9_-]{1,95}$/D', $key) !== 1) return null;
        try {
            $entry = ThemePackageBlueprint::assetCatalog($package['blueprint'], $preview)[$key] ?? null;
            if (!is_array($entry)) return null;
            $bytes = $package['files'][$entry['path']] ?? null;
            if (!is_string($bytes)) return null;
            return ['bytes' => $bytes] + ThemeImagePolicy::inspect($bytes, $entry['type'], $entry['path']);
        } catch (\Throwable) {
            return null;
        }
    }
}
