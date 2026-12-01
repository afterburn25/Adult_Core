<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use AdultCore\Pro\ProWorkerExecutionGuard;
use AdultCore\Pro\VideoAssetBinding;
use PDO;
use RuntimeException;
use Throwable;

/** Converts one approved exact result into pending private delivery metadata only. */
final class CreatorVideoRegistration
{
    private const MIME='application/vnd.apple.mpegurl';

    public function __construct(private readonly string $root,private readonly PDO $pdo){}

    /** @return array{registration_id:int,media_id:int,status:string} */
    public function register(int $jobId,int $actorId):array
    {
        if(PHP_SAPI!=='cli'||$jobId<1||$actorId<1)
            throw new RuntimeException('Creator video registration requires trusted CLI identifiers.');
        $guard=ProWorkerExecutionGuard::enter($this->root);
        $registration=null;$manifest=null;
        try{
            $this->pdo->beginTransaction();
            try{
                $this->requirePublisher($actorId);
                $row=$this->approvedAttempt($jobId);
                $manifest=$this->verifiedCurrent($row);
                $q=$this->pdo->prepare('SELECT id,media_id,status FROM ac_creator_video_registrations WHERE attempt_id=? FOR UPDATE');
                $q->execute([(int)$row['attempt_id']]);$existing=$q->fetch(PDO::FETCH_ASSOC);
                if(is_array($existing)){
                    $this->assertPendingMedia((int)$existing['media_id'],(int)$row['content_id'],(string)$manifest['hls']['bundle_key']);
                    $registration=['id'=>(int)$existing['id'],'media_id'=>(int)$existing['media_id'],'status'=>(string)$existing['status']];
                    if($registration['status']!=='registered'){
                        $q=$this->pdo->prepare("UPDATE ac_creator_video_registrations SET status='registering',actor_id=?,failed_at=NULL,failure_note=NULL WHERE id=?");
                        $q->execute([$actorId,$registration['id']]);$registration['status']='registering';
                    }
                }else{
                    $q=$this->pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status) VALUES (?,?,?,'pending')");
                    $q->execute([(int)$row['content_id'],(string)$manifest['hls']['bundle_key'],self::MIME]);
                    $mediaId=(int)$this->pdo->lastInsertId();
                    $q=$this->pdo->prepare("INSERT INTO ac_creator_video_registrations
                        (attempt_id,media_id,actor_id,provider,status,created_at) VALUES (?,?,?,'local','registering',UTC_TIMESTAMP())");
                    $q->execute([(int)$row['attempt_id'],$mediaId,$actorId]);
                    $registration=['id'=>(int)$this->pdo->lastInsertId(),'media_id'=>$mediaId,'status'=>'registering'];
                }
                $this->pdo->commit();
            }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}

            $binding=new VideoAssetBinding($this->root,$this->pdo);
            if(!$binding->hasPendingBinding($registration['media_id'])){
                try{
                    $binding->register($registration['media_id'],'local',(string)$manifest['normalized']['key'],
                        (int)$manifest['normalized']['bytes'],(string)$manifest['normalized']['sha256'],
                        (int)$manifest['hls']['manifest_bytes']);
                }catch(Throwable $error){
                    if(!$binding->hasPendingBinding($registration['media_id'])){
                        $this->fail($registration['id'],$error);throw $error;
                    }
                }
            }
            if($registration['status']==='registered')
                return ['registration_id'=>$registration['id'],'media_id'=>$registration['media_id'],'status'=>'registered'];

            $this->pdo->beginTransaction();
            try{
                $row=$this->approvedAttempt($jobId);
                $current=$this->verifiedCurrent($row);
                if($current!==$manifest)throw new RuntimeException('Creator video manifest changed during registration.');
                $this->assertPendingMedia($registration['media_id'],(int)$row['content_id'],(string)$manifest['hls']['bundle_key']);
                $q=$this->pdo->prepare('SELECT attempt_id,media_id,status FROM ac_creator_video_registrations WHERE id=? FOR UPDATE');
                $q->execute([$registration['id']]);$locked=$q->fetch(PDO::FETCH_ASSOC);
                if(!is_array($locked)||(int)$locked['attempt_id']!==(int)$row['attempt_id']
                    ||(int)$locked['media_id']!==$registration['media_id'])
                    throw new RuntimeException('Creator video registration identity changed before completion.');
                if($locked['status']==='registered'){
                    $this->pdo->commit();
                    return ['registration_id'=>$registration['id'],'media_id'=>$registration['media_id'],'status'=>'registered'];
                }
                if($locked['status']!=='registering')throw new RuntimeException('Creator video registration state changed before completion.');
                $q=$this->pdo->prepare("UPDATE ac_creator_video_registrations SET status='registered',registered_at=UTC_TIMESTAMP(),failed_at=NULL,failure_note=NULL
                    WHERE id=? AND attempt_id=? AND media_id=? AND status='registering'");
                $q->execute([$registration['id'],(int)$row['attempt_id'],$registration['media_id']]);
                if($q->rowCount()!==1)throw new RuntimeException('Creator video registration changed before completion.');
                $q=$this->pdo->prepare("INSERT INTO ac_moderation_actions
                    (content_id,report_id,actor_id,action,note,created_at) VALUES (?,NULL,?,'creator_video_registered_pending',?,UTC_TIMESTAMP())");
                $q->execute([(int)$row['content_id'],$actorId,
                    'Approved exact creator video outputs registered as pending private media; no media/content approval, entitlement, or publication occurred.']);
                $this->pdo->commit();
                return ['registration_id'=>$registration['id'],'media_id'=>$registration['media_id'],'status'=>'registered'];
            }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();$this->fail($registration['id'],$error);throw $error;}
        }finally{fclose($guard);}
    }

    private function requirePublisher(int $actorId):void
    {
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' FOR UPDATE");
        $q->execute([$actorId]);$role=$q->fetchColumn();
        if(!is_string($role)||!RolePolicy::allows($role,'content.publish'))
            throw new RuntimeException('Creator video registration permission required.');
    }

    /** @return array<string,mixed> */
    private function approvedAttempt(int $jobId):array
    {
        $q=$this->pdo->prepare("SELECT j.id AS job_id,j.status AS job_status,j.attempts,a.id AS attempt_id,
                a.status AS attempt_status,a.manifest_json,a.manifest_sha256,a.manifest_mac,
                a.input_sha256 AS attempt_input_sha256,a.input_bytes AS attempt_input_bytes,a.normalized_key,
                a.thumbnail_key,a.hls_bundle_key,j.input_key,j.input_sha256,j.input_bytes,v.status AS input_status,
                v.content_id,d.status AS plan_status,c.status AS content_status,c.visibility,c.review_status,
                r.decision AS owner_decision,s.decision,s.manifest_sha256 AS scan_manifest_sha256,
                s.definitions_at,s.occurred_at
            FROM ac_creator_video_jobs j
            JOIN ac_creator_video_job_attempts a ON a.job_id=j.id AND a.attempt_number=j.attempts
            JOIN ac_creator_video_inputs v ON v.id=j.video_input_id
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
            JOIN ac_content c ON c.id=v.content_id
            JOIN ac_creator_video_reviews r ON r.attempt_id=a.id
            JOIN ac_creator_video_scan_receipts s ON s.id=(SELECT ss.id FROM ac_creator_video_scan_receipts ss
                WHERE ss.attempt_id=a.id ORDER BY ss.occurred_at DESC,ss.id DESC LIMIT 1)
            WHERE j.id=? FOR UPDATE");
        $q->execute([$jobId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||$row['job_status']!=='approved'||$row['attempt_status']!=='approved'
            ||$row['owner_decision']!=='approved'||!CreatorVideoReview::receiptFresh($row))
            throw new RuntimeException('Clean owner-approved creator video result required.');
        return $row;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function verifiedCurrent(array $row):array
    {
        if(!is_string($row['manifest_json'])||!is_string($row['manifest_sha256'])
            ||!hash_equals((string)$row['manifest_sha256'],(string)$row['scan_manifest_sha256'])
            ||!hash_equals((string)$row['manifest_sha256'],hash('sha256',(string)$row['manifest_json'])))
            throw new RuntimeException('Creator video registration manifest identity changed.');
        $m=(new CreatorVideoManifestVerifier($this->root))->verify((string)$row['manifest_json'],(string)$row['manifest_sha256']);
        if($row['input_status']!=='authorized'||$row['plan_status']!=='submitted'||$row['content_status']!=='draft'
            ||$row['visibility']!=='private'||$row['review_status']!=='pending'
            ||(int)$m['job_id']!==(int)$row['job_id']||(int)$m['attempt']!==(int)$row['attempts']
            ||!hash_equals((string)$row['manifest_mac'],(string)$m['mac'])
            ||!hash_equals((string)$row['input_key'],(string)$m['input']['key'])
            ||!hash_equals((string)$row['input_sha256'],(string)$m['input']['sha256'])
            ||(int)$row['input_bytes']!==(int)$m['input']['bytes']
            ||!hash_equals((string)$row['attempt_input_sha256'],(string)$m['input']['sha256'])
            ||(int)$row['attempt_input_bytes']!==(int)$m['input']['bytes']
            ||!hash_equals((string)$row['normalized_key'],(string)$m['normalized']['key'])
            ||!hash_equals((string)$row['thumbnail_key'],(string)$m['thumbnail']['key'])
            ||!hash_equals((string)$row['hls_bundle_key'],(string)$m['hls']['bundle_key']))
            throw new RuntimeException('Creator video authorization or exact output manifest changed.');
        return $m;
    }

    private function assertPendingMedia(int $mediaId,int $contentId,string $bundle):void
    {
        $q=$this->pdo->prepare('SELECT content_id,private_storage_key,mime_type,review_status FROM ac_media WHERE id=? FOR UPDATE');
        $q->execute([$mediaId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||(int)$row['content_id']!==$contentId||$row['private_storage_key']!==$bundle
            ||$row['mime_type']!==self::MIME||$row['review_status']!=='pending')
            throw new RuntimeException('Pending creator video media registration changed.');
    }

    private function fail(int $registrationId,Throwable $error):void
    {
        if($this->pdo->inTransaction())return;
        $note=preg_replace('/[\x00-\x1f\x7f]+/',' ',trim($error->getMessage()))?:'Private binding registration failed.';
        $note=substr($note,0,500);
        try{$q=$this->pdo->prepare("UPDATE ac_creator_video_registrations SET status='failed',failed_at=UTC_TIMESTAMP(),failure_note=?
            WHERE id=? AND status='registering'");$q->execute([$note,$registrationId]);}catch(Throwable){}
    }
}
