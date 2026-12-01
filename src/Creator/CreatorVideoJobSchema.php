<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use RuntimeException;

/** Additive retained queue/claim ledger for authorized private creator video inputs. */
final class CreatorVideoJobSchema
{
    public const VERSION='m27_creator_video_job_claims_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction())throw new RuntimeException('Creator video job schema requires an idle database connection.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorVideoSchema::VERSION]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Apply creator video intake before video job claims.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_creator_video_jobs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            video_input_id BIGINT UNSIGNED NOT NULL UNIQUE,
            input_key CHAR(40) NOT NULL,
            input_sha256 CHAR(64) NOT NULL,
            input_bytes BIGINT UNSIGNED NOT NULL,
            status VARCHAR(20) NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            claim_token_sha256 CHAR(64) NULL,
            queued_by BIGINT UNSIGNED NOT NULL,
            queued_at DATETIME NOT NULL,
            claimed_at DATETIME NULL,
            failed_at DATETIME NULL,
            failure_note VARCHAR(500) NULL,
            INDEX creator_video_job_queue (status,id),
            CONSTRAINT creator_video_job_status CHECK (status IN ('queued','processing','failed')),
            CONSTRAINT creator_video_job_attempts CHECK (attempts BETWEEN 0 AND 3),
            CONSTRAINT creator_video_job_key CHECK (input_key REGEXP '^[0-9a-f]{40}$'),
            CONSTRAINT creator_video_job_sha CHECK (input_sha256 REGEXP '^[0-9a-f]{64}$'),
            CONSTRAINT creator_video_job_bytes CHECK (input_bytes BETWEEN 12 AND 268435456),
            CONSTRAINT creator_video_job_token CHECK (claim_token_sha256 IS NULL OR claim_token_sha256 REGEXP '^[0-9a-f]{64}$'),
            FOREIGN KEY (video_input_id) REFERENCES ac_creator_video_inputs(id),
            FOREIGN KEY (queued_by) REFERENCES ac_users(id)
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
