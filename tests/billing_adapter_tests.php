<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Billing\SignedBillingEvent;
$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{
    if(!$ok)throw new RuntimeException('Billing adapter regression: '.$message);
    ++$checks;
};
$refuse=static function(callable $action,string $message)use($check):void{
    try{$action();}catch(RuntimeException){$check(true,$message);return;}
    throw new RuntimeException('Billing adapter regression: '.$message);
};
$now=1796360000;$timestamp=(string)$now;$secret=str_repeat('ab',32);
$verify=static function(array $event,?string $useSecret=null,?string $useTimestamp=null,
    ?int $useNow=null)use($secret,$timestamp,$now):array{
    $useSecret??=$secret;$useTimestamp??=$timestamp;$useNow??=$now;
    $body=json_encode($event,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $key=hex2bin($useSecret);
    $signature=is_string($key)?'sha256='.hash_hmac('sha256',$useTimestamp.'.'.$body,$key):'sha256='.str_repeat('0',64);
    return SignedBillingEvent::verify($body,$useTimestamp,$signature,$useSecret,$useNow);
};
$purchase=[
    'event_id'=>'evt_purchase_registered_001','type'=>'purchase.registered',
    'order_ref'=>'order-001','payment_ref'=>'payment-001','member_id'=>17,'content_id'=>42,
    'amount_minor'=>1299,'currency'=>'USD','occurred_at'=>$now-10,
];
$check($verify($purchase)===$purchase,'valid purchase registration envelope accepted');
$types=[
    'payment.confirmed','payment.failed','payment.refunded','payment.chargeback',
];
foreach($types as $index=>$type){
    $event=$purchase;$event['event_id']='evt_purchase_lifecycle_'.($index+1);$event['type']=$type;
    $check($verify($event)['type']===$type,'purchase lifecycle type accepted '.$type);
}
$subscription=[
    'event_id'=>'evt_subscription_registered_001','type'=>'subscription.registered',
    'subscription_ref'=>'subscription-001','member_id'=>17,'tier_id'=>2,
    'amount_minor'=>999,'currency'=>'USD','occurred_at'=>$now-10,
];
$check($verify($subscription)===$subscription,'valid subscription registration accepted');
$period=[
    'event_id'=>'evt_subscription_period_001','type'=>'subscription.period.registered',
    'subscription_ref'=>'subscription-001','payment_ref'=>'invoice-001',
    'starts_at'=>'2026-12-01 00:00:00','expires_at'=>'2027-01-01 00:00:00',
    'amount_minor'=>999,'currency'=>'USD','occurred_at'=>$now-10,
];
$check($verify($period)===$period,'valid subscription period registration accepted');
foreach(['confirmed','failed','refunded','chargeback'] as $index=>$decision){
    $event=$period;$event['event_id']='evt_subscription_payment_'.($index+1);
    $event['type']='subscription.payment.'.$decision;
    $check($verify($event)['type']===$event['type'],'subscription lifecycle type accepted '.$decision);
}
$canceled=[
    'event_id'=>'evt_subscription_canceled_001','type'=>'subscription.canceled',
    'subscription_ref'=>'subscription-001','occurred_at'=>$now-10,
];
$check($verify($canceled)===$canceled,'immediate cancellation accepted');
$nonrenewing=[
    'event_id'=>'evt_subscription_nonrenew_001','type'=>'subscription.nonrenewing',
    'subscription_ref'=>'subscription-001','payment_ref'=>'invoice-001',
    'starts_at'=>'2026-12-01 00:00:00','expires_at'=>'2027-01-01 00:00:00',
    'occurred_at'=>$now-10,
];
$check($verify($nonrenewing)===$nonrenewing,'end-of-term cancellation accepted');

$bad=$purchase;$bad['unexpected']='value';
$refuse(static fn()=>$verify($bad),'extra fields refused');
$bad=$purchase;$bad['amount_minor']=0;
$refuse(static fn()=>$verify($bad),'zero amount refused');
$bad=$purchase;$bad['currency']='usd';
$refuse(static fn()=>$verify($bad),'noncanonical currency refused');
$bad=$purchase;$bad['occurred_at']=$now-86401;
$refuse(static fn()=>$verify($bad),'stale event refused');
$bad=$period;$bad['expires_at']='2026-11-30 00:00:00';
$refuse(static fn()=>$verify($bad),'reversed subscription period refused');
$bad=$period;$bad['starts_at']='2026-02-30 00:00:00';
$refuse(static fn()=>$verify($bad),'invalid UTC date refused');
$refuse(static fn()=>$verify($purchase,str_repeat('a',62)),'short secret refused');
$refuse(static fn()=>$verify($purchase,$secret,(string)($now-301),$now),'stale envelope refused');
$body=json_encode($purchase,JSON_THROW_ON_ERROR);
$refuse(static fn()=>SignedBillingEvent::verify(
    $body,$timestamp,'sha256='.str_repeat('0',64),$secret,$now
),'wrong signature refused');

$root=dirname(__DIR__);
$controller=(string)file_get_contents($root.'/src/Http/BillingWebhookController.php');
$route=(string)file_get_contents($root.'/public/index.php');
$gitignore=(string)file_get_contents($root.'/.gitignore');
$check(str_contains($controller,'config/payment-adapter.php')
    &&str_contains($controller,'BillingSchema::installed')
    &&str_contains($controller,'SignedBillingEvent::verify')
    &&str_contains($controller,"hash('sha256',\$body)")
    &&str_contains($controller,'secureRequest')
    &&str_contains($controller,"DIRECTORY_SEPARATOR==='/'")
    &&str_contains($controller,"['dev','ino','mode','nlink','size','mtime','ctime']")
    &&str_contains($controller,"http_response_code(409)")
    &&str_contains($controller,"http_response_code(503)")
    &&str_contains($controller,"header('Retry-After: 60')")
    &&str_contains($controller,'billing event rejected'),
    'installed controller is HTTPS-only, private-custody/schema-gated, signed and failure-redacted');
$check(str_contains($route,"'/webhooks/billing'")
    &&str_contains($gitignore,'/config/payment-adapter.php')
    &&!file_exists($root.'/config/payment-adapter.php'),
    'billing adapter route is registered but private configuration remains absent and ignored');

echo "Passed {$checks} generic billing adapter contract checks.\n";
