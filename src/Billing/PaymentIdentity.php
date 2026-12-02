<?php
declare(strict_types=1);

namespace AdultCore\Billing;

use PDO;
use RuntimeException;
use Throwable;

/** One provider payment identity may fund exactly one immutable product attempt. */
final class PaymentIdentity
{
    /** Explicit internal migration; application writers must be quiesced. */
    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)
            throw new RuntimeException('Payment identity schema requires idle exception-mode PDO.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_payment_identities (
            provider VARBINARY(40) NOT NULL,payment_ref VARBINARY(190) NOT NULL,
            kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            target_ref VARBINARY(190) NOT NULL,
            PRIMARY KEY(provider,payment_ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Backfill existing internal ledgers only if identities are
        // unambiguous. Never use INSERT IGNORE to mask a cross-product conflict.
        $sources=[
            'ac_purchase_intents'=>"SELECT provider,payment_ref,'purchase' AS kind,order_ref AS target_ref FROM ac_purchase_intents",
            'ac_billing_subscription_periods'=>"SELECT p.provider,p.payment_ref,'subscription' AS kind,s.subscription_ref AS target_ref
                FROM ac_billing_subscription_periods p JOIN ac_billing_subscriptions s ON s.id=p.subscription_id AND s.provider=p.provider"
        ];
        $pdo->beginTransaction();
        try{
            foreach($sources as $table=>$sql){
                $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
                $q->execute([$table]);$exists=(int)$q->fetchColumn();$q->closeCursor();
                if(!$exists)continue;
                $rows=$pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
                foreach($rows as $row){
                    $existing=self::lookup($pdo,$row['provider'],$row['payment_ref']);
                    if($existing===null)self::claim($pdo,$row['provider'],$row['payment_ref'],$row['kind'],$row['target_ref']);
                    elseif($existing['kind']!==$row['kind']||$existing['target_ref']!==$row['target_ref'])
                        throw new RuntimeException('Conflicting historical payment identity; manual reconciliation required.');
                }
            }
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }

    /** Must share the transaction of the immutable product registration. */
    public static function claim(PDO $pdo,string $provider,string $payment,string $kind,string $target):void
    {
        if(!$pdo->inTransaction()||!in_array($kind,['purchase','subscription'],true))
            throw new RuntimeException('Payment claim requires owning transaction.');
        $q=$pdo->prepare('INSERT INTO ac_payment_identities (provider,payment_ref,kind,target_ref) VALUES (?,?,?,?)');
        $q->execute([$provider,$payment,$kind,$target]);
        if($q->rowCount()!==1)throw new RuntimeException('Payment identity not claimed.');
    }

    public static function assertClaim(PDO $pdo,string $provider,string $payment,string $kind,string $target):void
    {
        if(!$pdo->inTransaction())throw new RuntimeException('Payment verification requires owning transaction.');
        $row=self::lookup($pdo,$provider,$payment);
        if($row===null||$row['kind']!==$kind||$row['target_ref']!==$target)
            throw new RuntimeException('Payment identity does not match product attempt.');
    }

    private static function lookup(PDO $pdo,string $provider,string $payment):?array
    {
        $q=$pdo->prepare('SELECT kind,target_ref FROM ac_payment_identities WHERE provider=? AND payment_ref=? FOR UPDATE');
        $q->execute([$provider,$payment]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        return is_array($row)?$row:null;
    }
}
