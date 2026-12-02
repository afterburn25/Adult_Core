<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use AdultCore\Moderation\ModerationRepository;
use AdultCore\Pro\VideoAssetBinding;
use PDO;
use RuntimeException;
use Throwable;

/** Separate human moderation of registered pending video media; never publication. */
final class CreatorVideoModeration
{
    private const MIME='application/vnd.apple.mpegurl';

    public function __construct(private readonly string $root,private readonly PDO $pdo){}

    /** @return array{items:list<array<string,mixed>>} */
    public function pendingPage():array
    {
        $q=$this->pdo->query("SELECT r.media_id,r.created_at,r.registered_at,v.content_id,v.creator_draft_id,
                d.title,a.job_id,a.attempt_number,s.decision AS scan_decision,s.definitions_at,s.occurred_at
            FROM ac_creator_video_registrations r
            JOIN ac_media m ON m.id=r.media_id
            JOIN ac_creator_video_job_attempts a ON a.id=r.attempt_id
            JOIN ac_creator_video_jobs j ON j.id=a.job_id
            JOIN ac_creator_video_inputs v ON v.id=j.video_input_id
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_content c ON c.id=v.content_id AND c.id=m.content_id
            JOIN ac_creator_video_scan_receipts s ON s.id=(SELECT ss.id FROM ac_creator_video_scan_receipts ss
                WHERE ss.attempt_id=a.id ORDER BY ss.occurred_at DESC,ss.id DESC LIMIT 1)
            WHERE r.status='registered' AND m.review_status='pending' AND m.mime_type='application/vnd.apple.mpegurl'
                AND j.status='approved' AND a.status='approved' AND v.status='authorized'
                AND d.status='submitted' AND c.status='draft' AND c.visibility='private' AND c.review_status='pending'
            ORDER BY r.id DESC LIMIT 50");
        return ['items'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** @return array{items:list<array<string,mixed>>} */
    public function pendingRestorationPage():array
    {
        $q=$this->pdo->query("SELECT r.media_id,r.created_at,r.registered_at,v.content_id,v.creator_draft_id,
                d.title,a.job_id,a.attempt_number,s.decision AS scan_decision,s.definitions_at,s.occurred_at,
                c.visibility
            FROM ac_creator_video_registrations r
            JOIN ac_media m ON m.id=r.media_id
            JOIN ac_creator_video_job_attempts a ON a.id=r.attempt_id
            JOIN ac_creator_video_jobs j ON j.id=a.job_id
            JOIN ac_creator_video_inputs v ON v.id=j.video_input_id
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_content c ON c.id=v.content_id AND c.id=m.content_id
            JOIN ac_creator_video_scan_receipts s ON s.id=(SELECT ss.id FROM ac_creator_video_scan_receipts ss
                WHERE ss.attempt_id=a.id ORDER BY ss.occurred_at DESC,ss.id DESC LIMIT 1)
            WHERE r.status='registered' AND m.review_status='pending' AND m.mime_type='application/vnd.apple.mpegurl'
                AND j.status='approved' AND a.status='approved' AND v.status='authorized'
                AND d.status='submitted' AND c.status='quarantined'
                AND c.visibility IN ('members','paid') AND c.review_status='pending'
            ORDER BY r.id DESC LIMIT 50");
        return ['items'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function review(int $mediaId,int $actorId,string $decision,string $note):void
    {
        $note=ModerationRepository::validateNote($note);
        if($mediaId<1||$actorId<1||!in_array($decision,['approved','rejected'],true))
            throw new RuntimeException('Invalid creator video media review.');
        $binding=new VideoAssetBinding($this->root,$this->pdo);
        if($decision==='approved'&&!$binding->hasPendingBinding($mediaId))
            throw new RuntimeException('Authenticated pending creator video binding required.');
        $this->pdo->beginTransaction();
        try{
            $this->requireActor($actorId,$decision);
            $identity=$this->lookup($mediaId);
            $q=$this->pdo->prepare('SELECT status FROM ac_creator_drafts WHERE id=? FOR UPDATE');
            $q->execute([(int)$identity['creator_draft_id']]);$plan=$q->fetchColumn();
            $q=$this->pdo->prepare("SELECT id FROM ac_creator_takedown_cases
                WHERE creator_draft_id=? AND status='open' AND active_token=1 LIMIT 1 FOR UPDATE");
            $q->execute([(int)$identity['creator_draft_id']]);
            if($q->fetchColumn()!==false)throw new RuntimeException('An open creator takedown blocks video media review.');
            $row=$this->locked($mediaId);
            if($plan!=='submitted'||(int)$row['creator_draft_id']!==$identity['creator_draft_id']
                ||(int)$row['content_id']!==$identity['content_id']||!$this->baseCurrent($row))
                throw new RuntimeException('Registered pending creator video media is unavailable.');
            $q=$this->pdo->prepare("SELECT 1 FROM ac_content_reports WHERE content_id=? AND status='open' LIMIT 1 FOR UPDATE");
            $q->execute([(int)$row['content_id']]);
            if($q->fetchColumn())throw new RuntimeException('Open safety reports block video media review.');
            if($decision==='approved')$this->assertApprovedEvidence($row);
            $q=$this->pdo->prepare('UPDATE ac_media SET review_status=? WHERE id=? AND review_status=\'pending\'');
            $q->execute([$decision,$mediaId]);
            if($q->rowCount()!==1)throw new RuntimeException('Creator video media changed during review.');
            $this->audit((int)$row['content_id'],$actorId,'creator_video_media_'.$decision,$note);
            $this->pdo->commit();
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}

        // The parent remains a private draft, so this check cannot expose the
        // asset. If local descriptor authentication unexpectedly changed,
        // restore pending state before reporting failure.
        if($decision==='approved'&&!$binding->hasApprovedBinding($mediaId)){
            $this->revertApproval($mediaId,$actorId);
            throw new RuntimeException('Creator video binding changed during media approval.');
        }
    }

    /** Renew the separate media approval while delivery remains quarantined. */
    public function approveQuarantined(int $mediaId,int $actorId,string $note):void
    {
        $note=ModerationRepository::validateNote($note);
        if($mediaId<1||$actorId<1)throw new RuntimeException('Invalid quarantined creator video review.');
        $binding=new VideoAssetBinding($this->root,$this->pdo);
        if(!$binding->hasPendingBinding($mediaId))
            throw new RuntimeException('Authenticated pending creator video binding required.');
        $this->pdo->beginTransaction();
        try{
            $this->requireActor($actorId,'approved');
            $identity=$this->lookup($mediaId);
            $q=$this->pdo->prepare('SELECT status FROM ac_creator_drafts WHERE id=? FOR UPDATE');
            $q->execute([(int)$identity['creator_draft_id']]);$plan=$q->fetchColumn();
            $q=$this->pdo->prepare("SELECT t.id FROM ac_creator_takedown_cases t
                LEFT JOIN ac_creator_takedown_appeals a ON a.case_id=t.id
                WHERE t.creator_draft_id=? AND (t.status='open'
                    OR (t.status='retained' AND (a.status IS NULL OR a.status<>'review_granted')))
                LIMIT 1 FOR UPDATE");
            $q->execute([(int)$identity['creator_draft_id']]);
            if($q->fetchColumn()!==false)
                throw new RuntimeException('An active or retained creator takedown blocks video restoration review.');
            $row=$this->locked($mediaId);
            if($plan!=='submitted'||(int)$row['creator_draft_id']!==$identity['creator_draft_id']
                ||(int)$row['content_id']!==$identity['content_id']||!$this->restorationPendingCurrent($row))
                throw new RuntimeException('Pending quarantined creator video media is unavailable.');
            $q=$this->pdo->prepare("SELECT 1 FROM ac_content_reports WHERE content_id=? AND status='open' LIMIT 1 FOR UPDATE");
            $q->execute([(int)$row['content_id']]);
            if($q->fetchColumn())throw new RuntimeException('Open safety reports block video restoration review.');
            $this->assertApprovedEvidence($row);
            $q=$this->pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE id=? AND review_status='pending'");
            $q->execute([$mediaId]);
            if($q->rowCount()!==1)throw new RuntimeException('Quarantined creator video media changed during review.');
            $this->audit((int)$row['content_id'],$actorId,'quarantined_creator_video_approved',$note);
            $this->pdo->commit();
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}

        if(!$binding->hasApprovedBinding($mediaId)){
            $this->revertRestorationApproval($mediaId,$actorId);
            throw new RuntimeException('Creator video binding changed during restoration review.');
        }
    }

    /**
     * Protected final-publication preflight. Reauthenticates the approved
     * descriptor, current clean receipt and every exact retained output.
     * It changes no state and grants no entitlement.
     */
    public function publicationEligible(int $mediaId):bool
    {
        if($mediaId<1||$this->pdo->inTransaction())return false;
        $binding=new VideoAssetBinding($this->root,$this->pdo);
        if(!$binding->hasApprovedBinding($mediaId))return false;
        try{
            $this->pdo->beginTransaction();
            $row=$this->locked($mediaId);
            if(!$this->approvedCurrent($row))throw new RuntimeException('Approved creator video media is unavailable.');
            $this->assertApprovedEvidence($row);
            $this->pdo->commit();
            return $binding->hasApprovedBinding($mediaId);
        }catch(Throwable){if($this->pdo->inTransaction())$this->pdo->rollBack();return false;}
    }

    /** Reauthenticate an approved video without restoring its parent content. */
    public function restorationEligible(int $mediaId):bool
    {
        if($mediaId<1||$this->pdo->inTransaction())return false;
        $binding=new VideoAssetBinding($this->root,$this->pdo);
        if(!$binding->hasApprovedBinding($mediaId))return false;
        try{
            $this->pdo->beginTransaction();
            $row=$this->locked($mediaId);
            if(!$this->restorationApprovedCurrent($row))
                throw new RuntimeException('Approved quarantined creator video media is unavailable.');
            $this->assertApprovedEvidence($row);
            $this->pdo->commit();
            return $binding->hasApprovedBinding($mediaId);
        }catch(Throwable){if($this->pdo->inTransaction())$this->pdo->rollBack();return false;}
    }

    /** @return array{creator_draft_id:int,content_id:int} */
    private function lookup(int $mediaId):array
    {
        $q=$this->pdo->prepare('SELECT v.creator_draft_id,v.content_id FROM ac_creator_video_registrations r
            JOIN ac_creator_video_job_attempts a ON a.id=r.attempt_id
            JOIN ac_creator_video_jobs j ON j.id=a.job_id
            JOIN ac_creator_video_inputs v ON v.id=j.video_input_id WHERE r.media_id=? LIMIT 1');
        $q->execute([$mediaId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||(int)$row['creator_draft_id']<1||(int)$row['content_id']<1)
            throw new RuntimeException('Registered pending creator video media is unavailable.');
        return ['creator_draft_id'=>(int)$row['creator_draft_id'],'content_id'=>(int)$row['content_id']];
    }

    /** @return array<string,mixed> */
    private function locked(int $mediaId):array
    {
        $q=$this->pdo->prepare("SELECT r.id AS registration_id,r.status AS registration_status,r.provider,
                m.id AS media_id,m.content_id,m.private_storage_key,m.mime_type,m.review_status AS media_status,
                j.id AS job_id,j.status AS job_status,j.attempts,j.input_key,j.input_sha256,j.input_bytes,
                a.id AS attempt_id,a.attempt_number,a.status AS attempt_status,a.manifest_json,a.manifest_sha256,
                a.manifest_mac,a.input_sha256 AS attempt_input_sha256,a.input_bytes AS attempt_input_bytes,
                a.normalized_key,a.thumbnail_key,a.hls_bundle_key,v.creator_draft_id,v.status AS input_status,
                v.input_key AS current_input_key,v.input_sha256 AS current_input_sha256,
                v.input_bytes AS current_input_bytes,
                d.status AS plan_status,c.status AS content_status,c.visibility,c.review_status,
                rv.decision AS owner_decision,s.decision,s.manifest_sha256 AS scan_manifest_sha256,
                s.definitions_at,s.occurred_at
            FROM ac_creator_video_registrations r
            JOIN ac_media m ON m.id=r.media_id
            JOIN ac_creator_video_job_attempts a ON a.id=r.attempt_id
            JOIN ac_creator_video_jobs j ON j.id=a.job_id
            JOIN ac_creator_video_inputs v ON v.id=j.video_input_id
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
            JOIN ac_content c ON c.id=v.content_id AND c.id=m.content_id
            JOIN ac_creator_video_reviews rv ON rv.attempt_id=a.id
            JOIN ac_creator_video_scan_receipts s ON s.id=(SELECT ss.id FROM ac_creator_video_scan_receipts ss
                WHERE ss.attempt_id=a.id ORDER BY ss.occurred_at DESC,ss.id DESC LIMIT 1)
            WHERE r.media_id=? FOR UPDATE");
        $q->execute([$mediaId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new RuntimeException('Registered pending creator video media is unavailable.');
        return $row;
    }

    /** @param array<string,mixed> $row */
    private function baseCurrent(array $row):bool
    {
        return $row['registration_status']==='registered'&&$row['provider']==='local'
            &&$row['media_status']==='pending'&&$row['mime_type']===self::MIME
            &&$row['job_status']==='approved'&&$row['attempt_status']==='approved'
            &&$row['owner_decision']==='approved'&&$row['input_status']==='authorized'
            &&$row['plan_status']==='submitted'&&$row['content_status']==='draft'
            &&$row['visibility']==='private'&&$row['review_status']==='pending'
            &&(int)$row['attempt_number']===(int)$row['attempts'];
    }

    /** @param array<string,mixed> $row */
    private function approvedCurrent(array $row):bool
    {
        return $row['registration_status']==='registered'&&$row['provider']==='local'
            &&$row['media_status']==='approved'&&$row['mime_type']===self::MIME
            &&$row['job_status']==='approved'&&$row['attempt_status']==='approved'
            &&$row['owner_decision']==='approved'&&$row['input_status']==='authorized'
            &&$row['plan_status']==='submitted'&&$row['content_status']==='draft'
            &&$row['visibility']==='private'&&$row['review_status']==='pending'
            &&(int)$row['attempt_number']===(int)$row['attempts'];
    }

    /** @param array<string,mixed> $row */
    private function restorationPendingCurrent(array $row):bool
    {
        return $this->restorationCurrent($row,'pending');
    }

    /** @param array<string,mixed> $row */
    private function restorationApprovedCurrent(array $row):bool
    {
        return $this->restorationCurrent($row,'approved');
    }

    /** @param array<string,mixed> $row */
    private function restorationCurrent(array $row,string $mediaStatus):bool
    {
        return $row['registration_status']==='registered'&&$row['provider']==='local'
            &&$row['media_status']===$mediaStatus&&$row['mime_type']===self::MIME
            &&$row['job_status']==='approved'&&$row['attempt_status']==='approved'
            &&$row['owner_decision']==='approved'&&$row['input_status']==='authorized'
            &&$row['plan_status']==='submitted'&&$row['content_status']==='quarantined'
            &&in_array($row['visibility'],['members','paid'],true)&&$row['review_status']==='pending'
            &&(int)$row['attempt_number']===(int)$row['attempts'];
    }

    /** @param array<string,mixed> $row */
    private function assertApprovedEvidence(array $row):void
    {
        if(!CreatorVideoReview::receiptFresh($row)||!is_string($row['manifest_json'])
            ||!is_string($row['manifest_sha256'])
            ||!hash_equals((string)$row['manifest_sha256'],(string)$row['scan_manifest_sha256'])
            ||!hash_equals((string)$row['manifest_sha256'],hash('sha256',(string)$row['manifest_json'])))
            throw new RuntimeException('Current clean exact-manifest video evidence required.');
        $m=(new CreatorVideoManifestVerifier($this->root))->verify((string)$row['manifest_json'],(string)$row['manifest_sha256']);
        if((int)$m['job_id']!==(int)$row['job_id']||(int)$m['attempt']!==(int)$row['attempts']
            ||!hash_equals((string)$row['manifest_mac'],(string)$m['mac'])
            ||!hash_equals((string)$row['input_key'],(string)$m['input']['key'])
            ||!hash_equals((string)$row['input_sha256'],(string)$m['input']['sha256'])
            ||(int)$row['input_bytes']!==(int)$m['input']['bytes']
            ||!hash_equals((string)$row['current_input_key'],(string)$m['input']['key'])
            ||!hash_equals((string)$row['current_input_sha256'],(string)$m['input']['sha256'])
            ||(int)$row['current_input_bytes']!==(int)$m['input']['bytes']
            ||!hash_equals((string)$row['attempt_input_sha256'],(string)$m['input']['sha256'])
            ||(int)$row['attempt_input_bytes']!==(int)$m['input']['bytes']
            ||!hash_equals((string)$row['normalized_key'],(string)$m['normalized']['key'])
            ||!hash_equals((string)$row['thumbnail_key'],(string)$m['thumbnail']['key'])
            ||!hash_equals((string)$row['hls_bundle_key'],(string)$m['hls']['bundle_key'])
            ||!hash_equals((string)$row['private_storage_key'],(string)$m['hls']['bundle_key']))
            throw new RuntimeException('Creator video authorization or exact output manifest changed.');
    }

    private function requireActor(int $actorId,string $decision):void
    {
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' FOR UPDATE");
        $q->execute([$actorId]);$role=$q->fetchColumn();
        $permission=$decision==='approved'?'content.publish':'content.moderate';
        if(!is_string($role)||!RolePolicy::allows($role,$permission))
            throw new RuntimeException('Creator video media review permission required.');
    }

    private function revertApproval(int $mediaId,int $actorId):void
    {
        try{
            $this->pdo->beginTransaction();
            $q=$this->pdo->prepare("SELECT m.content_id FROM ac_media m JOIN ac_content c ON c.id=m.content_id
                WHERE m.id=? AND m.review_status='approved' AND c.status='draft'
                    AND c.visibility='private' AND c.review_status='pending' FOR UPDATE");
            $q->execute([$mediaId]);$contentId=(int)$q->fetchColumn();
            if($contentId>0){
                $this->pdo->prepare("UPDATE ac_media SET review_status='pending' WHERE id=? AND review_status='approved'")
                    ->execute([$mediaId]);
                $this->audit($contentId,$actorId,'creator_video_media_approval_reverted',
                    'Authenticated private binding changed after review; media returned to pending and content remained unpublished.');
            }
            $this->pdo->commit();
        }catch(Throwable){if($this->pdo->inTransaction())$this->pdo->rollBack();}
    }

    private function revertRestorationApproval(int $mediaId,int $actorId):void
    {
        try{
            $this->pdo->beginTransaction();
            $q=$this->pdo->prepare("SELECT m.content_id FROM ac_media m JOIN ac_content c ON c.id=m.content_id
                WHERE m.id=? AND m.review_status='approved' AND c.status='quarantined'
                    AND c.visibility IN ('members','paid') AND c.review_status='pending' FOR UPDATE");
            $q->execute([$mediaId]);$contentId=(int)$q->fetchColumn();
            if($contentId>0){
                $this->pdo->prepare("UPDATE ac_media SET review_status='pending' WHERE id=? AND review_status='approved'")
                    ->execute([$mediaId]);
                $this->audit($contentId,$actorId,'quarantined_creator_video_approval_reverted',
                    'Authenticated binding changed after renewed review; media returned to pending and content remained quarantined.');
            }
            $this->pdo->commit();
        }catch(Throwable){if($this->pdo->inTransaction())$this->pdo->rollBack();}
    }

    private function audit(int $contentId,int $actorId,string $action,string $note):void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions
            (content_id,report_id,actor_id,action,note,created_at) VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$actorId,$action,$note]);
    }
}
