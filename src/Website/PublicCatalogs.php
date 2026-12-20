<?php

declare(strict_types=1);

namespace AdultCore\Website;

use AdultCore\Design\DesignImages;
use AdultCore\Design\DesignImageReferenceLocks;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Explicit public catalog copy. This class never queries private content,
 * moderation, membership, commerce, entitlement, video or media tables.
 */
final class PublicCatalogs
{
    public const SECTIONS=['galleries','videos'];
    public const MAX_ITEMS=48;
    public const PAGE_SIZE=12;
    public const MAX_PAGE=50;
    public const PUBLISH_CONFIRMATION='PUBLISH PUBLIC CATALOG';
    public const UNPUBLISH_CONFIRMATION='UNPUBLISH PUBLIC CATALOG';
    public const ENTRY_ACTIONS=['none','sign_in','member_library'];

    public function __construct(private readonly string $root,private readonly PDO $pdo) {}

    /** @return array<string,mixed> */
    public function state(int $actorId,string $section):array
    {
        $this->requireManager($actorId);$section=self::section($section);$row=$this->row($section,false);
        return [
            'section'=>$section,'revision'=>(int)$row['revision'],
            'draft'=>self::decode((string)$row['draft_json'],'draft'),
            'published_revision'=>$row['published_revision']===null?null:(int)$row['published_revision'],
            'published'=>self::decodeNullable($row['published_json']),
            'assets'=>$this->approvedAssets(),
        ];
    }

    /** @param list<array<string,mixed>> $items */
    public function saveDraft(int $actorId,string $section,int $expectedRevision,array $items):int
    {
        $this->requireManager($actorId);$section=self::section($section);
        $items=self::canonicalItems($items,true,true);
        $this->pdo->beginTransaction();
        try{
            $row=$this->row($section,true);
            if((int)$row['revision']!==$expectedRevision)throw new RuntimeException('Public catalog draft changed; reload before saving.');
            $items=$this->bindAssets($items);
            $next=$expectedRevision+1;
            $q=$this->pdo->prepare('UPDATE ac_public_catalogs SET revision=?,draft_json=?,updated_at=UTC_TIMESTAMP()
                WHERE section_key=? AND revision=?');
            $q->execute([$next,self::encode($items),$section,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Public catalog draft changed; reload before saving.');
            $this->pdo->commit();return $next;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function publish(int $actorId,string $section,int $expectedRevision,string $confirmation):void
    {
        $this->requireManager($actorId);$section=self::section($section);
        if(!hash_equals(self::PUBLISH_CONFIRMATION,$confirmation)){
            throw new RuntimeException('Type the public catalog publication confirmation exactly.');
        }
        $this->pdo->beginTransaction();
        try{
            $row=$this->row($section,true);
            if((int)$row['revision']!==$expectedRevision)throw new RuntimeException('Public catalog draft changed; reload before publishing.');
            $items=self::decode((string)$row['draft_json'],'draft');
            if($items===[])throw new RuntimeException('Save at least one public catalog entry before publishing.');
            $this->requireAssets($items);$next=$expectedRevision+1;
            $q=$this->pdo->prepare('UPDATE ac_public_catalogs SET revision=?,published_revision=?,published_json=?,
                published_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE section_key=? AND revision=?');
            $q->execute([$next,$next,self::encode($items),$section,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Public catalog draft changed; reload before publishing.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function unpublish(int $actorId,string $section,int $expectedPublishedRevision,string $confirmation):void
    {
        $this->requireManager($actorId);$section=self::section($section);
        if(!hash_equals(self::UNPUBLISH_CONFIRMATION,$confirmation)){
            throw new RuntimeException('Type the public catalog removal confirmation exactly.');
        }
        $this->pdo->beginTransaction();
        try{
            $row=$this->row($section,true);$revision=(int)$row['revision'];
            $q=$this->pdo->prepare('UPDATE ac_public_catalogs SET revision=?,published_revision=NULL,
                published_json=NULL,published_at=NULL,updated_at=UTC_TIMESTAMP()
                WHERE section_key=? AND revision=? AND published_revision=? AND published_json IS NOT NULL');
            $q->execute([$revision+1,$section,$revision,$expectedPublishedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Published public catalog snapshot changed; reload before removing it.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /**
     * Bounded public projection. It intentionally returns no total count.
     * @return array{items:list<array<string,mixed>>,categories:list<string>,page:int,has_previous:bool,has_next:bool,category:string,search:string}
     */
    public function published(string $section,string $category='',string $search='',int $page=1):array
    {
        $section=self::section($section);$category=self::filterCategory($category);
        $search=self::search($search);if($page<1||$page>self::MAX_PAGE)throw new RuntimeException('Invalid public catalog page.');
        $row=$this->row($section,false);$all=self::decodeNullable($row['published_json']);$categories=[];$filtered=[];
        foreach($all as $item){
            if(!in_array($item['category'],$categories,true))$categories[]=$item['category'];
            if($category!==''&&!hash_equals(self::fold($item['category']),self::fold($category)))continue;
            if($search!==''&&!str_contains(self::fold($item['title'].' '.$item['category'].' '.$item['description']),self::fold($search)))continue;
            $filtered[]=$item;
        }
        sort($categories,SORT_NATURAL|SORT_FLAG_CASE);$offset=($page-1)*self::PAGE_SIZE;
        $slice=array_slice($filtered,$offset,self::PAGE_SIZE+1);$hasNext=count($slice)>self::PAGE_SIZE;
        if($hasNext)array_pop($slice);
        $assetCache=[];
        foreach($slice as &$item){
            $assetId=$item['preview_asset_id'];if($assetId===null)continue;
            if(!array_key_exists($assetId,$assetCache))$assetCache[$assetId]=$this->asset($assetId,true);
            $asset=$assetCache[$assetId];$digest=$item['preview_asset_sha256'];
            if(!is_array($asset)||!is_string($digest)||!hash_equals($digest,$asset['sha256'])){
                $item['preview_asset_id']=null;$item['preview_asset_sha256']=null;
            }
        }unset($item);
        return ['items'=>$slice,'categories'=>$categories,'page'=>$page,'has_previous'=>$page>1,
            'has_next'=>$hasNext,'category'=>$category,'search'=>$search];
    }

    /** Fail-closed boundary for the core renderer. */
    public static function presentation(mixed $value):array
    {
        if(!is_array($value))return self::emptyPresentation();
        try{
            $items=self::canonicalItems($value['items']??null,true);
            $categories=$value['categories']??null;
            if(!is_array($categories)||!array_is_list($categories)||count($categories)>self::MAX_ITEMS)return self::emptyPresentation();
            $safeCategories=[];foreach($categories as $category)$safeCategories[]=self::category($category);
            $page=$value['page']??null;if(!is_int($page)||$page<1||$page>self::MAX_PAGE)return self::emptyPresentation();
            foreach(['has_previous','has_next'] as $key)if(!is_bool($value[$key]??null))return self::emptyPresentation();
            return ['items'=>$items,'categories'=>$safeCategories,'page'=>$page,
                'has_previous'=>$value['has_previous'],'has_next'=>$value['has_next'],
                'category'=>self::filterCategory($value['category']??null),'search'=>self::search($value['search']??null)];
        }catch(RuntimeException){return self::emptyPresentation();}
    }

    /** @return null|array{id:int,filename:string,mime:string,byte_size:int,sha256:string} */
    public function publishedAsset(string $section,string $entryKey,int $assetId):?array
    {
        if($assetId<1||preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/D',$entryKey)!==1)return null;
        $section=self::section($section);
        $q=$this->pdo->prepare("SELECT COUNT(*) FROM ac_pages WHERE slug=? AND status='published'");
        $q->execute([$section]);if((int)$q->fetchColumn()!==1)return null;
        $row=$this->row($section,false);$items=self::decodeNullable($row['published_json']);$digest=null;
        foreach($items as $item){
            if(hash_equals($item['key'],$entryKey)&&$item['preview_asset_id']===$assetId){$digest=$item['preview_asset_sha256'];break;}
        }
        if(!is_string($digest))return null;$asset=$this->assetMetadata($assetId,true);
        if(!is_array($asset))return null;$asset['sha256']=$digest;return $asset;
    }

    /** @return list<array{id:int,mime:string,byte_size:int}> */
    private function approvedAssets():array
    {
        $rows=$this->pdo->query('SELECT id,filename,mime,byte_size FROM ac_design_assets
            WHERE public_ok=1 ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);$assets=[];
        foreach($rows as $row){$asset=$this->safeAssetRow($row);if($asset!==null)$assets[]=[
            'id'=>$asset['id'],'mime'=>$asset['mime'],'byte_size'=>$asset['byte_size'],
        ];}return $assets;
    }

    /** @param list<array<string,mixed>> $items */
    private function requireAssets(array $items):void
    {
        $this->lockPreviewAssets($items);
        foreach($items as $item){
            $id=$item['preview_asset_id'];if($id===null)continue;$asset=$this->asset($id,true);
            if(!is_array($asset)||!is_string($item['preview_asset_sha256'])
                ||!hash_equals($item['preview_asset_sha256'],$asset['sha256'])){
                throw new RuntimeException('Choose only approved public-safe catalog preview images.');
            }
        }
    }

    /** @param list<array<string,mixed>> $items @return list<array<string,mixed>> */
    private function bindAssets(array $items):array
    {
        $this->lockPreviewAssets($items);
        foreach($items as &$item){
            $id=$item['preview_asset_id'];if($id===null){$item['preview_asset_sha256']=null;continue;}
            $asset=$this->asset($id,true);
            if(!is_array($asset))throw new RuntimeException('Choose only approved public-safe catalog preview images.');
            $item['preview_asset_sha256']=$asset['sha256'];
        }unset($item);return $items;
    }

    private function lockPreviewAssets(array $items): void
    {
        $ids = array_values(array_filter(array_column($items, 'preview_asset_id'), 'is_int'));
        DesignImageReferenceLocks::require($this->pdo, $ids, true);
    }

    /** @return null|array{id:int,filename:string,mime:string,byte_size:int,sha256:string} */
    private function asset(int $id,bool $public):?array
    {
        $row=$this->assetMetadata($id,$public);return is_array($row)?$this->safeAssetRow($row):null;
    }

    /** @return null|array{id:int,filename:string,mime:string,byte_size:int} */
    private function assetMetadata(int $id,bool $public):?array
    {
        if($id<1)return null;
        $q=$this->pdo->prepare('SELECT id,filename,mime,byte_size,public_ok FROM ac_design_assets WHERE id=? LIMIT 1');
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||($public&&(int)$row['public_ok']!==1))return null;
        $assetId=(int)($row['id']??0);$filename=(string)($row['filename']??'');
        $mime=(string)($row['mime']??'');$bytes=(int)($row['byte_size']??0);
        if($assetId<1||preg_match('/^[a-f0-9]{40}\.(?:png|webp|jpg)$/D',$filename)!==1
            ||!in_array($mime,['image/png','image/webp','image/jpeg'],true)
            ||$bytes<1||$bytes>DesignImages::MAX_BYTES)return null;
        return ['id'=>$assetId,'filename'=>$filename,'mime'=>$mime,'byte_size'=>$bytes];
    }

    /** @param array<string,mixed> $row @return null|array{id:int,filename:string,mime:string,byte_size:int,sha256:string} */
    private function safeAssetRow(array $row):?array
    {
        $id=(int)($row['id']??0);$filename=(string)($row['filename']??'');
        $mime=(string)($row['mime']??'');$bytes=(int)($row['byte_size']??0);
        if($id<1||preg_match('/^[a-f0-9]{40}\.(?:png|webp|jpg)$/D',$filename)!==1)return null;
        $storage=$this->root.'/storage';$dir=$storage.'/design-assets';$path=$dir.'/'.$filename;
        if(!is_dir($storage)||is_link($storage)||!is_dir($dir)||is_link($dir)
            ||!DesignImages::safeToServe($path,$mime,$bytes))return null;
        $sha=hash_file('sha256',$path);
        if(!is_string($sha)||preg_match('/^[a-f0-9]{64}$/D',$sha)!==1)return null;
        return ['id'=>$id,'filename'=>$filename,'mime'=>$mime,'byte_size'=>$bytes,'sha256'=>$sha];
    }

    /** @return array<string,mixed> */
    private function row(string $section,bool $lock):array
    {
        $q=$this->pdo->prepare('SELECT revision,draft_json,published_revision,published_json,published_at
            FROM ac_public_catalogs WHERE section_key=?'.($lock?' FOR UPDATE':''));$q->execute([$section]);
        $row=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($row))throw new RuntimeException('Public catalog record is unavailable.');
        self::assertPublicationTuple($row);return $row;
    }

    /** @return array{drafts:list<?int>,publications:list<?int>} */
    public static function retainedPreviewIds(array $row): array
    {
        self::assertPublicationTuple($row);
        if (!is_string($row['draft_json'] ?? null)) {
            throw new RuntimeException('Public catalog draft is unavailable.');
        }
        return [
            'drafts' => array_column(self::decode($row['draft_json'], 'draft'), 'preview_asset_id'),
            'publications' => array_column(self::decodeNullable($row['published_json']), 'preview_asset_id'),
        ];
    }

    /** @param array<string,mixed> $row */
    private static function assertPublicationTuple(array $row):void
    {
        $revision=$row['revision']??null;$publishedRevision=$row['published_revision']??null;
        $json=$row['published_json']??null;$publishedAt=$row['published_at']??null;
        if($publishedRevision===null&&$json===null&&$publishedAt===null)return;
        if(!is_scalar($revision)||preg_match('/^(?:0|[1-9][0-9]*)$/D',(string)$revision)!==1
            ||!is_scalar($publishedRevision)||preg_match('/^[1-9][0-9]*$/D',(string)$publishedRevision)!==1
            ||(int)$publishedRevision>(int)$revision||!is_string($json)||$json===''
            ||!is_string($publishedAt)||preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$publishedAt)!==1){
            throw new RuntimeException('Published public catalog snapshot is invalid.');
        }
    }

    /** @param list<array<string,mixed>> $items */
    private static function encode(array $items):string
    {
        return json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }

    /** @return list<array<string,mixed>> */
    private static function decodeNullable(mixed $json):array
    {
        if($json===null)return [];if(!is_string($json))throw new RuntimeException('Published public catalog snapshot is invalid.');
        return self::decode($json,'published');
    }

    /** @return list<array<string,mixed>> */
    private static function decode(string $json,string $context):array
    {
        try{$value=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){
            throw new RuntimeException($context==='published'?'Published public catalog snapshot is invalid.':'Public catalog draft is invalid.');
        }
        try{return self::canonicalItems($value,$context!=='published');}catch(RuntimeException){
            throw new RuntimeException($context==='published'?'Published public catalog snapshot is invalid.':'Public catalog draft is invalid.');
        }
    }

    /** @return list<array<string,mixed>> */
    private static function canonicalItems(mixed $items,bool $allowEmpty,bool $allowUnboundAsset=false):array
    {
        if(!is_array($items)||!array_is_list($items)||count($items)>self::MAX_ITEMS||(!$allowEmpty&&$items===[])){
            throw new RuntimeException('Choose 1–48 public catalog entries.');
        }
        $canonical=[];$keysSeen=[];
        foreach($items as $item){
            if(!is_array($item)||array_is_list($item))throw new RuntimeException('Invalid public catalog fields.');
            $keys=array_keys($item);sort($keys,SORT_STRING);
            if($keys!==['category','description','entry_action','key','locked','preview_asset_id','preview_asset_sha256','title']){
                throw new RuntimeException('Invalid public catalog fields.');
            }
            $key=$item['key']??null;
            if(!is_string($key)||preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/D',$key)!==1||isset($keysSeen[$key])){
                throw new RuntimeException('Use a unique lowercase public entry key.');
            }
            $keysSeen[$key]=true;$title=self::safeText($item['title']??null,2,120);
            $category=self::category($item['category']??null);$description=self::safeText($item['description']??null,10,320);
            $locked=$item['locked']??null;if(!is_bool($locked))throw new RuntimeException('Invalid public catalog fields.');
            $action=$item['entry_action']??null;
            if(!is_string($action)||!in_array($action,self::ENTRY_ACTIONS,true))throw new RuntimeException('Invalid public catalog fields.');
            $asset=$item['preview_asset_id']??null;
            if($asset!==null&&(!is_int($asset)||$asset<1))throw new RuntimeException('Invalid public catalog fields.');
            $digest=$item['preview_asset_sha256']??null;
            if($digest!==null&&(!is_string($digest)||preg_match('/^[a-f0-9]{64}$/D',$digest)!==1)){
                throw new RuntimeException('Invalid public catalog fields.');
            }
            if(($asset===null)!==($digest===null)
                &&!($allowUnboundAsset&&$asset!==null&&$digest===null)){
                throw new RuntimeException('Invalid public catalog fields.');
            }
            $canonical[]=['key'=>$key,'title'=>$title,'category'=>$category,'description'=>$description,
                'locked'=>$locked,'entry_action'=>$action,'preview_asset_id'=>$asset,'preview_asset_sha256'=>$digest];
        }
        return $canonical;
    }

    private static function safeText(mixed $value,int $min,int $max):string
    {
        if(!is_string($value)||trim($value)!==$value||strlen($value)<$min||strlen($value)>$max
            ||preg_match('//u',$value)!==1||preg_match('/[\x00-\x1f\x7f]/',$value)===1
            ||preg_match('#(?:https?://|www\.|/members/|/downloads/|/stream/)#iu',$value)===1
            ||preg_match('/[$€£¥]/u',$value)===1
            ||preg_match('/\b(?:usd|eur|gbp|cad|aud|price|cost|buy|purchase|checkout|subscribe|subscription|members?\s*only|vip|locked|unlock|access|benefit|entitlement)\b/iu',$value)===1){
            throw new RuntimeException('Use bounded public catalog copy without URLs, prices, checkout or entitlement claims.');
        }
        return $value;
    }

    private static function category(mixed $value):string
    {
        if(!is_string($value)||trim($value)!==$value||strlen($value)<2||strlen($value)>40
            ||preg_match("/^[A-Za-z][A-Za-z '&-]{1,39}$/D",$value)!==1||str_contains($value,'  ')){
            throw new RuntimeException('Use a normalized public category label.');
        }
        return $value;
    }

    private static function filterCategory(mixed $value):string
    {
        if($value==='')return '';return self::category($value);
    }

    private static function search(mixed $value):string
    {
        if(!is_string($value)||trim($value)!==$value||strlen($value)>80||preg_match('//u',$value)!==1
            ||preg_match('/[\x00-\x1f\x7f]/',$value)===1){
            throw new RuntimeException('Invalid public catalog search.');
        }
        return $value;
    }

    private static function fold(string $value):string
    {
        return function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
    }

    private static function section(string $section):string
    {
        if(!in_array($section,self::SECTIONS,true))throw new RuntimeException('Choose a supported public catalog section.');return $section;
    }

    /** @return array{items:list<never>,categories:list<never>,page:int,has_previous:bool,has_next:bool,category:string,search:string} */
    private static function emptyPresentation():array
    {
        return ['items'=>[],'categories'=>[],'page'=>1,'has_previous'=>false,'has_next'=>false,'category'=>'','search'=>''];
    }

    private function requireManager(int $actorId):void
    {
        if($actorId<1)throw new RuntimeException('Public catalog management permission required.');
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1");$q->execute([$actorId]);
        if(!in_array($q->fetchColumn(),['owner','admin'],true))throw new RuntimeException('Public catalog management permission required.');
    }
}
