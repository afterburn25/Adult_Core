<?php
declare(strict_types=1);

namespace AdultCore\Membership;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

/**
 * Read-only member billing history. Only trusted authenticated callers
 * may supply the member identity. No provider identifiers, payment tokens
 * or mutable actions appear in the response. Default-off until provider
 * integration and installed-site acceptance are complete.
 */
final class VerifiedSubscriptionSummary
{
    public function __construct(private readonly PDO $pdo,private readonly bool $enabled=false) {}

    /** Null means unavailable, not an empty or unpaid account. */
    public function forMember(int $memberId):?array
    {
        if(!$this->enabled||$memberId<1||$this->pdo->inTransaction()
            ||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)return null;
        try{
            $q=$this->pdo->prepare("SELECT t.name,t.is_active,s.state AS contract_state,s.cancel_at,
                p.state AS payment_state,p.starts_at,p.expires_at,s.amount_minor,s.currency
                FROM ac_billing_subscriptions s
                JOIN ac_users u ON u.id=s.member_id AND u.role='member' AND u.status='active'
                JOIN ac_membership_tiers t ON t.id=s.tier_id
                LEFT JOIN ac_billing_subscription_periods p ON p.subscription_id=s.id AND p.provider=s.provider
                WHERE s.member_id=? ORDER BY s.id DESC,p.id DESC LIMIT 20");
            $q->execute([$memberId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
            return $rows;
        }catch(PDOException){return null;}
    }

    public static function render(?array $rows,?DateTimeImmutable $now=null,bool $enabled=false):string
    {
        if(!$enabled)return '';
        $when=($now??new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $out='<section class="panel"><h2>Subscription billing history</h2>'
            .'<p>Recorded verified billing events are not proof of current content access. Age, consent, moderation and tier checks still apply. '
            .'This view does not initiate charges, renewals or cancellation requests.</p>';
        if($rows===null)return $out.'<p>Billing history is temporarily unavailable.</p></section>';
        if($rows===[])return $out.'<p>No subscription billing records are available for this account.</p></section>';
        $out.='<p>Up to 20 recent billing records.</p>';
        foreach(array_slice($rows,0,20) as $r){
            if(!is_array($r))continue;
            $contract=$r['contract_state']??null;$payment=$r['payment_state']??null;
            $start=self::date($r['starts_at']??null);$end=self::date($r['expires_at']??null);
            $cutoff=self::date($r['cancel_at']??null);
            $valid=($contract==='open'&&($r['cancel_at']??null)===null)
                ||($contract==='nonrenewing'&&$cutoff!==null);
            $paid=$payment==='paid'&&$start!==null&&$end!==null&&$start<$end;
            $within=$valid&&$paid&&$start<=$when&&$end>$when
                &&($contract!=='nonrenewing'||($end<=$cutoff&&$when<$cutoff));
            $contractLabel=match($contract){
                'open'=>'Open contract (renewal not guaranteed)',
                'nonrenewing'=>'Nonrenewing',
                'canceled'=>'Canceled',
                default=>'Unavailable',
            };
            $paymentLabel=match($payment){
                'paid'=>'Confirmed payment recorded',
                'pending'=>'Pending payment',
                'failed'=>'Failed payment',
                'refunded'=>'Refund recorded',
                'chargeback'=>'Chargeback recorded',
                default=>'No confirmed period',
            };
            $out.='<article class="panel"><h3>'.self::e((string)($r['name']??'Membership tier')).'</h3><dl>'
                .'<dt>Contract</dt><dd>'.$contractLabel.'</dd>'
                .'<dt>Payment</dt><dd>'.$paymentLabel.'</dd>'
                .'<dt>Paid-period status</dt><dd>'.($within?'Within verified paid period':'No current verified paid period for this record').'</dd>'
                .'<dt>Tier setting</dt><dd>'.((int)($r['is_active']??0)===1?'Enabled':'Disabled').'</dd>';
            if($start!==null&&$end!==null)$out.='<dt>Period starts (UTC)</dt><dd>'.self::e($start).'</dd>'
                .'<dt>Period ends (UTC)</dt><dd>'.self::e($end).'</dd>';
            if($contract==='nonrenewing'&&$cutoff!==null)$out.='<dt>Final term ends (UTC)</dt><dd>'.self::e($cutoff).'</dd>';
            $amount=(string)($r['amount_minor']??'');$currency=(string)($r['currency']??'');
            // No assumed decimal exponent for currencies; avoid portraying
            // a contract amount as an actual settled charge or refund total.
            if(preg_match('/^[1-9][0-9]{0,11}$/D',$amount)&&preg_match('/^[A-Z]{3}$/D',$currency))
                $out.='<dt>Registered contract amount</dt><dd>'.self::e($amount.' '.$currency.' minor units').'</dd>';
            $out.='</dl></article>';
        }
        return $out.'</section>';
    }

    private static function date(mixed $value):?string
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$value))return null;
        $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('UTC'));
        return $d!==false&&$d->format('Y-m-d H:i:s')===$value?$value:null;
    }

    private static function e(string $value):string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
