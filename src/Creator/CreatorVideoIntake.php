<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use PDO;
use RuntimeException;
use Throwable;

/** Pro-only retained creator MP4 intake. No media row, worker action or delivery. */
final class CreatorVideoIntake
{
    public function __construct(private readonly PDO $pdo) {}

    public function proAvailable(): bool
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM ac_installations WHERE id=1 AND edition='pro'")
            ->fetchColumn()===1;
    }

    /** @return array<int,list<array{id:int,bytes:int,status:string}>> */
    public function itemsForMember(int $memberId): array
    {
        if ($memberId<1) return [];
        $q=$this->pdo->prepare("SELECT v.creator_draft_id,v.id,v.input_bytes,v.status
            FROM ac_creator_video_inputs v
            JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_creator_profiles p ON p.id=d.creator_id
            JOIN ac_users u ON u.id=p.member_id
            JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
            JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
            WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
              AND u.status IN ('pending','active') ORDER BY v.id DESC LIMIT 250");
        $q->execute([$memberId]);$out=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int)$row['creator_draft_id']][]=[
                'id'=>(int)$row['id'],'bytes'=>(int)$row['input_bytes'],'status'=>(string)$row['status'],
            ];
        }
        return $out;
    }

    public function attach(int $memberId,int $creatorDraftId,int $expectedRevision,
        string $temporaryPath,bool $uploaded,PrivateVideoIntakeStorage $storage): int
    {
        if ($memberId<1 || $creatorDraftId<1 || $expectedRevision<1 || !$this->proAvailable()) {
            throw new RuntimeException('Pro creator video intake is unavailable.');
        }
        $stored=$storage->storeUploadedMp4($temporaryPath,$uploaded);
        try {
            $this->pdo->beginTransaction();
            $creatorId=$this->lockCreator($memberId);
            $q=$this->pdo->prepare('SELECT title,status,revision FROM ac_creator_drafts
                WHERE id=? AND creator_id=? FOR UPDATE');
            $q->execute([$creatorDraftId,$creatorId]);$draft=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($draft) || $draft['status']!=='private') {
                throw new RuntimeException('Only editable private plans accept video inputs.');
            }
            if ((int)$draft['revision']!==$expectedRevision) {
                throw new RuntimeException('Draft changed; reload your workspace.');
            }
            $contentId=$this->lockOrCreateContent($creatorDraftId,(string)$draft['title']);
            $q=$this->pdo->prepare('SELECT COUNT(*) FROM ac_creator_video_inputs WHERE creator_draft_id=?');
            $q->execute([$creatorDraftId]);
            if ((int)$q->fetchColumn()>=5) throw new RuntimeException('Private creator video limit reached.');
            $q=$this->pdo->prepare("INSERT INTO ac_creator_video_inputs
                (creator_draft_id,content_id,input_key,input_sha256,input_bytes,status,created_at)
                VALUES (?,?,?,?,?,'pending',UTC_TIMESTAMP())");
            $q->execute([$creatorDraftId,$contentId,$stored['key'],$stored['sha256'],$stored['bytes']]);
            $id=(int)$this->pdo->lastInsertId();
            $this->audit($contentId,$memberId,'creator_video_staged',
                'Creator MP4 stored as a retained private processing input; no media asset, approval, processing or publication occurred.');
            $this->pdo->commit();
            return $id;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $storage->removeUncommitted($stored['key']);
            throw $error;
        }
    }

    public function withdraw(int $memberId,int $creatorDraftId,int $videoId,int $expectedRevision): void
    {
        if ($memberId<1 || $creatorDraftId<1 || $videoId<1 || $expectedRevision<1) {
            throw new RuntimeException('Invalid private creator video withdrawal.');
        }
        $this->pdo->beginTransaction();
        try {
            $creatorId=$this->lockCreator($memberId);
            $q=$this->pdo->prepare('SELECT revision FROM ac_creator_drafts WHERE id=? AND creator_id=? FOR UPDATE');
            $q->execute([$creatorDraftId,$creatorId]);$revision=$q->fetchColumn();
            if ($revision===false) throw new RuntimeException('Private draft not found.');
            if ((int)$revision!==$expectedRevision) throw new RuntimeException('Draft changed; reload your workspace.');
            $q=$this->pdo->prepare("SELECT content_id FROM ac_creator_video_inputs
                WHERE id=? AND creator_draft_id=? AND status='pending' FOR UPDATE");
            $q->execute([$videoId,$creatorDraftId]);$contentId=(int)$q->fetchColumn();
            if ($contentId<1) throw new RuntimeException('Pending private creator video not found.');
            $q=$this->pdo->prepare("UPDATE ac_creator_video_inputs SET status='withdrawn',reviewed_at=UTC_TIMESTAMP()
                WHERE id=? AND status='pending'");$q->execute([$videoId]);
            if ($q->rowCount()!==1) throw new RuntimeException('Pending private creator video not found.');
            $this->audit($contentId,$memberId,'creator_video_withdrawn',
                'Creator withdrew a pending video input; private bytes and evidence were retained and no processing or publication occurred.');
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    public function review(int $videoId,int $actorId,string $decision,string $note,
        PrivateVideoIntakeStorage $storage): void
    {
        if ($videoId<1 || $actorId<1 || !in_array($decision,['rejected','authorized'],true)) {
            throw new RuntimeException('Invalid private video review.');
        }
        $note=trim($note);
        if (strlen($note)<10 || strlen($note)>500 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$note)) {
            throw new RuntimeException('Enter a video review explanation between 10 and 500 bytes.');
        }
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1 FOR UPDATE");
            $q->execute([$actorId]);$role=$q->fetchColumn();
            if (!is_string($role) || !RolePolicy::allows($role,'content.moderate')
                || ($decision==='authorized'&&!RolePolicy::allows($role,'content.publish'))) {
                throw new RuntimeException('Video processing authorization permission required.');
            }
            $q=$this->pdo->prepare("SELECT v.content_id,v.input_key,v.input_sha256,v.input_bytes,
                    d.status AS plan_status,c.status AS content_status,c.visibility,c.review_status
                FROM ac_creator_video_inputs v
                JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
                JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
                JOIN ac_content c ON c.id=v.content_id
                WHERE v.id=? AND v.status='pending' FOR UPDATE");
            $q->execute([$videoId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['content_status']!=='draft' || $row['visibility']!=='private'
                || $row['review_status']!=='pending') {
                throw new RuntimeException('Pending private creator video not found.');
            }
            if ($decision==='authorized' && $row['plan_status']!=='submitted') {
                throw new RuntimeException('Submit the creator plan before authorizing video processing.');
            }
            if ($decision==='authorized' && (!$this->proAvailable()
                || !$storage->matches((string)$row['input_key'],(int)$row['input_bytes'],
                    (string)$row['input_sha256']))) {
                throw new RuntimeException('Exact private video input is unavailable for processing authorization.');
            }
            $q=$this->pdo->prepare('UPDATE ac_creator_video_inputs
                SET status=?,review_note=?,reviewer_id=?,reviewed_at=UTC_TIMESTAMP()
                WHERE id=? AND status=\'pending\'');
            $q->execute([$decision,$note,$actorId,$videoId]);
            if ($q->rowCount()!==1) throw new RuntimeException('Pending private creator video not found.');
            $this->audit((int)$row['content_id'],$actorId,
                $decision==='authorized'?'creator_video_process_authorized':'creator_video_rejected',$note);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** @return array{items:list<array<string,mixed>>,next:?int} */
    public function pendingPage(?int $before=null): array
    {
        if ($before!==null && $before<1) throw new RuntimeException('Invalid private video queue cursor.');
        $sql="SELECT v.id,v.creator_draft_id,v.content_id,v.input_bytes,v.input_sha256,v.created_at,
                d.title,d.status AS plan_status
            FROM ac_creator_video_inputs v JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
            JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
            WHERE v.status='pending'".($before===null?'':' AND v.id<?')." ORDER BY v.id DESC LIMIT 51";
        $q=$this->pdo->prepare($sql);$q->execute($before===null?[]:[$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);$next=null;
        if (count($rows)>50) { $next=(int)$rows[49]['id'];$rows=array_slice($rows,0,50); }
        return ['items'=>$rows,'next'=>$next];
    }

    private function lockCreator(int $memberId): int
    {
        $q=$this->pdo->prepare("SELECT p.id FROM ac_creator_profiles p
            JOIN ac_users u ON u.id=p.member_id
            JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
            WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
              AND u.status IN ('pending','active') LIMIT 1 FOR UPDATE");
        $q->execute([$memberId]);$id=(int)$q->fetchColumn();
        if ($id<1) throw new RuntimeException('Creator workspace unavailable.');
        return $id;
    }

    private function lockOrCreateContent(int $draftId,string $title): int
    {
        $q=$this->pdo->prepare('SELECT content_id FROM ac_creator_content WHERE creator_draft_id=? FOR UPDATE');
        $q->execute([$draftId]);$contentId=(int)$q->fetchColumn();
        if ($contentId<1) {
            $q=$this->pdo->prepare("INSERT INTO ac_content
                (title,status,visibility,review_status,requires_consent,created_at)
                VALUES (?,'draft','private','pending',1,UTC_TIMESTAMP())");
            $q->execute([$title]);$contentId=(int)$this->pdo->lastInsertId();
            $q=$this->pdo->prepare('INSERT INTO ac_creator_content
                (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())');
            $q->execute([$draftId,$contentId]);
        } else {
            $q=$this->pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);$content=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || $content['status']!=='draft'
                || $content['visibility']!=='private' || $content['review_status']!=='pending') {
                throw new RuntimeException('Creator media draft is no longer accepting uploads.');
            }
        }
        return $contentId;
    }

    private function audit(int $contentId,int $actorId,string $action,string $note): void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions
            (content_id,report_id,actor_id,action,note,created_at)
            VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$actorId,$action,$note]);
    }
}
