<?php

declare(strict_types=1);

/**
 * Disposable MySQL integration for verified payment event identity.
 * Never configure this command against an installed/customer database.
 */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Billing\WebhookInbox;
use AdultCore\Billing\PurchaseLifecycle;
use AdultCore\Billing\BillingAdapterIngress;
use AdultCore\Database\Schema;

if (getenv('AC_TEST_DB_CONFIRM') !== 'YES_THIS_IS_A_DISPOSABLE_DATABASE') {
    fwrite(STDERR, "Refusing billing integration test without disposable-database confirmation.\n");
    exit(2);
}
$host=getenv('AC_TEST_DB_HOST') ?: '127.0.0.1';
$port=getenv('AC_TEST_DB_PORT') ?: '3306';
$name=getenv('AC_TEST_DB_NAME');
$user=getenv('AC_TEST_DB_USER');
$pass=getenv('AC_TEST_DB_PASSWORD');
if (!is_string($name) || !is_string($user) || !is_string($pass)
    || $name === '' || $user === '' || !ctype_digit((string)$port)
    || (int)$port < 1 || (int)$port > 65535) {
    throw new RuntimeException('Disposable billing test database credentials invalid.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
Schema::assertFresh($pdo);
$checks=0;
$check=static function(bool $ok, string $message)use(&$checks):void {
    if(!$ok)throw new RuntimeException('Billing test failed: '.$message);
    ++$checks;
};
$refuse=static function(callable $fn,string $message)use($check):void {
    try{$fn();}catch(RuntimeException){$check(true,$message);return;}
    throw new RuntimeException('Billing test failed: '.$message);
};
try{
    WebhookInbox::migrate($pdo);
    $inbox=new WebhookInbox($pdo);
    $event='sandbox_evt_123456';
    $hash=hash('sha256', 'immutable simulated payment payload');
    $different=hash('sha256', 'different payload');
    $check($inbox->recordVerified('sandbox',$event,'payment.confirmed',$hash),
        'First verified event inserted');
    $check(!$inbox->recordVerified('sandbox',$event,'payment.confirmed',$hash),
        'Exact verified retry is idempotent');
    $refuse(static fn()=> $inbox->recordVerified('sandbox',$event,'payment.refunded',$hash),
        'Conflicting event type rejected');
    $refuse(static fn()=> $inbox->recordVerified('sandbox',$event,'payment.confirmed',$different),
        'Conflicting payload digest rejected');
    $check($inbox->recordVerified('other_provider',$event,'payment.confirmed',$different),
        'Independent provider event namespace');
    // Existing schema may be case-insensitive. A distinct provider event
    // identifier must never be acknowledged as an exact retry.
    $refuse(static fn()=> $inbox->recordVerified('sandbox',strtoupper($event),'payment.confirmed',$hash),
        'Case-colliding event ID fails closed');
    $refuse(static fn()=> $inbox->recordVerified(str_repeat('p',41),$event,'payment.confirmed',$hash),
        'Provider ID exceeding database column rejected before INSERT IGNORE');
    $check((int)$pdo->query('SELECT COUNT(*) FROM ac_billing_events')->fetchColumn() === 2,
        'Only distinct verified events persisted');
    $row=$pdo->query("SELECT event_type,payload_sha256 FROM ac_billing_events WHERE provider='sandbox'")
        ->fetch(PDO::FETCH_ASSOC);
    $check(is_array($row) && $row['event_type']==='payment.confirmed'
        && $row['payload_sha256']===$hash, 'Conflicting retry never mutates stored event');
    foreach([
        ["sandbox\ninjection",$event,'payment.confirmed',$hash],
        ['sandbox',"bad\nid",'payment.confirmed',$hash],
        ['sandbox',$event,"payment\nconfirmed",$hash],
        ['sandbox',$event,'payment.confirmed','not-a-digest'],
    ] as [$provider,$eventId,$type,$digest]){
        $refuse(static fn()=> $inbox->recordVerified($provider,$eventId,$type,$digest),
            'Unsafe metadata rejected');
    }
    // A synthetic projection table is isolated from real membership and
    // payment records. Prove atomic rollback and retry before using any adapter.
    $pdo->exec("CREATE TABLE ac_billing_test_effects (id INT PRIMARY KEY, applied INT NOT NULL) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO ac_billing_test_effects VALUES (1,0)");
    $readEffects=static fn():int=>(int)$pdo->query('SELECT applied FROM ac_billing_test_effects WHERE id=1')->fetchColumn();
    $effect=static function(PDO $db):void {
        $db->exec('UPDATE ac_billing_test_effects SET applied=applied+1 WHERE id=1');
    };
    $atomicEvent='sandbox_atomic_evt_123456';
    $receiptCount=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM ac_billing_events')->fetchColumn();
    $before=$receiptCount();
    $refuse(static fn()=> $inbox->recordAndApplyVerified('sandbox',$atomicEvent,'payment.confirmed',$hash,
        static function(PDO $db)use($effect):void {
            $effect($db);
            throw new RuntimeException('Synthetic failure before projection completion.');
        }), 'Failed projection refused');
    $check(!$pdo->inTransaction()&&$readEffects()===0&&$receiptCount()===$before,
        'Failed projection rolls back both event and local effects');
    $check($inbox->recordAndApplyVerified('sandbox',$atomicEvent,'payment.confirmed',$hash,$effect),
        'Retry succeeds after rollback');
    $check(!$pdo->inTransaction()&&$readEffects()===1&&$receiptCount()===$before+1,
        'New verified event commits receipt and effect together');
    $check(!$inbox->recordAndApplyVerified('sandbox',$atomicEvent,'payment.confirmed',$hash,$effect),
        'Exact retry does not repeat projection');
    $refuse(static fn()=> $inbox->recordAndApplyVerified('sandbox',$atomicEvent,'payment.refunded',$hash,$effect),
        'Conflicting replay does not apply projection');
    $check(!$inbox->recordAndApplyVerified('sandbox',$event,'payment.confirmed',$hash,$effect),
        'Existing receipt-only events are not re-applied');
    $pdo->beginTransaction();
    try {
        $refuse(static fn()=> $inbox->recordAndApplyVerified('sandbox','nested_evt','payment.confirmed',$hash,$effect),
            'Nested caller transaction refused');
        $check($pdo->inTransaction(),'Refusal preserves caller-owned transaction');
    } finally {
        $pdo->rollBack();
    }
    $check($readEffects()===1&&$receiptCount()===$before+1,'Duplicate/conflicting/nested requests do not mutate state');
    PurchaseLifecycle::migrate($pdo);
    $purchases=new PurchaseLifecycle($pdo);
    $purchases->register('sandbox','order-1','payment-1',17,42,1299,'USD');
    $purchases->register('sandbox','order-2','payment-2',18,43,1599,'USD');
    $state=static function(string $order)use($pdo):string{
        $q=$pdo->prepare('SELECT state FROM ac_purchase_intents WHERE provider=? AND order_ref=?');
        $q->execute(['sandbox',$order]);return (string)$q->fetchColumn();
    };
    $check($state('order-1')==='pending','Registered purchase does not imply payment');
    $refuse(static fn()=> $purchases->register('sandbox','order-other','payment-1',19,44,1299,'USD'),
        'One provider payment cannot be bound to multiple purchase intents');
    $n=$receiptCount();
    foreach([
        ['order-1','payment-2',1299,'USD'],
        ['order-1','payment-1',1298,'USD'],
        ['order-1','payment-1',1299,'EUR'],
        ['ORDER-1','payment-1',1299,'USD'],
    ] as [$order,$payment,$amount,$currency]){
        $refuse(static fn()=> $purchases->applyVerified('sandbox','purchase-mismatch','payment.confirmed',$hash,
            $order,$payment,$amount,$currency),'Purchase identity or amount mismatch denied');
    }
    $check($receiptCount()===$n&&$state('order-1')==='pending','Mismatched events roll back receipts and preserve state');
    $check($purchases->applyVerified('sandbox','purchase-confirm','payment.confirmed',$hash,'order-1','payment-1',1299,'USD')
        &&$state('order-1')==='paid','Matching verified confirmation recorded');
    $check(!$purchases->applyVerified('sandbox','purchase-confirm','payment.confirmed',$hash,'order-1','payment-1',1299,'USD'),
        'Exact confirmation retry is idempotent');
    $check($purchases->applyVerified('sandbox','purchase-refund','payment.refunded',$hash,'order-1','payment-1',1299,'USD')
        &&$state('order-1')==='refunded','Verified refund revokes purchase state');
    $check($purchases->applyVerified('sandbox','purchase-late-confirm','payment.confirmed',$hash,'order-1','payment-1',1299,'USD')
        &&$state('order-1')==='refunded','Late confirmation cannot reverse refund');
    $check($purchases->applyVerified('sandbox','purchase-chargeback','payment.chargeback',$hash,'order-1','payment-1',1299,'USD')
        &&$state('order-1')==='chargeback','Chargeback takes precedence over refund');
    $check($purchases->applyVerified('sandbox','purchase-late-refund','payment.refunded',$hash,'order-1','payment-1',1299,'USD')
        &&$state('order-1')==='chargeback','Late refund does not downgrade chargeback');
    $check($state('order-2')==='pending','Other purchase unaffected');
    $check($purchases->applyVerified('sandbox','purchase-failed','payment.failed',$hash,'order-2','payment-2',1599,'USD')
        &&$state('order-2')==='failed','Failure blocks payment attempt');
    $check($purchases->applyVerified('sandbox','purchase-failed-late','payment.confirmed',$hash,'order-2','payment-2',1599,'USD')
        &&$state('order-2')==='failed','Failed attempt cannot be revived by delayed confirmation');
    \AdultCore\Billing\SubscriptionLifecycle::migrate($pdo);
    $subscriptions=new \AdultCore\Billing\SubscriptionLifecycle($pdo);
    $subscriptions->register('sandbox','sub-1',17,2,999,'USD');
    $subscriptions->register('sandbox','sub-2',18,2,999,'USD');
    $start='2026-01-01 00:00:00';$end='2026-02-01 00:00:00';$renew='2026-03-01 00:00:00';
    $now=new DateTimeImmutable('2026-01-15T00:00:00Z');
    $next=new DateTimeImmutable('2026-02-15T00:00:00Z');
    $subscriptions->registerPeriod('sandbox','sub-1','invoice-1',$start,$end);
    $check(!$subscriptions->hasPaidPeriod(17,2,$now),'Pending subscription denies access');
    $refuse(static fn()=> $subscriptions->registerPeriod('sandbox','sub-1','overlap',$start,$renew),'Overlapping period refused');
    $refuse(static fn()=> $subscriptions->registerPeriod('sandbox','sub-2','invoice-1',$start,$end),'Duplicate payment across contracts refused');
    $refuse(static fn()=> $subscriptions->registerPeriod('sandbox','sub-1','bad-date','2026-02-30 00:00:00',$renew),'Invalid UTC date refused');
    $n=$receiptCount();
    $refuse(static fn()=> $subscriptions->applyVerifiedPeriod('sandbox','sub-mismatch','subscription.payment.confirmed',$hash,'sub-1','invoice-1',$start,$end,998,'USD'),'Mismatched amount refused');
    $check($receiptCount()===$n&&!$subscriptions->hasPaidPeriod(17,2,$now),'Mismatch leaves neither receipt nor access');
    $apply=static fn(string $event,string $type,string $payment,string $from,string $until)=>
        $subscriptions->applyVerifiedPeriod('sandbox',$event,'subscription.payment.'.$type,$hash,'sub-1',$payment,$from,$until,999,'USD');
    $check($apply('sub-confirm','confirmed','invoice-1',$start,$end)&&$subscriptions->hasPaidPeriod(17,2,$now),'Confirmed period grants payment predicate');
    $check(!$apply('sub-confirm','confirmed','invoice-1',$start,$end),'Exact event retry idempotent');
    $check(!$subscriptions->hasPaidPeriod(18,2,$now)&&!$subscriptions->hasPaidPeriod(17,3,$now),'Member and tier isolation');
    $check(!$subscriptions->hasPaidPeriod(17,2,new DateTimeImmutable('2026-02-01T00:00:00Z')),'Expiry boundary exclusive');
    $subscriptions->registerPeriod('sandbox','sub-1','invoice-2',$end,$renew);
    $check(!$subscriptions->hasPaidPeriod(17,2,$next),'Unpaid renewal denied');
    $check($apply('sub-renew','confirmed','invoice-2',$end,$renew)&&$subscriptions->hasPaidPeriod(17,2,$next),'Confirmed renewal grants only its paid period');
    $check($apply('sub-refund','refunded','invoice-1',$start,$end)&&!$subscriptions->hasPaidPeriod(17,2,$now)
        &&$subscriptions->hasPaidPeriod(17,2,$next),'Refund affects its own period only');
    $check($apply('sub-late','confirmed','invoice-1',$start,$end)&&!$subscriptions->hasPaidPeriod(17,2,$now),'Late confirmation cannot revive refund');
    $check($apply('sub-chargeback','chargeback','invoice-2',$end,$renew)&&!$subscriptions->hasPaidPeriod(17,2,$next),'Chargeback denies renewal');
    $subscriptions->registerPeriod('sandbox','sub-1','invoice-3',$renew,'2026-04-01 00:00:00');
    $check($subscriptions->applyVerifiedCancellation('sandbox','sub-cancel',$hash,'sub-1'),'Verified immediate cancellation');
    $check($apply('sub-post-cancel','confirmed','invoice-3',$renew,'2026-04-01 00:00:00')
        &&!$subscriptions->hasPaidPeriod(17,2,new DateTimeImmutable('2026-03-15T00:00:00Z')),'Cancellation cannot be revived');
    $refuse(static fn()=> $subscriptions->registerPeriod('sandbox','sub-1','invoice-4','2026-04-01 00:00:00','2026-05-01 00:00:00'),'Canceled contract rejects additional periods');
    $subscriptions->registerPeriod('sandbox','sub-2','invoice-other',$start,$end);
    $check($subscriptions->applyVerifiedPeriod('sandbox','sub-other','subscription.payment.confirmed',$hash,'sub-2','invoice-other',$start,$end,999,'USD')
        &&$subscriptions->hasPaidPeriod(18,2,$now),'Unrelated contract remains independent');
    $pdo->beginTransaction();
    try{$check(!$subscriptions->hasPaidPeriod(18,2,$now),'Stale transaction denies subscription predicate');}
    finally{$pdo->rollBack();}
    // End-of-term cancellation preserves only the final verified paid
    // period; neither pre-registered nor already paid future periods extend it.
    $subscriptions->register('sandbox','sub-term',19,3,999,'USD');
    $subscriptions->registerPeriod('sandbox','sub-term','term-invoice-1',$start,$end);
    $subscriptions->registerPeriod('sandbox','sub-term','term-invoice-2',$end,$renew);
    $subscriptions->registerPeriod('sandbox','sub-term','term-invoice-3',$renew,'2026-04-01 00:00:00');
    $term=static fn(string $event,string $type,string $payment,string $from,string $until)=>
        $subscriptions->applyVerifiedPeriod('sandbox',$event,'subscription.payment.'.$type,$hash,
            'sub-term',$payment,$from,$until,999,'USD');
    $schedule=static fn(string $event,string $payment,string $from,string $until)=>
        $subscriptions->applyVerifiedEndOfTerm('sandbox',$event,$hash,'sub-term',$payment,$from,$until);
    $before=$receiptCount();
    $refuse(static fn()=> $schedule('term-pending','term-invoice-1',$start,$end),'Unpaid period cannot establish final paid term');
    $check($receiptCount()===$before,'Rejected end-of-term event rolled back receipt');
    $term('term-paid-1','confirmed','term-invoice-1',$start,$end);
    $term('term-paid-2','confirmed','term-invoice-2',$end,$renew);
    $refuse(static fn()=> $schedule('term-wrong','term-invoice-1',$start,$renew),'Wrong final invoice expiry rejected');
    $check($schedule('term-cancel','term-invoice-1',$start,$end),'Verified end-of-term cancellation accepted');
    $check(!$schedule('term-cancel','term-invoice-1',$start,$end),'Exact cancellation retry idempotent');
    $check($subscriptions->hasPaidPeriod(19,3,$now),'Already paid final term retained');
    $check(!$subscriptions->hasPaidPeriod(19,3,new DateTimeImmutable('2026-02-01T00:00:00Z'))
        &&!$subscriptions->hasPaidPeriod(19,3,$next),'Cutoff excludes even previously confirmed future period');
    $refuse(static fn()=> $schedule('term-extend','term-invoice-2',$end,$renew),'Conflicting cancellation cutoff cannot extend access');
    $refuse(static fn()=> $subscriptions->registerPeriod('sandbox','sub-term','term-invoice-4','2026-04-01 00:00:00','2026-05-01 00:00:00'),'Nonrenewing contract refuses new invoice');
    $term('term-late-confirm','confirmed','term-invoice-3',$renew,'2026-04-01 00:00:00');
    $check(!$subscriptions->hasPaidPeriod(19,3,new DateTimeImmutable('2026-03-15T00:00:00Z')),'Delayed confirmation cannot extend canceled term');
    $term('term-refund','refunded','term-invoice-1',$start,$end);
    $check(!$subscriptions->hasPaidPeriod(19,3,$now),'Refund still revokes final paid term');
    $subscriptions->register('sandbox','sub-immediate',20,3,999,'USD');
    $subscriptions->registerPeriod('sandbox','sub-immediate','immediate-invoice',$start,$end);
    $subscriptions->applyVerifiedPeriod('sandbox','immediate-paid','subscription.payment.confirmed',$hash,
        'sub-immediate','immediate-invoice',$start,$end,999,'USD');
    $subscriptions->applyVerifiedEndOfTerm('sandbox','immediate-scheduled',$hash,'sub-immediate','immediate-invoice',$start,$end);
    $check($subscriptions->hasPaidPeriod(20,3,$now),'Scheduled contract active before immediate cancellation');
    $subscriptions->applyVerifiedCancellation('sandbox','immediate-canceled',$hash,'sub-immediate');
    $check(!$subscriptions->hasPaidPeriod(20,3,$now),'Immediate cancellation overrides final term');
    \AdultCore\Billing\SubscriptionLifecycle::migrate($pdo);
    $check(!$subscriptions->hasPaidPeriod(20,3,$now)&&$subscriptions->hasPaidPeriod(18,2,$now),'Idempotent migration preserves independent contract state');
    $subscriptions->register('sandbox','cross-product',21,4,999,'USD');
    $claims=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM ac_payment_identities')->fetchColumn();
    $before=$claims();
    $refuse(static fn()=> $subscriptions->registerPeriod('sandbox','cross-product','payment-1',$start,$end),
        'Purchase payment cannot also fund a subscription');
    $refuse(static fn()=> $purchases->register('sandbox','cross-order','invoice-other',21,44,999,'USD'),
        'Subscription payment cannot also fund a purchase');
    $check($claims()===$before,'Cross-product conflict preserves original claims');
    $refuse(static fn()=> $purchases->register('sandbox','order-1','unused-payment',21,44,999,'USD'),
        'Duplicate order rolls back newly claimed payment');
    $check($claims()===$before,'Failed purchase insert leaves no orphan claim');
    $subscriptions->registerPeriod('sandbox','cross-product','unused-payment',$start,$end);
    $check($claims()===$before+1,'Rolled back claim remains available to valid registration');
    $purchases->register('other_provider','independent-order','payment-1',21,44,999,'USD');
    $check($claims()===$before+2,'Independent provider payment namespace');
    $before=$claims();
    \AdultCore\Billing\PaymentIdentity::migrate($pdo);
    $check($claims()===$before,'Payment registry migration is idempotent');
    $pdo->exec("DELETE FROM ac_payment_identities WHERE provider='sandbox' AND payment_ref='invoice-other'");
    $check(!$subscriptions->hasPaidPeriod(18,2,$now),'Missing registry claim denies paid subscription');
    \AdultCore\Billing\PaymentIdentity::migrate($pdo);
    $check($subscriptions->hasPaidPeriod(18,2,$now),'Unambiguous historical claim restored by explicit migration');

    // Exercise the real canonical adapter dispatcher against persistent
    // ledgers. These are synthetic signed-boundary fixtures, never evidence
    // of an external processor or merchant acceptance.
    $adapter=new BillingAdapterIngress($pdo);
    $adapterEvent=static function(string $type,string $id,array $fields):array{
        return ['event_id'=>$id,'type'=>$type]+$fields+['occurred_at'=>1796360000];
    };
    $adapterHash=static fn(array $event):string=>hash('sha256',json_encode($event,JSON_THROW_ON_ERROR));
    $purchaseFields=[
        'order_ref'=>'adapter-order-1','payment_ref'=>'adapter-payment-1',
        'member_id'=>31,'content_id'=>71,'amount_minor'=>2499,'currency'=>'USD',
    ];
    $registered=$adapterEvent('purchase.registered','adapter_purchase_registered_1',$purchaseFields);
    $check($adapter->apply('approved_processor',$registered,$adapterHash($registered)),
        'Canonical adapter purchase registration persisted');
    $check(!$adapter->apply('approved_processor',$registered,$adapterHash($registered)),
        'Canonical adapter purchase registration retry idempotent');
    $adapterState=static function(string $order)use($pdo):string{
        $q=$pdo->prepare('SELECT state FROM ac_purchase_intents WHERE provider=? AND order_ref=?');
        $q->execute(['approved_processor',$order]);return (string)$q->fetchColumn();
    };
    $check($adapterState('adapter-order-1')==='pending',
        'Canonical registration alone grants no paid purchase');
    $confirmed=$adapterEvent('payment.confirmed','adapter_purchase_confirmed_1',$purchaseFields);
    $check($adapter->apply('approved_processor',$confirmed,$adapterHash($confirmed))
        &&$adapterState('adapter-order-1')==='paid',
        'Canonical adapter confirmation commits receipt and paid state');
    $refunded=$adapterEvent('payment.refunded','adapter_purchase_refunded_1',$purchaseFields);
    $check($adapter->apply('approved_processor',$refunded,$adapterHash($refunded))
        &&$adapterState('adapter-order-1')==='refunded',
        'Canonical adapter refund revokes purchase state');

    $subscriptionFields=[
        'subscription_ref'=>'adapter-subscription-1','member_id'=>32,'tier_id'=>8,
        'amount_minor'=>1999,'currency'=>'USD',
    ];
    $registeredSub=$adapterEvent('subscription.registered','adapter_subscription_registered_1',$subscriptionFields);
    $check($adapter->apply('approved_processor',$registeredSub,$adapterHash($registeredSub)),
        'Canonical adapter subscription registration persisted');
    $periodFields=[
        'subscription_ref'=>'adapter-subscription-1','payment_ref'=>'adapter-invoice-1',
        'starts_at'=>'2026-12-01 00:00:00','expires_at'=>'2027-01-01 00:00:00',
        'amount_minor'=>1999,'currency'=>'USD',
    ];
    $periodRegistered=$adapterEvent('subscription.period.registered','adapter_period_registered_1',$periodFields);
    $check($adapter->apply('approved_processor',$periodRegistered,$adapterHash($periodRegistered)),
        'Canonical adapter pending subscription period persisted');
    $periodConfirmed=$adapterEvent('subscription.payment.confirmed','adapter_period_confirmed_1',$periodFields);
    $check($adapter->apply('approved_processor',$periodConfirmed,$adapterHash($periodConfirmed))
        &&$subscriptions->hasPaidPeriod(32,8,new DateTimeImmutable('2026-12-15T00:00:00Z')),
        'Canonical adapter paid period grants only the payment predicate');
    $nonrenewingFields=[
        'subscription_ref'=>'adapter-subscription-1','payment_ref'=>'adapter-invoice-1',
        'starts_at'=>'2026-12-01 00:00:00','expires_at'=>'2027-01-01 00:00:00',
    ];
    $nonrenewing=$adapterEvent('subscription.nonrenewing','adapter_subscription_nonrenewing_1',$nonrenewingFields);
    $check($adapter->apply('approved_processor',$nonrenewing,$adapterHash($nonrenewing))
        &&$subscriptions->hasPaidPeriod(32,8,new DateTimeImmutable('2026-12-15T00:00:00Z'))
        &&!$subscriptions->hasPaidPeriod(32,8,new DateTimeImmutable('2027-01-01T00:00:00Z')),
        'Canonical end-of-term cancellation preserves only the paid final term');
    $before=$receiptCount();
    $missing=$adapterEvent('payment.confirmed','adapter_missing_purchase_1',array_replace(
        $purchaseFields,['order_ref'=>'missing-order','payment_ref'=>'missing-payment']
    ));
    $refuse(static fn()=>$adapter->apply('approved_processor',$missing,$adapterHash($missing)),
        'Out-of-order canonical payment event refused');
    $check($receiptCount()===$before,'Rejected canonical event leaves no receipt');
    echo "Passed {$checks} disposable MySQL billing, purchase and subscription lifecycle checks.\n";

}finally{
    // Only disposable fixture tables are removed, never a real site.
    $pdo->exec('DROP TABLE IF EXISTS ac_billing_subscription_periods');
    $pdo->exec('DROP TABLE IF EXISTS ac_billing_subscriptions');
    $pdo->exec('DROP TABLE IF EXISTS ac_purchase_intents');
    $pdo->exec('DROP TABLE IF EXISTS ac_payment_identities');
    $pdo->exec('DROP TABLE IF EXISTS ac_billing_test_effects');
    $pdo->exec('DROP TABLE IF EXISTS ac_billing_events');
}
