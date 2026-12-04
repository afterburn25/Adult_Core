<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\RolePolicy;
use AdultCore\Capability\HostInspector;
use AdultCore\Database\Connection;
use AdultCore\Theme\ThemeAssets;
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
        if ($method !== 'GET') {
            header('Allow: GET');
            $this->error(405, 'Theme preview is read-only.');
            return;
        }
        $id = $_GET['id'] ?? null;
        if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1) {
            $this->error(422, 'Choose an installed signed theme.');
            return;
        }
        try {
            $installed = json_decode((string) file_get_contents($this->root . '/storage/install-state.json'), true, 8, JSON_THROW_ON_ERROR);
            $edition = $installed['edition'] ?? null;
            if (!in_array($edition, ['lite', 'pro'], true)) {
                throw new \RuntimeException('Unknown installed edition.');
            }
            $capabilities = (new HostInspector($this->root))->inspect($_SERVER['DOCUMENT_ROOT'] ?? null)['capabilities'];
            $assets = new ThemeAssets($this->root);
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
            $title = 'Signed theme preview';
            $body = 'Inspect typography, color, spacing and public-site presentation before activation.';
            $siteName = 'Adult Core';
            $menu = [];
            try {
                $pdo = Connection::open($this->root);
                $siteName = (string) ($pdo->query("SELECT setting_value FROM ac_settings WHERE setting_key='site_name'")->fetchColumn() ?: $siteName);
                $repo = new PageRepository($pdo);
                $home = $repo->published('home');
                if (is_array($home)) {
                    $title = (string) $home['title'];
                    $body = (string) $home['body'];
                }
                $menu = $repo->publishedMenu();
            } catch (Throwable) {
                // The bounded sample contains no customer or package HTML.
            }
            echo Layout::site(
                $title, $body, $menu, $siteName, true, [], true, null, null,
                '/admin/theme-preview.css?id=' . rawurlencode($id), '/admin/packages',
                'PRIVATE SIGNED THEME PREVIEW — NOT ACTIVE',
            );
        } catch (Throwable) {
            $this->error(503, 'Theme preview is unavailable. Check the database and private package store.');
        }
    }

    private function error(int $status, string $message): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $message;
    }
}
