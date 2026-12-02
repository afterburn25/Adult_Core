<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use RuntimeException;

/** Additive, append-only creator-gallery presentation revisions. */
final class CreatorGalleryPresentationSchema
{
    public const VERSION='m32_creator_gallery_presentation_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction())throw new RuntimeException('Creator gallery presentation schema requires an idle database connection.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorEvidenceRetentionSchema::VERSION]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Apply creator evidence retention before gallery presentation.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_gallery_revisions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            content_id BIGINT UNSIGNED NOT NULL,
            revision_number INT UNSIGNED NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            note VARCHAR(500) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY creator_gallery_revision (content_id,revision_number),
            INDEX creator_gallery_latest (content_id,id),
            FOREIGN KEY (content_id) REFERENCES ac_content(id),
            FOREIGN KEY (actor_id) REFERENCES ac_users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_gallery_items (
            revision_id BIGINT UNSIGNED NOT NULL,
            media_id BIGINT UNSIGNED NOT NULL,
            display_position SMALLINT UNSIGNED NOT NULL,
            cover_token TINYINT UNSIGNED NULL,
            description VARCHAR(240) NOT NULL,
            PRIMARY KEY (revision_id,media_id),
            UNIQUE KEY creator_gallery_position (revision_id,display_position),
            UNIQUE KEY creator_gallery_cover (revision_id,cover_token),
            CONSTRAINT creator_gallery_position_range CHECK (display_position BETWEEN 1 AND 40),
            CONSTRAINT creator_gallery_cover_value CHECK (cover_token IS NULL OR cover_token=1),
            FOREIGN KEY (revision_id) REFERENCES ac_creator_gallery_revisions(id),
            FOREIGN KEY (media_id) REFERENCES ac_media(id)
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
