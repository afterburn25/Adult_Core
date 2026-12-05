<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Membership\PromotionDrafts;

$checks=0;
$check=static function(bool $okay,string $message)use(&$checks):void{
    if(!$okay)throw new RuntimeException('Membership promotion draft: '.$message);
    $checks++;
};
$valid=[
    'code'=>'spring-vip','name'=>'Spring VIP campaign',
    'description'=>'Private planning for a bounded spring promotion.',
    'tier_id'=>'42','discount_type'=>'percent','discount_percent'=>'15',
    'discount_amount'=>'5.00','currency'=>'usd','starts_on'=>'2027-03-01',
    'ends_on'=>'2027-03-31','max_redemptions'=>'250',
];
$draft=PromotionDrafts::normalize($valid);
$check($draft['format']==='adult-core-promotion-draft-v1'
    &&$draft['code']==='SPRING-VIP'&&$draft['tier_id']===42
    &&$draft['discount_percent']===15&&$draft['discount_amount_minor']===null,
    'normalizes a bounded percentage campaign');
$check($draft['state']==='disabled'&&$draft['checkout_effect']==='none'
    &&$draft['per_member_limit']===1,
    'draft is structurally unable to claim activation or checkout effect');
$check(PromotionDrafts::discountLabel($draft)==='15% off',
    'percentage label is deterministic');
$fixed=$valid;
$fixed['discount_type']='fixed';$fixed['discount_amount']='7.5';$fixed['currency']='cad';
$fixed=PromotionDrafts::normalize($fixed);
$check($fixed['discount_percent']===null&&$fixed['discount_amount_minor']===750
    &&$fixed['currency']==='CAD'&&PromotionDrafts::discountLabel($fixed)==='7.50 CAD off',
    'fixed discount uses integer minor units and explicit currency');
$sameDay=$valid;$sameDay['ends_on']=$sameDay['starts_on'];
$check(PromotionDrafts::normalize($sameDay)['ends_on']==='2027-03-01',
    'single-day bounded campaign is accepted');

$invalid=[];
$case=$valid;$case['code']='bad code';$invalid[]=$case;
$case=$valid;$case['discount_percent']='91';$invalid[]=$case;
$case=$valid;$case['discount_type']='fixed';$case['discount_amount']='0';$invalid[]=$case;
$case=$valid;$case['discount_type']='fixed';$case['currency']='US';$invalid[]=$case;
$case=$valid;$case['starts_on']='2027-02-30';$invalid[]=$case;
$case=$valid;$case['ends_on']='2027-02-28';$invalid[]=$case;
$case=$valid;$case['ends_on']='2028-04-01';$invalid[]=$case;
$case=$valid;$case['max_redemptions']='0';$invalid[]=$case;
$case=$valid;$case['description']="Campaign\x00value retained privately.";$invalid[]=$case;
$case=$valid;$case['tier_id']='999999999999999999999999';$invalid[]=$case;
foreach($invalid as $index=>$case){
    try{PromotionDrafts::normalize($case);$check(false,'invalid case '.$index.' accepted');}
    catch(RuntimeException){$check(true,'invalid case '.$index.' rejected');}
}

$root=dirname(__DIR__);
$repository=(string)file_get_contents($root.'/src/Membership/PromotionDrafts.php');
$controller=(string)file_get_contents($root.'/src/Http/TierController.php');
$check(str_contains($repository,"'state'=>'disabled'")
    &&str_contains($repository,"'checkout_effect'=>'none'")
    &&!str_contains($repository,'ac_memberships')
    &&!str_contains($repository,'ac_billing_')
    &&!str_contains($repository,'BillingAdapterIngress')
    &&!str_contains($repository,'SubscriptionLifecycle'),
    'persistence has no membership, billing or entitlement mutation path');
$check(str_contains($controller,"action==='create_promotion'")
    &&str_contains($controller,'Save disabled promotion draft')
    &&str_contains($controller,'no checkout or redemption endpoint consumes them')
    &&str_contains($controller,'No activation, redemption, checkout, payment confirmation or entitlement path exists'),
    'administrator workflow clearly exposes only private disabled planning');

echo "Passed {$checks} membership promotion draft checks.\n";
