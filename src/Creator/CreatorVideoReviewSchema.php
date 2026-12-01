<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use RuntimeException;

/** Signed exact-manifest scan receipts and separate owner review decisions. */
final class CreatorVideoReviewSchema
{
    public const VERSION='m29_creator_video_scan_review_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction())throw new RuntimeException('Creator video review schema requires an idle database connection.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorVideoProcessingSchema::VERSION]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Apply creator video processing results before scan review.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        if((int)$q->fetchColumn()===1)return;

        // MySQL and MariaDB both accept DROP CONSTRAINT for named CHECKs.
        // Query first so an interrupted DDL sequence remains safely rerunnable.
        if(self::constraintExists($pdo,'ac_creator_video_job_attempts','creator_video_attempt_status')){
            $pdo->exec('ALTER TABLE ac_creator_video_job_attempts DROP CONSTRAINT creator_video_attempt_status');
        }
        if(!self::constraintExists($pdo,'ac_creator_video_job_attempts','creator_video_attempt_status')){
            $pdo->exec("ALTER TABLE ac_creator_video_job_attempts ADD CONSTRAINT creator_video_attempt_status
                CHECK (status IN ('processing','pending_scan','pending_review','approved','rejected','failed'))");
        }
        if(self::constraintExists($pdo,'ac_creator_video_jobs','creator_video_job_status')){
            $pdo->exec('ALTER TABLE ac_creator_video_jobs DROP CONSTRAINT creator_video_job_status');
        }
        if(!self::constraintExists($pdo,'ac_creator_video_jobs','creator_video_job_status')){
            $pdo->exec("ALTER TABLE ac_creator_video_jobs ADD CONSTRAINT creator_video_job_status
                CHECK (status IN ('queued','processing','approved','rejected','failed'))");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_video_scan_receipts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            attempt_id BIGINT UNSIGNED NOT NULL,
            provider VARCHAR(40) NOT NULL,
            event_id VARCHAR(120) NOT NULL,
            decision VARCHAR(16) NOT NULL,
            manifest_sha256 CHAR(64) NOT NULL,
            reference_sha256 CHAR(64) NOT NULL,
            engine VARCHAR(64) NOT NULL,
            engine_version VARCHAR(64) NOT NULL,
            definitions_at DATETIME NOT NULL,
            occurred_at DATETIME NOT NULL,
            received_at DATETIME NOT NULL,
            UNIQUE KEY creator_video_scan_event (provider,event_id),
            INDEX creator_video_scan_history (attempt_id,occurred_at,id),
            CONSTRAINT creator_video_scan_decision CHECK (decision IN ('clean','infected','error')),
            FOREIGN KEY (attempt_id) REFERENCES ac_creator_video_job_attempts(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_video_reviews (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            attempt_id BIGINT UNSIGNED NOT NULL UNIQUE,
            actor_id BIGINT UNSIGNED NOT NULL,
            decision VARCHAR(16) NOT NULL,
            note VARCHAR(500) NOT NULL,
            reviewed_at DATETIME NOT NULL,
            CONSTRAINT creator_video_review_decision CHECK (decision IN ('approved','rejected')),
            FOREIGN KEY (attempt_id) REFERENCES ac_creator_video_job_attempts(id),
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

    private static function constraintExists(PDO $pdo,string $table,string $name):bool
    {
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=? AND CONSTRAINT_TYPE='CHECK'");
        $q->execute([$table,$name]);
        return (int)$q->fetchColumn()===1;
    }
}
