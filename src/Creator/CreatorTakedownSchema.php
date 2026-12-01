<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use RuntimeException;

/** Additive retained case ledger for creator-requested whole-content takedowns. */
final class CreatorTakedownSchema
{
    public const VERSION = 'm24_creator_takedown_cases_v1';

    public static function migrate(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Creator takedown schema requires an idle database connection.');
        }
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorMediaSchema::VERSION]);
        if ((int)$q->fetchColumn()!==1) {
            throw new RuntimeException('Apply private creator media intake before creator takedown cases.');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_takedown_cases (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            creator_draft_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            requester_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(24) NOT NULL,
            active_token TINYINT UNSIGNED NULL,
            reason VARCHAR(500) NOT NULL,
            resolution_note VARCHAR(500) NULL,
            resolver_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            resolved_at DATETIME NULL,
            UNIQUE KEY creator_open_case (creator_draft_id,active_token),
            INDEX case_queue (status,id),
            INDEX content_cases (content_id,id),
            CONSTRAINT creator_takedown_state CHECK (
                (status='open' AND active_token=1 AND resolution_note IS NULL
                    AND resolver_id IS NULL AND resolved_at IS NULL)
                OR (status IN ('retained','rejected') AND active_token IS NULL
                    AND resolution_note IS NOT NULL AND resolver_id IS NOT NULL
                    AND resolved_at IS NOT NULL)
            ),
            FOREIGN KEY (creator_draft_id) REFERENCES ac_creator_drafts(id),
            FOREIGN KEY (content_id) REFERENCES ac_content(id),
            FOREIGN KEY (requester_id) REFERENCES ac_users(id),
            FOREIGN KEY (resolver_id) REFERENCES ac_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }
}
