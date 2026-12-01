<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Moderation\MediaScanSchema;
use PDO;
use RuntimeException;

/** Additive retained ledger for non-deliverable Pro creator video inputs. */
final class CreatorVideoSchema
{
    public const VERSION='m26_creator_private_video_intake_v1';

    public static function migrate(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Creator video schema requires an idle database connection.');
        }
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([MediaScanSchema::VERSION]);
        if ((int)$q->fetchColumn()!==1) {
            throw new RuntimeException('Apply signed media scanning before creator video intake.');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_video_inputs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            creator_draft_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            input_key CHAR(40) NOT NULL UNIQUE,
            input_sha256 CHAR(64) NOT NULL,
            input_bytes BIGINT UNSIGNED NOT NULL,
            status VARCHAR(20) NOT NULL,
            review_note VARCHAR(500) NULL,
            reviewer_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            reviewed_at DATETIME NULL,
            INDEX creator_video_plan (creator_draft_id,id),
            INDEX creator_video_queue (status,id),
            CONSTRAINT creator_video_status CHECK (status IN ('pending','withdrawn','rejected','authorized')),
            CONSTRAINT creator_video_bytes CHECK (input_bytes BETWEEN 12 AND 268435456),
            CONSTRAINT creator_video_key CHECK (input_key REGEXP '^[0-9a-f]{40}$'),
            CONSTRAINT creator_video_sha CHECK (input_sha256 REGEXP '^[0-9a-f]{64}$'),
            FOREIGN KEY (creator_draft_id) REFERENCES ac_creator_drafts(id),
            FOREIGN KEY (content_id) REFERENCES ac_content(id),
            FOREIGN KEY (reviewer_id) REFERENCES ac_users(id)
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
