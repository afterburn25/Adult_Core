<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use RuntimeException;

/** Additive retained notices and one creator appeal per resolved takedown. */
final class CreatorTakedownAppealSchema
{
    public const VERSION='m33_creator_takedown_notice_appeal_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction())throw new RuntimeException('Creator takedown appeal schema requires an idle database connection.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorGalleryPresentationSchema::VERSION]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Apply creator gallery presentation before takedown notices and appeals.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_takedown_notices (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            case_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            recipient_id BIGINT UNSIGNED NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            outcome VARCHAR(16) NOT NULL,
            summary VARCHAR(1000) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY creator_takedown_case_notice (case_id),
            INDEX creator_takedown_recipient_notice (recipient_id,id),
            CONSTRAINT creator_takedown_notice_outcome CHECK (outcome IN ('retained','rejected')),
            FOREIGN KEY (case_id) REFERENCES ac_creator_takedown_cases(id),
            FOREIGN KEY (content_id) REFERENCES ac_content(id),
            FOREIGN KEY (recipient_id) REFERENCES ac_users(id),
            FOREIGN KEY (actor_id) REFERENCES ac_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_takedown_appeals (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            notice_id BIGINT UNSIGNED NOT NULL,
            case_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            requester_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(24) NOT NULL,
            active_token TINYINT UNSIGNED NULL,
            statement VARCHAR(1000) NOT NULL,
            created_at DATETIME NOT NULL,
            resolver_id BIGINT UNSIGNED NULL,
            resolution_note VARCHAR(1000) NULL,
            resolved_at DATETIME NULL,
            UNIQUE KEY creator_takedown_notice_appeal (notice_id),
            UNIQUE KEY creator_takedown_case_appeal (case_id),
            INDEX creator_takedown_appeal_queue (status,id),
            CONSTRAINT creator_takedown_appeal_state CHECK (
                (status='open' AND active_token=1 AND resolver_id IS NULL
                    AND resolution_note IS NULL AND resolved_at IS NULL)
                OR (status IN ('upheld','review_granted') AND active_token IS NULL
                    AND resolver_id IS NOT NULL AND resolution_note IS NOT NULL
                    AND resolved_at IS NOT NULL)
            ),
            FOREIGN KEY (notice_id) REFERENCES ac_creator_takedown_notices(id),
            FOREIGN KEY (case_id) REFERENCES ac_creator_takedown_cases(id),
            FOREIGN KEY (content_id) REFERENCES ac_content(id),
            FOREIGN KEY (requester_id) REFERENCES ac_users(id),
            FOREIGN KEY (resolver_id) REFERENCES ac_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Existing resolved cases receive a provenance-safe generic notice.
        // Private resolution notes are deliberately not copied into creator-visible text.
        $pdo->exec("INSERT INTO ac_creator_takedown_notices
            (case_id,content_id,recipient_id,actor_id,outcome,summary,created_at)
            SELECT t.id,t.content_id,t.requester_id,t.resolver_id,t.status,
                CASE WHEN t.status='retained'
                    THEN 'Your takedown request was resolved by retaining the content in quarantine.'
                    ELSE 'Your takedown request was resolved by rejecting the content and its media.' END,
                t.resolved_at
            FROM ac_creator_takedown_cases t
            WHERE t.status IN ('retained','rejected') AND t.active_token IS NULL
                AND t.resolver_id IS NOT NULL AND t.resolved_at IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM ac_creator_takedown_notices n WHERE n.case_id=t.id)");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }
}
