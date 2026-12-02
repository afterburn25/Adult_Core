<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Membership\MemberSubscriptionSummary;

$checks=0;
$ck=static function(bool $ok,string $message)use(&$checks):void{
    if (!$ok) throw new RuntimeException('Subscription overview: '.$message);
    $checks++;
};
$empty=MemberSubscriptionSummary::render([]);
$ck(str_contains($empty,'No membership records are linked to this account.')
    && str_contains($empty,'not proof of a completed payment'),
    'Empty member catalog is neutral and does not imply checkout');
$rows=[[
    'name'=>'Tier <img src=x onerror=alert(1)>',
    'status'=>'active<script>alert(1)</script>',
    'starts_at'=>'2026-01-01 00:00:00',
    'expires_at'=>'2027-01-01 00:00:00',
    'is_active'=>0,
]];
$html=MemberSubscriptionSummary::render($rows);
$ck(str_contains($html,'Tier &lt;img src=x onerror=alert(1)&gt;')
    && !str_contains($html,'<img src=x onerror=alert(1)>'),
    'Member-visible tier label is escaped');
$ck(str_contains($html,'active&lt;script&gt;alert(1)&lt;/script&gt;')
    && !str_contains($html,'<script>alert(1)</script>'),
    'Untrusted membership record status is escaped');
$ck(str_contains($html,'Disabled for access')
    && !str_contains($html,'Verified payment'),
    'Disabled tier never appears as an approved charge');
$ck(str_contains($html,'No purchases or cancellations can be made here.')
    && !str_contains($html,'license_key'),
    'Page does not expose payment actions or licensing secrets');
$now=new DateTimeImmutable('2026-06-01T00:00:00Z');
$fixture=['name'=>'Local tier','status'=>'active','is_active'=>1,
    'starts_at'=>'2026-01-01 00:00:00','expires_at'=>'2027-01-01 00:00:00'];
$ck(str_contains(MemberSubscriptionSummary::render([$fixture],$now),'Within recorded period (not access approval)'),
    'Current dates never imply entitlement');
$ck(str_contains(MemberSubscriptionSummary::render([$fixture],new DateTimeImmutable('2027-01-01T00:00:00Z')),'Recorded period has ended'),
    'Exact expiry is ended');
$ck(str_contains(MemberSubscriptionSummary::render([$fixture],new DateTimeImmutable('2025-12-31T23:59:59Z')),'Recorded period has not started'),
    'Future record remains future');
$invalid=$fixture;$invalid['starts_at']='2026-02-30 00:00:00';
$ck(str_contains(MemberSubscriptionSummary::render([$invalid],$now),'Invalid recorded period'),
    'Impossible dates are not silently normalized');
$invalid=$fixture;$invalid['expires_at']=$invalid['starts_at'];
$ck(str_contains(MemberSubscriptionSummary::render([$invalid],$now),'Invalid recorded period'),
    'Empty interval is invalid');
$ck(substr_count(MemberSubscriptionSummary::render(array_fill(0,21,$fixture),$now),'<article class="panel">')===20,
    'Member cards stay bounded');
$verified=['name'=>'Verified <tier>','contract_state'=>'nonrenewing','payment_state'=>'paid',
    'is_active'=>1,'starts_at'=>'2026-01-01 00:00:00','expires_at'=>'2027-01-01 00:00:00',
    'cancel_at'=>'2027-01-01 00:00:00','amount_minor'=>'999','currency'=>'USD'];
$render=static fn(?array $rows,?DateTimeImmutable $date=null)=>\AdultCore\Membership\VerifiedSubscriptionSummary::render($rows,$date??$now,true);
$ck(\AdultCore\Membership\VerifiedSubscriptionSummary::render([$verified],$now)==='','Verified summary default off');
$ck(str_contains($render(null),'temporarily unavailable')&&!str_contains($render(null),'No subscription billing records'),'Unavailable is not empty history');
$ck(str_contains($render([]),'No subscription billing records'),'Empty account neutral');
$valid=$render([$verified]);
$ck(str_contains($valid,'Verified &lt;tier&gt;')&&str_contains($valid,'Within verified paid period')
    &&str_contains($valid,'Final term ends (UTC)')&&str_contains($valid,'999 USD minor units'),'Escaped final paid period and exact contract amount');
$ck(!str_contains($render([$verified],new DateTimeImmutable('2027-01-01T00:00:00Z')),'Within verified paid period'),'Exact final term expiry denied');
$changed=$verified;$changed['expires_at']='2027-02-01 00:00:00';
$ck(!str_contains($render([$changed]),'Within verified paid period'),'Period beyond final cutoff not current');
foreach(['pending','failed','refunded','chargeback'] as $state){
    $changed=$verified;$changed['payment_state']=$state;
    $ck(!str_contains($render([$changed]),'Within verified paid period'),'Nonpaid period never current');
}
$changed=$verified;$changed['contract_state']='canceled';
$ck(!str_contains($render([$changed]),'Within verified paid period'),'Canceled contract not current');
$changed=$verified;$changed['starts_at']='2026-02-30 00:00:00';
$ck(!str_contains($render([$changed]),'Within verified paid period'),'Invalid date fails closed');
$ck(substr_count($render(array_fill(0,21,$verified)),'<article class="panel">')===20,'Verified billing history bounded');
$ops=['purchase'=>['pending'=>0,'paid'=>1,'failed'=>0,'refunded'=>0,'chargeback'=>0],
    'subscriptions'=>null,'periods'=>null,'requests'=>['not_dispatched'=>0,'reserved'=>0,'acknowledged'=>0,'uncertain'=>2]];
$ck(\AdultCore\Billing\BillingOperationsSummary::render($ops)==='','Billing dashboard default off');
$dashboard=\AdultCore\Billing\BillingOperationsSummary::render($ops,true);
$ck(str_contains($dashboard,'Uncertain — reconciliation required')&&str_contains($dashboard,'<dd>2</dd>')
    &&str_contains($dashboard,'Records unavailable or not provisioned'),'Counts distinguish unresolved and unavailable');
$ck(!str_contains($dashboard,'<form')&&str_contains($dashboard,'cannot issue refunds'),'Read-only overview');
$ops['purchase']['paid']='<script>alert(1)</script>';
$ck(!str_contains(\AdultCore\Billing\BillingOperationsSummary::render($ops,true),'<script>'),'Malformed count not rendered');
echo "Passed {$checks} subscription overview safety checks.\n";
