<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use RuntimeException;

/** Additive owner-managed holds over creator-content evidence. */
final class CreatorEvidenceRetentionSchema
{
    public const VERSION='m31_creator_evidence_retention_holds_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction())throw new RuntimeException('Creator evidence-retention schema requires an idle database connection.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorVideoRegistrationSchema::VERSION]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Apply creator video registration before evidence-retention holds.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_evidence_holds (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            content_id BIGINT UNSIGNED NOT NULL,
            placed_by BIGINT UNSIGNED NOT NULL,
            status VARCHAR(16) NOT NULL,
            active_token TINYINT UNSIGNED NULL,
            reason VARCHAR(500) NOT NULL,
            created_at DATETIME NOT NULL,
            released_by BIGINT UNSIGNED NULL,
            release_note VARCHAR(500) NULL,
            released_at DATETIME NULL,
            UNIQUE KEY creator_content_active_hold (content_id,active_token),
            INDEX creator_evidence_hold_queue (status,id),
            CONSTRAINT creator_evidence_hold_state CHECK (
                (status='active' AND active_token=1 AND released_by IS NULL
                    AND release_note IS NULL AND released_at IS NULL)
                OR (status='released' AND active_token IS NULL AND released_by IS NOT NULL
                    AND release_note IS NOT NULL AND released_at IS NOT NULL)
            ),
            FOREIGN KEY (content_id) REFERENCES ac_content(id),
            FOREIGN KEY (placed_by) REFERENCES ac_users(id),
            FOREIGN KEY (released_by) REFERENCES ac_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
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
