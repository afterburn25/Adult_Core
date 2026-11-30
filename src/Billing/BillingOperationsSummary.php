<?php
declare(strict_types=1);

namespace AdultCore\Billing;

use PDO;
use PDOException;

/** Internal owner/administrator operational overview. No mutations or provider calls. */
final class BillingOperationsSummary
{
    public function __construct(private readonly PDO $pdo,private readonly bool $enabled=false){}

    private const QUERIES=[
        'purchase'=>"SELECT state,COUNT(*) AS total FROM ac_purchase_intents GROUP BY state",
        'subscriptions'=>"SELECT state,COUNT(*) AS total FROM ac_billing_subscriptions GROUP BY state",
        'periods'=>"SELECT state,COUNT(*) AS total FROM ac_billing_subscription_periods GROUP BY state",
        'requests'=>"SELECT CASE WHEN d.state IS NULL THEN 'not_dispatched' ELSE d.state END AS state,
            COUNT(*) AS total FROM ac_subscription_cancellation_requests r
            JOIN ac_billing_subscriptions s ON s.id=r.subscription_id
            LEFT JOIN ac_cancellation_dispatch d ON d.subscription_id=s.id
            WHERE s.state='open' AND s.cancel_at IS NULL GROUP BY 1",
    ];
    private const LABELS=[
        'purchase'=>['pending'=>'Pending','paid'=>'Paid','failed'=>'Failed','refunded'=>'Refunded','chargeback'=>'Chargeback'],
        'subscriptions'=>['open'=>'Open','nonrenewing'=>'Nonrenewing','canceled'=>'Canceled'],
        'periods'=>['pending'=>'Pending','paid'=>'Paid','failed'=>'Failed','refunded'=>'Refunded','chargeback'=>'Chargeback'],
        'requests'=>['not_dispatched'=>'Awaiting dispatch','reserved'=>'Reserved — reconcile before any further action',
            'acknowledged'=>'Awaiting verified confirmation','uncertain'=>'Uncertain — reconciliation required'],
    ];
    private const SECTIONS=['purchase'=>'One-time purchase attempts','subscriptions'=>'Subscription contracts',
        'periods'=>'Subscription payment periods','requests'=>'Unresolved cancellation requests'];

    /** Caller supplies the authenticated administrator identity, never a browser-selected ID. */
    public function forOwner(int $ownerId):?array
    {
        if(!$this->enabled||$ownerId<1||$this->pdo->inTransaction()
            ||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)return null;
        try{
            $q=$this->pdo->prepare("SELECT 1 FROM ac_users WHERE id=? AND role IN ('owner','admin') AND status='active' LIMIT 1");
            $q->execute([$ownerId]);$owner=(bool)$q->fetchColumn();$q->closeCursor();
            if(!$owner)return null;
            $result=[];
            foreach(self::QUERIES as $section=>$sql){
                try{
                    $q=$this->pdo->query($sql);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
                    $counts=array_fill_keys(array_keys(self::LABELS[$section]),0);
                    foreach($rows as $row){
                        $state=$row['state']??null;$total=(string)($row['total']??'');
                        if(!is_string($state)||!array_key_exists($state,$counts)||!preg_match('/^(0|[1-9][0-9]{0,17})$/D',$total)){
                            $counts=null;break;
                        }
                        $counts[$state]=(int)$total;
                    }
                    $result[$section]=$counts;
                }catch(PDOException){$result[$section]=null;}
            }
            // Recheck current privileged account status before returning financial metadata.
            $q=$this->pdo->prepare("SELECT 1 FROM ac_users WHERE id=? AND role IN ('owner','admin') AND status='active' LIMIT 1");
            $q->execute([$ownerId]);$owner=(bool)$q->fetchColumn();$q->closeCursor();
            return $owner?$result:null;
        }catch(PDOException){return null;}
    }

    public static function render(?array $summary,bool $enabled=false):string
    {
        if(!$enabled)return '';
        $html='<section class="panel"><h2>Billing operations</h2>'
            .'<p>Internal ledger counts, not revenue, settlement totals, active member counts or proof of provider connectivity. '
            .'This read-only overview cannot issue refunds, retry requests or change access.</p>';
        if($summary===null)return $html.'<p>Billing overview unavailable.</p></section>';
        foreach(self::SECTIONS as $section=>$title){
            $html.='<article class="panel"><h3>'.$title.'</h3>';
            $counts=$summary[$section]??null;
            if(!is_array($counts)){
                $html.='<p>Records unavailable or not provisioned.</p></article>';continue;
            }
            foreach(self::LABELS[$section] as $state=>$label){
                if(!isset($counts[$state])||!is_int($counts[$state])||$counts[$state]<0){
                    $counts=null;break;
                }
            }
            if($counts===null){$html.='<p>Records unavailable or not provisioned.</p></article>';continue;}
            $html.='<dl>';
            foreach(self::LABELS[$section] as $state=>$label)
                $html.='<dt>'.$label.'</dt><dd>'.(string)$counts[$state].'</dd>';
            $html.='</dl></article>';
        }
        return $html.'</section>';
    }
}
