<?php

declare(strict_types=1);

namespace AdultCore\Website;

use AdultCore\Design\DesignImages;
use AdultCore\Design\DesignImageReferenceLocks;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Owner-authored public teaser copy, wholly separate from private content rows.
 *
 * The snapshot deliberately contains no content/media IDs, prices, benefits,
 * entitlements, counts, checkout links or access claims. Optional imagery can
 * reference only a currently public-safe decorative Design Studio asset and
 * retain its SHA-256 so a same-size byte replacement loses authorization.
 */
final class PublicTeasers
{
    public const SECTIONS=['galleries','videos','updates'];
    public const MAX_ITEMS=8;
    public const PUBLISH_CONFIRMATION='PUBLISH PUBLIC TEASERS';
    public const UNPUBLISH_CONFIRMATION='UNPUBLISH PUBLIC TEASERS';
    public const TITLE_OPTIONS=['Featured public preview','New public preview','Studio public preview'];
    public const SUMMARY_OPTIONS=[
        'A public preview selected by the site owner.',
        'An editorial preview selected for public visitors.',
        'A new public note from the site owner.',
    ];

    public function __construct(private readonly string $root,private readonly PDO $pdo) {}

    /** @return array{section:string,revision:int,draft:list<array{title:string,summary:string,preview_asset_id:?int}>,published_revision:?int,published:list<array{title:string,summary:string,preview_asset_id:?int}>,assets:list<array{id:int,mime:string,byte_size:int}>} */
    public function state(int $actorId,string $section):array
    {
        $this->requireManager($actorId);$section=self::section($section);
        $row=$this->row($section,false);
        return [
            'section'=>$section,'revision'=>(int)$row['revision'],
            'draft'=>self::decode((string)$row['draft_json'],'draft'),
            'published_revision'=>$row['published_revision']===null?null:(int)$row['published_revision'],
            'published'=>self::decodeNullable($row['published_json']),
            'assets'=>$this->approvedAssets(),
        ];
    }

    /** @param list<array{title:string,summary:string,preview_asset_id:?int}> $items */
    public function saveDraft(int $actorId,string $section,int $expectedRevision,array $items):int
    {
        $this->requireManager($actorId);$section=self::section($section);
        $items=self::canonicalItems($items,true);self::requireVocabulary($items);
        $this->pdo->beginTransaction();
        try{
            $row=$this->row($section,true);
            if((int)$row['revision']!==$expectedRevision)throw new RuntimeException('Public teaser draft changed; reload before saving.');
            $items=$this->bindAssets($items);
            $next=$expectedRevision+1;
            $q=$this->pdo->prepare('UPDATE ac_public_teasers SET revision=?,draft_json=?,updated_at=UTC_TIMESTAMP()
                WHERE section_key=? AND revision=?');
            $q->execute([$next,self::encode($items),$section,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Public teaser draft changed; reload before saving.');
            $this->pdo->commit();return $next;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function publish(int $actorId,string $section,int $expectedRevision,string $confirmation):void
    {
        $this->requireManager($actorId);$section=self::section($section);
        if(!hash_equals(self::PUBLISH_CONFIRMATION,$confirmation)){
            throw new RuntimeException('Type the public teaser publication confirmation exactly.');
        }
        $this->pdo->beginTransaction();
        try{
            $row=$this->row($section,true);
            if((int)$row['revision']!==$expectedRevision)throw new RuntimeException('Public teaser draft changed; reload before publishing.');
            $items=self::decode((string)$row['draft_json'],'draft');
            if($items===[])throw new RuntimeException('Save at least one public teaser before publishing.');
            self::requireVocabulary($items);$this->requireAssets($items);$next=$expectedRevision+1;
            $q=$this->pdo->prepare('UPDATE ac_public_teasers SET revision=?,published_revision=?,published_json=?,
                published_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE section_key=? AND revision=?');
            $q->execute([$next,$next,self::encode($items),$section,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Public teaser draft changed; reload before publishing.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function unpublish(int $actorId,string $section,int $expectedPublishedRevision,string $confirmation):void
    {
        $this->requireManager($actorId);$section=self::section($section);
        if(!hash_equals(self::UNPUBLISH_CONFIRMATION,$confirmation)){
            throw new RuntimeException('Type the public teaser removal confirmation exactly.');
        }
        $this->pdo->beginTransaction();
        try{
            $row=$this->row($section,true);$revision=(int)$row['revision'];
            $q=$this->pdo->prepare('UPDATE ac_public_teasers SET revision=?,published_revision=NULL,
                published_json=NULL,published_at=NULL,updated_at=UTC_TIMESTAMP()
                WHERE section_key=? AND revision=? AND published_revision=? AND published_json IS NOT NULL');
            $q->execute([$revision+1,$section,$revision,$expectedPublishedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Published public teaser snapshot changed; reload before removing it.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** @return list<array{title:string,summary:string,preview_asset_id:?int}> */
    public function published(string $section):array
    {
        $section=self::section($section);$row=$this->row($section,false);
        $items=self::decodeNullable($row['published_json']);self::requireVocabulary($items);
        if($items===[])return [];
        $safe=[];
        foreach($items as $item){
            $asset=$item['preview_asset_id'];
            // Public HTML never reads teaser image bytes. It exposes only an
            // opaque, route-bound URL when the retained publication digest and
            // current public-safe database row are coherent. The asset route
            // authorizes and streams one selected open file handle below.
            $storedDigest=$item['preview_asset_sha256'];
            $current=$asset===null?null:$this->assetMetadata($asset,true);
            if($asset!==null&&(!is_array($current)||!is_string($storedDigest))){
                $item['preview_asset_id']=null;$item['preview_asset_sha256']=null;
            }
            $safe[]=$item;
        }
        return $safe;
    }

    /** Fail-closed renderer boundary for already public snapshot values. */
    public static function presentationItems(mixed $items):array
    {
        try{$items=self::canonicalItems($items,true);self::requireVocabulary($items);return $items;}
        catch(RuntimeException){return [];}
    }

    /** @return null|array{id:int,filename:string,mime:string,byte_size:int} */
    public function publishedAsset(string $section,int $assetId):?array
    {
        if($assetId<1)return null;$section=self::section($section);
        $q=$this->pdo->prepare("SELECT COUNT(*) FROM ac_pages WHERE slug=? AND status='published'");
        $q->execute([$section]);if((int)$q->fetchColumn()!==1)return null;
        $row=$this->row($section,false);
        $items=self::decodeNullable($row['published_json']);self::requireVocabulary($items);
        $referencedDigest=null;
        foreach($items as $item){
            if($item['preview_asset_id']===$assetId){$referencedDigest=$item['preview_asset_sha256'];break;}
        }
        if(!is_string($referencedDigest))return null;
        $asset=$this->assetMetadata($assetId,true);
        if(!is_array($asset))return null;
        $asset['sha256']=$referencedDigest;
        return $asset;
    }

    /** @return list<array{id:int,mime:string,byte_size:int}> */
    private function approvedAssets():array
    {
        $rows=$this->pdo->query('SELECT id,filename,mime,byte_size FROM ac_design_assets
            WHERE public_ok=1 ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);$assets=[];
        foreach($rows as $row){
            $asset=$this->safeAssetRow($row);if($asset!==null)$assets[]=[
                'id'=>$asset['id'],'mime'=>$asset['mime'],'byte_size'=>$asset['byte_size'],
            ];
        }
        return $assets;
    }

    /** @param list<array{title:string,summary:string,preview_asset_id:?int}> $items */
    private function requireAssets(array $items):void
    {
        $this->lockPreviewAssets($items);
        foreach($items as $item){
            $id=$item['preview_asset_id'];if($id===null)continue;$asset=$this->asset($id,true);
            if(!is_array($asset)||!is_string($item['preview_asset_sha256'])
                ||!hash_equals($item['preview_asset_sha256'],$asset['sha256'])){
                throw new RuntimeException('Choose only approved public-safe preview images.');
            }
        }
    }

    /** @param list<array{title:string,summary:string,preview_asset_id:?int,preview_asset_sha256:?string}> $items */
    private function bindAssets(array $items):array
    {
        $this->lockPreviewAssets($items);
        foreach($items as &$item){
            $id=$item['preview_asset_id'];
            if($id===null){$item['preview_asset_sha256']=null;continue;}
            $asset=$this->asset($id,true);
            if(!is_array($asset))throw new RuntimeException('Choose only approved public-safe preview images.');
            $item['preview_asset_sha256']=$asset['sha256'];
        }unset($item);return $items;
    }

    private function lockPreviewAssets(array $items): void
    {
        $ids = array_values(array_filter(array_column($items, 'preview_asset_id'), 'is_int'));
        DesignImageReferenceLocks::require($this->pdo, $ids, true);
    }

    /** @return null|array{id:int,filename:string,mime:string,byte_size:int} */
    private function asset(int $id,bool $public):?array
    {
        $row=$this->assetMetadata($id,$public);
        return is_array($row)?$this->safeAssetRow($row):null;
    }

    /** Byte-free lookup used by public HTML and the selected asset route. */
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

    /** @param array<string,mixed> $row @return null|array{id:int,filename:string,mime:string,byte_size:int} */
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
            FROM ac_public_teasers WHERE section_key=?'.($lock?' FOR UPDATE':''));$q->execute([$section]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new RuntimeException('Public teaser record is unavailable.');
        self::assertPublicationTuple($row);return $row;
    }

    /** @return array{drafts:list<?int>,publications:list<?int>} */
    public static function retainedPreviewIds(array $row): array
    {
        self::assertPublicationTuple($row);
        if (!is_string($row['draft_json'] ?? null)) {
            throw new RuntimeException('Public teaser draft is unavailable.');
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
            throw new RuntimeException('Published public teaser snapshot is invalid.');
        }
    }

    /** @param list<array{title:string,summary:string,preview_asset_id:?int}> $items */
    private static function encode(array $items):string
    {
        return json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }

    /** @return list<array{title:string,summary:string,preview_asset_id:?int}> */
    private static function decodeNullable(mixed $json):array
    {
        if($json===null)return [];
        if(!is_string($json))throw new RuntimeException('Published public teaser snapshot is invalid.');
        return self::decode($json,'published');
    }

    /** @return list<array{title:string,summary:string,preview_asset_id:?int}> */
    private static function decode(string $json,string $context):array
    {
        try{$value=json_decode($json,true,16,JSON_THROW_ON_ERROR);}catch(Throwable){
            throw new RuntimeException($context==='published'?'Published public teaser snapshot is invalid.':'Public teaser draft is invalid.');
        }
        try{return self::canonicalItems($value,$context!=='published');}catch(RuntimeException){
            throw new RuntimeException($context==='published'?'Published public teaser snapshot is invalid.':'Public teaser draft is invalid.');
        }
    }

    /** @param mixed $items @return list<array{title:string,summary:string,preview_asset_id:?int}> */
    private static function canonicalItems(mixed $items,bool $allowEmpty):array
    {
        if(!is_array($items)||!array_is_list($items)||count($items)>self::MAX_ITEMS||(!$allowEmpty&&$items===[])){
            throw new RuntimeException('Choose 1–8 public teasers.');
        }
        $canonical=[];
        foreach($items as $item){
            if(!is_array($item)||array_is_list($item))throw new RuntimeException('Invalid public teaser fields.');
            $keys=array_keys($item);sort($keys,SORT_STRING);
            if($keys!==['preview_asset_id','preview_asset_sha256','summary','title'])throw new RuntimeException('Invalid public teaser fields.');
            $title=self::safeText($item['title']??null,2,120);
            $summary=self::safeText($item['summary']??null,10,280);
            $asset=$item['preview_asset_id']??null;
            if($asset!==null&&(!is_int($asset)||$asset<1))throw new RuntimeException('Invalid public teaser fields.');
            $digest=$item['preview_asset_sha256']??null;
            if($digest!==null&&(!is_string($digest)||preg_match('/^[a-f0-9]{64}$/D',$digest)!==1)){
                throw new RuntimeException('Invalid public teaser fields.');
            }
            if($asset===null&&$digest!==null)throw new RuntimeException('Invalid public teaser fields.');
            $canonical[]=['title'=>$title,'summary'=>$summary,'preview_asset_id'=>$asset,'preview_asset_sha256'=>$digest];
        }
        return $canonical;
    }

    private static function safeText(mixed $value,int $min,int $max):string
    {
        if(!is_string($value)||trim($value)!==$value||strlen($value)<$min||strlen($value)>$max
            ||preg_match('//u',$value)!==1||preg_match('/[\x00-\x1f\x7f]/',$value)===1
            ||preg_match('/[0-9$€£¥]/u',$value)===1
            ||preg_match('/\b(?:usd|eur|gbp|cad|aud|price|cost|buy|purchase|checkout|subscribe|subscription|member\s*only|members\s*only|vip|locked|unlock|access|benefit|entitlement)\b/iu',$value)===1){
            throw new RuntimeException('Use bounded public teaser copy without prices, counts, checkout or access claims.');
        }
        return $value;
    }

    /** @param list<array{title:string,summary:string,preview_asset_id:?int,preview_asset_sha256:?string}> $items */
    private static function requireVocabulary(array $items):void
    {
        foreach($items as $item){
            if(!in_array($item['title'],self::TITLE_OPTIONS,true)
                ||!in_array($item['summary'],self::SUMMARY_OPTIONS,true)){
                throw new RuntimeException('Choose public teaser copy from the fixed safe vocabulary.');
            }
        }
    }

    private static function section(string $section):string
    {
        if(!in_array($section,self::SECTIONS,true))throw new RuntimeException('Choose a supported public teaser section.');
        return $section;
    }

    private function requireManager(int $actorId):void
    {
        if($actorId<1)throw new RuntimeException('Public teaser management permission required.');
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1");$q->execute([$actorId]);
        if(!in_array($q->fetchColumn(),['owner','admin'],true))throw new RuntimeException('Public teaser management permission required.');
    }
}
