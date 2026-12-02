<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Retained, site-local notice and appeal operations. An appeal can uphold a
 * disposition or permit separate renewed review; it cannot restore, publish,
 * approve media, erase evidence or decide external legal compliance.
 */
final class CreatorTakedownAppeals
{
    public function __construct(private readonly PDO $pdo){}

    public function submit(int $memberId,int $noticeId,string $statement):int
    {
        if($memberId<1||$noticeId<1)throw new RuntimeException('Invalid creator takedown appeal.');
        $statement=self::text($statement,'Explain the appeal in 10–1000 bytes.');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("SELECT p.id FROM ac_creator_profiles p
                JOIN ac_users u ON u.id=p.member_id
                JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
                WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
                    AND u.status IN ('pending','active') LIMIT 1 FOR UPDATE");
            $q->execute([$memberId]);
            $creatorId=(int)$q->fetchColumn();
            if($creatorId<1)throw new RuntimeException('Creator workspace unavailable.');
            $q=$this->pdo->prepare("SELECT n.case_id,n.content_id,t.status AS case_status,c.status AS content_status
                FROM ac_creator_takedown_notices n
                JOIN ac_creator_takedown_cases t ON t.id=n.case_id
                JOIN ac_creator_drafts d ON d.id=t.creator_draft_id
                JOIN ac_content c ON c.id=n.content_id
                WHERE n.id=? AND n.recipient_id=? AND d.creator_id=? FOR UPDATE");
            $q->execute([$noticeId,$memberId,$creatorId]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||!in_array($row['case_status'],['retained','rejected'],true))
                throw new RuntimeException('Appealable creator takedown notice not found.');
            if(!in_array($row['content_status'],['quarantined','rejected'],true))
                throw new RuntimeException('Creator takedown notice is no longer appealable.');
            $q=$this->pdo->prepare('SELECT id FROM ac_creator_takedown_appeals WHERE notice_id=? LIMIT 1 FOR UPDATE');
            $q->execute([$noticeId]);
            if($q->fetchColumn()!==false)throw new RuntimeException('This creator takedown notice already has an appeal.');
            $q=$this->pdo->prepare("INSERT INTO ac_creator_takedown_appeals
                (notice_id,case_id,content_id,requester_id,status,active_token,statement,created_at)
                VALUES (?,?,?,?,'open',1,?,UTC_TIMESTAMP())");
            $q->execute([$noticeId,(int)$row['case_id'],(int)$row['content_id'],$memberId,$statement]);
            $id=(int)$this->pdo->lastInsertId();
            $this->audit((int)$row['content_id'],$memberId,'creator_takedown_appealed',
                'Creator submitted one retained site-local appeal; delivery and evidence state did not change.');
            $this->pdo->commit();
            return $id;
        }catch(Throwable $error){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $error;
        }
    }

    /** @return list<array<string,mixed>> */
    public function forMember(int $memberId):array
    {
        if($memberId<1)return [];
        $q=$this->pdo->prepare("SELECT n.id AS notice_id,n.case_id,n.content_id,n.outcome,n.summary,n.created_at AS notice_created_at,
                a.id AS appeal_id,a.status AS appeal_status,a.statement,a.created_at AS appeal_created_at,
                a.resolution_note,a.resolved_at
            FROM ac_creator_takedown_notices n
            JOIN ac_creator_takedown_cases t ON t.id=n.case_id
            JOIN ac_creator_drafts d ON d.id=t.creator_draft_id
            JOIN ac_creator_profiles p ON p.id=d.creator_id
            JOIN ac_users u ON u.id=p.member_id
            JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
            LEFT JOIN ac_creator_takedown_appeals a ON a.notice_id=n.id
            WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
                AND u.status IN ('pending','active')
            ORDER BY n.id DESC LIMIT 200");
        $q->execute([$memberId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{items:list<array<string,mixed>>,next:?int} */
    public function openQueuePage(?int $before=null):array
    {
        return $this->queuePage('open',$before);
    }

    /** @return array{items:list<array<string,mixed>>,next:?int} */
    public function resolvedQueuePage(?int $before=null):array
    {
        return $this->queuePage('resolved',$before);
    }

    public function resolve(int $appealId,int $actorId,string $decision,string $note):void
    {
        if($appealId<1||$actorId<1||!in_array($decision,['upheld','review_granted'],true))
            throw new RuntimeException('Invalid creator takedown appeal resolution.');
        $note=self::text($note,'Explain the appeal resolution in 10–1000 bytes.');
        $this->pdo->beginTransaction();
        try{
            $this->requireResolver($actorId,$decision);
            $q=$this->pdo->prepare("SELECT case_id,content_id FROM ac_creator_takedown_appeals
                WHERE id=? AND status='open' AND active_token=1");
            $q->execute([$appealId]);
            $identity=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($identity))throw new RuntimeException('Open creator takedown appeal not found.');
            $contentId=(int)$identity['content_id'];$caseId=(int)$identity['case_id'];
            $q=$this->pdo->prepare("SELECT status,content_id FROM ac_creator_takedown_cases
                WHERE id=? AND status IN ('retained','rejected') AND active_token IS NULL FOR UPDATE");
            $q->execute([$caseId]);$case=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($case)||(int)$case['content_id']!==$contentId)
                throw new RuntimeException('Resolved creator takedown case not found.');
            $q=$this->pdo->prepare("SELECT id FROM ac_creator_takedown_appeals
                WHERE id=? AND case_id=? AND content_id=? AND status='open' AND active_token=1 FOR UPDATE");
            $q->execute([$appealId,$caseId,$contentId]);
            if($q->fetchColumn()===false)throw new RuntimeException('Open creator takedown appeal not found.');
            $q=$this->pdo->prepare('SELECT status,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);$content=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($content))throw new RuntimeException('Open creator takedown appeal not found.');
            if($decision==='review_granted'
                &&($case['status']!=='retained'||$content['status']!=='quarantined'||$content['review_status']!=='pending'))
                throw new RuntimeException('Only retained quarantined content can enter renewed review.');
            $q=$this->pdo->prepare("UPDATE ac_creator_takedown_appeals
                SET status=?,active_token=NULL,resolver_id=?,resolution_note=?,resolved_at=UTC_TIMESTAMP()
                WHERE id=? AND status='open' AND active_token=1");
            $q->execute([$decision,$actorId,$note,$appealId]);
            if($q->rowCount()!==1)throw new RuntimeException('Open creator takedown appeal not found.');
            $this->audit($contentId,$actorId,
                $decision==='upheld'?'creator_appeal_upheld':'creator_appeal_review_granted',
                $decision==='upheld'
                    ?'Site-local appeal was upheld; restrictive content and evidence state did not change.'
                    :'Owner/admin granted separate renewed review; content stayed quarantined and nothing was approved or restored.');
            $this->pdo->commit();
        }catch(Throwable $error){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $error;
        }
    }

    public static function blocksCaseStatus(PDO $pdo,int $caseId):bool
    {
        if($caseId<1)return true;
        $q=$pdo->prepare("SELECT t.status,
                (SELECT a.status FROM ac_creator_takedown_appeals a WHERE a.case_id=t.id LIMIT 1) AS appeal_status
            FROM ac_creator_takedown_cases t WHERE t.id=? LIMIT 1");
        $q->execute([$caseId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))return true;
        return $row['status']==='open'
            ||($row['status']==='retained'&&$row['appeal_status']!=='review_granted');
    }

    /** @return array{items:list<array<string,mixed>>,next:?int} */
    private function queuePage(string $kind,?int $before):array
    {
        if($before!==null&&$before<1)throw new RuntimeException('Invalid creator takedown appeal queue cursor.');
        $where=$kind==='open'?"a.status='open' AND a.active_token=1":"a.status IN ('upheld','review_granted') AND a.active_token IS NULL";
        $sql="SELECT a.id,a.notice_id,a.case_id,a.content_id,a.requester_id,a.status,a.statement,a.created_at,
                a.resolver_id,a.resolution_note,a.resolved_at,n.outcome,n.summary,
                d.title,c.status AS content_status,c.review_status
            FROM ac_creator_takedown_appeals a
            JOIN ac_creator_takedown_notices n ON n.id=a.notice_id
            JOIN ac_creator_takedown_cases t ON t.id=a.case_id
            JOIN ac_creator_drafts d ON d.id=t.creator_draft_id
            JOIN ac_content c ON c.id=a.content_id WHERE {$where}";
        if($before!==null)$sql.=' AND a.id<?';
        $q=$this->pdo->prepare($sql.' ORDER BY a.id DESC LIMIT 51');
        $q->execute($before===null?[]:[$before]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;if($more)array_pop($rows);
        return ['items'=>$rows,'next'=>$more&&$rows!==[]?(int)$rows[count($rows)-1]['id']:null];
    }

    private function requireResolver(int $actorId,string $decision):void
    {
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' FOR UPDATE");
        $q->execute([$actorId]);$role=(string)$q->fetchColumn();
        $permission=$decision==='review_granted'?'content.publish':'content.moderate';
        if(!RolePolicy::allows($role,$permission))
            throw new RuntimeException($decision==='review_granted'
                ?'Owner or administrator appeal review permission required.'
                :'Creator takedown appeal moderation permission required.');
    }

    private function audit(int $contentId,int $actorId,string $action,string $note):void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions
            (content_id,report_id,actor_id,action,note,created_at)
            VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$actorId,$action,$note]);
    }

    private static function text(string $value,string $error):string
    {
        $value=trim($value);$bytes=strlen($value);
        if($bytes<10||$bytes>1000||preg_match('/[\x00-\x1F\x7F]/',$value)===1)
            throw new RuntimeException($error);
        return $value;
    }
}
