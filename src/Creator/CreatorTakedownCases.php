<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Retained creator-owned takedown cases. Every transition is restrictive:
 * request quarantines immediately; resolution either retains quarantine or
 * irreversibly rejects the content. This service cannot restore or publish.
 */
final class CreatorTakedownCases
{
    public function __construct(private readonly PDO $pdo) {}

    public function request(
        int $memberId,
        int $creatorDraftId,
        int $expectedRevision,
        string $reason,
    ): int {
        if ($memberId<1 || $creatorDraftId<1 || $expectedRevision<1) {
            throw new RuntimeException('Invalid creator takedown request.');
        }
        $reason=self::text($reason,'Explain the takedown request in 10–500 bytes.');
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

            // Case before content is the shared lock order used by resolution.
            $q=$this->pdo->prepare("SELECT id FROM ac_creator_takedown_cases
                WHERE creator_draft_id=? AND status='open' AND active_token=1
                LIMIT 1 FOR UPDATE");
            $q->execute([$creatorDraftId]);
            if ($q->fetchColumn()!==false) {
                throw new RuntimeException('A takedown request is already open for this content.');
            }

            $q=$this->pdo->prepare('SELECT c.id,c.status
                FROM ac_creator_content x JOIN ac_content c ON c.id=x.content_id
                WHERE x.creator_draft_id=? FOR UPDATE');
            $q->execute([$creatorDraftId]);
            $content=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($content)) {
                throw new RuntimeException('No creator content exists for this plan.');
            }
            if ($content['status']==='rejected') {
                throw new RuntimeException('Creator content is already rejected.');
            }
            if (!in_array($content['status'],['draft','published','quarantined'],true)) {
                throw new RuntimeException('Creator content cannot accept a takedown request.');
            }
            $contentId=(int)$content['id'];
            $q=$this->pdo->prepare("INSERT INTO ac_creator_takedown_cases
                (creator_draft_id,content_id,requester_id,status,active_token,reason,created_at)
                VALUES (?,?,?,'open',1,?,UTC_TIMESTAMP())");
            $q->execute([$creatorDraftId,$contentId,$memberId,$reason]);
            $caseId=(int)$this->pdo->lastInsertId();
            $this->pdo->prepare("UPDATE ac_content
                SET status='quarantined',review_status='pending' WHERE id=?")
                ->execute([$contentId]);
            $this->audit($contentId,$memberId,'creator_takedown_requested',
                'Creator requested whole-content takedown; content was quarantined immediately and retained for review.');
            $this->pdo->commit();
            return $caseId;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** @return list<array<string,mixed>> */
    public function forMember(int $memberId): array
    {
        if ($memberId<1) return [];
        $q=$this->pdo->prepare("SELECT t.id,t.creator_draft_id,t.content_id,t.status,
                t.reason,t.created_at,t.resolved_at
            FROM ac_creator_takedown_cases t
            JOIN ac_creator_drafts d ON d.id=t.creator_draft_id
            JOIN ac_creator_profiles p ON p.id=d.creator_id
            JOIN ac_users u ON u.id=p.member_id
            JOIN ac_member_email_confirmations e ON e.user_id=u.id AND e.confirmed_at IS NOT NULL
            WHERE p.member_id=? AND p.status='enabled' AND u.role='member'
                AND u.status IN ('pending','active')
            ORDER BY t.id DESC LIMIT 200");
        $q->execute([$memberId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{items:list<array<string,mixed>>,next:?int} */
    public function openQueuePage(?int $before=null): array
    {
        if ($before!==null && $before<1) {
            throw new RuntimeException('Invalid creator takedown queue cursor.');
        }
        $sql="SELECT t.id,t.creator_draft_id,t.content_id,t.requester_id,t.reason,t.created_at,
                d.title,c.status AS content_status,c.review_status
            FROM ac_creator_takedown_cases t
            JOIN ac_creator_drafts d ON d.id=t.creator_draft_id
            JOIN ac_content c ON c.id=t.content_id
            WHERE t.status='open' AND t.active_token=1";
        if ($before!==null) $sql.=' AND t.id<?';
        $q=$this->pdo->prepare($sql.' ORDER BY t.id DESC LIMIT 51');
        $q->execute($before===null?[]:[$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        return ['items'=>$rows,
            'next'=>$more && $rows!==[]?(int)$rows[count($rows)-1]['id']:null];
    }

    /** @return array{items:list<array<string,mixed>>,next:?int} */
    public function resolvedQueuePage(?int $before=null): array
    {
        if ($before!==null && $before<1) {
            throw new RuntimeException('Invalid resolved creator takedown queue cursor.');
        }
        $sql="SELECT t.id,t.creator_draft_id,t.content_id,t.requester_id,t.status,
                t.reason,t.resolution_note,t.resolver_id,t.created_at,t.resolved_at,
                d.title,c.status AS content_status,c.review_status
            FROM ac_creator_takedown_cases t
            JOIN ac_creator_drafts d ON d.id=t.creator_draft_id
            JOIN ac_content c ON c.id=t.content_id
            WHERE t.status IN ('retained','rejected') AND t.active_token IS NULL";
        if ($before!==null) $sql.=' AND t.id<?';
        $q=$this->pdo->prepare($sql.' ORDER BY t.id DESC LIMIT 51');
        $q->execute($before===null?[]:[$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        if ($more) array_pop($rows);
        return ['items'=>$rows,
            'next'=>$more && $rows!==[]?(int)$rows[count($rows)-1]['id']:null];
    }

    public function resolve(
        int $caseId,
        int $moderatorId,
        string $decision,
        string $note,
        string $notice,
    ): void {
        if ($caseId<1 || $moderatorId<1
            || !in_array($decision,['retained','rejected'],true)) {
            throw new RuntimeException('Invalid creator takedown resolution.');
        }
        $note=self::text($note,'Explain the takedown resolution in 10–500 bytes.');
        $notice=self::noticeText($notice);
        $this->pdo->beginTransaction();
        try {
            $this->requireModerator($moderatorId);
            $q=$this->pdo->prepare("SELECT content_id,requester_id FROM ac_creator_takedown_cases
                WHERE id=? AND status='open' AND active_token=1 FOR UPDATE");
            $q->execute([$caseId]);
            $case=$q->fetch(PDO::FETCH_ASSOC);
            $contentId=is_array($case)?(int)$case['content_id']:0;
            if ($contentId<1) throw new RuntimeException('Open creator takedown case not found.');

            $q=$this->pdo->prepare('SELECT status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);
            $contentStatus=$q->fetchColumn();
            if ($contentStatus===false) {
                throw new RuntimeException('Open creator takedown case not found.');
            }
            if ($decision==='retained') {
                if ($contentStatus==='rejected') {
                    throw new RuntimeException('Rejected creator content cannot return to quarantine.');
                }
                $this->pdo->prepare("UPDATE ac_content
                    SET status='quarantined',review_status='pending' WHERE id=?")
                    ->execute([$contentId]);
            } else {
                $this->pdo->prepare("UPDATE ac_content
                    SET status='rejected',review_status='rejected' WHERE id=?")
                    ->execute([$contentId]);
                $this->pdo->prepare("UPDATE ac_media SET review_status='rejected' WHERE content_id=?")
                    ->execute([$contentId]);
            }
            $q=$this->pdo->prepare('UPDATE ac_creator_takedown_cases
                SET status=?,active_token=NULL,resolution_note=?,resolver_id=?,resolved_at=UTC_TIMESTAMP()
                WHERE id=? AND status=\'open\' AND active_token=1');
            $q->execute([$decision,$note,$moderatorId,$caseId]);
            if ($q->rowCount()!==1) {
                throw new RuntimeException('Open creator takedown case not found.');
            }
            $q=$this->pdo->prepare('INSERT INTO ac_creator_takedown_notices
                (case_id,content_id,recipient_id,actor_id,outcome,summary,created_at)
                VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())');
            $q->execute([$caseId,$contentId,(int)$case['requester_id'],$moderatorId,$decision,$notice]);
            $this->audit($contentId,$moderatorId,
                $decision==='retained'?'creator_takedown_retained':'creator_takedown_rejected',$note);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    private function requireModerator(int $actorId): void
    {
        $q=$this->pdo->prepare("SELECT role FROM ac_users
            WHERE id=? AND status='active' FOR UPDATE");
        $q->execute([$actorId]);
        if (!RolePolicy::allows((string)$q->fetchColumn(),'content.moderate')) {
            throw new RuntimeException('Creator takedown moderation permission required.');
        }
    }

    private function audit(int $contentId,int $actorId,string $action,string $note): void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions
            (content_id,report_id,actor_id,action,note,created_at)
            VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$actorId,$action,$note]);
    }

    private static function text(string $value,string $error): string
    {
        $value=trim($value);
        $bytes=strlen($value);
        if ($bytes<10 || $bytes>500 || preg_match('/[\x00-\x1F\x7F]/',$value)===1) {
            throw new RuntimeException($error);
        }
        return $value;
    }

    private static function noticeText(string $value):string
    {
        $value=trim($value);$bytes=strlen($value);
        if($bytes<10||$bytes>1000||preg_match('/[\x00-\x1F\x7F]/',$value)===1)
            throw new RuntimeException('Explain the creator-visible notice in 10–1000 bytes.');
        return $value;
    }
}
