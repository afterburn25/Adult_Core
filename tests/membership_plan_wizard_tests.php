<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Membership\TierPlanDrafts;

$checks=0;
$check=static function(bool $okay,string $message)use(&$checks):void{
    if(!$okay)throw new RuntimeException('Membership plan wizard: '.$message);
    $checks++;
};
$valid=[
    'name'=>'Founders Circle','description'=>'Premium member galleries and early access.',
    'benefits'=>"Weekly gallery\nEarly releases",'billing_mode'=>'monthly','amount'=>'19.9',
    'currency'=>'usd','duration_days'=>'30','renewal'=>'customer_authorized_recurring',
];
$draft=TierPlanDrafts::normalize($valid);
$check($draft['format']==='adult-core-tier-plan-draft-v1'
    &&$draft['amount_minor']===1990&&$draft['currency']==='USD'
    &&$draft['benefits']===['Weekly gallery','Early releases'],
    'normalizes bounded provider-neutral plan fields');
$check($draft['access_rule']==='explicit_tier_assignment',
    'draft access cannot imply automatic site-wide entitlement');
$check(TierPlanDrafts::priceLabel($draft)==='19.90 USD / month',
    'monthly price label uses integer minor units');
$free=$valid;$free['billing_mode']='free';$free['amount']='999.00';$free['renewal']='none';
$free=TierPlanDrafts::normalize($free);
$check($free['amount_minor']===0&&TierPlanDrafts::priceLabel($free)==='Free',
    'free plans cannot retain a charge amount');
$fixed=$valid;$fixed['billing_mode']='fixed';$fixed['amount']='49';$fixed['duration_days']='90';$fixed['renewal']='none';
$fixed=TierPlanDrafts::normalize($fixed);
$check($fixed['duration_days']===90&&TierPlanDrafts::priceLabel($fixed)==='49.00 USD / 90 days',
    'fixed-duration plan remains nonrecurring');

$invalid=[];
$case=$valid;$case['renewal']='none';$invalid[]=$case;
$case=$valid;$case['billing_mode']='fixed';$case['duration_days']='0';$case['renewal']='none';$invalid[]=$case;
$case=$valid;$case['billing_mode']='free';$case['renewal']='customer_authorized_recurring';$invalid[]=$case;
$case=$valid;$case['amount']='10.999';$invalid[]=$case;
$case=$valid;$case['currency']='US';$invalid[]=$case;
$case=$valid;$case['benefits']="Okay\nBad\x00value";$invalid[]=$case;
$case=$valid;$case['description']='<script>';$invalid[]=$case;
foreach($invalid as $index=>$case){
    try{TierPlanDrafts::normalize($case);$check(false,'invalid case '.$index.' accepted');}
    catch(RuntimeException){$check(true,'invalid case '.$index.' rejected');}
}

$root=dirname(__DIR__);
$controller=(string)file_get_contents($root.'/src/Http/TierController.php');
$repository=(string)file_get_contents($root.'/src/Membership/TierPlanDrafts.php');
$client=(string)file_get_contents($root.'/public/assets/membership-wizard.js');
$check(str_contains($controller,"action==='create_plan'")
    &&str_contains($controller,'data-membership-wizard')
    &&str_contains($controller,'Save disabled plan draft')
    &&str_contains($controller,"?'Disabled draft':'Labels only'")
    &&str_contains($controller,'Checkout and entitlement activation are unavailable from this workspace.'),
    'administrator route exposes a guided wizard with explicit safe state');
$check(str_contains($repository,"VALUES (?,0)")
    &&!str_contains($repository,'ac_memberships')
    &&!str_contains($repository,'ac_billing_')
    &&!str_contains($repository,'BillingAdapterIngress')
    &&!str_contains($repository,'SubscriptionLifecycle'),
    'persistence creates an inactive tier without membership or billing mutation');
$check(str_contains($client,'textContent=value')
    &&!str_contains($client,'innerHTML')
    &&str_contains($client,'reportValidity()'),
    'browser wizard renders review text without HTML interpretation and checks fields');

echo "Passed {$checks} membership plan wizard checks.\n";
