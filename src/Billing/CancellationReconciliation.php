<?php
declare(strict_types=1);

namespace AdultCore\Billing;

use PDO;
use RuntimeException;

/**
 * Read-only operational queue plus a verified reconciliation boundary.
 * No processor transport, no automatic resend, no browser access.
 * A reviewed adapter independently verifies the provider's response,
 * account, contract, payment and cancellation semantics before applying it.
 */
final class CancellationReconciliation
{
    public function __construct(private readonly PDO $pdo,private readonly bool $enabled=false){}

    /**
     * Bounded keyset page of unresolved requests for a configured provider.
     * Local IDs only; never include provider subscription references or
     * dispatch keys in operational listings.
     */
    public function unresolved(string $provider,int $after=0,int $limit=50):?array
    {
        if(!$this->ready()||!self::provider($provider)||$after<0||$limit<1||$limit>100)return null;
        try{
            $q=$this->pdo->prepare("SELECT s.id AS contract_id,r.requested_at,d.state AS dispatch_state,
                d.reserved_at,d.completed_at
                FROM ac_subscription_cancellation_requests r
                JOIN ac_billing_subscriptions s ON s.id=r.subscription_id
                LEFT JOIN ac_cancellation_dispatch d ON d.subscription_id=s.id
                WHERE s.provider=? AND s.id>? AND s.state='open' AND s.cancel_at IS NULL
                ORDER BY s.id ASC LIMIT ".($limit+1));
            $q->execute([$provider,$after]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
            $more=count($rows)>$limit;
            if($more)array_pop($rows);
            $items=[];
            foreach($rows as $row){
                $state=match($row['dispatch_state']){
                    null=>'not_dispatched',
                    'reserved'=>'reserved_needs_reconciliation',
                    'acknowledged'=>'awaiting_verified_confirmation',
                    'uncertain'=>'uncertain_needs_reconciliation',
                    default=>'invalid_needs_review',
                };
                $items[]=['contract_id'=>(int)$row['contract_id'],'requested_at'=>$row['requested_at'],
                    'status'=>$state,'reserved_at'=>$row['reserved_at'],'completed_at'=>$row['completed_at']];
            }
            return ['items'=>$items,'next'=>$more?(int)$items[count($items)-1]['contract_id']:null];
        }catch(\PDOException){return null;}
    }

    /**
     * A trusted adapter may privately retrieve immutable identity to query
     * its own provider. This operation is read-only and cannot authorize
     * resending a cancellation. Never expose these values to customers/logs.
     */
    public function identity(int $contractId,string $provider):?array
    {
        if(!$this->ready()||$contractId<1||!self::provider($provider))return null;
        $q=$this->pdo->prepare("SELECT s.subscription_ref,d.dispatch_key FROM ac_billing_subscriptions s
            JOIN ac_cancellation_dispatch d ON d.subscription_id=s.id
            WHERE s.id=? AND s.provider=? AND d.state IN ('reserved','acknowledged','uncertain') LIMIT 1");
        $q->execute([$contractId,$provider]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!is_array($row)||!is_string($row['subscription_ref'])||!is_string($row['dispatch_key'])
            ||!preg_match('/^[a-f0-9]{64}$/D',$row['dispatch_key']))return null;
        return ['subscription_ref'=>$row['subscription_ref'],'dispatch_key'=>$row['dispatch_key']];
    }

    /**
     * Apply a verified provider result for the exact reserved contract.
     * Transport acknowledgments and negative/ambiguous lookup results must
     * NOT call this method. Existing lifecycle atomically records the event
     * and entitlement change. Resolution is derived from that committed
     * contract, so a crash cannot leave a separate false confirmation.
     */
    public function confirmEndOfTerm(int $contractId,string $provider,string $key,string $subscription,
        string $event,string $hash,string $payment,string $starts,string $expires):bool
    {
        $this->assertIdentity($contractId,$provider,$key,$subscription);
        (new SubscriptionLifecycle($this->pdo))->applyVerifiedEndOfTerm($provider,$event,$hash,$subscription,$payment,$starts,$expires);
        return $this->confirmed($contractId,$provider,$expires);
    }

    public function confirmImmediate(int $contractId,string $provider,string $key,string $subscription,
        string $event,string $hash):bool
    {
        $this->assertIdentity($contractId,$provider,$key,$subscription);
        (new SubscriptionLifecycle($this->pdo))->applyVerifiedCancellation($provider,$event,$hash,$subscription);
        return $this->confirmed($contractId,$provider,null);
    }

    private function confirmed(int $contractId,string $provider,?string $expires):bool
    {
        $q=$this->pdo->prepare('SELECT state,cancel_at FROM ac_billing_subscriptions WHERE id=? AND provider=?');
        $q->execute([$contractId,$provider]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        return is_array($row)&&($row['state']==='canceled'
            ||($expires!==null&&$row['state']==='nonrenewing'&&$row['cancel_at']===$expires));
    }

    private function assertIdentity(int $id,string $provider,string $key,string $subscription):void
    {
        $identity=$this->identity($id,$provider);
        if($identity===null||!hash_equals($identity['dispatch_key'],$key)
            ||!hash_equals($identity['subscription_ref'],$subscription))
            throw new RuntimeException('Verified cancellation reconciliation identity mismatch.');
    }

    private function ready():bool
    {
        return $this->enabled&&!$this->pdo->inTransaction()
            &&$this->pdo->getAttribute(PDO::ATTR_ERRMODE)===PDO::ERRMODE_EXCEPTION;
    }

    private static function provider(string $value):bool
    {
        return preg_match('/^[a-z][a-z0-9_-]{1,39}$/D',$value)===1;
    }
}
