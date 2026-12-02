<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Private Pro input queue and one-time claim boundary.
 * There is intentionally no success transition until exact derived outputs
 * have their own retained manifest, scan and human-review contract.
 */
final class CreatorVideoJobQueue
{
    public function __construct(private readonly PDO $pdo){}

    /** @return array{items:list<array<string,mixed>>,next:?int} */
    public function queueablePage(?int $before=null):array
    {
        if($before!==null&&$before<1)throw new RuntimeException('Invalid creator video job queue cursor.');
        $sql="SELECT v.id,v.creator_draft_id,v.content_id,v.input_sha256,v.input_bytes,v.reviewed_at,
                d.title,j.id AS job_id,j.status AS job_status,j.attempts,a.status AS attempt_status
            FROM ac_creator_video_inputs v
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
            JOIN ac_content c ON c.id=v.content_id
            LEFT JOIN ac_creator_video_jobs j ON j.video_input_id=v.id
            LEFT JOIN ac_creator_video_job_attempts a ON a.job_id=j.id AND a.attempt_number=j.attempts
            WHERE v.status='authorized' AND d.status='submitted' AND c.status='draft'
              AND c.visibility='private' AND c.review_status='pending'".($before===null?'':' AND v.id<?').
            " ORDER BY v.id DESC LIMIT 51";
        $q=$this->pdo->prepare($sql);$q->execute($before===null?[]:[$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);$next=null;
        if(count($rows)>50){$next=(int)$rows[49]['id'];$rows=array_slice($rows,0,50);}
        return ['items'=>$rows,'next'=>$next];
    }

    public function queue(int $videoInputId,int $actorId,PrivateVideoIntakeStorage $storage):int
    {
        if($videoInputId<1||$actorId<1)throw new RuntimeException('Invalid creator video queue request.');
        $this->pdo->beginTransaction();
        try{
            $this->assertOwner($actorId);
            $row=$this->lockedAuthorizedInput($videoInputId);
            $this->assertExactInput($row,$storage);
            $q=$this->pdo->prepare('SELECT id,status,attempts,input_key,input_sha256,input_bytes
                FROM ac_creator_video_jobs WHERE video_input_id=? FOR UPDATE');
            $q->execute([$videoInputId]);$job=$q->fetch(PDO::FETCH_ASSOC);
            if(is_array($job)){
                if($job['status']!=='failed')throw new RuntimeException('Creator video input already has an open job.');
                if((int)$job['attempts']>=3)throw new RuntimeException('Creator video retry limit reached.');
                if(CreatorVideoProcessingSchema::installed($this->pdo)&&(int)$job['attempts']>0){
                    $a=$this->pdo->prepare('SELECT status FROM ac_creator_video_job_attempts
                        WHERE job_id=? AND attempt_number=? FOR UPDATE');
                    $a->execute([(int)$job['id'],(int)$job['attempts']]);
                    $attemptStatus=$a->fetchColumn();
                    if($attemptStatus!==false&&$attemptStatus!=='failed')
                        throw new RuntimeException('Creator video processing attempt is not retryable.');
                }
                if(!hash_equals((string)$job['input_key'],(string)$row['input_key'])
                    ||!hash_equals((string)$job['input_sha256'],(string)$row['input_sha256'])
                    ||(int)$job['input_bytes']!==(int)$row['input_bytes'])
                    throw new RuntimeException('Creator video job snapshot does not match the authorized input.');
                $q=$this->pdo->prepare("UPDATE ac_creator_video_jobs SET status='queued',queued_by=?,queued_at=UTC_TIMESTAMP(),
                    claim_token_sha256=NULL,claimed_at=NULL,failed_at=NULL,failure_note=NULL
                    WHERE id=? AND status='failed'");
                $q->execute([$actorId,(int)$job['id']]);$jobId=(int)$job['id'];
            }else{
                $q=$this->pdo->prepare("INSERT INTO ac_creator_video_jobs
                    (video_input_id,input_key,input_sha256,input_bytes,status,attempts,queued_by,queued_at)
                    VALUES (?,?,?,?,'queued',0,?,UTC_TIMESTAMP())");
                $q->execute([$videoInputId,$row['input_key'],$row['input_sha256'],(int)$row['input_bytes'],$actorId]);
                $jobId=(int)$this->pdo->lastInsertId();
            }
            $this->audit((int)$row['content_id'],$actorId,'creator_video_job_queued',
                'Authorized exact creator video input queued for one private Pro worker claim; no processing, asset, approval or publication occurred.');
            $this->pdo->commit();
            return $jobId;
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    /** @return null|array{job_id:int,video_input_id:int,claim_token:string,input_key:string,input_sha256:string,input_bytes:int} */
    public function claimNext(PrivateVideoIntakeStorage $storage):?array
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Creator video worker claims are console-only.');
        $this->pdo->beginTransaction();
        try{
            if(!$this->proAvailable())throw new RuntimeException('Creator video worker claims require Pro edition.');
            $q=$this->pdo->query("SELECT id,video_input_id,input_key,input_sha256,input_bytes,attempts
                FROM ac_creator_video_jobs WHERE status='queued' ORDER BY id ASC LIMIT 1 FOR UPDATE");
            $job=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($job)){$this->pdo->commit();return null;}
            try{
                $row=$this->lockedAuthorizedInput((int)$job['video_input_id']);
                if(!hash_equals((string)$job['input_key'],(string)$row['input_key'])
                    ||!hash_equals((string)$job['input_sha256'],(string)$row['input_sha256'])
                    ||(int)$job['input_bytes']!==(int)$row['input_bytes'])
                    throw new RuntimeException('Queued creator video snapshot changed.');
                $this->assertExactInput($row,$storage);
            }catch(Throwable $invalid){
                $q=$this->pdo->prepare("UPDATE ac_creator_video_jobs SET status='failed',failed_at=UTC_TIMESTAMP(),
                    failure_note='Claim refused because the authorized input or exact private bytes changed.'
                    WHERE id=? AND status='queued'");
                $q->execute([(int)$job['id']]);
                $this->pdo->commit();
                throw new RuntimeException('Queued creator video failed closed before claim.',0,$invalid);
            }
            $token=bin2hex(random_bytes(32));$tokenHash=hash('sha256',$token);
            $q=$this->pdo->prepare("UPDATE ac_creator_video_jobs SET status='processing',attempts=attempts+1,
                claim_token_sha256=?,claimed_at=UTC_TIMESTAMP(),failed_at=NULL,failure_note=NULL
                WHERE id=? AND status='queued' AND attempts<3");
            $q->execute([$tokenHash,(int)$job['id']]);
            if($q->rowCount()!==1)throw new RuntimeException('Creator video job claim changed.');
            $this->pdo->commit();
            return ['job_id'=>(int)$job['id'],'video_input_id'=>(int)$job['video_input_id'],
                'claim_token'=>$token,'input_key'=>(string)$job['input_key'],
                'input_sha256'=>(string)$job['input_sha256'],'input_bytes'=>(int)$job['input_bytes']];
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    public function fail(int $jobId,string $claimToken,string $note):void
    {
        $note=trim($note);
        if($jobId<1||preg_match('/^[0-9a-f]{64}$/D',$claimToken)!==1||strlen($note)<10||strlen($note)>500
            ||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$note))
            throw new RuntimeException('Invalid creator video job failure report.');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("SELECT claim_token_sha256 FROM ac_creator_video_jobs
                WHERE id=? AND status='processing' FOR UPDATE");
            $q->execute([$jobId]);$expected=$q->fetchColumn();
            if(!is_string($expected)||!hash_equals($expected,hash('sha256',$claimToken)))
                throw new RuntimeException('Creator video claim token is invalid.');
            if(CreatorVideoProcessingSchema::installed($this->pdo)){
                $a=$this->pdo->prepare('SELECT a.status FROM ac_creator_video_job_attempts a
                    JOIN ac_creator_video_jobs j ON j.id=a.job_id AND j.attempts=a.attempt_number
                    WHERE j.id=? FOR UPDATE');
                $a->execute([$jobId]);$attemptStatus=$a->fetchColumn();
                if(in_array($attemptStatus,['pending_scan','pending_review'],true))
                    throw new RuntimeException('Creator video retained outputs require review, not worker failure.');
            }
            $q=$this->pdo->prepare("UPDATE ac_creator_video_jobs SET status='failed',failed_at=UTC_TIMESTAMP(),failure_note=?
                WHERE id=? AND status='processing'");
            $q->execute([$note,$jobId]);
            if($q->rowCount()!==1)throw new RuntimeException('Creator video job failure changed.');
            $this->pdo->commit();
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    private function assertOwner(int $actorId):void
    {
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1 FOR UPDATE");
        $q->execute([$actorId]);$role=$q->fetchColumn();
        if(!is_string($role)||!RolePolicy::allows($role,'content.publish'))
            throw new RuntimeException('Video processing queue permission required.');
    }

    private function lockedAuthorizedInput(int $videoInputId):array
    {
        $q=$this->pdo->prepare("SELECT v.content_id,v.input_key,v.input_sha256,v.input_bytes,
                d.status AS plan_status,c.status AS content_status,c.visibility,c.review_status
            FROM ac_creator_video_inputs v
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
            JOIN ac_content c ON c.id=v.content_id
            WHERE v.id=? AND v.status='authorized' FOR UPDATE");
        $q->execute([$videoInputId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||$row['plan_status']!=='submitted'||$row['content_status']!=='draft'
            ||$row['visibility']!=='private'||$row['review_status']!=='pending')
            throw new RuntimeException('Authorized private creator video is not queueable.');
        return $row;
    }

    private function assertExactInput(array $row,PrivateVideoIntakeStorage $storage):void
    {
        if(!$this->proAvailable()||!$storage->matches((string)$row['input_key'],(int)$row['input_bytes'],(string)$row['input_sha256']))
            throw new RuntimeException('Exact authorized creator video input is unavailable.');
    }

    private function proAvailable():bool
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM ac_installations WHERE id=1 AND edition='pro'")->fetchColumn()===1;
    }

    private function audit(int $contentId,int $actorId,string $action,string $note):void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions
            (content_id,report_id,actor_id,action,note,created_at) VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$actorId,$action,$note]);
    }
}
