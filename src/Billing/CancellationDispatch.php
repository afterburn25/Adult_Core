<?php
declare(strict_types=1);

namespace AdultCore\Billing;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Internal one-shot provider handoff. A durable reservation precedes any
 * network operation. A crash or ambiguous response requires reconciliation,
 * never automatic resubmission. An acknowledgement is not a verified
 * cancellation and cannot change a subscription or its entitlements.
 */
final class CancellationDispatch
{
    public function __construct(private readonly PDO $pdo,private readonly bool $enabled=false){}

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)
            throw new RuntimeException('Dispatch schema requires idle exception-mode PDO.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_cancellation_dispatch (
            subscription_id BIGINT UNSIGNED PRIMARY KEY,
            dispatch_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            reserved_at DATETIME NOT NULL, completed_at DATETIME NULL,
            UNIQUE KEY dispatch_identity(dispatch_key),
            FOREIGN KEY(subscription_id) REFERENCES ac_subscription_cancellation_requests(subscription_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /**
     * Only a reviewed site-owned adapter may consume this result. Provider
     * selection must come from trusted adapter configuration, not a request.
     * Returned subscription reference is private and must not be logged.
     * @return array{subscription_ref:string,idempotency_key:string}|null
     */
    public function reserve(int $contractId,string $provider):?array
    {
        if(!$this->ready()||$contractId<1||!preg_match('/^[a-z][a-z0-9_-]{1,39}$/D',$provider))return null;
        $this->pdo->beginTransaction();
        try{
            // Serialize with the verified subscription lifecycle first.
            $q=$this->pdo->prepare('SELECT subscription_ref,state,cancel_at FROM ac_billing_subscriptions
                WHERE id=? AND provider=? FOR UPDATE');
            $q->execute([$contractId,$provider]);$contract=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if(!$contract||$contract['state']!=='open'||$contract['cancel_at']!==null){
                $this->pdo->rollBack();return null;
            }
            $q=$this->pdo->prepare('SELECT 1 FROM ac_subscription_cancellation_requests WHERE subscription_id=? FOR UPDATE');
            $q->execute([$contractId]);$requested=(bool)$q->fetchColumn();$q->closeCursor();
            if(!$requested){$this->pdo->rollBack();return null;}
            $q=$this->pdo->prepare('SELECT 1 FROM ac_cancellation_dispatch WHERE subscription_id=? FOR UPDATE');
            $q->execute([$contractId]);$reserved=(bool)$q->fetchColumn();$q->closeCursor();
            if($reserved){$this->pdo->rollBack();return null;}
            $key=bin2hex(random_bytes(32));
            $q=$this->pdo->prepare("INSERT INTO ac_cancellation_dispatch
                (subscription_id,dispatch_key,state,reserved_at) VALUES (?,?,'reserved',UTC_TIMESTAMP())");
            $q->execute([$contractId,$key]);
            if($q->rowCount()!==1)throw new RuntimeException('Cancellation dispatch reservation failed.');
            $this->pdo->commit();
            return ['subscription_ref'=>$contract['subscription_ref'],'idempotency_key'=>$key];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /**
     * Record an adapter's transport outcome only. Neither outcome unlocks
     * another send, or records a cancellation. Reconcile externally against
     * verified provider records; use SubscriptionLifecycle for confirmation.
     */
    public function complete(int $contractId,string $key,bool $acknowledged):bool
    {
        if(!$this->ready()||$contractId<1||!preg_match('/^[a-f0-9]{64}$/D',$key))return false;
        $state=$acknowledged?'acknowledged':'uncertain';
        $q=$this->pdo->prepare("UPDATE ac_cancellation_dispatch SET state=?,completed_at=UTC_TIMESTAMP()
            WHERE subscription_id=? AND dispatch_key=? AND state='reserved'");
        $q->execute([$state,$contractId,$key]);
        return $q->rowCount()===1;
    }

    private function ready():bool
    {
        return $this->enabled&&!$this->pdo->inTransaction()
            &&$this->pdo->getAttribute(PDO::ATTR_ERRMODE)===PDO::ERRMODE_EXCEPTION;
    }
}
