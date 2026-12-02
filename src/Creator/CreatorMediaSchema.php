<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Membership\MembershipSchema;
use AdultCore\Moderation\ModerationSchema;
use PDO;
use RuntimeException;

/** Additive ownership bridge from creator plans to private moderation drafts. */
final class CreatorMediaSchema
{
    public const VERSION = 'm23_creator_private_media_intake_v1';

    public static function migrate(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Creator media schema requires an idle database connection.');
        }
        $q=$pdo->prepare('SELECT version FROM ac_schema_migrations WHERE version IN (?,?,?)');
        $q->execute([CreatorSchema::VERSION,MembershipSchema::VERSION,ModerationSchema::VERSION]);
        if (count($q->fetchAll(PDO::FETCH_COLUMN))!==3) {
            throw new RuntimeException('Apply creator, membership and moderation migrations before creator media intake.');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_content (
            creator_draft_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            content_id BIGINT UNSIGNED NOT NULL UNIQUE,
            created_at DATETIME NOT NULL,
            FOREIGN KEY (creator_draft_id) REFERENCES ac_creator_drafts(id),
            FOREIGN KEY (content_id) REFERENCES ac_content(id)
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
