<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Database\Connection;
use AdultCore\Installer\InstallInput;
use AdultCore\Member\MemberSession;
use AdultCore\Pro\PrivateVideoAccess;
use AdultCore\Pro\PrivateVideoDelivery;
use Throwable;

/**
 * Same-origin, member-cookie authenticated Pro HLS playback. No public URLs,
 * signed share links, byte ranges, cross-origin access, or MP4 downloads.
 * Every playlist and transport segment is independently authorized.
 */
final class PrivateVideoController
{
    public function __construct(private readonly string $root) {}

    public function handle(string $path, string $method): void
    {
        header('Cache-Control: private, no-store, max-age=0, must-revalidate');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Referrer-Policy: no-referrer');
        header('Accept-Ranges: none');

        if ($method !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            return;
        }
        // Do not silently deliver an entire segment to a partial-range
        // request, and never disclose a private object's size through 416.
        if (isset($_SERVER['HTTP_RANGE']) || isset($_SERVER['HTTP_IF_RANGE'])) {
            http_response_code(400);
            return;
        }
        if (PrivateVideoAccess::parsePath($path) === null) {
            http_response_code(404);
            return;
        }
        if (!InstallInput::secureRequest($_SERVER)) {
            http_response_code(403);
            return;
        }

        try {
            $https = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
            MemberSession::start($this->root, $https);
            $memberId = MemberSession::id();
            $generation = MemberSession::generation();
            if ($memberId === null || $generation === null) {
                http_response_code(404);
                return;
            }

            $delivery = new PrivateVideoDelivery($this->root, Connection::open($this->root));
            $delivery->deliverHls(
                $path,
                $memberId,
                $generation,
                static function (string $bytes, string $mimeType): void {
                    // The trusted delivery boundary buffers, hashes and
                    // reauthorizes before this callback is invoked.
                    header('Content-Type: ' . $mimeType);
                    header('Content-Length: ' . strlen($bytes));
                    header('Content-Disposition: inline');
                    echo $bytes;
                }
            );
        } catch (Throwable) {
            // Do not expose member IDs, storage keys, SQL errors, moderation
            // decisions, consent/age evidence or provider configuration.
            // The emitter is never called on an authorization/read failure.
            http_response_code(404);
        }
    }
}
