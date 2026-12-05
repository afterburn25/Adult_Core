<?php

declare(strict_types=1);

namespace AdultCore\Member;

use AdultCore\Membership\Entitlements;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Opt-in on-site new-content notices. Candidate metadata stays private until
 * the existing entitlement policy authorizes the current member.
 */
final class MemberNotifications
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly bool $allowVerifiedPurchases=false,
        private readonly bool $requireVerifiedSubscriptions=false,
        private readonly ?string $verifiedPurchaseProvider=null,
    ) {}

    /** @return array{enabled:bool,last_seen_event_id:int,revision:int} */
    public function preference(int $memberId):array
    {
        $this->requireMember($memberId,false);
        $q=$this->pdo->prepare('SELECT new_content_enabled,last_seen_event_id,revision
            FROM ac_member_notification_preferences WHERE user_id=? LIMIT 1');
        $q->execute([$memberId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return ['enabled'=>false,'last_seen_event_id'=>0,'revision'=>0];
        return [
            'enabled'=>(int)$row['new_content_enabled']===1,
            'last_seen_event_id'=>(int)$row['last_seen_event_id'],
            'revision'=>(int)$row['revision'],
        ];
    }

    /** @return array{enabled:bool,last_seen_event_id:int,revision:int} */
    public function save(int $memberId,int $expectedRevision,bool $enabled):array
    {
        if ($expectedRevision<0) throw new RuntimeException('Invalid notification preference revision.');
        $this->pdo->beginTransaction();
        try {
            $this->requireMember($memberId,true);
            $q=$this->pdo->prepare('SELECT new_content_enabled,last_seen_event_id,revision
                FROM ac_member_notification_preferences WHERE user_id=? FOR UPDATE');
            $q->execute([$memberId]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            $latest=$this->latestEventId();
            if (!is_array($row)) {
                if ($expectedRevision!==0) throw new RuntimeException('Notification preferences changed; reload before saving.');
                $insert=$this->pdo->prepare('INSERT INTO ac_member_notification_preferences
                    (user_id,new_content_enabled,last_seen_event_id,revision,updated_at)
                    VALUES (?,?,?,?,UTC_TIMESTAMP())');
                $insert->execute([$memberId,$enabled?1:0,$latest,1]);
            } else {
                $revision=(int)$row['revision'];
                if ($revision!==$expectedRevision) {
                    throw new RuntimeException('Notification preferences changed; reload before saving.');
                }
                $wasEnabled=(int)$row['new_content_enabled']===1;
                $cursor=(int)$row['last_seen_event_id'];
                if ($enabled && !$wasEnabled) $cursor=max($cursor,$latest);
                $update=$this->pdo->prepare('UPDATE ac_member_notification_preferences
                    SET new_content_enabled=?,last_seen_event_id=?,revision=revision+1,updated_at=UTC_TIMESTAMP()
                    WHERE user_id=? AND revision=?');
                $update->execute([$enabled?1:0,$cursor,$memberId,$revision]);
                if ($update->rowCount()!==1) {
                    throw new RuntimeException('Notification preferences changed; reload before saving.');
                }
            }
            $this->pdo->commit();
            return $this->preference($memberId);
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * @return list<array{event_id:int,content_id:int,title:string,visibility:string,event_type:string,created_at:string}>
     */
    public function unread(int $memberId,int $limit=20):array
    {
        if ($limit<1 || $limit>50) throw new RuntimeException('Invalid notification page size.');
        $preference=$this->preference($memberId);
        if (!$preference['enabled']
            || (($this->allowVerifiedPurchases || $this->requireVerifiedSubscriptions) && $this->pdo->inTransaction())) {
            return [];
        }
        $gate=new Entitlements($this->pdo,$this->allowVerifiedPurchases,
            $this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider);
        $allowed=$this->allowVerifiedPurchases?['members','paid','purchase']:['members','paid'];
        $visible=[];
        $cursor=$preference['last_seen_event_id'];
        $before=null;
        $scanned=0;
        while ($scanned<5000 && count($visible)<$limit) {
            $batch=min(250,5000-$scanned);
            $visibilitySql="'members','paid'".($this->allowVerifiedPurchases?",'purchase'":'');
            $beforeSql=$before===null?'':' AND e.id<?';
            $q=$this->pdo->prepare("SELECT e.id AS event_id,e.content_id,e.event_type,e.created_at,
                    c.title,c.visibility
                FROM ac_member_content_events e
                JOIN ac_content c ON c.id=e.content_id
                WHERE e.id>?".$beforeSql." AND c.status='published' AND c.review_status='approved'
                  AND c.visibility IN (".$visibilitySql.")
                ORDER BY e.id DESC LIMIT ".$batch);
            $q->execute($before===null?[$cursor]:[$cursor,$before]);
            $seen=0;
            while (($row=$q->fetch(PDO::FETCH_ASSOC))!==false) {
                $seen++;
                $scanned++;
                $eventId=(int)($row['event_id']??0);
                $contentId=(int)($row['content_id']??0);
                if ($eventId<1 || $contentId<1) continue;
                $before=$eventId;
                $title=$row['title']??null;
                $visibility=$row['visibility']??null;
                $eventType=$row['event_type']??null;
                $createdAt=$row['created_at']??null;
                if (!is_string($title) || !in_array($visibility,$allowed,true)
                    || !in_array($eventType,['published','restored'],true)
                    || !is_string($createdAt) || !$gate->canView($memberId,$contentId)) {
                    continue;
                }
                $visible[]=[
                    'event_id'=>$eventId,
                    'content_id'=>$contentId,
                    'title'=>$title,
                    'visibility'=>$visibility,
                    'event_type'=>$eventType,
                    'created_at'=>$createdAt,
                ];
                if (count($visible)>=$limit) break;
            }
            if ($seen<$batch) break;
        }
        return $visible;
    }

    /** @return array{enabled:bool,last_seen_event_id:int,revision:int} */
    public function markAllRead(int $memberId,int $expectedRevision):array
    {
        if ($expectedRevision<1) throw new RuntimeException('Invalid notification preference revision.');
        $this->pdo->beginTransaction();
        try {
            $this->requireMember($memberId,true);
            $q=$this->pdo->prepare('SELECT new_content_enabled,last_seen_event_id,revision
                FROM ac_member_notification_preferences WHERE user_id=? FOR UPDATE');
            $q->execute([$memberId]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || (int)$row['new_content_enabled']!==1
                || (int)$row['revision']!==$expectedRevision) {
                throw new RuntimeException('Notification preferences changed; reload before continuing.');
            }
            $cursor=max((int)$row['last_seen_event_id'],$this->latestEventId());
            $update=$this->pdo->prepare('UPDATE ac_member_notification_preferences
                SET last_seen_event_id=?,revision=revision+1,updated_at=UTC_TIMESTAMP()
                WHERE user_id=? AND revision=?');
            $update->execute([$cursor,$memberId,$expectedRevision]);
            if ($update->rowCount()!==1) {
                throw new RuntimeException('Notification preferences changed; reload before continuing.');
            }
            $this->pdo->commit();
            return $this->preference($memberId);
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Called only inside the existing controlled publication transaction. */
    public static function recordContentEvent(PDO $pdo,int $contentId,string $eventType):void
    {
        if ($contentId<1 || !in_array($eventType,['published','restored'],true)) {
            throw new RuntimeException('Invalid member notification event.');
        }
        if (!MemberNotificationSchema::installed($pdo)) return;
        $q=$pdo->prepare('INSERT INTO ac_member_content_events(content_id,event_type,created_at)
            VALUES (?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$eventType]);
    }

    /** @param list<array{event_id:int,content_id:int,title:string,visibility:string,event_type:string,created_at:string}> $items */
    public static function render(array $preference,array $items,string $csrf):string
    {
        $enabled=($preference['enabled']??null)===true;
        $revision=$preference['revision']??null;
        if (!is_int($revision) || $revision<0 || preg_match('/^[a-f0-9]{64}$/D',$csrf)!==1) {
            throw new RuntimeException('Invalid notification view.');
        }
        $html='<p class="intro">Choose whether this installed website may show new-content notices inside your private member area. '
            .'On-site notices are off by default. No email, push message, provider contact or public activity feed is created.</p>'
            .'<section class="panel" aria-labelledby="notification-preference-heading">'
            .'<h2 id="notification-preference-heading">Notification preference</h2>'
            .'<form method="post" action="/members/notifications" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.self::e($csrf).'">'
            .'<input type="hidden" name="action" value="save">'
            .'<input type="hidden" name="revision" value="'.$revision.'">'
            .'<label><input type="checkbox" name="new_content" value="1"'.($enabled?' checked':'').'> '
            .'Show on-site notices for newly published content</label>'
            .'<p class="muted">A notice appears only while the content remains approved and currently authorized for this account. '
            .'Turning notices on starts with future publication events.</p>'
            .'<button class="install-button" type="submit">Save notification preference</button></form></section>';
        $html.='<section class="panel" aria-labelledby="notification-list-heading">'
            .'<h2 id="notification-list-heading">New authorized content</h2>';
        if (!$enabled) {
            $html.='<p role="status">On-site new-content notices are currently off.</p>';
        } elseif ($items===[]) {
            $html.='<p role="status">There are no unread authorized content notices.</p>';
        } else {
            $html.='<ul class="member-library">';
            foreach ($items as $item) {
                $eventId=$item['event_id']??null;
                $contentId=$item['content_id']??null;
                $title=$item['title']??null;
                $visibility=$item['visibility']??null;
                $eventType=$item['event_type']??null;
                $createdAt=$item['created_at']??null;
                if (!is_int($eventId) || $eventId<1 || !is_int($contentId) || $contentId<1
                    || !is_string($title) || !in_array($visibility,['members','paid','purchase'],true)
                    || !in_array($eventType,['published','restored'],true) || !is_string($createdAt)) continue;
                $label=$visibility==='purchase'?'One-time purchase':($visibility==='paid'?'Paid membership':'Members');
                $html.='<li><a href="/members/library/'.$contentId.'"><strong>'.self::e($title).'</strong></a> '
                    .'<small>'.self::e($label).' · '.($eventType==='restored'?'Restored':'Published').' '
                    .self::e($createdAt).' UTC</small></li>';
            }
            $html.='</ul><form method="post" action="/members/notifications" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.self::e($csrf).'">'
                .'<input type="hidden" name="action" value="mark_read">'
                .'<input type="hidden" name="revision" value="'.$revision.'">'
                .'<button class="button-secondary" type="submit">Mark all current notices read</button></form>';
        }
        return $html.'</section><p><a href="/members">Back to your account</a></p>';
    }

    private function latestEventId():int
    {
        return (int)($this->pdo->query('SELECT COALESCE(MAX(id),0) FROM ac_member_content_events')->fetchColumn() ?: 0);
    }

    private function requireMember(int $memberId,bool $lock):void
    {
        if ($memberId<1) throw new RuntimeException('Invalid member notification account.');
        $q=$this->pdo->prepare("SELECT id FROM ac_users
            WHERE id=? AND role='member' AND status IN ('pending','active') LIMIT 1".($lock?' FOR UPDATE':''));
        $q->execute([$memberId]);
        if (!(bool)$q->fetchColumn()) throw new RuntimeException('Member notification account is unavailable.');
    }

    private static function e(string $value):string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
