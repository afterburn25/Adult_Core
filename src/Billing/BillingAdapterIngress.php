<?php

declare(strict_types=1);

namespace AdultCore\Billing;

use PDO;
use RuntimeException;

/** Applies one already-authenticated canonical adapter event to the local ledger. */
final class BillingAdapterIngress
{
    public function __construct(private readonly PDO $pdo){}

    /** @param array<string,mixed> $event */
    public function apply(string $provider,array $event,string $payloadHash):bool
    {
        if(preg_match('/^[a-z][a-z0-9_-]{1,39}$/D',$provider)!==1
            ||preg_match('/^[a-f0-9]{64}$/D',$payloadHash)!==1
            ||!is_string($event['type']??null)||!is_string($event['event_id']??null))
            throw new RuntimeException('Billing adapter event unavailable.');
        $type=$event['type'];$id=$event['event_id'];
        $purchases=new PurchaseLifecycle($this->pdo);
        $subscriptions=new SubscriptionLifecycle($this->pdo);
        return match($type){
            'purchase.registered'=>$purchases->registerVerified(
                $provider,$id,$payloadHash,$event['order_ref'],$event['payment_ref'],
                $event['member_id'],$event['content_id'],$event['amount_minor'],$event['currency']
            ),
            'payment.confirmed','payment.failed','payment.refunded','payment.chargeback'=>
                $purchases->applyVerified(
                    $provider,$id,$type,$payloadHash,$event['order_ref'],$event['payment_ref'],
                    $event['amount_minor'],$event['currency']
                ),
            'subscription.registered'=>$subscriptions->registerVerified(
                $provider,$id,$payloadHash,$event['subscription_ref'],$event['member_id'],
                $event['tier_id'],$event['amount_minor'],$event['currency']
            ),
            'subscription.period.registered'=>$subscriptions->registerPeriodVerified(
                $provider,$id,$payloadHash,$event['subscription_ref'],$event['payment_ref'],
                $event['starts_at'],$event['expires_at'],$event['amount_minor'],$event['currency']
            ),
            'subscription.payment.confirmed','subscription.payment.failed',
            'subscription.payment.refunded','subscription.payment.chargeback'=>
                $subscriptions->applyVerifiedPeriod(
                    $provider,$id,$type,$payloadHash,$event['subscription_ref'],$event['payment_ref'],
                    $event['starts_at'],$event['expires_at'],$event['amount_minor'],$event['currency']
                ),
            'subscription.canceled'=>$subscriptions->applyVerifiedCancellation(
                $provider,$id,$payloadHash,$event['subscription_ref']
            ),
            'subscription.nonrenewing'=>$subscriptions->applyVerifiedEndOfTerm(
                $provider,$id,$payloadHash,$event['subscription_ref'],$event['payment_ref'],
                $event['starts_at'],$event['expires_at']
            ),
            default=>throw new RuntimeException('Billing adapter event unavailable.'),
        };
    }
}
