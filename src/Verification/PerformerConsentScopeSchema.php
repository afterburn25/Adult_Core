<?php

declare(strict_types=1);

namespace AdultCore\Verification;

use AdultCore\Creator\CreatorTakedownAppealSchema;
use PDO;
use RuntimeException;

/** Additive exact-media scope ledger for independently asserted performer consent. */
final class PerformerConsentScopeSchema
{
    public const VERSION='m34_performer_consent_media_scope_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction())throw new RuntimeException('Performer consent scope schema requires an idle database connection.');
        foreach([VerificationSchema::VERSION,CreatorTakedownAppealSchema::VERSION] as $required){
            $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $q->execute([$required]);
            if((int)$q->fetchColumn()!==1)
                throw new RuntimeException('Apply verification and creator workflow migrations before performer consent scope.');
        }
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        if((int)$q->fetchColumn()===1)return;
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_performer_consent_scopes (
            receipt_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            performer_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            media_set_sha256 CHAR(64) NULL,
            created_at DATETIME NOT NULL,
            INDEX performer_consent_scope_history (performer_id,receipt_id),
            INDEX performer_consent_content (content_id,performer_id),
            FOREIGN KEY (receipt_id) REFERENCES ac_verification_receipts(id),
            FOREIGN KEY (performer_id) REFERENCES ac_performer_records(id),
            FOREIGN KEY (content_id) REFERENCES ac_content(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Legacy generic consent assertions did not prove an exact media scope.
        // Keep their immutable receipts, but revoke approval and delivery state
        // until a provider issues a new scope-bound consent decision.
        $pdo->exec("UPDATE ac_content c JOIN ac_performer_records p ON p.content_id=c.id
            SET c.status='quarantined',c.review_status='pending'
            WHERE c.status='published' AND p.consent_at IS NOT NULL");
        $pdo->exec("UPDATE ac_media m JOIN ac_content c ON c.id=m.content_id
            JOIN ac_performer_records p ON p.content_id=c.id
            SET m.review_status='pending' WHERE c.status='quarantined'
                AND c.review_status='pending' AND p.consent_at IS NOT NULL");
        $pdo->exec("UPDATE ac_performer_records SET consent_at=NULL,review_status='pending'
            WHERE consent_at IS NOT NULL");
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
