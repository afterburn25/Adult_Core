<?php

declare(strict_types=1);

namespace AdultCore\Moderation;

use AdultCore\Member\MemberNotifications;
use AdultCore\Auth\RolePolicy;
use AdultCore\Creator\CreatorGalleryPresentation;
use AdultCore\Media\PrivateMedia;
use AdultCore\Creator\CreatorVideoReview;
use AdultCore\Verification\PerformerConsentScope;
use PDO;
use RuntimeException;
use Throwable;

/** Quarantine-first moderation with separately gated exact-evidence publication. */
final class ModerationRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public static function validateTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '' || strlen($title) > 190 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $title)) {
            throw new RuntimeException('Use a title between 1 and 190 bytes.');
        }
        return $title;
    }

    public static function validateNote(string $note): string
    {
        $note = trim($note);
        if (strlen($note) < 10 || strlen($note) > 500 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $note)) {
            throw new RuntimeException('Enter a review explanation between 10 and 500 bytes.');
        }
        return $note;
    }

    public static function validateReportReason(string $reason): string
    {
        $reason = trim($reason);
        if (strlen($reason) < 10 || strlen($reason) > 1000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $reason)) {
            throw new RuntimeException('Enter a report reason between 10 and 1000 bytes.');
        }
        return $reason;
    }

    public function createDraft(string $title, int $actorId): int
    {
        $title = self::validateTitle($title);
        $this->requireModerator($actorId);
        $this->pdo->beginTransaction();
        try {
            $q = $this->pdo->prepare("INSERT INTO ac_content (title,status,visibility,review_status,requires_consent,created_at) VALUES (?,'draft','private','pending',1,UTC_TIMESTAMP())");
            $q->execute([$title]);
            $id = (int) $this->pdo->lastInsertId();
            $this->audit($id, null, $actorId, 'draft_created', 'New private draft created; publishing is not enabled.');
            $this->pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Edit the private title only while the draft is still unreviewed.
     * The original title is an optimistic concurrency token: two moderators
     * must not silently overwrite each other's changes. No status changes.
     */
    public function renameDraft(int $contentId, int $actorId, string $expectedTitle, string $newTitle): void
    {
        if ($contentId < 1) throw new RuntimeException('Invalid record ID.');
        $expectedTitle=self::validateTitle($expectedTitle);
        $newTitle=self::validateTitle($newTitle);
        $this->requireModerator($actorId);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT title,status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['status']!=='draft'
                || $row['visibility']!=='private' || $row['review_status']!=='pending') {
                throw new RuntimeException('Only private, unreviewed drafts can be edited.');
            }
            if (!hash_equals((string)$row['title'],$expectedTitle)) {
                throw new RuntimeException('Draft changed; reload the moderation queue before editing.');
            }
            if (hash_equals((string)$row['title'],$newTitle)) {
                throw new RuntimeException('Draft title is unchanged.');
            }
            $this->pdo->prepare('UPDATE ac_content SET title=? WHERE id=?')->execute([$newTitle,$contentId]);
            // Do not duplicate potentially sensitive draft titles in audit notes.
            $this->audit($contentId,null,$actorId,'draft_renamed',
                'Private draft title edited; visibility and review status unchanged.');
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Prepare a future paid-tier association for a private draft. Neither
     * visibility nor review status changes; no payment or content grant occurs.
     * A stale expected tier is rejected to avoid overwriting another edit.
     */
    public function assignDraftTier(int $contentId, int $actorId, ?int $expectedTierId, ?int $tierId): void
    {
        if ($contentId<1 || ($tierId!==null && $tierId<1)
            || ($expectedTierId!==null && $expectedTierId<1)) {
            throw new RuntimeException('Invalid draft tier assignment.');
        }
        $this->requireModerator($actorId);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT status,visibility,review_status,tier_id FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $draft=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($draft) || $draft['status']!=='draft'
                || $draft['visibility']!=='private' || $draft['review_status']!=='pending') {
                throw new RuntimeException('Only private, unreviewed drafts can receive a tier.');
            }
            $prior=$draft['tier_id']===null ? null : (int)$draft['tier_id'];
            if ($prior!==$expectedTierId) {
                throw new RuntimeException('Draft tier changed; reload the moderation queue.');
            }
            if ($prior===$tierId) throw new RuntimeException('Draft tier assignment is unchanged.');
            if ($tierId!==null) {
                $tier=$this->pdo->prepare('SELECT id FROM ac_membership_tiers WHERE id=? LIMIT 1');
                $tier->execute([$tierId]);
                if ($tier->fetchColumn()===false) {
                    throw new RuntimeException('Choose an existing membership tier.');
                }
                // An inactive catalog label may be prepared on a PRIVATE draft.
                // This never changes the tier's entitlement-active flag.
            }
            $this->pdo->prepare('UPDATE ac_content SET tier_id=? WHERE id=?')->execute([$tierId,$contentId]);
            $this->audit($contentId,null,$actorId,'draft_tier_changed',
                'Future tier association edited; draft remains private and unpublished.');
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Reject one image in an unpublished draft without deleting its private
     * bytes (which may require legal retention). This cannot mark anything
     * approved, restore a quarantined draft or publish a member gallery.
     */
    public function rejectDraftImage(int $mediaId, int $actorId, string $note): void
    {
        if ($mediaId < 1) throw new RuntimeException('Invalid record ID.');
        $note=self::validateNote($note);
        $this->requireModerator($actorId);
        $this->pdo->beginTransaction();
        try {
            // Identify parent, then lock parent before the media row to match
            // the staging path's locking order and avoid deadlocks.
            $lookup=$this->pdo->prepare('SELECT content_id FROM ac_media WHERE id=?');
            $lookup->execute([$mediaId]);
            $contentId=(int)$lookup->fetchColumn();
            if ($contentId < 1) throw new RuntimeException('Pending private draft image not found.');
            $q=$this->pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            $asset=$this->pdo->prepare('SELECT content_id,review_status FROM ac_media WHERE id=? FOR UPDATE');
            $asset->execute([$mediaId]);
            $media=$asset->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || !is_array($media) || (int)$media['content_id']!==$contentId
                || $content['status']!=='draft' || $content['visibility']!=='private'
                || $content['review_status']!=='pending' || $media['review_status']!=='pending') {
                throw new RuntimeException('Pending private draft image not found.');
            }
            $this->pdo->prepare("UPDATE ac_media SET review_status='rejected' WHERE id=?")->execute([$mediaId]);
            $this->audit($contentId,null,$actorId,'image_rejected',$note);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Human approval after a current signed clean scan; never publishes alone. */
    public function approveDraftImage(
        int $mediaId,
        int $actorId,
        string $note,
        PrivateMedia $storage,
    ): void {
        if ($mediaId<1) throw new RuntimeException('Invalid record ID.');
        $note=self::validateNote($note);
        $this->pdo->beginTransaction();
        try {
            $this->requirePublisher($actorId);
            $lookup=$this->pdo->prepare('SELECT content_id FROM ac_media WHERE id=?');
            $lookup->execute([$mediaId]);
            $contentId=(int)$lookup->fetchColumn();
            if ($contentId<1) throw new RuntimeException('Pending private draft image not found.');
            $q=$this->pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            $q=$this->pdo->prepare('SELECT private_storage_key,mime_type,review_status
                FROM ac_media WHERE id=? AND content_id=? FOR UPDATE');
            $q->execute([$mediaId,$contentId]);
            $media=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || !is_array($media)
                || $content['status']!=='draft' || $content['visibility']!=='private'
                || $content['review_status']!=='pending' || $media['review_status']!=='pending'
                || !PrivateMedia::validMime((string)$media['mime_type'])) {
                throw new RuntimeException('Pending private draft image not found.');
            }
            if (!(new MediaScanRegistry($this->pdo,$storage))->currentlyClean(
                $mediaId,(string)$media['private_storage_key'],(string)$media['mime_type'])) {
                throw new RuntimeException('A current signed clean scan for the exact private image is required.');
            }
            $q=$this->pdo->prepare("SELECT 1 FROM ac_creator_takedown_cases
                WHERE content_id=? AND status='open' AND active_token=1 LIMIT 1");
            $q->execute([$contentId]);
            if ($q->fetchColumn()) throw new RuntimeException('An open creator takedown blocks approval.');
            $this->pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE id=?")
                ->execute([$mediaId]);
            $this->audit($contentId,null,$actorId,'image_approved',$note);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Human review of independently asserted age and consent evidence. */
    public function approvePerformerRecord(int $performerId,int $actorId,string $note): void
    {
        if ($performerId<1) throw new RuntimeException('Invalid performer record.');
        $note=self::validateNote($note);
        $this->pdo->beginTransaction();
        try {
            $this->requirePublisher($actorId);
            $lookup=$this->pdo->prepare('SELECT content_id FROM ac_performer_records WHERE id=?');
            $lookup->execute([$performerId]);
            $contentId=(int)$lookup->fetchColumn();
            if ($contentId<1) throw new RuntimeException('Pending performer record not found.');
            $q=$this->pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            $q=$this->pdo->prepare('SELECT verified_at,consent_at,review_status
                FROM ac_performer_records WHERE id=? AND content_id=? FOR UPDATE');
            $q->execute([$performerId,$contentId]);
            $record=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || !is_array($record)
                || $content['status']!=='draft' || $content['visibility']!=='private'
                || $content['review_status']!=='pending' || $record['review_status']!=='pending'
                || $record['verified_at']===null || $record['consent_at']===null) {
                throw new RuntimeException('Complete pending performer evidence is required.');
            }
            if(!PerformerConsentScope::performerCovered($this->pdo,$performerId,$contentId))
                throw new RuntimeException('Performer consent does not cover the current media set.');
            $q=$this->pdo->prepare("SELECT 1 FROM ac_creator_takedown_cases
                WHERE content_id=? AND status='open' AND active_token=1 LIMIT 1");
            $q->execute([$contentId]);
            if ($q->fetchColumn()) throw new RuntimeException('An open creator takedown blocks approval.');
            $this->pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")
                ->execute([$performerId]);
            $this->audit($contentId,null,$actorId,'performer_approved',$note);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Re-review one exact image while a previously published gallery is quarantined. */
    public function approveQuarantinedImage(
        int $mediaId,
        int $actorId,
        string $note,
        PrivateMedia $storage,
    ): void {
        if ($mediaId<1) throw new RuntimeException('Invalid record ID.');
        $note=self::validateNote($note);
        $this->pdo->beginTransaction();
        try {
            $this->requirePublisher($actorId);
            $lookup=$this->pdo->prepare('SELECT content_id FROM ac_media WHERE id=?');
            $lookup->execute([$mediaId]);
            $contentId=(int)$lookup->fetchColumn();
            if ($contentId<1) throw new RuntimeException('Pending quarantined image not found.');
            $this->lockRestorationOwner($contentId);
            $q=$this->pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            $q=$this->pdo->prepare('SELECT private_storage_key,mime_type,review_status
                FROM ac_media WHERE id=? AND content_id=? FOR UPDATE');
            $q->execute([$mediaId,$contentId]);
            $media=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || !is_array($media)
                || $content['status']!=='quarantined'
                || !in_array($content['visibility'],['members','paid'],true)
                || $content['review_status']!=='pending' || $media['review_status']!=='pending'
                || !PrivateMedia::validMime((string)$media['mime_type'])) {
                throw new RuntimeException('Pending quarantined image not found.');
            }
            if (!(new MediaScanRegistry($this->pdo,$storage))->currentlyClean(
                $mediaId,(string)$media['private_storage_key'],(string)$media['mime_type'])) {
                throw new RuntimeException('A current signed clean scan for the exact private image is required.');
            }
            $this->assertRestorationCasesClear($contentId);
            $this->pdo->prepare("UPDATE ac_media SET review_status='approved' WHERE id=?")
                ->execute([$mediaId]);
            $this->audit($contentId,null,$actorId,'quarantined_image_approved',$note);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Re-review changed independent age/consent evidence before restoration. */
    public function approveQuarantinedPerformerRecord(int $performerId,int $actorId,string $note): void
    {
        if ($performerId<1) throw new RuntimeException('Invalid performer record.');
        $note=self::validateNote($note);
        $this->pdo->beginTransaction();
        try {
            $this->requirePublisher($actorId);
            $lookup=$this->pdo->prepare('SELECT content_id FROM ac_performer_records WHERE id=?');
            $lookup->execute([$performerId]);
            $contentId=(int)$lookup->fetchColumn();
            if ($contentId<1) throw new RuntimeException('Pending quarantined performer record not found.');
            $this->lockRestorationOwner($contentId);
            $q=$this->pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            $q=$this->pdo->prepare('SELECT verified_at,consent_at,review_status
                FROM ac_performer_records WHERE id=? AND content_id=? FOR UPDATE');
            $q->execute([$performerId,$contentId]);
            $record=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || !is_array($record)
                || $content['status']!=='quarantined'
                || !in_array($content['visibility'],['members','paid'],true)
                || $content['review_status']!=='pending' || $record['review_status']!=='pending'
                || $record['verified_at']===null || $record['consent_at']===null) {
                throw new RuntimeException('Complete pending quarantined performer evidence is required.');
            }
            if(!PerformerConsentScope::performerCovered($this->pdo,$performerId,$contentId))
                throw new RuntimeException('Performer consent does not cover the current media set.');
            $this->assertRestorationCasesClear($contentId);
            $this->pdo->prepare("UPDATE ac_performer_records SET review_status='approved' WHERE id=?")
                ->execute([$performerId]);
            $this->audit($contentId,null,$actorId,'quarantined_performer_approved',$note);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * First publication only. Quarantined/rejected content must use a later,
     * independently reviewed restoration workflow and cannot enter here.
     */
    public function publishDraft(
        int $contentId,
        int $actorId,
        string $expectedTitle,
        string $visibility,
        string $note,
        PrivateMedia $storage,
        ?callable $videoEligible=null,
    ): void {
        if ($contentId<1 || !in_array($visibility,['members','paid'],true)) {
            throw new RuntimeException('Invalid controlled publication request.');
        }
        $expectedTitle=self::validateTitle($expectedTitle);
        $note=self::validateNote($note);
        // Authenticate every currently attached HLS binding and exact output
        // before entering the final SQL transaction. The transaction below
        // then rechecks the identical media set and fresh scan state.
        $videoReady=[];
        $q=$this->pdo->prepare("SELECT id FROM ac_media WHERE content_id=?
            AND mime_type='application/vnd.apple.mpegurl' ORDER BY id ASC");
        $q->execute([$contentId]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id){
            $id=(int)$id;
            if($id<1||$videoEligible===null||$videoEligible($id)!==true)
                throw new RuntimeException('Every gallery video requires current scan, binding and human approval.');
            $videoReady[$id]=true;
        }
        $this->pdo->beginTransaction();
        try {
            $this->requirePublisher($actorId);
            // Creator operations lock plan -> takedown case -> content. Match
            // that order so a concurrent withdrawal/takedown cannot race the
            // final publication checks or deadlock with this transaction.
            $q=$this->pdo->prepare('SELECT creator_draft_id FROM ac_creator_content
                WHERE content_id=? LIMIT 1');
            $q->execute([$contentId]);
            $mappedDraft=$q->fetchColumn();
            $creatorPlan=false;
            if ($mappedDraft!==false) {
                $mappedDraft=(int)$mappedDraft;
                $q=$this->pdo->prepare('SELECT status FROM ac_creator_drafts WHERE id=? FOR UPDATE');
                $q->execute([$mappedDraft]);
                $creatorPlan=$q->fetchColumn();
                if ($creatorPlan===false) {
                    throw new RuntimeException('Creator content ownership is unavailable.');
                }
                $q=$this->pdo->prepare("SELECT id FROM ac_creator_takedown_cases
                    WHERE creator_draft_id=? AND status='open' AND active_token=1
                    LIMIT 1 FOR UPDATE");
                $q->execute([$mappedDraft]);
                if ($q->fetchColumn()!==false) {
                    throw new RuntimeException('An open creator takedown blocks publication.');
                }
            }
            $q=$this->pdo->prepare('SELECT title,status,visibility,review_status,tier_id,
                requires_consent,expected_performers FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || $content['status']!=='draft'
                || $content['visibility']!=='private' || $content['review_status']!=='pending'
                || (int)$content['requires_consent']!==1
                || !hash_equals((string)$content['title'],$expectedTitle)) {
                throw new RuntimeException('Private draft changed or is not eligible for first publication.');
            }
            $tierId=$content['tier_id']===null?null:(int)$content['tier_id'];
            if (($visibility==='members' && $tierId!==null)
                || ($visibility==='paid' && $tierId===null)) {
                throw new RuntimeException('Publication visibility does not match the draft tier.');
            }
            if ($tierId!==null) {
                $tier=$this->pdo->prepare('SELECT 1 FROM ac_membership_tiers WHERE id=? AND is_active=1 LIMIT 1');
                $tier->execute([$tierId]);
                if (!$tier->fetchColumn()) throw new RuntimeException('An active paid tier is required for publication.');
            }
            $q=$this->pdo->prepare("SELECT 1 FROM ac_content_reports WHERE content_id=? AND status='open' LIMIT 1");
            $q->execute([$contentId]);
            if ($q->fetchColumn()) throw new RuntimeException('Open safety reports block publication.');
            if ($creatorPlan!==false && $creatorPlan!=='submitted') {
                throw new RuntimeException('Creator content must be submitted for moderation before publication.');
            }

            $q=$this->pdo->prepare("SELECT m.id,m.private_storage_key,m.mime_type,m.review_status,
                    r.status AS video_registration_status,a.status AS video_attempt_status,
                    j.status AS video_job_status,s.decision,s.definitions_at,s.occurred_at
                FROM ac_media m
                LEFT JOIN ac_creator_video_registrations r ON r.media_id=m.id
                LEFT JOIN ac_creator_video_job_attempts a ON a.id=r.attempt_id
                LEFT JOIN ac_creator_video_jobs j ON j.id=a.job_id
                LEFT JOIN ac_creator_video_scan_receipts s ON s.id=(SELECT ss.id FROM ac_creator_video_scan_receipts ss
                    WHERE ss.attempt_id=a.id ORDER BY ss.occurred_at DESC,ss.id DESC LIMIT 1)
                WHERE m.content_id=? ORDER BY m.id ASC FOR UPDATE");
            $q->execute([$contentId]);
            $media=$q->fetchAll(PDO::FETCH_ASSOC);
            if ($media===[] || count($media)>40) {
                throw new RuntimeException('A controlled gallery requires 1–40 reviewed images.');
            }
            $scans=new MediaScanRegistry($this->pdo,$storage);
            foreach ($media as $asset) {
                if($asset['review_status']!=='approved'){
                    throw new RuntimeException('Every gallery image requires current scan and human approval.');
                }
                if(PrivateMedia::validMime((string)$asset['mime_type'])){
                    if(!$scans->currentlyClean((int)$asset['id'],(string)$asset['private_storage_key'],
                        (string)$asset['mime_type']))
                        throw new RuntimeException('Every gallery image requires current scan and human approval.');
                    continue;
                }
                if($asset['mime_type']==='application/vnd.apple.mpegurl'
                    &&isset($videoReady[(int)$asset['id']])
                    &&$asset['video_registration_status']==='registered'
                    &&$asset['video_attempt_status']==='approved'&&$asset['video_job_status']==='approved'
                    &&CreatorVideoReview::receiptFresh($asset))continue;
                if($asset['mime_type']==='application/vnd.apple.mpegurl')
                    throw new RuntimeException('Every gallery video requires current scan, binding and human approval.');
                else{
                    throw new RuntimeException('Every gallery image requires current scan and human approval.');
                }
            }
            (new CreatorGalleryPresentation($this->pdo))->requireCurrent(
                $contentId,array_map(static fn(array $asset):int=>(int)$asset['id'],$media)
            );

            $expected=(int)$content['expected_performers'];
            if ($expected<1 || $expected>20) {
                throw new RuntimeException('A complete declared performer roster is required.');
            }
            $q=$this->pdo->prepare('SELECT id,review_status,verified_at,consent_at
                FROM ac_performer_records WHERE content_id=? ORDER BY id ASC FOR UPDATE');
            $q->execute([$contentId]);
            $performers=$q->fetchAll(PDO::FETCH_ASSOC);
            $complete=count($performers)===$expected;
            foreach ($performers as $performer) {
                if ($performer['review_status']!=='approved'
                    || $performer['verified_at']===null || $performer['consent_at']===null) {
                    $complete=false;
                    break;
                }
            }
            if (!$complete) {
                throw new RuntimeException('Every declared performer requires verified, consented human approval.');
            }
            if(!PerformerConsentScope::contentCovered($this->pdo,$contentId))
                throw new RuntimeException('Every declared performer consent must cover the current media set.');
            $q=$this->pdo->prepare("UPDATE ac_content SET status='published',visibility=?,review_status='approved'
                WHERE id=? AND status='draft' AND visibility='private' AND review_status='pending' AND title=?");
            $q->execute([$visibility,$contentId,$expectedTitle]);
            if ($q->rowCount()!==1) {
                throw new RuntimeException('Private draft changed or is not eligible for first publication.');
            }
            MemberNotifications::recordContentEvent($this->pdo,$contentId,'published');
            $this->audit($contentId,null,$actorId,'content_published',$note);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * Restore only a previously published gallery after a complete fresh
     * owner/admin review. Private drafts and rejected content cannot enter.
     */
    public function restoreQuarantinedContent(
        int $contentId,
        int $actorId,
        string $expectedTitle,
        string $expectedVisibility,
        string $note,
        PrivateMedia $storage,
        ?callable $videoEligible=null,
    ): void {
        if ($contentId<1 || !in_array($expectedVisibility,['members','paid'],true)) {
            throw new RuntimeException('Invalid controlled restoration request.');
        }
        $expectedTitle=self::validateTitle($expectedTitle);
        $note=self::validateNote($note);
        $videoReady=[];
        $q=$this->pdo->prepare("SELECT id FROM ac_media
            WHERE content_id=? AND mime_type='application/vnd.apple.mpegurl' ORDER BY id ASC");
        $q->execute([$contentId]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $rawId){
            $id=(int)$rawId;
            if($id<1||$videoEligible===null||$videoEligible($id)!==true)
                throw new RuntimeException('Every quarantined video requires current scan, renewed approval and binding.');
            $videoReady[$id]=true;
        }
        $this->pdo->beginTransaction();
        try {
            $this->requirePublisher($actorId);
            $creatorPlan=$this->lockRestorationOwner($contentId);
            $this->assertRestorationCasesClear($contentId);
            $q=$this->pdo->prepare('SELECT title,status,visibility,review_status,tier_id,
                requires_consent,expected_performers FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || $content['status']!=='quarantined'
                || $content['review_status']!=='pending'
                || !hash_equals((string)$content['title'],$expectedTitle)
                || !hash_equals((string)$content['visibility'],$expectedVisibility)
                || (int)$content['requires_consent']!==1) {
                throw new RuntimeException('Quarantined publication changed or is not eligible for restoration.');
            }
            if ($creatorPlan!==false && $creatorPlan!=='submitted') {
                throw new RuntimeException('Creator content must be submitted for moderation before restoration.');
            }
            $tierId=$content['tier_id']===null?null:(int)$content['tier_id'];
            if (($expectedVisibility==='members' && $tierId!==null)
                || ($expectedVisibility==='paid' && $tierId===null)) {
                throw new RuntimeException('Restoration visibility does not match the content tier.');
            }
            if ($tierId!==null) {
                $tier=$this->pdo->prepare('SELECT 1 FROM ac_membership_tiers WHERE id=? AND is_active=1 LIMIT 1');
                $tier->execute([$tierId]);
                if (!$tier->fetchColumn()) throw new RuntimeException('An active paid tier is required for restoration.');
            }
            $q=$this->pdo->prepare("SELECT 1 FROM ac_content_reports WHERE content_id=? AND status='open' LIMIT 1");
            $q->execute([$contentId]);
            if ($q->fetchColumn()) throw new RuntimeException('Open safety reports block restoration.');

            $q=$this->pdo->prepare("SELECT m.id,m.private_storage_key,m.mime_type,m.review_status,
                    r.status AS video_registration_status,a.status AS video_attempt_status,
                    j.status AS video_job_status,s.decision,s.definitions_at,s.occurred_at
                FROM ac_media m
                LEFT JOIN ac_creator_video_registrations r ON r.media_id=m.id
                LEFT JOIN ac_creator_video_job_attempts a ON a.id=r.attempt_id
                LEFT JOIN ac_creator_video_jobs j ON j.id=a.job_id
                LEFT JOIN ac_creator_video_scan_receipts s ON s.id=(SELECT ss.id FROM ac_creator_video_scan_receipts ss
                    WHERE ss.attempt_id=a.id ORDER BY ss.occurred_at DESC,ss.id DESC LIMIT 1)
                WHERE m.content_id=? ORDER BY m.id ASC FOR UPDATE");
            $q->execute([$contentId]);
            $media=$q->fetchAll(PDO::FETCH_ASSOC);
            if ($media===[] || count($media)>40) {
                throw new RuntimeException('A controlled gallery requires 1–40 reviewed media assets.');
            }
            $scans=new MediaScanRegistry($this->pdo,$storage);
            foreach ($media as $asset) {
                if($asset['review_status']!=='approved')
                    throw new RuntimeException('Every quarantined asset requires current scan and renewed human approval.');
                if(PrivateMedia::validMime((string)$asset['mime_type'])){
                    if(!$scans->currentlyClean((int)$asset['id'],(string)$asset['private_storage_key'],
                        (string)$asset['mime_type']))
                        throw new RuntimeException('Every quarantined image requires current scan and renewed human approval.');
                    continue;
                }
                if($asset['mime_type']==='application/vnd.apple.mpegurl'
                    &&isset($videoReady[(int)$asset['id']])
                    &&$asset['video_registration_status']==='registered'
                    &&$asset['video_attempt_status']==='approved'&&$asset['video_job_status']==='approved'
                    &&CreatorVideoReview::receiptFresh($asset))continue;
                if($asset['mime_type']==='application/vnd.apple.mpegurl')
                    throw new RuntimeException('Every quarantined video requires current scan, renewed approval and binding.');
                throw new RuntimeException('Unsupported quarantined media prevents restoration.');
            }
            (new CreatorGalleryPresentation($this->pdo))->requireCurrent(
                $contentId,array_map(static fn(array $asset):int=>(int)$asset['id'],$media)
            );
            $expected=(int)$content['expected_performers'];
            if ($expected<1 || $expected>20) {
                throw new RuntimeException('A complete declared performer roster is required.');
            }
            $q=$this->pdo->prepare('SELECT id,review_status,verified_at,consent_at
                FROM ac_performer_records WHERE content_id=? ORDER BY id ASC FOR UPDATE');
            $q->execute([$contentId]);
            $performers=$q->fetchAll(PDO::FETCH_ASSOC);
            $complete=count($performers)===$expected;
            foreach ($performers as $performer) {
                if ($performer['review_status']!=='approved'
                    || $performer['verified_at']===null || $performer['consent_at']===null) {
                    $complete=false;
                    break;
                }
            }
            if (!$complete) {
                throw new RuntimeException('Every declared performer requires renewed verified, consented human approval.');
            }
            if(!PerformerConsentScope::contentCovered($this->pdo,$contentId))
                throw new RuntimeException('Every renewed performer consent must cover the current media set.');
            $q=$this->pdo->prepare("UPDATE ac_content SET status='published',review_status='approved'
                WHERE id=? AND status='quarantined' AND visibility=? AND review_status='pending' AND title=?");
            $q->execute([$contentId,$expectedVisibility,$expectedTitle]);
            if ($q->rowCount()!==1) {
                throw new RuntimeException('Quarantined publication changed or is not eligible for restoration.');
            }
            MemberNotifications::recordContentEvent($this->pdo,$contentId,'restored');
            $this->audit($contentId,null,$actorId,'content_restored',$note);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * Stage an actual HTTP-uploaded image in a strictly private, unpublished
     * draft. Its DB record stays pending; no member/media route can serve it.
     * All actor and draft checks also run for direct service callers.
     */
    public function attachPrivateImage(
        int $contentId, int $actorId, string $temporaryPath,
        bool $uploaded, PrivateMedia $storage,
    ): int {
        if ($contentId < 1 || !$uploaded || !is_uploaded_file($temporaryPath)
            || !is_file($temporaryPath) || is_link($temporaryPath)) {
            throw new RuntimeException('Invalid private draft image upload.');
        }
        $this->requireModerator($actorId);
        $this->pdo->beginTransaction();
        $storedKey=null;
        try {
            $q=$this->pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || $content['status']!=='draft'
                || $content['visibility']!=='private'
                || $content['review_status']!=='pending') {
                throw new RuntimeException('Only private, unreviewed drafts accept images.');
            }
            $count=$this->pdo->prepare('SELECT COUNT(*) FROM ac_media WHERE content_id=?');
            $count->execute([$contentId]);
            if ((int)$count->fetchColumn()>=40) {
                throw new RuntimeException('Private draft image limit reached.');
            }
            $inputMime=(new \finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
            if (!is_string($inputMime) || !PrivateMedia::validMime($inputMime)) {
                throw new RuntimeException('Image type not allowed.');
            }
            $stored=$storage->storeNormalizedImage($temporaryPath, $uploaded);
            $storedKey=$stored['key'];
            $q=$this->pdo->prepare("INSERT INTO ac_media
                (content_id,private_storage_key,mime_type,review_status)
                VALUES (?,?,?,'pending')");
            $q->execute([$contentId,$storedKey,$stored['mime_type']]);
            $id=(int)$this->pdo->lastInsertId();
            $this->audit($contentId,null,$actorId,'image_staged',
                'Private image decoded, normalized and stored for review; upload did not approve or publish content.');
            $this->pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            // If the DB/audit write failed after moving the upload, remove
            // its unreferenced private blob whenever safe to do so.
            if ($storedKey!==null) {
                $file=$storage->locate($storedKey);
                if ($file!==null) @unlink($file['path']);
            }
            throw $e;
        }
    }

    /**
     * Declare the number of depicted performers before requesting independent
     * evidence. Does not mark any evidence as verified or permit publication.
     * A roster can only be created once; subsequent changes need a formal review.
     */
    public function declarePerformers(int $contentId, int $adminId, int $count): array
    {
        if ($contentId < 1 || $count < 1 || $count > 20) throw new RuntimeException('Declare between 1 and 20 performers.');
        $this->requireModerator($adminId);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT status,expected_performers FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || !in_array($content['status'], ['draft','quarantined'], true)
                || (int)$content['expected_performers'] !== 0) {
                throw new RuntimeException('Content is not an eligible unreviewed draft.');
            }
            $q=$this->pdo->prepare('SELECT COUNT(*) FROM ac_performer_records WHERE content_id=?');
            $q->execute([$contentId]);
            if ((int)$q->fetchColumn() !== 0) throw new RuntimeException('Performer roster already exists.');
            $this->pdo->prepare("UPDATE ac_content SET expected_performers=?,review_status='pending' WHERE id=?")
                ->execute([$count,$contentId]);
            $created=[];
            for ($i=0;$i<$count;$i++) {
                $key=bin2hex(random_bytes(20));
                $q=$this->pdo->prepare("INSERT INTO ac_performer_records (content_id,private_record_key,review_status) VALUES (?,?,'pending')");
                $q->execute([$contentId,$key]);
                $created[]=(int)$this->pdo->lastInsertId();
            }
            $this->audit($contentId,null,$adminId,'roster_declared',sprintf('Declared %d performer records; evidence is pending.', $count));
            $this->pdo->commit();
            return $created;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Review links show opaque numeric IDs only, never private file keys.
     * Only current unpublished drafts can be previewed through the
     * separately permission-gated administrator binary endpoint.
     *
     * @return list<array<string,mixed>>
     */
    public function pendingDraftImages(): array
    {
        return $this->pdo->query("SELECT m.id,m.content_id,c.title,m.mime_type
            FROM ac_media m JOIN ac_content c ON c.id=m.content_id
            WHERE m.review_status='pending' AND c.status='draft'
                AND c.visibility='private' AND c.review_status='pending'
            ORDER BY m.id DESC LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Bounded pending PRIVATE image queue; binary media remains served only
     * from the separately authenticated and revalidated preview endpoint.
     * @return array{items:list<array<string,mixed>>,next:?int}
     */
    public function pendingDraftImagesPage(?int $before=null): array
    {
        if ($before!==null && $before<1) {
            throw new RuntimeException('Invalid pending image queue cursor.');
        }
        $sql="SELECT m.id,m.content_id,c.title,m.mime_type,
            (SELECT s.decision FROM ac_media_scan_receipts s WHERE s.media_id=m.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_decision,
            (SELECT s.definitions_at FROM ac_media_scan_receipts s WHERE s.media_id=m.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_definitions_at,
            (SELECT s.occurred_at FROM ac_media_scan_receipts s WHERE s.media_id=m.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_occurred_at
            FROM ac_media m JOIN ac_content c ON c.id=m.content_id
            WHERE m.review_status='pending' AND c.status='draft'
                AND c.visibility='private' AND c.review_status='pending'";
        if ($before!==null) $sql.=' AND m.id<?';
        $q=$this->pdo->prepare($sql.' ORDER BY m.id DESC LIMIT 51');
        $q->execute($before===null?[]:[$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        return ['items'=>$rows,
            'next'=>$more && $rows!==[] ? (int)$rows[count($rows)-1]['id'] : null];
    }

    /**
     * Bounded pending-image queue for previously published, now quarantined
     * galleries. These rows are never member-deliverable while quarantined.
     * @return array{items:list<array<string,mixed>>,next:?int}
     */
    public function pendingRestorationImagesPage(?int $before=null): array
    {
        if ($before!==null && $before<1) {
            throw new RuntimeException('Invalid restoration image queue cursor.');
        }
        $sql="SELECT m.id,m.content_id,c.title,c.visibility,m.mime_type,
            (SELECT s.decision FROM ac_media_scan_receipts s WHERE s.media_id=m.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_decision,
            (SELECT s.definitions_at FROM ac_media_scan_receipts s WHERE s.media_id=m.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_definitions_at,
            (SELECT s.occurred_at FROM ac_media_scan_receipts s WHERE s.media_id=m.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_occurred_at
            FROM ac_media m JOIN ac_content c ON c.id=m.content_id
            WHERE m.review_status='pending' AND c.status='quarantined'
                AND c.visibility IN ('members','paid') AND c.review_status='pending'";
        if ($before!==null) $sql.=' AND m.id<?';
        $q=$this->pdo->prepare($sql.' ORDER BY m.id DESC LIMIT 51');
        $q->execute($before===null?[]:[$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        return ['items'=>$rows,
            'next'=>$more && $rows!==[] ? (int)$rows[count($rows)-1]['id'] : null];
    }

    /**
     * Private draft review summary, with only safe numeric record references.
     * Does not return private image keys, provider evidence, or member access.
     * The calling HTTP controller must enforce current moderator permissions.
     *
     * @return array{content:array<string,mixed>,images:list<array<string,mixed>>,performers:list<array<string,mixed>>,history:list<array<string,mixed>>}|null
     */
    public function privateDraftDetail(int $contentId): ?array
    {
        if ($contentId<1) return null;
        $q=$this->pdo->prepare("SELECT id,title,status,visibility,review_status,
            tier_id,expected_performers FROM ac_content
            WHERE id=? AND visibility='private'
                AND status IN ('draft','quarantined','rejected') LIMIT 1");
        $q->execute([$contentId]);
        $content=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($content)) return null;
        $q=$this->pdo->prepare("SELECT id,mime_type,review_status,
            (SELECT s.decision FROM ac_media_scan_receipts s WHERE s.media_id=ac_media.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_decision,
            (SELECT s.definitions_at FROM ac_media_scan_receipts s WHERE s.media_id=ac_media.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_definitions_at,
            (SELECT s.occurred_at FROM ac_media_scan_receipts s WHERE s.media_id=ac_media.id
                ORDER BY s.occurred_at DESC,s.id DESC LIMIT 1) AS scan_occurred_at
            FROM ac_media WHERE content_id=? ORDER BY id ASC LIMIT 80");
        $q->execute([$contentId]);
        $images=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$this->pdo->prepare("SELECT id,review_status,verified_at,consent_at
            FROM ac_performer_records WHERE content_id=? ORDER BY id ASC LIMIT 20");
        $q->execute([$contentId]);
        $performers=$q->fetchAll(PDO::FETCH_ASSOC);
        return [
            'content'=>$content,
            'images'=>$images,
            'performers'=>$performers,
            'history'=>$this->auditTrail($contentId),
        ];
    }

    /**
     * Read-only 50-row private performer status summaries; no identity
     * documents, provider keys, self-certification or moderation approval.
     * @return array{items:list<array<string,mixed>>,next:?int}
     */
    public function performerQueuePage(?int $before=null): array
    {
        if ($before!==null && $before<1) {
            throw new RuntimeException('Invalid performer summary cursor.');
        }
        $q=$this->pdo->prepare('SELECT p.id,p.content_id,p.review_status,p.verified_at,p.consent_at,c.title,
                c.status AS content_status,c.visibility AS content_visibility,
                c.review_status AS content_review_status
            FROM ac_performer_records p JOIN ac_content c ON c.id=p.content_id'
            .($before===null?'':' WHERE p.id<?')
            .' ORDER BY p.id DESC LIMIT 51');
        $q->execute($before===null?[]:[$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        return ['items'=>$rows,
            'next'=>$more && $rows!==[]?(int)$rows[count($rows)-1]['id']:null];
    }

    /** @return list<array<string,mixed>> */
    public function performerQueue(): array
    {
        return $this->pdo->query('SELECT p.id,p.content_id,p.review_status,p.verified_at,p.consent_at,c.title
            FROM ac_performer_records p JOIN ac_content c ON c.id=p.content_id ORDER BY p.id DESC LIMIT 100')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Keyset-scoped moderator content queue. Hidden older records must remain
     * reachable without changing ANY approval, review, consent or publication
     * state. Each page is capped independently of the number of rows stored.
     * @return array{items:list<array<string,mixed>>,next:?int}
     */
    public function contentQueuePage(?int $before=null): array
    {
        if ($before!==null && $before<1) {
            throw new RuntimeException('Invalid moderation queue cursor.');
        }
        $sql="SELECT c.id,c.title,c.status,c.review_status,c.visibility,c.tier_id,c.expected_performers,
            (SELECT COUNT(*) FROM ac_performer_records p WHERE p.content_id=c.id) AS recorded_performers,
            (SELECT COUNT(*) FROM ac_performer_records p WHERE p.content_id=c.id
                AND p.review_status='approved' AND p.verified_at IS NOT NULL
                AND p.consent_at IS NOT NULL) AS evidenced_performers,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND m.review_status='pending') AS pending_images,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND m.review_status='approved') AS approved_images,
            (SELECT COUNT(*) FROM ac_content_reports r WHERE r.content_id=c.id AND r.status='open') AS open_reports
            FROM ac_content c";
        $q=$this->pdo->prepare($sql.($before===null?'':' WHERE c.id<?')
            .' ORDER BY c.id DESC LIMIT 51');
        $q->execute($before===null?[]:[$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        $next=$more && $rows!==[] ? (int)$rows[count($rows)-1]['id'] : null;
        return ['items'=>$rows,'next'=>$next];
    }

    /** @return list<array<string,mixed>> */
    public function contentQueue(): array
    {
        return $this->pdo->query("SELECT c.id,c.title,c.status,c.review_status,c.visibility,c.tier_id,c.expected_performers,
            (SELECT COUNT(*) FROM ac_performer_records p WHERE p.content_id=c.id) AS recorded_performers,
            (SELECT COUNT(*) FROM ac_performer_records p WHERE p.content_id=c.id
                AND p.review_status='approved' AND p.verified_at IS NOT NULL
                AND p.consent_at IS NOT NULL) AS evidenced_performers,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND m.review_status='pending') AS pending_images,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND m.review_status='approved') AS approved_images,
            (SELECT COUNT(*) FROM ac_content_reports r WHERE r.content_id=c.id AND r.status='open') AS open_reports
            FROM ac_content c ORDER BY c.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Bounded private report triage, preserving open-first priority across
     * multiple pages. Cursor is priority bucket (0 open; 1 other) plus ID.
     * A status transition may change a record's sort position: decisions
     * remain revision/status-checked server-side, never by cursor alone.
     * @return array{items:list<array<string,mixed>>,next:?string}
     */
    public function reportQueuePage(?string $after=null): array
    {
        $parts=null;
        if ($after!==null) {
            if (preg_match('/^([01]):([1-9][0-9]{0,18})$/D',$after,$match)!==1) {
                throw new RuntimeException('Invalid private report queue cursor.');
            }
            $id=filter_var($match[2],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!is_int($id)) {
                throw new RuntimeException('Invalid private report queue cursor.');
            }
            $parts=[(int)$match[1],$id];
        }
        $bucket="CASE WHEN r.status='open' THEN 0 ELSE 1 END";
        $sql="SELECT r.id,r.content_id,r.reporter_id,r.reason,r.status,r.created_at,c.title,
            {$bucket} AS sort_bucket
            FROM ac_content_reports r JOIN ac_content c ON c.id=r.content_id";
        $params=[];
        if ($parts!==null) {
            $sql.=" WHERE ({$bucket}>? OR ({$bucket}=? AND r.id<?))";
            $params=[$parts[0],$parts[0],$parts[1]];
        }
        $q=$this->pdo->prepare($sql." ORDER BY {$bucket} ASC,r.id DESC LIMIT 51");
        $q->execute($params);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        $next=null;
        if ($more && $rows!==[]) {
            $last=$rows[count($rows)-1];
            $next=(int)$last['sort_bucket'].':'.(int)$last['id'];
        }
        return ['items'=>$rows,'next'=>$next];
    }

    /** @return list<array<string,mixed>> */
    public function reportQueue(): array
    {
        return $this->pdo->query("SELECT r.id,r.content_id,r.reporter_id,r.reason,r.status,r.created_at,c.title
            FROM ac_content_reports r JOIN ac_content c ON c.id=r.content_id
            ORDER BY (r.status='open') DESC,r.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Private immutable moderation action timeline, 50 entries at a time.
     * Cursor only selects older numeric action IDs belonging to this content.
     * No evidence keys, identity documents or raw media bytes are selected.
     * @return array{items:list<array<string,mixed>>,next:?int}
     */
    public function auditTrailPage(int $contentId,?int $before=null): array
    {
        if ($contentId<1 || ($before!==null && $before<1)) {
            throw new RuntimeException('Invalid audit history cursor.');
        }
        $sql='SELECT id,action,actor_id,note,created_at FROM ac_moderation_actions
            WHERE content_id=?';
        $parameters=[$contentId];
        if ($before!==null) {
            $sql.=' AND id<?';
            $parameters[]=$before;
        }
        $q=$this->pdo->prepare($sql.' ORDER BY id DESC LIMIT 51');
        $q->execute($parameters);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        return ['items'=>$rows,
            'next'=>$more && $rows!==[]?(int)$rows[count($rows)-1]['id']:null];
    }

    /** @return list<array<string,mixed>> */
    public function auditTrail(int $contentId): array
    {
        if ($contentId < 1) return [];
        $q=$this->pdo->prepare('SELECT action,actor_id,note,created_at FROM ac_moderation_actions WHERE content_id=? ORDER BY id DESC LIMIT 50');
        $q->execute([$contentId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Called by authenticated member. An unknown ID produces the same external result. */
    public function submitReport(int $memberId, int $contentId, string $reason): void
    {
        $reason = self::validateReportReason($reason);
        if ($memberId < 1 || $contentId < 1) throw new RuntimeException('Invalid report.');
        $q = $this->pdo->prepare("SELECT id FROM ac_users WHERE id=? AND role='member' AND status IN ('pending','active') LIMIT 1");
        $q->execute([$memberId]);
        if (!$q->fetchColumn()) throw new RuntimeException('Member account is not eligible to report.');
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $current=$q->fetchColumn();
            if ($current===false || $current==='rejected') {
                // Neutral no-op: member reporting must never restore rejected
                // takedown evidence to pending/quarantined state.
                $this->pdo->commit(); return;
            }
            // Serialize reports for this content row; allow at most one per member in 24h.
            $q=$this->pdo->prepare('SELECT COUNT(*) FROM ac_content_reports WHERE content_id=? AND reporter_id=? AND created_at >= (UTC_TIMESTAMP() - INTERVAL 1 DAY)');
            $q->execute([$contentId,$memberId]);
            if ((int)$q->fetchColumn() > 0) { $this->pdo->commit(); return; }
            $q=$this->pdo->prepare("INSERT INTO ac_content_reports (content_id,reporter_id,reason,status,created_at) VALUES (?,?,?,'open',UTC_TIMESTAMP())");
            $q->execute([$contentId,$memberId,$reason]);
            $reportId=(int)$this->pdo->lastInsertId();
            $this->pdo->prepare("UPDATE ac_content SET status='quarantined',review_status='pending' WHERE id=?")->execute([$contentId]);
            $this->pdo->prepare("UPDATE ac_media SET review_status='pending' WHERE content_id=?")->execute([$contentId]);
            $this->audit($contentId,$reportId,$memberId,'member_reported','Content automatically quarantined after a member report.');
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function moderateContent(int $contentId, int $adminId, string $decision, string $note): void
    {
        if (!in_array($decision, ['quarantine','reject'], true) || $contentId < 1) throw new RuntimeException('Unsupported review action.');
        $note=self::validateNote($note);
        $this->requireModerator($adminId);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $current=$q->fetchColumn();
            if ($current===false) throw new RuntimeException('Content not found.');
            if ($current==='rejected' && $decision==='quarantine') {
                throw new RuntimeException('Rejected content cannot return to quarantine.');
            }
            $status=$decision==='reject'?'rejected':'quarantined';
            $review=$decision==='reject'?'rejected':'pending';
            $this->pdo->prepare('UPDATE ac_content SET status=?,review_status=? WHERE id=?')->execute([$status,$review,$contentId]);
            $this->pdo->prepare('UPDATE ac_media SET review_status=? WHERE content_id=?')->execute([$review,$contentId]);
            $this->audit($contentId,null,$adminId,$decision,$note);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function resolveReport(int $reportId, int $adminId, string $decision, string $note): void
    {
        if (!in_array($decision, ['resolved','dismissed'], true) || $reportId < 1) throw new RuntimeException('Unsupported report resolution.');
        $note=self::validateNote($note);
        $this->requireModerator($adminId);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT content_id,status FROM ac_content_reports WHERE id=? FOR UPDATE');
            $q->execute([$reportId]);
            $record=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($record) || $record['status']!=='open') throw new RuntimeException('Report not open.');
            $this->pdo->prepare('UPDATE ac_content_reports SET status=? WHERE id=?')->execute([$decision,$reportId]);
            $this->audit((int)$record['content_id'],$reportId,$adminId,'report_'.$decision,$note);
            // Crucially, closing a report NEVER restores quarantined media.
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private function requireModerator(int $id): void
    {
        if ($id < 1) throw new RuntimeException('Administrator privileges required.');
        $q=$this->pdo->prepare("SELECT role FROM ac_users
            WHERE id=? AND status='active' LIMIT 1 FOR UPDATE");
        $q->execute([$id]);
        if (!in_array($q->fetchColumn(), ['admin','owner','moderator'], true)) throw new RuntimeException('Administrator privileges required.');
    }

    private function requirePublisher(int $id): void
    {
        if ($id<1) throw new RuntimeException('Owner or administrator publication permission required.');
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1 FOR UPDATE");
        $q->execute([$id]);
        if (!RolePolicy::allows((string)$q->fetchColumn(),'content.publish')) {
            throw new RuntimeException('Owner or administrator publication permission required.');
        }
    }

    /**
     * Match creator operations' plan -> takedown -> content lock order.
     * Returns false when the content is not creator-mapped.
     */
    private function lockRestorationOwner(int $contentId): string|false
    {
        $q=$this->pdo->prepare('SELECT creator_draft_id FROM ac_creator_content
            WHERE content_id=? LIMIT 1');
        $q->execute([$contentId]);
        $creatorDraftId=$q->fetchColumn();
        if ($creatorDraftId===false) return false;
        $creatorDraftId=(int)$creatorDraftId;
        $q=$this->pdo->prepare('SELECT status FROM ac_creator_drafts WHERE id=? FOR UPDATE');
        $q->execute([$creatorDraftId]);
        $status=$q->fetchColumn();
        if (!is_string($status)) {
            throw new RuntimeException('Creator content ownership is unavailable.');
        }
        $q=$this->pdo->prepare('SELECT t.id,a.id AS appeal_id FROM ac_creator_takedown_cases t
            LEFT JOIN ac_creator_takedown_appeals a ON a.case_id=t.id
            WHERE t.creator_draft_id=? ORDER BY t.id ASC FOR UPDATE');
        $q->execute([$creatorDraftId]);
        $q->fetchAll(PDO::FETCH_COLUMN);
        return $status;
    }

    private function assertRestorationCasesClear(int $contentId): void
    {
        $q=$this->pdo->prepare("SELECT t.status FROM ac_creator_takedown_cases t
            LEFT JOIN ac_creator_takedown_appeals a ON a.case_id=t.id
            WHERE t.content_id=? AND (t.status='open'
                OR (t.status='retained' AND (a.status IS NULL OR a.status<>'review_granted')))
            ORDER BY t.id ASC LIMIT 1 FOR UPDATE");
        $q->execute([$contentId]);
        if ($q->fetchColumn()!==false) {
            throw new RuntimeException('An active or retained creator takedown blocks restoration.');
        }
    }

    private function audit(int $contentId, ?int $reportId, int $actorId, string $action, string $note): void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions (content_id,report_id,actor_id,action,note,created_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$reportId,$actorId,$action,$note]);
    }
}
