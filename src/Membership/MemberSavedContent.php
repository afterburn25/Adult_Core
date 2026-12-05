<?php

declare(strict_types=1);

namespace AdultCore\Membership;

use PDO;
use RuntimeException;

/**
 * Member-scoped saved references. Content metadata is selected only after a
 * fresh entitlement decision and is rechecked before it leaves this service.
 */
final class MemberSavedContent
{
    private const MAX_COLLECTIONS=20;
    private const MAX_ITEMS=200;

    public function __construct(
        private readonly PDO $pdo,
        private readonly bool $allowVerifiedPurchases=false,
        private readonly bool $requireVerifiedSubscriptions=false,
        private readonly ?string $verifiedPurchaseProvider=null
    ) {}

    public function setFavorite(int $memberId,int $contentId,bool $saved):bool
    {
        if ($memberId<1 || $contentId<1 || !$this->memberAccount($memberId)) return false;
        if (!$saved) {
            $q=$this->pdo->prepare('DELETE FROM ac_member_favorites WHERE user_id=? AND content_id=?');
            $q->execute([$memberId,$contentId]);
            return true;
        }
        if (!$this->authorized($memberId,$contentId)) return false;
        $q=$this->pdo->prepare('INSERT IGNORE INTO ac_member_favorites(user_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())');
        $q->execute([$memberId,$contentId]);
        if ($this->authorized($memberId,$contentId)) return true;
        $q=$this->pdo->prepare('DELETE FROM ac_member_favorites WHERE user_id=? AND content_id=?');
        $q->execute([$memberId,$contentId]);
        return false;
    }

    public function createCollection(int $memberId,mixed $name):int
    {
        $name=self::name($name);
        if ($memberId<1 || !$this->memberAccount($memberId)) {
            throw new RuntimeException('The member account is unavailable.');
        }
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM ac_member_collections WHERE user_id=?');
        $q->execute([$memberId]);
        if ((int)$q->fetchColumn()>=self::MAX_COLLECTIONS) {
            throw new RuntimeException('You can keep up to 20 saved collections.');
        }
        $q=$this->pdo->prepare('INSERT INTO ac_member_collections(user_id,name,created_at,updated_at) VALUES (?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
        try {$q->execute([$memberId,$name]);}
        catch (\PDOException) {throw new RuntimeException('Choose a different collection name.');}
        return (int)$this->pdo->lastInsertId();
    }

    public function renameCollection(int $memberId,int $collectionId,mixed $name):bool
    {
        if ($memberId<1 || $collectionId<1 || !$this->memberAccount($memberId)) return false;
        $name=self::name($name);
        $owner=$this->pdo->prepare('SELECT 1 FROM ac_member_collections WHERE id=? AND user_id=? LIMIT 1');
        $owner->execute([$collectionId,$memberId]);
        if (!$owner->fetchColumn()) return false;
        $q=$this->pdo->prepare('UPDATE ac_member_collections SET name=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND user_id=?');
        try {$q->execute([$name,$collectionId,$memberId]);}
        catch (\PDOException) {throw new RuntimeException('Choose a different collection name.');}
        return true;
    }

    public function deleteCollection(int $memberId,int $collectionId):bool
    {
        if ($memberId<1 || $collectionId<1 || !$this->memberAccount($memberId)) return false;
        $q=$this->pdo->prepare('DELETE FROM ac_member_collections WHERE id=? AND user_id=?');
        $q->execute([$collectionId,$memberId]);
        return true;
    }

    public function setCollectionItem(int $memberId,int $collectionId,int $contentId,bool $saved):bool
    {
        if ($memberId<1 || $collectionId<1 || $contentId<1 || !$this->memberAccount($memberId)) return false;
        $owner=$this->pdo->prepare('SELECT 1 FROM ac_member_collections WHERE id=? AND user_id=? LIMIT 1');
        $owner->execute([$collectionId,$memberId]);
        if (!$owner->fetchColumn()) return false;
        if (!$saved) {
            $q=$this->pdo->prepare('DELETE i FROM ac_member_collection_items i
                JOIN ac_member_collections c ON c.id=i.collection_id
                WHERE i.collection_id=? AND i.content_id=? AND c.user_id=?');
            $q->execute([$collectionId,$contentId,$memberId]);
            return true;
        }
        if (!$this->authorized($memberId,$contentId)) return false;
        $exists=$this->pdo->prepare('SELECT 1 FROM ac_member_collection_items WHERE collection_id=? AND content_id=? LIMIT 1');
        $exists->execute([$collectionId,$contentId]);
        if ($exists->fetchColumn()) return $this->authorized($memberId,$contentId);
        $count=$this->pdo->prepare('SELECT COUNT(*) FROM ac_member_collection_items WHERE collection_id=?');
        $count->execute([$collectionId]);
        if ((int)$count->fetchColumn()>=self::MAX_ITEMS) {
            throw new RuntimeException('A collection can hold up to 200 saved items.');
        }
        $q=$this->pdo->prepare('INSERT IGNORE INTO ac_member_collection_items(collection_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())');
        $q->execute([$collectionId,$contentId]);
        if ($this->authorized($memberId,$contentId)) return true;
        $q=$this->pdo->prepare('DELETE i FROM ac_member_collection_items i
            JOIN ac_member_collections c ON c.id=i.collection_id
            WHERE i.collection_id=? AND i.content_id=? AND c.user_id=?');
        $q->execute([$collectionId,$contentId,$memberId]);
        return false;
    }

    /** @return array{favorites:array<int,bool>,collections:list<array{id:int,name:string}>} */
    public function controls(int $memberId,array $authorizedItems):array
    {
        $ids=[];
        foreach ($authorizedItems as $item) {
            $id=$item['id']??null;
            if (is_int($id)&&$id>0)$ids[$id]=$id;
        }
        $favorites=[];
        if ($ids!==[]) {
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $q=$this->pdo->prepare("SELECT content_id FROM ac_member_favorites WHERE user_id=? AND content_id IN ($marks)");
            $q->execute(array_merge([$memberId],array_values($ids)));
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id)$favorites[(int)$id]=true;
        }
        return ['favorites'=>$favorites,'collections'=>$this->collections($memberId)];
    }

    /** @return list<array{id:int,name:string}> */
    public function collections(int $memberId):array
    {
        if ($memberId<1||!$this->memberAccount($memberId))return [];
        $q=$this->pdo->prepare('SELECT id,name FROM ac_member_collections WHERE user_id=? ORDER BY updated_at DESC,id DESC LIMIT 20');
        $q->execute([$memberId]);
        $rows=[];
        while (($row=$q->fetch(PDO::FETCH_ASSOC))!==false) {
            if (is_string($row['name']??null))$rows[]=['id'=>(int)$row['id'],'name'=>$row['name']];
        }
        return $rows;
    }

    /** @return array{favorites:list<array{id:int,title:string,visibility:string}>,collections:list<array{id:int,name:string,items:list<array{id:int,title:string,visibility:string}>}>} */
    public function page(int $memberId):array
    {
        if ($memberId<1||!$this->memberAccount($memberId))return ['favorites'=>[],'collections'=>[]];
        $q=$this->pdo->prepare('SELECT content_id FROM ac_member_favorites WHERE user_id=? ORDER BY created_at DESC,content_id DESC LIMIT 200');
        $q->execute([$memberId]);
        $favorites=$this->authorizedRows($memberId,array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN)));
        $collections=[];
        foreach ($this->collections($memberId) as $collection) {
            $q=$this->pdo->prepare('SELECT i.content_id FROM ac_member_collection_items i
                JOIN ac_member_collections c ON c.id=i.collection_id
                WHERE i.collection_id=? AND c.user_id=?
                ORDER BY i.created_at DESC,i.content_id DESC LIMIT 200');
            $q->execute([$collection['id'],$memberId]);
            $collections[]=$collection+['items'=>$this->authorizedRows(
                $memberId,array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))
            )];
        }
        return ['favorites'=>$favorites,'collections'=>$collections];
    }

    /** @param list<int> $ids @return list<array{id:int,title:string,visibility:string}> */
    private function authorizedRows(int $memberId,array $ids):array
    {
        $rows=[];
        foreach ($ids as $id) {
            if ($id<1 || !$this->authorized($memberId,$id))continue;
            $q=$this->pdo->prepare("SELECT id,title,visibility FROM ac_content
                WHERE id=? AND status='published' AND review_status='approved'
                  AND visibility IN ('members','paid'".($this->allowVerifiedPurchases?",'purchase'":"").") LIMIT 1");
            $q->execute([$id]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||!is_string($row['title']??null)||!is_string($row['visibility']??null)
                ||!$this->authorized($memberId,$id))continue;
            $rows[]=['id'=>(int)$row['id'],'title'=>$row['title'],'visibility'=>$row['visibility']];
        }
        return $rows;
    }

    private function authorized(int $memberId,int $contentId):bool
    {
        return (new Entitlements($this->pdo,$this->allowVerifiedPurchases,
            $this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider))->canView($memberId,$contentId);
    }

    private function memberAccount(int $memberId):bool
    {
        $q=$this->pdo->prepare("SELECT 1 FROM ac_users
            WHERE id=? AND role='member' AND status IN ('pending','active') LIMIT 1");
        $q->execute([$memberId]);
        return (bool)$q->fetchColumn();
    }

    private static function name(mixed $value):string
    {
        if (!is_string($value)||preg_match('//u',$value)!==1||preg_match('/[\x00-\x1F\x7F]/uD',$value)===1) {
            throw new RuntimeException('Collection names must be valid single-line text.');
        }
        $value=trim((string)preg_replace('/[ \t]+/u',' ',$value));
        $length=strlen($value);
        if ($length<2||$length>80)throw new RuntimeException('Collection names must be 2–80 UTF-8 bytes.');
        return $value;
    }

    public static function renderControls(int $contentId,bool $favorite,array $collections,string $csrf,string $returnTo):string
    {
        if ($contentId<1||!in_array($returnTo,['library','detail'],true))throw new RuntimeException('Invalid saved-content controls.');
        $e=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $out='<div class="member-save-controls" aria-label="Save options">'
            .'<form method="post" action="/members/saved"><input type="hidden" name="csrf" value="'.$e($csrf).'">'
            .'<input type="hidden" name="action" value="'.($favorite?'unfavorite':'favorite').'">'
            .'<input type="hidden" name="content_id" value="'.$contentId.'"><input type="hidden" name="return" value="'.$returnTo.'">'
            .'<button class="button-secondary" type="submit" aria-pressed="'.($favorite?'true':'false').'">'
            .($favorite?'Remove favorite':'Add favorite').'</button></form>';
        if ($collections!==[]) {
            $out.='<form method="post" action="/members/saved"><input type="hidden" name="csrf" value="'.$e($csrf).'">'
                .'<input type="hidden" name="action" value="add_collection"><input type="hidden" name="content_id" value="'.$contentId.'">'
                .'<input type="hidden" name="return" value="'.$returnTo.'"><label><span class="sr-only">Choose a saved collection</span>'
                .'<select name="collection_id" required aria-label="Choose a saved collection">';
            foreach ($collections as $collection) {
                $id=$collection['id']??null;$name=$collection['name']??null;
                if(is_int($id)&&$id>0&&is_string($name))$out.='<option value="'.$id.'">'.$e($name).'</option>';
            }
            $out.='</select></label><button class="button-secondary" type="submit">Save to collection</button></form>';
        }
        return $out.'</div>';
    }

    public static function renderPage(array $page,string $csrf,?string $notice=null):string
    {
        $e=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $out='<p class="intro">Favorites and collections are private to this account. Only content you are authorized to open right now is shown.</p>';
        if ($notice!==null&&$notice!=='')$out.='<p role="status">'.$e($notice).'</p>';
        $out.='<section class="panel"><h2>Create a collection</h2><form method="post" action="/members/saved" class="member-collection-form">'
            .'<input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="action" value="create_collection">'
            .'<label for="collection-name">Collection name</label><input id="collection-name" name="name" maxlength="80" required>'
            .'<button class="button-secondary" type="submit">Create collection</button></form></section>';
        $out.='<section class="panel" aria-labelledby="favorites-heading"><h2 id="favorites-heading">Favorites</h2>'
            .self::renderItems($page['favorites']??[],$csrf,null).'</section>';
        foreach (($page['collections']??[]) as $collection) {
            $id=$collection['id']??null;$name=$collection['name']??null;$items=$collection['items']??null;
            if(!is_int($id)||$id<1||!is_string($name)||!is_array($items))continue;
            $out.='<section class="panel member-saved-collection"><h2>'.$e($name).'</h2>'
                .'<div class="member-collection-actions"><form method="post" action="/members/saved" class="member-collection-form">'
                .'<input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="action" value="rename_collection">'
                .'<input type="hidden" name="collection_id" value="'.$id.'"><label><span class="sr-only">Rename '.$e($name).'</span>'
                .'<input name="name" value="'.$e($name).'" maxlength="80" required aria-label="New name for '.$e($name).'"></label>'
                .'<button class="button-secondary" type="submit">Rename</button></form>'
                .'<form method="post" action="/members/saved"><input type="hidden" name="csrf" value="'.$e($csrf).'">'
                .'<input type="hidden" name="action" value="delete_collection"><input type="hidden" name="collection_id" value="'.$id.'">'
                .'<button class="button-secondary" type="submit">Delete collection</button></form></div>'
                .self::renderItems($items,$csrf,$id).'</section>';
        }
        return $out.'<p><a href="/members/library">Browse your authorized library</a> · <a href="/members">Back to your account</a></p>';
    }

    private static function renderItems(array $items,string $csrf,?int $collectionId):string
    {
        if ($items===[])return '<p>No currently authorized content is saved here.</p>';
        $e=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $out='<ul class="member-library member-saved-items">';
        foreach ($items as $item) {
            $id=$item['id']??null;$title=$item['title']??null;
            if(!is_int($id)||$id<1||!is_string($title))continue;
            $action=$collectionId===null?'unfavorite':'remove_collection';
            $out.='<li><a href="/members/library/'.$id.'"><strong>'.$e($title).'</strong></a>'
                .'<form method="post" action="/members/saved"><input type="hidden" name="csrf" value="'.$e($csrf).'">'
                .'<input type="hidden" name="action" value="'.$action.'"><input type="hidden" name="content_id" value="'.$id.'">'
                .($collectionId===null?'':'<input type="hidden" name="collection_id" value="'.$collectionId.'">')
                .'<button class="button-secondary" type="submit">Remove</button></form></li>';
        }
        return $out.'</ul>';
    }
}
