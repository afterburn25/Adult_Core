<?php

declare(strict_types=1);

namespace AdultCore\Billing;

use AdultCore\Verification\PerformerConsentScopeSchema;
use PDO;
use RuntimeException;

/** Additive, default-off storage for verified provider billing lifecycles. */
final class BillingSchema
{
    public const VERSION='m35_verified_billing_lifecycle_v1';

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)
            throw new RuntimeException('Billing lifecycle schema requires an idle exception-mode connection.');
        $required=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $required->execute([PerformerConsentScopeSchema::VERSION]);
        if((int)$required->fetchColumn()!==1)
            throw new RuntimeException('Apply performer consent scope before billing lifecycle storage.');
        if(self::installed($pdo))return;

        WebhookInbox::migrate($pdo);
        PurchaseLifecycle::migrate($pdo);
        SubscriptionLifecycle::migrate($pdo);
        SubscriptionCancellationRequests::migrate($pdo);
        CancellationDispatch::migrate($pdo);

        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        if($q->rowCount()!==1&&!self::installed($pdo))
            throw new RuntimeException('Billing lifecycle schema marker was not recorded.');
    }

    public static function installed(PDO $pdo):bool
    {
        try{
            $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $q->execute([self::VERSION]);
            return (int)$q->fetchColumn()===1;
        }catch(\Throwable){return false;}
    }
}
