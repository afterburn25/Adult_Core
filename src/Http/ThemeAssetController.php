<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Capability\HostInspector;
use AdultCore\Theme\ThemeAssets;
use RuntimeException;
use Throwable;

/** Fixed logical-key HTTP boundary for verified signed theme artwork. */
final class ThemeAssetController
{
    public function __construct(private readonly string $root) {}

    public function handle(string $path, string $method): void
    {
        if (preg_match('#^/theme-asset/([a-z][a-z0-9_-]{1,95})$#D', $path, $matches) !== 1) {
            self::error(404); return;
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD'); self::error(405); return;
        }
        try {
            [$edition, $capabilities] = $this->runtime();
            $asset = (new ThemeAssets($this->root))->asset($matches[1], $edition, $capabilities);
            if ($asset === null) { self::error(404); return; }
            self::serve($asset, $method, false);
        } catch (Throwable) {
            self::error(503);
        }
    }

    /** @return array{0:string,1:list<string>} */
    private function runtime(): array
    {
        $installed = json_decode((string)file_get_contents($this->root . '/storage/install-state.json'), true, 8, JSON_THROW_ON_ERROR);
        $edition = $installed['edition'] ?? null;
        if (!in_array($edition, ['lite', 'pro'], true)) throw new RuntimeException('Unknown installed edition.');
        $capabilities = (new HostInspector($this->root))->inspect($_SERVER['DOCUMENT_ROOT'] ?? null)['capabilities'];
        return [$edition, $capabilities];
    }

    /**
     * @param array{bytes:string,mime:string,width:int,height:int,sha256:string} $asset
     */
    public static function serve(array $asset, string $method, bool $private): void
    {
        header_remove('Pragma');
        header('Content-Type: ' . $asset['mime']);
        header('Content-Length: ' . strlen($asset['bytes']));
        header('ETag: "' . $asset['sha256'] . '"');
        header('Cache-Control: ' . ($private
            ? 'private, no-store, max-age=0'
            : 'public, max-age=300, must-revalidate'));
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');
        if ($method === 'GET') echo $asset['bytes'];
    }

    private static function error(int $status): void
    {
        http_response_code($status);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
}
