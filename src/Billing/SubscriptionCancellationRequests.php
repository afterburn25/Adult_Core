<?php
declare(strict_types=1);

namespace AdultCore\Billing;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Durable member request for nonrenewal. A request is NOT a cancellation
 * confirmation, refund, access change or payment-provider operation.
 * A reviewed adapter must independently fulfill and verify the request.
 */
final class SubscriptionCancellationRequests
{
    public function __construct(private readonly PDO $pdo,private readonly bool $enabled=false){}

    public static function migrate(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)
            throw new RuntimeException('Cancellation request schema requires idle exception-mode PDO.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_subscription_cancellation_requests (
            subscription_id BIGINT UNSIGNED PRIMARY KEY,
            requested_at DATETIME NOT NULL,
            FOREIGN KEY(subscription_id) REFERENCES ac_billing_subscriptions(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** A trusted caller obtains member and generation from the current session. */
    public function request(int $memberId,int $generation,int $contractId):bool
    {
        if(!$this->enabled||$memberId<1||$generation<0||$contractId<1
            ||$this->pdo->inTransaction()||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)
            return false;
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("SELECT s.id,s.state FROM ac_billing_subscriptions s
                JOIN ac_users u ON u.id=s.member_id AND u.role='member' AND u.status='active'
                JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
                WHERE s.id=? AND s.member_id=? LIMIT 1 FOR UPDATE");
            $q->execute([$contractId,$memberId]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if(!$row||(new \AdultCore\Member\PasswordRecovery($this->pdo))->generation($memberId)!==$generation
                ||!in_array($row['state'],['open','nonrenewing','canceled'],true)){
                $this->pdo->rollBack();return false;
            }
            // A verified terminal state already satisfies the request.
            if($row['state']==='open'){
                $q=$this->pdo->prepare('SELECT 1 FROM ac_subscription_cancellation_requests WHERE subscription_id=? FOR UPDATE');
                $q->execute([$contractId]);$exists=(bool)$q->fetchColumn();$q->closeCursor();
                if(!$exists){
                    $q=$this->pdo->prepare('INSERT INTO ac_subscription_cancellation_requests (subscription_id,requested_at) VALUES (?,UTC_TIMESTAMP())');
                    $q->execute([$contractId]);
                    if($q->rowCount()!==1)throw new RuntimeException('Cancellation request not persisted.');
                }
            }
            $this->pdo->commit();return true;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Member-only rows; never return provider references or secrets. */
    public function forMember(int $memberId):?array
    {
        if(!$this->enabled||$memberId<1||$this->pdo->inTransaction()
            ||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)return null;
        try{
            $q=$this->pdo->prepare("SELECT s.id,t.name,s.state,s.cancel_at,r.requested_at
                FROM ac_billing_subscriptions s
                JOIN ac_users u ON u.id=s.member_id AND u.role='member' AND u.status='active'
                JOIN ac_membership_tiers t ON t.id=s.tier_id
                LEFT JOIN ac_subscription_cancellation_requests r ON r.subscription_id=s.id
                WHERE s.member_id=? ORDER BY s.id DESC LIMIT 20");
            $q->execute([$memberId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();return $rows;
        }catch(\PDOException){return null;}
    }

    public static function render(?array $rows,string $csrf,bool $enabled=false):string
    {
        if(!$enabled)return '';
        $out='<section class="panel"><h2>Subscription cancellation</h2>'
            .'<p>Request nonrenewal. A submitted request does not confirm cancellation. '
            .'Your payment provider must confirm the change. No refund is initiated here.</p>';
        if($rows===null)return $out.'<p>Cancellation requests are temporarily unavailable.</p></section>';
        if($rows===[])return $out.'<p>No subscription contracts are linked to this account.</p></section>';
        foreach(array_slice($rows,0,20) as $row){
            $id=(string)($row['id']??'');$state=$row['state']??null;
            if(!preg_match('/^[1-9][0-9]{0,17}$/D',$id))continue;
            $out.='<article class="panel"><h3>'.self::e((string)($row['name']??'Subscription')).'</h3>';
            if($state==='canceled')$out.='<p>Cancellation recorded.</p>';
            elseif($state==='nonrenewing')$out.='<p>Nonrenewal recorded. Final term ends (UTC): '.self::e((string)($row['cancel_at']??'Unknown')).'</p>';
            elseif($state==='open'&&is_string($row['requested_at']??null))
                $out.='<p>Request received; awaiting provider confirmation. Renewal may still occur until confirmed.</p>';
            elseif($state==='open'&&preg_match('/^[a-f0-9]{64}$/D',$csrf))
                $out.='<form method="post" action="/members/subscriptions/cancel">'
                    .'<input type="hidden" name="csrf" value="'.self::e($csrf).'">'
                    .'<input type="hidden" name="contract" value="'.$id.'">'
                    .'<button type="submit">Request end-of-term cancellation</button></form>';
            else $out.='<p>Cancellation status unavailable.</p>';
            $out.='</article>';
        }
        return $out.'</section>';
    }

    private static function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
