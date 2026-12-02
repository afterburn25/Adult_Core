<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Media\PrivateMedia;
use PDO;
use RuntimeException;
use Throwable;

/** Creator-owned intake into private pending moderation records; never publishes. */
final class CreatorMediaIntake
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * @return array<int,array{content_id:int,status:string,review_status:string,pending:int,rejected:int,total:int}>
     */
    public function summaries(int $memberId): array
    {
        if ($memberId<1) return [];
        $q=$this->pdo->prepare("SELECT d.id AS creator_draft_id,c.id AS content_id,
                c.status,c.review_status,
                SUM(CASE WHEN m.review_status='pending' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN m.review_status='rejected' THEN 1 ELSE 0 END) AS rejected_count,
                COUNT(m.id) AS total_count
            FROM ac_creator_profiles p
            JOIN ac_users u ON u.id=p.member_id
            JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
            JOIN ac_creator_drafts d ON d.creator_id=p.id
            JOIN ac_creator_content x ON x.creator_draft_id=d.id
            JOIN ac_content c ON c.id=x.content_id
            LEFT JOIN ac_media m ON m.content_id=c.id
            WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
                AND u.status IN ('pending','active')
            GROUP BY d.id,c.id,c.status,c.review_status ORDER BY d.id DESC LIMIT 50");
        $q->execute([$memberId]);
        $out=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int)$row['creator_draft_id']]=[
                'content_id'=>(int)$row['content_id'],
                'status'=>(string)$row['status'],
                'review_status'=>(string)$row['review_status'],
                'pending'=>(int)$row['pending_count'],
                'rejected'=>(int)$row['rejected_count'],
                'total'=>(int)$row['total_count'],
            ];
        }
        return $out;
    }

    /** @return array<int,list<array{media_id:int,mime_type:string}>> */
    public function pendingItems(int $memberId): array
    {
        if ($memberId<1) return [];
        $q=$this->pdo->prepare("SELECT d.id AS creator_draft_id,m.id AS media_id,m.mime_type
            FROM ac_creator_profiles p
            JOIN ac_users u ON u.id=p.member_id
            JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
            JOIN ac_creator_drafts d ON d.creator_id=p.id
            JOIN ac_creator_content x ON x.creator_draft_id=d.id
            JOIN ac_content c ON c.id=x.content_id
            JOIN ac_media m ON m.content_id=c.id AND m.review_status='pending'
            WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
                AND u.status IN ('pending','active')
                AND c.status='draft' AND c.visibility='private' AND c.review_status='pending'
            ORDER BY d.id DESC,m.id DESC LIMIT 2000");
        $q->execute([$memberId]);
        $out=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int)$row['creator_draft_id']][]=[
                'media_id'=>(int)$row['media_id'],
                'mime_type'=>(string)$row['mime_type'],
            ];
        }
        return $out;
    }

    /**
     * Withdraw one still-pending owned image without deleting the retained
     * private evidence blob or changing content/plan publication state.
     */
    public function withdrawImage(
        int $memberId,
        int $creatorDraftId,
        int $mediaId,
        int $expectedRevision,
    ): void {
        if ($memberId<1 || $creatorDraftId<1 || $mediaId<1 || $expectedRevision<1) {
            throw new RuntimeException('Invalid private creator image withdrawal.');
        }
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare("SELECT p.id FROM ac_creator_profiles p
                JOIN ac_users u ON u.id=p.member_id
                JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
                WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
                    AND u.status IN ('pending','active') LIMIT 1 FOR UPDATE");
            $q->execute([$memberId]);
            $creatorId=(int)$q->fetchColumn();
            if ($creatorId<1) throw new RuntimeException('Creator workspace unavailable.');

            $q=$this->pdo->prepare('SELECT revision FROM ac_creator_drafts
                WHERE id=? AND creator_id=? FOR UPDATE');
            $q->execute([$creatorDraftId,$creatorId]);
            $revision=$q->fetchColumn();
            if ($revision===false) throw new RuntimeException('Private draft not found.');
            if ((int)$revision!==$expectedRevision) {
                throw new RuntimeException('Draft changed; reload your workspace.');
            }

            $q=$this->pdo->prepare('SELECT c.id,c.status,c.visibility,c.review_status
                FROM ac_creator_content x JOIN ac_content c ON c.id=x.content_id
                WHERE x.creator_draft_id=? FOR UPDATE');
            $q->execute([$creatorDraftId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content) || $content['status']!=='draft'
                || $content['visibility']!=='private' || $content['review_status']!=='pending') {
                throw new RuntimeException('Creator media draft is no longer accepting withdrawals.');
            }
            $contentId=(int)$content['id'];

            $q=$this->pdo->prepare('SELECT review_status FROM ac_media
                WHERE id=? AND content_id=? FOR UPDATE');
            $q->execute([$mediaId,$contentId]);
            if ($q->fetchColumn()!=='pending') {
                throw new RuntimeException('Pending private creator image not found.');
            }
            $q=$this->pdo->prepare("UPDATE ac_media SET review_status='rejected'
                WHERE id=? AND content_id=? AND review_status='pending'");
            $q->execute([$mediaId,$contentId]);
            if ($q->rowCount()!==1) {
                throw new RuntimeException('Pending private creator image not found.');
            }
            $q=$this->pdo->prepare("INSERT INTO ac_moderation_actions
                (content_id,report_id,actor_id,action,note,created_at)
                VALUES (?,NULL,?,'creator_image_withdrawn',?,UTC_TIMESTAMP())");
            $q->execute([$contentId,$memberId,
                'Creator withdrew a pending image; private evidence was retained for audit and no publication occurred.']);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    public function attachImage(
        int $memberId,
        int $creatorDraftId,
        int $expectedRevision,
        string $temporaryPath,
        bool $uploaded,
        PrivateMedia $storage,
    ): int {
        if ($memberId<1 || $creatorDraftId<1 || $expectedRevision<1
            || !$uploaded || !is_uploaded_file($temporaryPath)
            || !is_file($temporaryPath) || is_link($temporaryPath)) {
            throw new RuntimeException('Invalid private creator image upload.');
        }
        $this->pdo->beginTransaction();
        $storedKey=null;
        try {
            // Lock creator first so owner suspension and member status changes
            // serialize ahead of all draft/media writes.
            $q=$this->pdo->prepare("SELECT p.id FROM ac_creator_profiles p
                JOIN ac_users u ON u.id=p.member_id
                JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
                WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
                    AND u.status IN ('pending','active') LIMIT 1 FOR UPDATE");
            $q->execute([$memberId]);
            $creatorId=(int)$q->fetchColumn();
            if ($creatorId<1) throw new RuntimeException('Creator workspace unavailable.');

            $q=$this->pdo->prepare('SELECT title,status,revision FROM ac_creator_drafts
                WHERE id=? AND creator_id=? FOR UPDATE');
            $q->execute([$creatorDraftId,$creatorId]);
            $draft=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($draft) || $draft['status']!=='private') {
                throw new RuntimeException('Only editable private plans accept media.');
            }
            if ((int)$draft['revision']!==$expectedRevision) {
                throw new RuntimeException('Draft changed; reload your workspace.');
            }

            $q=$this->pdo->prepare('SELECT content_id FROM ac_creator_content
                WHERE creator_draft_id=? FOR UPDATE');
            $q->execute([$creatorDraftId]);
            $contentId=(int)$q->fetchColumn();
            if ($contentId<1) {
                $q=$this->pdo->prepare("INSERT INTO ac_content
                    (title,status,visibility,review_status,requires_consent,created_at)
                    VALUES (?,'draft','private','pending',1,UTC_TIMESTAMP())");
                $q->execute([(string)$draft['title']]);
                $contentId=(int)$this->pdo->lastInsertId();
                $q=$this->pdo->prepare('INSERT INTO ac_creator_content
                    (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())');
                $q->execute([$creatorDraftId,$contentId]);
            } else {
                $q=$this->pdo->prepare('SELECT status,visibility,review_status
                    FROM ac_content WHERE id=? FOR UPDATE');
                $q->execute([$contentId]);
                $content=$q->fetch(PDO::FETCH_ASSOC);
                if (!is_array($content) || $content['status']!=='draft'
                    || $content['visibility']!=='private' || $content['review_status']!=='pending') {
                    throw new RuntimeException('Creator media draft is no longer accepting uploads.');
                }
            }

            $q=$this->pdo->prepare('SELECT COUNT(*) FROM ac_media WHERE content_id=?');
            $q->execute([$contentId]);
            if ((int)$q->fetchColumn()>=40) {
                throw new RuntimeException('Private creator image limit reached.');
            }
            $inputMime=(new \finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
            if (!is_string($inputMime) || !PrivateMedia::validMime($inputMime)) {
                throw new RuntimeException('Image type not allowed.');
            }
            $stored=$storage->storeNormalizedImage($temporaryPath,$uploaded);
            $storedKey=$stored['key'];
            $q=$this->pdo->prepare("INSERT INTO ac_media
                (content_id,private_storage_key,mime_type,review_status)
                VALUES (?,?,?,'pending')");
            $q->execute([$contentId,$storedKey,$stored['mime_type']]);
            $mediaId=(int)$this->pdo->lastInsertId();
            $q=$this->pdo->prepare("INSERT INTO ac_moderation_actions
                (content_id,report_id,actor_id,action,note,created_at)
                VALUES (?,NULL,?,'creator_image_staged',?,UTC_TIMESTAMP())");
            $q->execute([$contentId,$memberId,
                'Creator-owned image decoded, normalized and stored privately for moderation; no approval or publication occurred.']);
            $this->pdo->commit();
            return $mediaId;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($storedKey!==null) {
                $file=$storage->locate($storedKey);
                if ($file!==null) @unlink($file['path']);
            }
            throw $error;
        }
    }
}
