<?php
declare(strict_types=1);

namespace AdultCore\Billing;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Internal provider-neutral recurring contract and immutable paid periods.
 * No checkout, public callback, membership mutation or production activation.
 * A reviewed adapter must verify the original charge, period, customer,
 * contract, price and event signature before using this boundary.
 */
final class SubscriptionLifecycle
{
    public function __construct(private readonly PDO $pdo) {}

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)
            throw new RuntimeException('Subscription schema requires idle exception-mode PDO.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_billing_subscriptions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            provider VARBINARY(40) NOT NULL, subscription_ref VARBINARY(190) NOT NULL,
            member_id BIGINT UNSIGNED NOT NULL, tier_id BIGINT UNSIGNED NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL, currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'open',
            cancel_at DATETIME NULL DEFAULT NULL,
            UNIQUE KEY subscription_identity(provider,subscription_ref),
            INDEX subscription_member(member_id,tier_id,state)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Additive compatibility with the earlier internal ledger; operator
        // must run migrations with application writers quiesced.
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='ac_billing_subscriptions' AND COLUMN_NAME='cancel_at'");
        $exists=(int)$q->fetchColumn();$q->closeCursor();
        if($exists===0)$pdo->exec("ALTER TABLE ac_billing_subscriptions ADD COLUMN cancel_at DATETIME NULL DEFAULT NULL");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_billing_subscription_periods (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            subscription_id BIGINT UNSIGNED NOT NULL, provider VARBINARY(40) NOT NULL,
            payment_ref VARBINARY(190) NOT NULL,
            starts_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
            state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
            UNIQUE KEY subscription_payment(provider,payment_ref),
            INDEX subscription_period(subscription_id,starts_at,expires_at,state),
            FOREIGN KEY(subscription_id) REFERENCES ac_billing_subscriptions(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        PaymentIdentity::migrate($pdo);
    }

    public function register(string $provider,string $subscription,int $member,int $tier,
        int $amount,string $currency):void
    {
        $this->idle();
        self::identity($provider,$subscription);
        self::validateContract($member,$tier,$amount,$currency);
        self::insertContract($this->pdo,$provider,$subscription,$member,$tier,$amount,$currency);
    }

    /** Canonical adapter registration; records no paid period or entitlement. */
    public function registerVerified(string $provider,string $event,string $hash,string $subscription,
        int $member,int $tier,int $amount,string $currency):bool
    {
        self::identity($provider,$subscription);
        self::validateContract($member,$tier,$amount,$currency);
        return (new WebhookInbox($this->pdo))->recordAndApplyVerified(
            $provider,$event,'subscription.registered',$hash,
            static function(PDO $db)use($provider,$subscription,$member,$tier,$amount,$currency):void{
                self::insertContract($db,$provider,$subscription,$member,$tier,$amount,$currency);
            }
        );
    }

    /** Trusted invoice registration, before confirmation; no overlapping periods. */
    public function registerPeriod(string $provider,string $subscription,string $payment,
        string $starts,string $expires):void
    {
        $this->idle();
        self::identity($provider,$subscription);self::identity($provider,$payment);
        self::period($starts,$expires);
        $this->pdo->beginTransaction();
        try{
            self::insertPeriod($this->pdo,$provider,$subscription,$payment,$starts,$expires,null,null);
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Canonical adapter invoice registration; pending until a separate verified payment event. */
    public function registerPeriodVerified(string $provider,string $event,string $hash,
        string $subscription,string $payment,string $starts,string $expires,
        int $amount,string $currency):bool
    {
        self::identity($provider,$subscription);self::identity($provider,$payment);
        self::period($starts,$expires);
        if($amount<1||$amount>999999999999||preg_match('/^[A-Z]{3}$/D',$currency)!==1)
            throw new RuntimeException('Invalid subscription amount or currency.');
        return (new WebhookInbox($this->pdo))->recordAndApplyVerified(
            $provider,$event,'subscription.period.registered',$hash,
            static function(PDO $db)use($provider,$subscription,$payment,$starts,$expires,$amount,$currency):void{
                self::insertPeriod($db,$provider,$subscription,$payment,$starts,$expires,$amount,$currency);
            }
        );
    }

    /** Immutable period and original amount/currency must match exactly. */
    public function applyVerifiedPeriod(string $provider,string $event,string $type,string $hash,
        string $subscription,string $payment,string $starts,string $expires,int $amount,string $currency):bool
    {
        self::identity($provider,$subscription);self::identity($provider,$payment);
        self::period($starts,$expires);
        if(!in_array($type,['subscription.payment.confirmed','subscription.payment.failed',
            'subscription.payment.refunded','subscription.payment.chargeback'],true))
            throw new RuntimeException('Unknown subscription payment event.');
        return (new WebhookInbox($this->pdo))->recordAndApplyVerified($provider,$event,$type,$hash,
            static function(PDO $db)use($provider,$subscription,$payment,$starts,$expires,$amount,$currency,$type):void{
                $contract=self::lockedContract($db,$provider,$subscription);
                if((string)$contract['amount_minor']!==(string)$amount||$contract['currency']!==$currency)
                    throw new RuntimeException('Subscription amount or currency mismatch.');
                $q=$db->prepare('SELECT id,starts_at,expires_at,state FROM ac_billing_subscription_periods
                    WHERE subscription_id=? AND provider=? AND payment_ref=? FOR UPDATE');
                $q->execute([$contract['id'],$provider,$payment]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
                if(!is_array($row)||$row['starts_at']!==$starts||$row['expires_at']!==$expires)
                    throw new RuntimeException('Subscription payment period mismatch.');
                PaymentIdentity::assertClaim($db,$provider,$payment,'subscription',$subscription);
                $state=$row['state'];
                if(!in_array($state,['pending','paid','failed','refunded','chargeback'],true))
                    throw new RuntimeException('Unknown subscription period state.');
                $next=match(true){
                    $state==='chargeback'||$type==='subscription.payment.chargeback'=>'chargeback',
                    $state==='refunded'||$type==='subscription.payment.refunded'=>'refunded',
                    $state==='failed'||$type==='subscription.payment.failed'=>'failed',
                    $type==='subscription.payment.confirmed'&&$contract['state']==='open'=>'paid',
                    default=>$state,
                };
                if($next===$state)return;
                $q=$db->prepare('UPDATE ac_billing_subscription_periods SET state=? WHERE id=? AND state=?');
                $q->execute([$next,$row['id'],$state]);
                if($q->rowCount()!==1)throw new RuntimeException('Subscription payment projection failed.');
            });
    }

    /** Conservative terminal immediate cancellation; never revive the contract. */
    public function applyVerifiedCancellation(string $provider,string $event,string $hash,string $subscription):bool
    {
        self::identity($provider,$subscription);
        return (new WebhookInbox($this->pdo))->recordAndApplyVerified($provider,$event,'subscription.canceled',$hash,
            static function(PDO $db)use($provider,$subscription):void{
                $contract=self::lockedContract($db,$provider,$subscription);
                if($contract['state']==='canceled')return;
                $q=$db->prepare("UPDATE ac_billing_subscriptions SET state='canceled' WHERE id=? AND state IN ('open','nonrenewing')");
                $q->execute([$contract['id']]);
                if($q->rowCount()!==1)throw new RuntimeException('Subscription cancellation failed.');
            });
    }

    /**
     * Verified end-of-term cancellation, bound to an already paid invoice.
     * Adapter must establish the provider's actual effective cancellation
     * timestamp and the final paid period. No new grants after this event;
     * a later refund or immediate cancellation can still revoke access.
     */
    public function applyVerifiedEndOfTerm(string $provider,string $event,string $hash,
        string $subscription,string $payment,string $starts,string $expires):bool
    {
        self::identity($provider,$subscription);self::identity($provider,$payment);
        self::period($starts,$expires);
        return (new WebhookInbox($this->pdo))->recordAndApplyVerified($provider,$event,'subscription.nonrenewing',$hash,
            static function(PDO $db)use($provider,$subscription,$payment,$starts,$expires):void{
                $contract=self::lockedContract($db,$provider,$subscription);
                if($contract['state']==='canceled')return;
                if($contract['state']==='nonrenewing'){
                    if($contract['cancel_at']!==$expires)
                        throw new RuntimeException('Conflicting final subscription period.');
                    return;
                }
                $q=$db->prepare("SELECT 1 FROM ac_billing_subscription_periods
                    WHERE subscription_id=? AND provider=? AND payment_ref=? AND starts_at=? AND expires_at=?
                    AND state='paid' LIMIT 1 FOR UPDATE");
                $q->execute([$contract['id'],$provider,$payment,$starts,$expires]);$paid=$q->fetchColumn();$q->closeCursor();
                if(!$paid)throw new RuntimeException('Final subscription period must already be paid.');
                PaymentIdentity::assertClaim($db,$provider,$payment,'subscription',$subscription);
                $q=$db->prepare("UPDATE ac_billing_subscriptions SET state='nonrenewing',cancel_at=?
                    WHERE id=? AND state='open' AND cancel_at IS NULL");
                $q->execute([$expires,$contract['id']]);
                if($q->rowCount()!==1)throw new RuntimeException('End-of-term cancellation failed.');
            });
    }

    /** Payment predicate only; no membership entitlement is granted by this class. */
    public function hasPaidPeriod(int $member,int $tier,?DateTimeImmutable $now=null):bool
    {
        if($member<1||$tier<1||$this->pdo->inTransaction()
            ||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)return false;
        $when=($now??new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        try{
            $q=$this->pdo->prepare("SELECT 1 FROM ac_billing_subscriptions s
                JOIN ac_billing_subscription_periods p ON p.subscription_id=s.id AND p.provider=s.provider
                JOIN ac_payment_identities i ON i.provider=p.provider AND i.payment_ref=p.payment_ref
                    AND i.kind='subscription' AND i.target_ref=s.subscription_ref
                WHERE s.member_id=? AND s.tier_id=? AND p.state='paid'
                AND ((s.state='open' AND s.cancel_at IS NULL)
                  OR (s.state='nonrenewing' AND p.expires_at<=s.cancel_at AND s.cancel_at>?))
                AND p.starts_at<=? AND p.expires_at>? LIMIT 1");
            $q->execute([$member,$tier,$when,$when,$when]);$paid=(bool)$q->fetchColumn();$q->closeCursor();
            return $paid;
        }catch(\PDOException){return false;}
    }

    private static function lockedContract(PDO $db,string $provider,string $subscription):array
    {
        $q=$db->prepare('SELECT id,amount_minor,currency,state,cancel_at FROM ac_billing_subscriptions
            WHERE provider=? AND subscription_ref=? FOR UPDATE');
        $q->execute([$provider,$subscription]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!is_array($row)||!in_array($row['state'],['open','nonrenewing','canceled'],true)
            ||($row['state']==='open'&&$row['cancel_at']!==null)
            ||($row['state']==='nonrenewing'&&!is_string($row['cancel_at'])))
            throw new RuntimeException('Subscription contract missing or invalid.');
        return $row;
    }

    private static function validateContract(int $member,int $tier,int $amount,string $currency):void
    {
        if($member<1||$tier<1||$amount<1||$amount>999999999999
            ||preg_match('/^[A-Z]{3}$/D',$currency)!==1)
            throw new RuntimeException('Invalid subscription contract.');
    }

    private static function insertContract(PDO $db,string $provider,string $subscription,
        int $member,int $tier,int $amount,string $currency):void
    {
        $q=$db->prepare("INSERT INTO ac_billing_subscriptions
            (provider,subscription_ref,member_id,tier_id,amount_minor,currency,state) VALUES (?,?,?,?,?,?,'open')");
        $q->execute([$provider,$subscription,$member,$tier,$amount,$currency]);
        if($q->rowCount()!==1)throw new RuntimeException('Subscription not registered.');
    }

    private static function insertPeriod(PDO $db,string $provider,string $subscription,string $payment,
        string $starts,string $expires,?int $amount,?string $currency):void
    {
        $contract=self::lockedContract($db,$provider,$subscription);
        if($contract['state']!=='open')throw new RuntimeException('Subscription is canceled.');
        if($amount!==null&&((string)$contract['amount_minor']!==(string)$amount
            ||$contract['currency']!==$currency))
            throw new RuntimeException('Subscription amount or currency mismatch.');
        $q=$db->prepare('SELECT 1 FROM ac_billing_subscription_periods
            WHERE subscription_id=? AND starts_at<? AND expires_at>? LIMIT 1 FOR UPDATE');
        $q->execute([$contract['id'],$expires,$starts]);$overlap=$q->fetchColumn();$q->closeCursor();
        if($overlap)throw new RuntimeException('Overlapping subscription period.');
        PaymentIdentity::claim($db,$provider,$payment,'subscription',$subscription);
        $q=$db->prepare("INSERT INTO ac_billing_subscription_periods
            (subscription_id,provider,payment_ref,starts_at,expires_at,state) VALUES (?,?,?,?,?,'pending')");
        $q->execute([$contract['id'],$provider,$payment,$starts,$expires]);
        if($q->rowCount()!==1)throw new RuntimeException('Subscription period not registered.');
    }

    private function idle():void
    {
        if($this->pdo->inTransaction()||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)
            throw new RuntimeException('Subscription registration requires idle exception-mode PDO.');
    }

    private static function identity(string $provider,string $ref):void
    {
        if(!preg_match('/^[a-z][a-z0-9_-]{1,39}$/D',$provider)
            ||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,189}$/D',$ref))
            throw new RuntimeException('Invalid subscription identity.');
    }

    private static function period(string $starts,string $expires):void
    {
        $utc=new DateTimeZone('UTC');
        $a=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$starts,$utc);
        $b=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$expires,$utc);
        if(!$a||!$b||$a->format('Y-m-d H:i:s')!==$starts||$b->format('Y-m-d H:i:s')!==$expires
            ||$b<=$a||$b->getTimestamp()-$a->getTimestamp()>366*86400)
            throw new RuntimeException('Invalid bounded UTC subscription period.');
    }
}
