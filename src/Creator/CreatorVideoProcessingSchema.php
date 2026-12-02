<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use RuntimeException;

/** Retained, append-only processing attempts for claimed creator-video jobs. */
final class CreatorVideoProcessingSchema
{
    public const VERSION='m28_creator_video_processing_results_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction())throw new RuntimeException('Creator video processing schema requires an idle database connection.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorVideoJobSchema::VERSION]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Apply creator video job claims before processing results.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_video_job_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            job_id BIGINT UNSIGNED NOT NULL,
            attempt_number TINYINT UNSIGNED NOT NULL,
            input_sha256 CHAR(64) NOT NULL,
            input_bytes BIGINT UNSIGNED NOT NULL,
            normalized_key CHAR(40) NOT NULL,
            thumbnail_key CHAR(40) NOT NULL,
            hls_bundle_key CHAR(40) NOT NULL,
            status VARCHAR(20) NOT NULL,
            manifest_json TEXT NULL,
            manifest_sha256 CHAR(64) NULL,
            manifest_mac CHAR(64) NULL,
            started_at DATETIME NOT NULL,
            staged_at DATETIME NULL,
            failed_at DATETIME NULL,
            failure_note VARCHAR(500) NULL,
            UNIQUE KEY creator_video_job_attempt (job_id,attempt_number),
            UNIQUE KEY creator_video_normalized_key (normalized_key),
            UNIQUE KEY creator_video_thumbnail_key (thumbnail_key),
            UNIQUE KEY creator_video_hls_key (hls_bundle_key),
            INDEX creator_video_attempt_state (status,id),
            CONSTRAINT creator_video_attempt_number CHECK (attempt_number BETWEEN 1 AND 3),
            CONSTRAINT creator_video_attempt_input_sha CHECK (input_sha256 REGEXP '^[0-9a-f]{64}$'),
            CONSTRAINT creator_video_attempt_input_bytes CHECK (input_bytes BETWEEN 12 AND 268435456),
            CONSTRAINT creator_video_attempt_normalized_key CHECK (normalized_key REGEXP '^[0-9a-f]{40}$'),
            CONSTRAINT creator_video_attempt_thumbnail_key CHECK (thumbnail_key REGEXP '^[0-9a-f]{40}$'),
            CONSTRAINT creator_video_attempt_hls_key CHECK (hls_bundle_key REGEXP '^[0-9a-f]{40}$'),
            CONSTRAINT creator_video_attempt_status CHECK (status IN ('processing','pending_scan','failed')),
            CONSTRAINT creator_video_attempt_manifest_sha CHECK (manifest_sha256 IS NULL OR manifest_sha256 REGEXP '^[0-9a-f]{64}$'),
            CONSTRAINT creator_video_attempt_manifest_mac CHECK (manifest_mac IS NULL OR manifest_mac REGEXP '^[0-9a-f]{64}$'),
            FOREIGN KEY (job_id) REFERENCES ac_creator_video_jobs(id)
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
