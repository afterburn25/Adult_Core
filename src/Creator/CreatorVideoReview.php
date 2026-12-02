<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use PDO;
use RuntimeException;
use Throwable;

/** Exact-manifest scanner evidence and a distinct owner/admin terminal review. */
final class CreatorVideoReview
{
    public const MAX_RECEIPT_AGE_SECONDS=7*86400;

    public function __construct(private readonly string $root,private readonly PDO $pdo){}

    /** @param array{event_id:string,job_id:int,attempt:int,decision:string,manifest_sha256:string,reference:string,engine:string,engine_version:string,definitions_at:int,occurred_at:int} $claim */
    public function applyScan(string $provider,array $claim):bool
    {
        if(preg_match('/^[a-z][a-z0-9_-]{2,39}$/D',$provider)!==1)throw new RuntimeException('Video scanner provider ID not valid.');
        self::validateClaim($claim);
        $this->pdo->beginTransaction();
        try{
            $row=$this->lockedAttempt($claim['job_id'],$claim['attempt']);
            $manifest=$this->verifiedManifest($row,$claim['manifest_sha256']);
            $this->assertCurrent($row,$manifest);
            $duplicate=$this->pdo->prepare('SELECT attempt_id,decision,manifest_sha256,reference_sha256,
                engine,engine_version,definitions_at,occurred_at FROM ac_creator_video_scan_receipts
                WHERE provider=? AND event_id=? LIMIT 1');
            $duplicate->execute([$provider,$claim['event_id']]);$existing=$duplicate->fetch(PDO::FETCH_ASSOC);
            $eventTime=gmdate('Y-m-d H:i:s',$claim['occurred_at']);
            $definitionsTime=gmdate('Y-m-d H:i:s',$claim['definitions_at']);
            if(is_array($existing)){
                if((int)$existing['attempt_id']!==(int)$row['attempt_id']||$existing['decision']!==$claim['decision']
                    ||!hash_equals((string)$existing['manifest_sha256'],$claim['manifest_sha256'])
                    ||!hash_equals((string)$existing['reference_sha256'],hash('sha256',$claim['reference']))
                    ||$existing['engine']!==$claim['engine']||$existing['engine_version']!==$claim['engine_version']
                    ||$existing['definitions_at']!==$definitionsTime||$existing['occurred_at']!==$eventTime)
                    throw new RuntimeException('Conflicting creator video scanner event ID.');
                $this->pdo->commit();return false;
            }
            if(!in_array($row['attempt_status'],['pending_scan','pending_review'],true)||$row['job_status']!=='processing')
                throw new RuntimeException('Creator video attempt is not awaiting scan evidence.');
            $latest=$this->pdo->prepare('SELECT occurred_at FROM ac_creator_video_scan_receipts
                WHERE attempt_id=? ORDER BY occurred_at DESC,id DESC LIMIT 1');
            $latest->execute([(int)$row['attempt_id']]);$previous=$latest->fetchColumn();
            if(is_string($previous)&&$previous>=$eventTime)throw new RuntimeException('Stale creator video scanner decision.');
            $q=$this->pdo->prepare('INSERT INTO ac_creator_video_scan_receipts
                (attempt_id,provider,event_id,decision,manifest_sha256,reference_sha256,engine,engine_version,
                 definitions_at,occurred_at,received_at) VALUES (?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
            $q->execute([(int)$row['attempt_id'],$provider,$claim['event_id'],$claim['decision'],$claim['manifest_sha256'],
                hash('sha256',$claim['reference']),$claim['engine'],$claim['engine_version'],$definitionsTime,$eventTime]);
            $next=$claim['decision']==='error'?'pending_scan':'pending_review';
            if($row['attempt_status']!==$next){
                $q=$this->pdo->prepare('UPDATE ac_creator_video_job_attempts SET status=? WHERE id=?');
                $q->execute([$next,(int)$row['attempt_id']]);
                if($q->rowCount()!==1)throw new RuntimeException('Creator video attempt changed during scan admission.');
            }
            $this->pdo->commit();return true;
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    public function review(int $jobId,int $actorId,string $decision,string $note):void
    {
        $note=trim($note);
        if($jobId<1||$actorId<1||!in_array($decision,['approved','rejected'],true)
            ||strlen($note)<10||strlen($note)>500||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$note))
            throw new RuntimeException('Invalid creator video owner review.');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' FOR UPDATE");
            $q->execute([$actorId]);$role=$q->fetchColumn();
            if(!is_string($role)||!RolePolicy::allows($role,'content.publish'))
                throw new RuntimeException('Creator video owner review permission required.');
            $q=$this->pdo->prepare('SELECT attempts FROM ac_creator_video_jobs WHERE id=? FOR UPDATE');
            $q->execute([$jobId]);$attempt=(int)$q->fetchColumn();
            if($attempt<1)throw new RuntimeException('Creator video review result not found.');
            $row=$this->lockedAttempt($jobId,$attempt);
            if($row['job_status']!=='processing'||$row['attempt_status']!=='pending_review')
                throw new RuntimeException('Creator video result is not awaiting owner review.');
            $latest=$this->pdo->prepare('SELECT decision,manifest_sha256,definitions_at,occurred_at
                FROM ac_creator_video_scan_receipts WHERE attempt_id=? ORDER BY occurred_at DESC,id DESC LIMIT 1 FOR UPDATE');
            $latest->execute([(int)$row['attempt_id']]);$receipt=$latest->fetch(PDO::FETCH_ASSOC);
            if(!is_array($receipt)||!self::receiptCurrent($receipt)
                ||!hash_equals((string)$row['manifest_sha256'],(string)$receipt['manifest_sha256']))
                throw new RuntimeException('A current signed scan for the exact video manifest is required.');
            if($decision==='approved'&&!self::receiptFresh($receipt))
                throw new RuntimeException('A current signed clean scan for the exact video manifest is required.');
            $manifest=$this->verifiedManifest($row,(string)$receipt['manifest_sha256']);
            $this->assertCurrent($row,$manifest);
            $q=$this->pdo->prepare('INSERT INTO ac_creator_video_reviews
                (attempt_id,actor_id,decision,note,reviewed_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
            $q->execute([(int)$row['attempt_id'],$actorId,$decision,$note]);
            $q=$this->pdo->prepare('UPDATE ac_creator_video_job_attempts SET status=? WHERE id=? AND status=\'pending_review\'');
            $q->execute([$decision,(int)$row['attempt_id']]);
            if($q->rowCount()!==1)throw new RuntimeException('Creator video result changed during owner review.');
            $q=$this->pdo->prepare('UPDATE ac_creator_video_jobs SET status=?,claim_token_sha256=NULL WHERE id=? AND status=\'processing\'');
            $q->execute([$decision,$jobId]);
            if($q->rowCount()!==1)throw new RuntimeException('Creator video job changed during owner review.');
            $this->audit((int)$row['content_id'],$actorId,'creator_video_'.$decision,$note);
            $this->pdo->commit();
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    /** @return array{items:list<array<string,mixed>>} */
    public function pendingPage():array
    {
        $q=$this->pdo->query("SELECT j.id AS job_id,j.attempts,a.status,a.manifest_sha256,a.staged_at,
                v.content_id,v.creator_draft_id,d.title,r.decision AS scan_decision,r.engine,r.engine_version,
                r.definitions_at,r.occurred_at
            FROM ac_creator_video_jobs j
            JOIN ac_creator_video_job_attempts a ON a.job_id=j.id AND a.attempt_number=j.attempts
            JOIN ac_creator_video_inputs v ON v.id=j.video_input_id
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            LEFT JOIN ac_creator_video_scan_receipts r ON r.id=(SELECT rr.id FROM ac_creator_video_scan_receipts rr
                WHERE rr.attempt_id=a.id ORDER BY rr.occurred_at DESC,rr.id DESC LIMIT 1)
            WHERE j.status='processing' AND a.status IN ('pending_scan','pending_review') ORDER BY j.id DESC LIMIT 50");
        return ['items'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** @param array<string,mixed> $receipt */
    public static function receiptFresh(array $receipt,?int $now=null):bool
    {
        return ($receipt['decision']??null)==='clean'&&self::receiptCurrent($receipt,$now);
    }

    /** @param array<string,mixed> $receipt */
    public static function receiptCurrent(array $receipt,?int $now=null):bool
    {
        $now??=time();if(!in_array($receipt['decision']??null,['clean','infected','error'],true))return false;
        $definitions=self::utc($receipt['definitions_at']??null);$occurred=self::utc($receipt['occurred_at']??null);
        return $definitions!==null&&$occurred!==null&&$definitions<=$occurred+300&&$occurred<=$now+300
            &&$definitions>=$now-self::MAX_RECEIPT_AGE_SECONDS&&$occurred>=$now-self::MAX_RECEIPT_AGE_SECONDS;
    }

    /** @return array<string,mixed> */
    private function lockedAttempt(int $jobId,int $attempt):array
    {
            $q=$this->pdo->prepare("SELECT j.id AS job_id,a.id AS attempt_id,a.status AS attempt_status,a.manifest_json,a.manifest_sha256,
                a.manifest_mac,a.input_sha256 AS attempt_input_sha256,a.input_bytes AS attempt_input_bytes,
                a.normalized_key,a.thumbnail_key,a.hls_bundle_key,j.status AS job_status,j.attempts,j.input_key,
                j.input_sha256,j.input_bytes,v.status AS input_status,v.content_id,d.status AS plan_status,
                c.status AS content_status,c.visibility,c.review_status
            FROM ac_creator_video_jobs j
            JOIN ac_creator_video_job_attempts a ON a.job_id=j.id AND a.attempt_number=?
            JOIN ac_creator_video_inputs v ON v.id=j.video_input_id
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
            JOIN ac_content c ON c.id=v.content_id WHERE j.id=? FOR UPDATE");
        $q->execute([$attempt,$jobId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||(int)$row['attempts']!==$attempt)throw new RuntimeException('Creator video review result not found.');
        return $row;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function verifiedManifest(array $row,string $sha):array
    {
        if(!is_string($row['manifest_json'])||!is_string($row['manifest_sha256'])
            ||!hash_equals($row['manifest_sha256'],$sha)||!hash_equals($sha,hash('sha256',$row['manifest_json'])))
            throw new RuntimeException('Creator video manifest identity changed.');
        $manifest=(new CreatorVideoManifestVerifier($this->root))->verify($row['manifest_json'],$sha);
        if(!is_string($row['manifest_mac'])||!hash_equals($row['manifest_mac'],(string)$manifest['mac']))
            throw new RuntimeException('Creator video manifest database authentication changed.');
        return $manifest;
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $manifest */
    private function assertCurrent(array $row,array $manifest):void
    {
        $pro=(int)$this->pdo->query("SELECT COUNT(*) FROM ac_installations WHERE id=1 AND edition='pro'")->fetchColumn()===1;
        if(!$pro||$row['input_status']!=='authorized'||$row['plan_status']!=='submitted'||$row['content_status']!=='draft'
            ||$row['visibility']!=='private'||$row['review_status']!=='pending'
            ||(int)$manifest['job_id']!==(int)$row['job_id']||(int)$manifest['attempt']!==(int)$row['attempts']
            ||!hash_equals((string)$row['input_key'],(string)$manifest['input']['key'])
            ||!hash_equals((string)$row['input_sha256'],(string)$manifest['input']['sha256'])
            ||(int)$row['input_bytes']!==(int)$manifest['input']['bytes']
            ||!hash_equals((string)$row['attempt_input_sha256'],(string)$manifest['input']['sha256'])
            ||(int)$row['attempt_input_bytes']!==(int)$manifest['input']['bytes']
            ||!hash_equals((string)$row['normalized_key'],(string)$manifest['normalized']['key'])
            ||!hash_equals((string)$row['thumbnail_key'],(string)$manifest['thumbnail']['key'])
            ||!hash_equals((string)$row['hls_bundle_key'],(string)$manifest['hls']['bundle_key']))
            throw new RuntimeException('Creator video authorization or exact output manifest changed.');
    }

    /** @param array<string,mixed> $claim */
    private static function validateClaim(array $claim):void
    {
        foreach(['event_id','decision','manifest_sha256','reference','engine','engine_version'] as $key)
            if(!is_string($claim[$key]??null))throw new RuntimeException('Invalid creator video scan assertion.');
        foreach(['job_id','attempt','definitions_at','occurred_at'] as $key)
            if(!is_int($claim[$key]??null))throw new RuntimeException('Invalid creator video scan assertion.');
        $now=time();
        if(preg_match('/^[A-Za-z0-9_-]{8,120}$/D',$claim['event_id'])!==1
            ||$claim['job_id']<1||$claim['attempt']<1||$claim['attempt']>3
            ||!in_array($claim['decision'],['clean','infected','error'],true)
            ||preg_match('/^[a-f0-9]{64}$/D',$claim['manifest_sha256'])!==1
            ||preg_match('/^[A-Za-z0-9_.:-]{8,190}$/D',$claim['reference'])!==1
            ||preg_match('/^[A-Za-z0-9_. -]{2,64}$/D',$claim['engine'])!==1
            ||preg_match('/^[A-Za-z0-9_.+-]{1,64}$/D',$claim['engine_version'])!==1
            ||$claim['definitions_at']>$claim['occurred_at']+300||$claim['definitions_at']<$now-7*86400
            ||$claim['occurred_at']>$now+300||$claim['occurred_at']<$now-86400)
            throw new RuntimeException('Invalid creator video scan assertion.');
    }

    private static function utc(mixed $value):?int
    {
        if(!is_string($value)||preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$value)!==1)return null;
        $t=strtotime($value.' UTC');return $t===false?null:$t;
    }

    private function audit(int $contentId,int $actorId,string $action,string $note):void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions
            (content_id,report_id,actor_id,action,note,created_at) VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$actorId,$action,$note]);
    }
}
