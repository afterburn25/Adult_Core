<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Database\Connection;
use AdultCore\Design\DesignImages;
use AdultCore\Theme\ThemePublicPresentation;
use Throwable;

/** Exact-role public delivery for published, public-safe local theme images. */
final class ThemePublicAssetController
{
    public function __construct(private readonly string $root) {}

    public function handle(string $path, string $method): void
    {
        if (preg_match('#^/theme-public-asset/([a-z][a-z0-9_]{1,63})/([1-9][0-9]{0,18})$#D', $path, $match) !== 1) {
            self::error(404); return;
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD'); self::error(405); return;
        }
        try {
            $pdo = Connection::open($this->root);
            $asset = (new ThemePublicPresentation($this->root, $pdo))
                ->authorizedDesignAsset($match[1], (int)$match[2]);
            if ($asset === null) { self::error(404); return; }
            header_remove('Pragma');
            header('Cross-Origin-Resource-Policy: same-origin');
            (new DesignImages($this->root, $pdo))->serve($asset, $method === 'HEAD');
        } catch (Throwable) {
            self::error(503);
        }
    }

    private static function error(int $status): void
    {
        http_response_code($status);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
}
