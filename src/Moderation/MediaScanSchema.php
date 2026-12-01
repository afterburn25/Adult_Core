<?php

declare(strict_types=1);

namespace AdultCore\Moderation;

use AdultCore\Creator\CreatorTakedownSchema;
use PDO;
use RuntimeException;

/** Immutable signed scanner decisions for exact private-media bytes. */
final class MediaScanSchema
{
    public const VERSION = 'm25_signed_media_scan_publication_v1';

    public static function migrate(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Media scan schema requires an idle database connection.');
        }
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorTakedownSchema::VERSION]);
        if ((int)$q->fetchColumn()!==1) {
            throw new RuntimeException('Apply creator takedown cases before signed media scanning.');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_media_scan_receipts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            media_id BIGINT UNSIGNED NOT NULL,
            provider VARCHAR(40) NOT NULL,
            event_id VARCHAR(120) NOT NULL,
            decision VARCHAR(16) NOT NULL,
            object_sha256 CHAR(64) NOT NULL,
            reference_sha256 CHAR(64) NOT NULL,
            engine VARCHAR(64) NOT NULL,
            engine_version VARCHAR(64) NOT NULL,
            definitions_at DATETIME NOT NULL,
            occurred_at DATETIME NOT NULL,
            received_at DATETIME NOT NULL,
            UNIQUE KEY provider_scan_event (provider,event_id),
            INDEX media_scan_history (media_id,occurred_at,id),
            CONSTRAINT media_scan_decision CHECK (decision IN ('clean','infected','error')),
            FOREIGN KEY (media_id) REFERENCES ac_media(id)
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
