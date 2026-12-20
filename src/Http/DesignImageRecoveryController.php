<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Design\DesignImageRetirement;
use AdultCore\Design\DesignImageRetirementJournal;
use AdultCore\Design\DesignImageRetirementJournalSchema;
use AdultCore\Licensing\LicenseManager;
use AdultCore\UI\Layout;
use Throwable;

/** Private, read-only inspection of the Design Image recovery journal. */
final class DesignImageRecoveryController
{
    public const PATH = '/admin/design/image-recovery';

    public function __construct(private readonly string $root) {}

    public function handle(string $method, array $admin): void
    {
        $role = $admin['role'];
        if (!RolePolicy::allows($role, 'site.settings.manage')) {
            $this->render(403, '<p>Access denied.</p>', $role);
            return;
        }
        if ($method !== 'GET') {
            header('Allow: GET');
            $this->render(405, '<p>Image recovery is available as a read-only view.</p>', $role);
            return;
        }
        $keys = array_keys($_GET);
        $number = null;
        if ($keys !== []) {
            $raw = count($keys) === 1 && in_array($keys[0], ['before', 'image'], true)
                ? $_GET[$keys[0]] : null;
            $number = is_string($raw) && preg_match('/^[1-9][0-9]{0,18}$/D', $raw) === 1
                ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if (!is_int($number)) {
                $this->render(400, '<p>Invalid image recovery request.</p>', $role);
                return;
            }
        }

        try {
            $pdo = Connection::open($this->root);
            if (!DesignImageRetirementJournalSchema::installed($pdo)) {
                $this->render(503, '<p>Apply the Design Image retirement journal migration in '
                    . '<a href="/admin/setup">Admin Setup</a> to view recovery records.</p>', $role);
                return;
            }
            if ($keys === ['image']) {
                $inspection = (new DesignImageRetirement($pdo, $this->root))->inspectRecovery($number);
                if ($inspection['status'] === 'no_record') {
                    $this->render(404, '<p>No recovery record was found for that image.</p>', $role);
                    return;
                }
                $description = match ($inspection['status']) {
                    'retired_bytes_retained' => 'The image is retired and its retained bytes match the journal.',
                    'active_matches_record' => 'The active image matches the journal.',
                    'active_matches_private_record' => 'The image is active as a private image.',
                    'identity_conflict' => 'The retained image identity needs operator review.',
                    'bytes_unverified' => 'The retained image bytes could not be verified.',
                };
                $this->render(200, '<h2>Image #' . $number . '</h2><p>' . $description . '</p>'
                    . '<p><a href="' . self::PATH . '">Back to recovery records</a></p>', $role);
                return;
            }

            $page = (new DesignImageRetirementJournal($pdo, $this->root))->imagePage($number);
            $html = $page['ids'] === [] ? '<p>No recovery records on this page.</p>' : '<ul>';
            foreach ($page['ids'] as $id) {
                $html .= '<li><a href="' . self::PATH . '?image=' . $id . '">Inspect Image #' . $id . '</a></li>';
            }
            if ($page['ids'] !== []) $html .= '</ul>';
            if ($page['next_before'] !== null) {
                $html .= '<p><a href="' . self::PATH . '?before=' . $page['next_before'] . '">Older recovery records</a></p>';
            }
            if ($number !== null) {
                $html .= '<p><a href="' . self::PATH . '">Newest recovery records</a></p>';
            }
            $this->render(200, $html, $role);
        } catch (Throwable) {
            $this->render(503, '<p>Image recovery records cannot be inspected right now.</p>', $role);
        }
    }

    private function render(int $status, string $content, string $role): void
    {
        http_response_code($status);
        $edition = (new LicenseManager($this->root))->config()['edition'] ?? 'unknown';
        echo Layout::admin('Design Image recovery',
            '<div class="admin-heading"><h1>Design Image recovery</h1></div><section class="panel">'
            . $content . '</section>', '/admin/design', AdminSession::csrf(), $edition, $role);
    }
}
