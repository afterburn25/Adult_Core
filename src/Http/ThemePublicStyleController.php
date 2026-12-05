<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Database\Connection;
use AdultCore\Theme\ThemePublicPresentation;
use Throwable;

/** Core-generated bounded placement CSS for a public theme presentation. */
final class ThemePublicStyleController
{
    public function __construct(private readonly string $root) {}

    public function handle(string $method): void
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD'); self::error(405); return;
        }
        $page = $_GET['page'] ?? null;
        if (!is_string($page) || preg_match('/^[a-z][a-z_]{1,31}$/D', $page) !== 1) {
            self::error(404); return;
        }
        try {
            $presentation = (new ThemePublicPresentation($this->root, Connection::open($this->root)))->resolve($page);
            if ($presentation === null) { self::error(404); return; }
            $css = ThemePublicPresentation::css($presentation);
            header_remove('Pragma');
            header('Content-Type: text/css; charset=UTF-8');
            header('Content-Length: ' . strlen($css));
            header('Cache-Control: no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
            if ($method === 'GET') echo $css;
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
