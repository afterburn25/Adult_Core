<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Database\Connection;
use AdultCore\Installer\InstallInput;
use AdultCore\Member\MemberSession;
use AdultCore\Member\MemberAccounts;
use AdultCore\Member\PasswordRecovery;
use AdultCore\Membership\Entitlements;
use AdultCore\Media\PrivateMedia;
use AdultCore\Moderation\MediaScanRegistry;
use Throwable;

/** Guarded binary delivery: user + age + entitlement + moderation + consent + private path. */
final class PrivateMediaController
{
    public function __construct(private readonly string $root) {}

    public function handle(string $path, string $method): void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        if ($method !== 'GET') { header('Allow: GET'); http_response_code(405); return; }
        if (preg_match('#^/media/([1-9][0-9]{0,17})$#D', $path, $m) !== 1) { http_response_code(404);return; }
        $https=in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')),['on','1'],true);
        // Public requests proxied from loopback still require verified TLS.
        if (!InstallInput::secureRequest($_SERVER)) {http_response_code(403);return;}
        try {
            MemberSession::start($this->root,$https);
            $id=MemberSession::id();
            if ($id===null) {http_response_code(403);return;}
            $pdo=Connection::open($this->root);
            $accounts=new MemberAccounts($pdo);
            $member=$accounts->byId($id);
            // A password change revokes all existing member sessions, including media URLs.
            if ($member===null || $member['status']!=='active'
                || MemberSession::generation() !== (new PasswordRecovery($pdo))->generation($id)) {
                MemberSession::revoke();
                http_response_code(403); return;
            }
            $mediaId=(int)$m[1];
            $q=$pdo->prepare('SELECT id,content_id,private_storage_key,mime_type,review_status,
                (SELECT s.decision FROM ac_media_scan_receipts s WHERE s.media_id=ac_media.id
                    ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_decision,
                (SELECT s.object_sha256 FROM ac_media_scan_receipts s WHERE s.media_id=ac_media.id
                    ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_sha256,
                (SELECT s.definitions_at FROM ac_media_scan_receipts s WHERE s.media_id=ac_media.id
                    ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_definitions_at,
                (SELECT s.occurred_at FROM ac_media_scan_receipts s WHERE s.media_id=ac_media.id
                    ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_occurred_at
                FROM ac_media WHERE id=? LIMIT 1');
            $q->execute([$mediaId]); $media=$q->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($media) || $media['review_status']!=='approved'
                || !PrivateMedia::validMime((string)$media['mime_type'])
                || !(new Entitlements($pdo))->canView($id,(int)$media['content_id'])) {
                http_response_code(404);return;
            }
            $file=(new PrivateMedia($this->root))->locate((string)$media['private_storage_key']);
            if ($file===null || !PrivateMedia::safeToServe($file['path'], (string)$media['mime_type'], $file['bytes'])) {
                http_response_code(404); return;
            }
            $current=hash_file('sha256',$file['path']);
            if (!MediaScanRegistry::receiptFresh([
                    'decision'=>$media['scan_decision']??null,
                    'definitions_at'=>$media['scan_definitions_at']??null,
                    'occurred_at'=>$media['scan_occurred_at']??null,
                ]) || !is_string($media['scan_sha256'])
                || !is_string($current) || !hash_equals($media['scan_sha256'],$current)) {
                http_response_code(404);return;
            }
            // Response headers are fixed allowlisted MIME; never use untrusted filenames.
            header('Content-Type: '.$media['mime_type']);
            header('Content-Length: '.$file['bytes']);
            header('Content-Disposition: inline; filename="protected-image"');
            readfile($file['path']);
        } catch (Throwable) {http_response_code(503);}
    }
}
