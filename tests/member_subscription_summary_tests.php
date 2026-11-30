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
echo "Passed {$checks} subscription overview safety checks.\n";
