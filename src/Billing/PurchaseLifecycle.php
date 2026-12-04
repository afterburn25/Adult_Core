<?php

declare(strict_types=1);

namespace AdultCore\Billing;

use PDO;
use RuntimeException;

/**
 * Internal ledger for an independently authenticated one-time purchase attempt.
 * Not an HTTP endpoint, checkout adapter, or content-access authority.
 * Refunds (including partial refunds) conservatively deny the whole purchase.
 * A failed or reversed attempt cannot be revived by delayed confirmations.
 */
final class PurchaseLifecycle
{
    public function __construct(private readonly PDO $pdo) {}

    /** Explicit additive provisioning; installation alone does not enable checkout. */
    public static function migrate(PDO $pdo): void
    {
        if ($pdo->inTransaction()) throw new RuntimeException('Purchase schema requires an idle connection.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_purchase_intents (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            provider VARBINARY(40) NOT NULL,
            order_ref VARBINARY(190) NOT NULL,
            payment_ref VARBINARY(190) NOT NULL,
            member_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL,
            currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY purchase_order (provider,order_ref),
            UNIQUE KEY purchase_payment (provider,payment_ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        PaymentIdentity::migrate($pdo);
    }

    /** Trusted checkout code must establish these immutable identities independently. */
    public function register(string $provider,string $order,string $payment,
        int $member,int $content,int $amount,string $currency): void
    {
        self::validateIdentity($provider,$order,$payment,$amount,$currency);
        if ($member<1||$content<1||$this->pdo->inTransaction()
            ||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)
            throw new RuntimeException('Invalid purchase intent registration.');
        $this->pdo->beginTransaction();
        try {
            self::insert($this->pdo,$provider,$order,$payment,$member,$content,$amount,$currency);
            $this->pdo->commit();
        } catch (\Throwable $error) {
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * Canonical adapter registration after the adapter authenticated checkout.
     * This records the exact signed adapter event and pending purchase together;
     * it never confirms payment or grants delivery.
     */
    public function registerVerified(string $provider,string $eventId,string $payloadHash,
        string $order,string $payment,int $member,int $content,int $amount,string $currency):bool
    {
        self::validateIdentity($provider,$order,$payment,$amount,$currency);
        if($member<1||$content<1)throw new RuntimeException('Invalid purchase intent registration.');
        return (new WebhookInbox($this->pdo))->recordAndApplyVerified(
            $provider,$eventId,'purchase.registered',$payloadHash,
            static function(PDO $db)use($provider,$order,$payment,$member,$content,$amount,$currency):void{
                self::insert($db,$provider,$order,$payment,$member,$content,$amount,$currency);
            }
        );
    }

    /**
     * Only an independently reviewed provider adapter may call this boundary.
     * Amount and currency describe the ORIGINAL payment, including on refund
     * events; the adapter must independently validate reversal details.
     * Exact raw provider payload hash is retained in the receipt inbox.
     * Never call from browser input or an unverified payment callback.
     */
    public function applyVerified(string $provider,string $eventId,string $type,
        string $payloadHash,string $order,string $payment,int $amount,string $currency): bool
    {
        self::validateIdentity($provider,$order,$payment,$amount,$currency);
        if(!in_array($type,['payment.confirmed','payment.failed','payment.refunded','payment.chargeback'],true))
            throw new RuntimeException('Unsupported purchase lifecycle event.');
        return (new WebhookInbox($this->pdo))->recordAndApplyVerified($provider,$eventId,$type,$payloadHash,
            static function(PDO $db)use($provider,$order,$payment,$amount,$currency,$type):void{
                $q=$db->prepare('SELECT id,payment_ref,amount_minor,currency,state FROM ac_purchase_intents
                    WHERE provider=? AND order_ref=? FOR UPDATE');
                $q->execute([$provider,$order]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
                if(!is_array($row)||$row['payment_ref']!==$payment
                    ||(string)$row['amount_minor']!==(string)$amount||$row['currency']!==$currency)
                    throw new RuntimeException('Verified purchase event does not match registered intent.');
                PaymentIdentity::assertClaim($db,$provider,$payment,'purchase',$order);
                $next=self::nextState($row['state'],$type);
                if($next===$row['state'])return;
                $change=$db->prepare('UPDATE ac_purchase_intents SET state=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND state=?');
                $change->execute([$next,$row['id'],$row['state']]);
                if($change->rowCount()!==1)throw new RuntimeException('Purchase state update failed.');
            });
    }

    /**
     * Read-only payment predicate, NOT media authorization. The caller must
     * independently enforce membership identity, age, consent and moderation.
     * Missing/unprovisioned tables, stale snapshots and uncertain reads deny.
     */
    public function hasPaidPurchase(int $memberId,int $contentId,?string $provider=null): bool
    {
        if ($memberId<1 || $contentId<1 || $this->pdo->inTransaction()
            ||($provider!==null&&preg_match('/^[a-z][a-z0-9_-]{1,39}$/D',$provider)!==1)) return false;
        try {
            $q=$this->pdo->prepare("SELECT 1 FROM ac_purchase_intents p JOIN ac_payment_identities i
                ON i.provider=p.provider AND i.payment_ref=p.payment_ref AND i.kind='purchase' AND i.target_ref=p.order_ref
                WHERE p.member_id=? AND p.content_id=? AND p.state='paid'"
                .($provider===null?'':' AND p.provider=?')." LIMIT 1");
            $q->execute($provider===null?[$memberId,$contentId]:[$memberId,$contentId,$provider]);
            $paid=(bool)$q->fetchColumn();
            $q->closeCursor();
            return $paid;
        } catch (\PDOException) {
            return false;
        }
    }

    private static function nextState(string $state,string $type):string
    {
        if(!in_array($state,['pending','paid','failed','refunded','chargeback'],true))
            throw new RuntimeException('Unknown stored purchase state.');
        // Negative decisions have precedence regardless of callback order.
        // No late confirmation or duplicate event can undo a reversal.
        if($state==='chargeback'||$type==='payment.chargeback')return 'chargeback';
        if($state==='refunded'||$type==='payment.refunded')return 'refunded';
        if($state==='failed'||$type==='payment.failed')return 'failed';
        return $type==='payment.confirmed'?'paid':$state;
    }

    private static function validateIdentity(string $provider,string $order,string $payment,int $amount,string $currency):void
    {
        if(!preg_match('/^[a-z][a-z0-9_-]{1,39}$/D',$provider)
            ||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,189}$/D',$order)
            ||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,189}$/D',$payment)
            ||$amount<1||$amount>999999999999||!preg_match('/^[A-Z]{3}$/D',$currency))
            throw new RuntimeException('Invalid purchase identity or money fields.');
    }

    private static function insert(PDO $pdo,string $provider,string $order,string $payment,
        int $member,int $content,int $amount,string $currency):void
    {
        PaymentIdentity::claim($pdo,$provider,$payment,'purchase',$order);
        $q=$pdo->prepare("INSERT INTO ac_purchase_intents
            (provider,order_ref,payment_ref,member_id,content_id,amount_minor,currency,state,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,'pending',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
        $q->execute([$provider,$order,$payment,$member,$content,$amount,$currency]);
        if($q->rowCount()!==1)throw new RuntimeException('Purchase intent was not registered.');
    }
}
