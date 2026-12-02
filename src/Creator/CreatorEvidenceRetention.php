<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Records explicit evidence holds without deleting bytes or deciding whether
 * external law permits erasure. Released holds remain in retained history.
 */
final class CreatorEvidenceRetention
{
    public function __construct(private readonly PDO $pdo){}

    public function place(int $contentId,int $actorId,string $reason):int
    {
        if($contentId<1||$actorId<1)throw new RuntimeException('Invalid creator evidence hold.');
        $reason=self::text($reason,'Explain the evidence hold in 10–500 bytes.');
        $this->pdo->beginTransaction();
        try{
            $this->requireOwner($actorId);
            $q=$this->pdo->prepare('SELECT c.id FROM ac_content c
                JOIN ac_creator_content x ON x.content_id=c.id
                WHERE c.id=? FOR UPDATE');
            $q->execute([$contentId]);
            if((int)$q->fetchColumn()<1)throw new RuntimeException('Creator content not found.');
            $q=$this->pdo->prepare("SELECT id FROM ac_creator_evidence_holds
                WHERE content_id=? AND status='active' AND active_token=1 LIMIT 1 FOR UPDATE");
            $q->execute([$contentId]);
            if($q->fetchColumn()!==false)throw new RuntimeException('Creator evidence is already on hold.');
            $q=$this->pdo->prepare("INSERT INTO ac_creator_evidence_holds
                (content_id,placed_by,status,active_token,reason,created_at)
                VALUES (?,?,'active',1,?,UTC_TIMESTAMP())");
            $q->execute([$contentId,$actorId,$reason]);
            $id=(int)$this->pdo->lastInsertId();
            $this->audit($contentId,$actorId,'creator_evidence_hold_placed',
                'Owner/admin placed a retained evidence hold; no files or records were deleted.');
            $this->pdo->commit();
            return $id;
        }catch(Throwable $error){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $error;
        }
    }

    public function release(int $holdId,int $actorId,string $note):void
    {
        if($holdId<1||$actorId<1)throw new RuntimeException('Invalid creator evidence hold release.');
        $note=self::text($note,'Explain the hold release in 10–500 bytes.');
        $this->pdo->beginTransaction();
        try{
            $this->requireOwner($actorId);
            // Discover the parent without locking, then use the same
            // content-before-hold order as placement to avoid inverse locks.
            $q=$this->pdo->prepare("SELECT content_id FROM ac_creator_evidence_holds
                WHERE id=? AND status='active' AND active_token=1");
            $q->execute([$holdId]);
            $contentId=(int)$q->fetchColumn();
            if($contentId<1)throw new RuntimeException('Active creator evidence hold not found.');
            $q=$this->pdo->prepare('SELECT c.id FROM ac_content c
                JOIN ac_creator_content x ON x.content_id=c.id
                WHERE c.id=? FOR UPDATE');
            $q->execute([$contentId]);
            if((int)$q->fetchColumn()<1)throw new RuntimeException('Creator content not found.');
            $q=$this->pdo->prepare("SELECT content_id FROM ac_creator_evidence_holds
                WHERE id=? AND status='active' AND active_token=1 FOR UPDATE");
            $q->execute([$holdId]);
            if((int)$q->fetchColumn()!==$contentId)
                throw new RuntimeException('Active creator evidence hold not found.');
            $q=$this->pdo->prepare("UPDATE ac_creator_evidence_holds
                SET status='released',active_token=NULL,released_by=?,release_note=?,released_at=UTC_TIMESTAMP()
                WHERE id=? AND status='active' AND active_token=1");
            $q->execute([$actorId,$note,$holdId]);
            if($q->rowCount()!==1)throw new RuntimeException('Active creator evidence hold not found.');
            $this->audit($contentId,$actorId,'creator_evidence_hold_released',
                'Owner/admin released the local evidence hold; retained history remains and erasure was not authorized.');
            $this->pdo->commit();
        }catch(Throwable $error){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $error;
        }
    }

    /** @return list<array<string,mixed>> */
    public function reviewPage():array
    {
        return $this->pdo->query("SELECT c.id AS content_id,c.title,c.status AS content_status,
                c.review_status,h.id AS hold_id,h.reason,h.created_at
            FROM ac_creator_content x JOIN ac_content c ON c.id=x.content_id
            LEFT JOIN ac_creator_evidence_holds h ON h.content_id=c.id
                AND h.status='active' AND h.active_token=1
            ORDER BY c.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Read-only evidence inventory. It deliberately can never authorize erasure.
     * @return array<string,int|bool>
     */
    public function assessment(int $contentId):array
    {
        if($contentId<1)throw new RuntimeException('Invalid creator retention assessment.');
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM ac_creator_content WHERE content_id=?');
        $q->execute([$contentId]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Creator content not found.');
        $counts=[];
        foreach([
            'active_holds'=>"SELECT COUNT(*) FROM ac_creator_evidence_holds WHERE content_id=? AND status='active' AND active_token=1",
            'open_reports'=>"SELECT COUNT(*) FROM ac_content_reports WHERE content_id=? AND status='open'",
            'blocking_takedowns'=>"SELECT COUNT(*) FROM ac_creator_takedown_cases t
                LEFT JOIN ac_creator_takedown_appeals a ON a.case_id=t.id
                WHERE t.content_id=? AND (t.status='open'
                    OR (t.status='retained' AND (a.status IS NULL OR a.status<>'review_granted')))",
            'media_records'=>'SELECT COUNT(*) FROM ac_media WHERE content_id=?',
            'performer_records'=>'SELECT COUNT(*) FROM ac_performer_records WHERE content_id=?',
            'video_inputs'=>'SELECT COUNT(*) FROM ac_creator_video_inputs WHERE content_id=?',
        ] as $name=>$sql){
            $q=$this->pdo->prepare($sql);$q->execute([$contentId]);$counts[$name]=(int)$q->fetchColumn();
        }
        return $counts+[
            'external_retention_policy_verified'=>false,
            'jurisdictional_review_verified'=>false,
            'erasure_permitted'=>false,
        ];
    }

    private function requireOwner(int $actorId):void
    {
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' FOR UPDATE");
        $q->execute([$actorId]);
        if(!RolePolicy::allows((string)$q->fetchColumn(),'content.publish'))
            throw new RuntimeException('Owner or administrator retention permission required.');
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
        if($bytes<10||$bytes>500||preg_match('/[\x00-\x1F\x7F]/',$value)===1)
            throw new RuntimeException($error);
        return $value;
    }
}
