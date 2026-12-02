<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use RuntimeException;

/** Crash-recoverable registration of approved processing evidence as pending media. */
final class CreatorVideoRegistrationSchema
{
    public const VERSION='m30_creator_video_delivery_registration_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction())throw new RuntimeException('Creator video registration schema requires an idle database connection.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorVideoReviewSchema::VERSION]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Apply creator video scan review before delivery registration.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_video_registrations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            attempt_id BIGINT UNSIGNED NOT NULL UNIQUE,
            media_id BIGINT UNSIGNED NOT NULL UNIQUE,
            actor_id BIGINT UNSIGNED NOT NULL,
            provider VARCHAR(40) NOT NULL,
            status VARCHAR(16) NOT NULL,
            created_at DATETIME NOT NULL,
            registered_at DATETIME NULL,
            failed_at DATETIME NULL,
            failure_note VARCHAR(500) NULL,
            INDEX creator_video_registration_state (status,id),
            CONSTRAINT creator_video_registration_provider CHECK (provider REGEXP '^[a-z][a-z0-9-]{0,39}$'),
            CONSTRAINT creator_video_registration_status CHECK (status IN ('registering','registered','failed')),
            FOREIGN KEY (attempt_id) REFERENCES ac_creator_video_job_attempts(id),
            FOREIGN KEY (media_id) REFERENCES ac_media(id),
            FOREIGN KEY (actor_id) REFERENCES ac_users(id)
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
