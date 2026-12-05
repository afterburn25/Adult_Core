<?php

declare(strict_types=1);

namespace AdultCore\Member;

use AdultCore\Membership\Entitlements;
use PDO;
use RuntimeException;
use Throwable;

/** Privacy-first optional history; stored rows contain identifiers and time only. */
final class ViewingHistory
{
    private const MAX_RECORDS=50;

    public function __construct(
        private readonly PDO $pdo,
        private readonly bool $allowVerifiedPurchases=false,
        private readonly bool $requireVerifiedSubscriptions=false,
        private readonly ?string $verifiedPurchaseProvider=null
    ){}

    public function enabled(int $userId):bool
    {
        if($userId<1||!ViewingHistorySchema::installed($this->pdo))return false;
        $q=$this->pdo->prepare('SELECT history_enabled FROM ac_member_viewing_preferences WHERE user_id=? LIMIT 1');$q->execute([$userId]);
        return (int)$q->fetchColumn()===1;
    }

    public function setEnabled(int $userId,bool $enabled):void
    {
        $this->transaction(function()use($userId,$enabled):void{
            $this->requireAvailableMember($userId);
            $this->lockPreference($userId);
            $q=$this->pdo->prepare('INSERT INTO ac_member_viewing_preferences(user_id,history_enabled,updated_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE history_enabled=VALUES(history_enabled),updated_at=UTC_TIMESTAMP()');
            $q->execute([$userId,$enabled?1:0]);
            if(!$enabled){$delete=$this->pdo->prepare('DELETE FROM ac_member_viewing_history WHERE user_id=?');$delete->execute([$userId]);}
        });
    }

    public function clear(int $userId):void
    {
        $this->transaction(function()use($userId):void{
            $this->requireAvailableMember($userId);$this->lockPreference($userId);
            $q=$this->pdo->prepare('DELETE FROM ac_member_viewing_history WHERE user_id=?');$q->execute([$userId]);
        });
    }

    public function recordAuthorizedView(int $userId,int $contentId):void
    {
        if($userId<1||$contentId<1||!ViewingHistorySchema::installed($this->pdo)||!$this->entitlements()->canView($userId,$contentId))return;
        $this->transaction(function()use($userId,$contentId):void{
            $this->requireAvailableMember($userId);$this->lockPreference($userId);
            $enabled=$this->pdo->prepare('SELECT history_enabled FROM ac_member_viewing_preferences WHERE user_id=? LIMIT 1');$enabled->execute([$userId]);
            if((int)$enabled->fetchColumn()!==1)return;
            $q=$this->pdo->prepare('INSERT INTO ac_member_viewing_history(user_id,content_id,viewed_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE viewed_at=UTC_TIMESTAMP()');$q->execute([$userId,$contentId]);
            $trim=$this->pdo->prepare('DELETE FROM ac_member_viewing_history WHERE user_id=? AND content_id NOT IN (SELECT content_id FROM (SELECT content_id FROM ac_member_viewing_history WHERE user_id=? ORDER BY viewed_at DESC,content_id DESC LIMIT '.self::MAX_RECORDS.') newest)');
            $trim->execute([$userId,$userId]);
        });
    }

    /** @return list<array{id:int,title:string,viewed_at:string}> */
    public function recentAuthorized(int $userId,int $limit=12):array
    {
        if($userId<1||$limit<1||$limit>24||!$this->enabled($userId))return [];
        $ids=$this->pdo->prepare('SELECT content_id,viewed_at FROM ac_member_viewing_history WHERE user_id=? ORDER BY viewed_at DESC,content_id DESC LIMIT '.self::MAX_RECORDS);$ids->execute([$userId]);
        $gate=$this->entitlements();$items=[];
        while(($row=$ids->fetch(PDO::FETCH_ASSOC))!==false&&count($items)<$limit){
            $id=(int)($row['content_id']??0);if($id<1||!$gate->canView($userId,$id))continue;
            $q=$this->pdo->prepare("SELECT title FROM ac_content WHERE id=? AND status='published' AND review_status='approved' AND visibility IN ('members','paid'".($this->allowVerifiedPurchases?",'purchase'":"").") LIMIT 1");$q->execute([$id]);$title=$q->fetchColumn();
            if(!is_string($title)||!$gate->canView($userId,$id))continue;
            $items[]=['id'=>$id,'title'=>$title,'viewed_at'=>(string)$row['viewed_at']];
        }
        return $items;
    }

    /** @param list<array{id:int,title:string,viewed_at:string}> $items */
    public static function render(bool $enabled,array $items,string $csrf,?string $notice=null):string
    {
        $html='<section class="panel viewing-history" aria-labelledby="viewing-history-title"><h2 id="viewing-history-title">Viewing history and privacy</h2>'
            .'<p>Your viewing history is optional and is off until you enable it. It is visible only in your signed-in account.</p>';
        if($notice!==null)$html.='<p class="notice" role="status">'.self::e($notice).'</p>';
        $html.='<p><strong>Recording is '.($enabled?'on':'off').'.</strong></p><div class="viewing-history-controls">';
        if(!$enabled)$html.=self::form('enable','Enable viewing history',$csrf);
        else $html.=self::form('clear','Clear viewing history',$csrf).self::form('disable','Turn off and clear',$csrf);
        $html.='</div>';
        if(!$enabled)$html.='<p>No recently viewed content is stored while recording is off.</p>';
        elseif($items===[])$html.='<p>Your authorized viewing history is empty.</p>';
        else{
            $html.='<h3>Recently viewed</h3><ol class="viewing-history-list">';
            foreach($items as $item)$html.='<li><a href="/members/library/'.(int)$item['id'].'">'.self::e($item['title']).'</a><time datetime="'.self::e(str_replace(' ','T',$item['viewed_at']).'Z').'">'.self::e($item['viewed_at']).' UTC</time></li>';
            $html.='</ol>';
        }
        return $html.'<p><a href="/members/library">Browse your authorized library</a></p></section>';
    }

    private static function form(string $action,string $label,string $csrf):string
    {
        return '<form method="post" action="/members/history"><input type="hidden" name="csrf" value="'.self::e($csrf).'"><input type="hidden" name="action" value="'.$action.'"><button class="install-button" type="submit">'.$label.'</button></form>';
    }

    private function entitlements():Entitlements{return new Entitlements($this->pdo,$this->allowVerifiedPurchases,$this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider);}
    private function requireAvailableMember(int $userId):void
    {
        $q=$this->pdo->prepare("SELECT 1 FROM ac_users WHERE id=? AND role='member' AND status IN ('pending','active') LIMIT 1");$q->execute([$userId]);
        if(!$q->fetchColumn())throw new RuntimeException('Viewing history unavailable.');
    }
    private function lockPreference(int $userId):void
    {
        $q=$this->pdo->prepare('SELECT history_enabled FROM ac_member_viewing_preferences WHERE user_id=? FOR UPDATE');$q->execute([$userId]);$q->fetchColumn();
    }
    private function transaction(callable $work):void
    {
        if(!ViewingHistorySchema::installed($this->pdo)||$this->pdo->inTransaction())throw new RuntimeException('Viewing history unavailable.');
        $this->pdo->beginTransaction();try{$work();$this->pdo->commit();}catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private static function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
