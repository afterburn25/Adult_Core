<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\RolePolicy;
use AdultCore\Capability\HostInspector;
use AdultCore\Database\Connection;
use AdultCore\Theme\ThemeAssets;
use AdultCore\Theme\ProfessionalThemeCatalog;
use AdultCore\UI\Layout;
use AdultCore\Website\PageRepository;
use Throwable;

/** Manager-only, read-only preview of installed publisher-signed CSS themes. */
final class ThemePreviewController
{
    public function __construct(private readonly string $root) {}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $path, string $method, array $admin): void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if (!RolePolicy::allows($admin['role'], 'modules.manage')) {
            $this->error(403, 'Theme preview requires package-management permission.');
            return;
        }
        $assetRoute = preg_match('#^/admin/theme-preview-asset/([a-z][a-z0-9_-]{1,95})$#D', $path, $assetMatch) === 1;
        $catalogAssetRoute = preg_match('#^/admin/theme-preview-image/(desktop|tablet|mobile|backgrounds-only)$#D', $path, $catalogAssetMatch) === 1;
        $binaryRoute = $assetRoute || $catalogAssetRoute;
        if (($binaryRoute && !in_array($method, ['GET', 'HEAD'], true)) || (!$binaryRoute && $method !== 'GET')) {
            header('Allow: ' . ($binaryRoute ? 'GET, HEAD' : 'GET'));
            $this->error(405, 'Theme preview is read-only.');
            return;
        }
        $id = $_GET['id'] ?? null;
        if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1) {
            $this->error(422, 'Choose an installed signed theme.');
            return;
        }
        try {
            if (in_array($path, ['/admin/theme-catalog-preview', '/admin/theme-catalog-preview.css'], true)) {
                $theme = ProfessionalThemeCatalog::find($id);
                $css = ProfessionalThemeCatalog::previewCss($this->root, $id);
                if ($theme === null || $css === null) {
                    $this->error(404, 'The bundled theme direction is unavailable.');
                    return;
                }
                if ($path === '/admin/theme-catalog-preview.css') {
                    header('Content-Type: text/css; charset=utf-8');
                    header('X-Content-Type-Options: nosniff');
                    echo $css;
                    return;
                }
                $sample = $this->sampleSite();
                echo Layout::site(
                    (string)$theme['name'], (string)$theme['description'], $sample['menu'], $sample['site_name'],
                    true, [], true, null, null,
                    '/admin/theme-catalog-preview.css?id=' . rawurlencode($id), '/admin/packages#professional-themes',
                    'BUNDLED CATALOG PREVIEW — NOT INSTALLED OR ACTIVE',
                );
                return;
            }
            $installed = json_decode((string) file_get_contents($this->root . '/storage/install-state.json'), true, 8, JSON_THROW_ON_ERROR);
            $edition = $installed['edition'] ?? null;
            if (!in_array($edition, ['lite', 'pro'], true)) {
                throw new \RuntimeException('Unknown installed edition.');
            }
            $capabilities = (new HostInspector($this->root))->inspect($_SERVER['DOCUMENT_ROOT'] ?? null)['capabilities'];
            $assets = new ThemeAssets($this->root);
            if ($catalogAssetRoute) {
                $variant = str_replace('-', '_', $catalogAssetMatch[1]);
                $asset = $assets->catalogPreviewAsset($id, $variant, $edition, $capabilities);
                if ($asset === null) {
                    $this->error(404, 'The signed theme preview image is unavailable or failed integrity verification.');
                    return;
                }
                ThemeAssetController::serve($asset, $method, true);
                return;
            }
            if ($assetRoute) {
                $asset = $assets->previewAsset($id, $assetMatch[1], $edition, $capabilities);
                if ($asset === null) {
                    $this->error(404, 'The signed theme artwork is unavailable or failed integrity verification.');
                    return;
                }
                ThemeAssetController::serve($asset, $method, true);
                return;
            }
            $css = $assets->previewCss($id, $edition, $capabilities);
            if ($css === null) {
                $this->error(404, 'The signed theme is unavailable, incompatible or failed integrity verification.');
                return;
            }
            if ($path === '/admin/theme-preview.css') {
                header('Content-Type: text/css; charset=utf-8');
                header('X-Content-Type-Options: nosniff');
                echo $css;
                return;
            }
            if ($path !== '/admin/theme-preview') {
                $this->error(404, 'Theme preview route not found.');
                return;
            }
            // Page-builder tables are additive and may not exist yet on an
            // otherwise valid upgraded installation. Preview must remain
            // usable before that optional migration, without weakening the
            // signed-package gate above.
            $sample = $this->sampleSite();
            echo Layout::site(
                $sample['title'], $sample['body'], $sample['menu'], $sample['site_name'], true, [], true, null, null,
                '/admin/theme-preview.css?id=' . rawurlencode($id), '/admin/packages',
                'PRIVATE SIGNED THEME PREVIEW — NOT ACTIVE',
            );
        } catch (Throwable) {
            $this->error(503, 'Theme preview is unavailable. Check the database and private package store.');
        }
    }

    /** @return array{title:string,body:string,site_name:string,menu:list<array<string,mixed>>} */
    private function sampleSite(): array
    {
        $sample = [
            'title' => 'A private membership experience, beautifully yours',
            'body' => 'Preview responsive typography, color, spacing and presentation before choosing a signed package.',
            'site_name' => 'Adult Core', 'menu' => [],
        ];
        try {
            $pdo = Connection::open($this->root);
            $sample['site_name'] = (string) ($pdo->query("SELECT setting_value FROM ac_settings WHERE setting_key='site_name'")->fetchColumn() ?: $sample['site_name']);
            $repo = new PageRepository($pdo);
            $home = $repo->published('home');
            if (is_array($home)) {
                $sample['title'] = (string) $home['title'];
                $sample['body'] = (string) $home['body'];
            }
            $sample['menu'] = $repo->publishedMenu();
        } catch (Throwable) {
            // The bounded fallback contains no customer or package HTML.
        }
        return $sample;
    }

    private function error(int $status, string $message): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $message;
    }
}
