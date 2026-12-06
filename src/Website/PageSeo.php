<?php

declare(strict_types=1);

namespace AdultCore\Website;

use AdultCore\Licensing\CajunWebClient;
use PDO;
use RuntimeException;
use Throwable;

/** Private SEO drafts and immutable, deliberately public per-page snapshots. */
final class PageSeo
{
    public const PUBLISH_CONFIRMATION='PUBLISH PAGE SEO';
    public const UNPUBLISH_CONFIRMATION='REMOVE PAGE SEO';

    public function __construct(private readonly PDO $pdo) {}

    /** @return array{page:array{id:int,slug:string,title:string,status:string},revision:int,draft:array<string,mixed>,published_revision:?int,published:?array<string,mixed>} */
    public function state(int $actorId,int $pageId):array
    {
        $this->requireManager($actorId);$page=$this->page($pageId,false);$row=$this->row($pageId,false);
        return ['page'=>$page,'revision'=>$row===null?0:(int)$row['revision'],
            'draft'=>$row===null?self::defaults():self::decode((string)$row['draft_json'],'draft'),
            'published_revision'=>$row===null||$row['published_revision']===null?null:(int)$row['published_revision'],
            'published'=>$row===null?null:self::decodePublished($row)];
    }

    /** @param array<string,mixed> $input */
    public function saveDraft(int $actorId,int $pageId,int $expectedRevision,array $input):int
    {
        $this->requireManager($actorId);$draft=self::normalize($input);
        $json=self::encode($draft);$this->pdo->beginTransaction();
        try{
            $this->page($pageId,true);$row=$this->row($pageId,true);
            if($row===null){
                if($expectedRevision!==0)throw new RuntimeException('Page SEO draft changed; reload before saving.');
                $q=$this->pdo->prepare('INSERT INTO ac_page_seo(page_id,revision,draft_json,published_revision,published_json,updated_at,published_at) VALUES (?,1,?,NULL,NULL,UTC_TIMESTAMP(),NULL)');
                $q->execute([$pageId,$json]);$next=1;
            }else{
                if((int)$row['revision']!==$expectedRevision)throw new RuntimeException('Page SEO draft changed; reload before saving.');
                $next=$expectedRevision+1;$q=$this->pdo->prepare('UPDATE ac_page_seo SET revision=?,draft_json=?,updated_at=UTC_TIMESTAMP() WHERE page_id=? AND revision=?');
                $q->execute([$next,$json,$pageId,$expectedRevision]);
                if($q->rowCount()!==1)throw new RuntimeException('Page SEO draft changed; reload before saving.');
            }
            $this->pdo->commit();return $next;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function publish(int $actorId,int $pageId,int $expectedRevision,string $confirmation):void
    {
        $this->requireManager($actorId);
        if(!hash_equals(self::PUBLISH_CONFIRMATION,$confirmation))throw new RuntimeException('Type the page SEO publication confirmation exactly.');
        $this->pdo->beginTransaction();
        try{
            $this->page($pageId,true);$row=$this->row($pageId,true);
            if($row===null||(int)$row['revision']!==$expectedRevision)throw new RuntimeException('Page SEO draft changed; reload before publishing.');
            $snapshot=self::decode((string)$row['draft_json'],'draft');$json=self::encode($snapshot);$next=$expectedRevision+1;
            $q=$this->pdo->prepare('UPDATE ac_page_seo SET revision=?,published_revision=?,published_json=?,published_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE page_id=? AND revision=?');
            $q->execute([$next,$next,$json,$pageId,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Page SEO draft changed; reload before publishing.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function unpublish(int $actorId,int $pageId,int $expectedPublishedRevision,string $confirmation):void
    {
        $this->requireManager($actorId);
        if(!hash_equals(self::UNPUBLISH_CONFIRMATION,$confirmation))throw new RuntimeException('Type the page SEO removal confirmation exactly.');
        $this->pdo->beginTransaction();
        try{
            $this->page($pageId,true);$row=$this->row($pageId,true);$revision=$row===null?0:(int)$row['revision'];
            $q=$this->pdo->prepare('UPDATE ac_page_seo SET revision=?,published_revision=NULL,published_json=NULL,published_at=NULL,updated_at=UTC_TIMESTAMP() WHERE page_id=? AND revision=? AND published_revision=? AND published_json IS NOT NULL');
            $q->execute([$revision+1,$pageId,$revision,$expectedPublishedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Published page SEO snapshot changed; reload before removing it.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** @return null|array{meta_title:string,meta_description:string,social_title:string,social_description:string,indexable:bool} */
    public function publishedForPage(int $pageId):?array
    {
        $row=$this->row($pageId,false);return $row===null?null:self::decodePublished($row);
    }

    /** @return list<array{id:int,slug:string,title:string,status:string}> */
    public function pages():array
    {
        $rows=$this->pdo->query('SELECT id,slug,title,status FROM ac_pages ORDER BY CASE WHEN slug=\'home\' THEN 0 ELSE 1 END,title,id LIMIT 5000')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn(array $row):array=>['id'=>(int)$row['id'],'slug'=>(string)$row['slug'],
            'title'=>(string)$row['title'],'status'=>(string)$row['status']],$rows);
    }

    /** @return list<array{slug:string,title:string}> */
    public function discoverablePages():array
    {
        $rows=$this->pdo->query("SELECT p.id,p.slug,p.title,s.revision,s.published_json,s.published_revision,s.published_at
            FROM ac_pages p LEFT JOIN ac_page_seo s ON s.page_id=p.id
            WHERE p.status='published' ORDER BY CASE WHEN p.slug='home' THEN 0 ELSE 1 END,p.slug,p.id LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
        $result=[];foreach($rows as $row){
            try{$snapshot=$this->decodePublished($row);}catch(RuntimeException){continue;}
            if($snapshot!==null&&$snapshot['indexable']!==true)continue;
            $slug=(string)$row['slug'];if($slug!=='home'&&preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)!==1)continue;
            $result[]=['slug'=>$slug,'title'=>(string)$row['title']];
        }
        return $result;
    }

    /** @param null|array<string,mixed> $snapshot @return array<string,string> */
    public static function presentation(string $domain,string $slug,string $pageTitle,?array $snapshot,bool $failClosed=false):array
    {
        $origin='https://'.CajunWebClient::domain($domain);$path=$slug==='home'?'/':'/p/'.$slug;
        if($slug!=='home'&&preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)!==1)throw new RuntimeException('Invalid public page slug.');
        $canonical=$origin.$path;$valid=$snapshot===null?self::defaults():self::normalize($snapshot);
        $indexable=$failClosed?false:$valid['indexable'];$metaTitle=$valid['meta_title']!==''?$valid['meta_title']:$pageTitle;
        $socialTitle=$valid['social_title']!==''?$valid['social_title']:$metaTitle;
        $socialDescription=$valid['social_description']!==''?$valid['social_description']:$valid['meta_description'];
        return ['title'=>$metaTitle,'description'=>$valid['meta_description'],
            'robots'=>$indexable?'index,follow':'noindex,nofollow','canonical'=>$canonical,
            'og_title'=>$socialTitle,'og_description'=>$socialDescription,'og_url'=>$canonical];
    }

    /** @param array<string,mixed> $input @return array{meta_title:string,meta_description:string,social_title:string,social_description:string,indexable:bool} */
    public static function normalize(array $input):array
    {
        $keys=array_keys($input);sort($keys,SORT_STRING);
        if($keys!==['indexable','meta_description','meta_title','social_description','social_title'])throw new RuntimeException('Invalid page SEO fields.');
        return [
            'meta_title'=>self::text($input['meta_title'],0,70,'SEO title'),
            'meta_description'=>self::text($input['meta_description'],0,300,'meta description',10),
            'social_title'=>self::text($input['social_title'],0,120,'social title'),
            'social_description'=>self::text($input['social_description'],0,300,'social description',10),
            'indexable'=>self::boolean($input['indexable']),
        ];
    }

    /** @return array{meta_title:string,meta_description:string,social_title:string,social_description:string,indexable:bool} */
    public static function defaults():array{return ['meta_title'=>'','meta_description'=>'','social_title'=>'','social_description'=>'','indexable'=>true];}

    /** @param array<string,mixed> $row */
    private static function decodePublished(array $row):?array
    {
        $revision=$row['revision']??null;$publishedRevision=$row['published_revision']??null;
        $json=$row['published_json']??null;$at=$row['published_at']??null;
        if($publishedRevision===null&&$json===null&&$at===null)return null;
        if(!is_scalar($revision)||preg_match('/^[1-9][0-9]*$/D',(string)$revision)!==1
            ||!is_scalar($publishedRevision)||preg_match('/^[1-9][0-9]*$/D',(string)$publishedRevision)!==1
            ||(int)$publishedRevision>(int)$revision||!is_string($json)||$json===''||!is_string($at)||$at===''){
            throw new RuntimeException('Published page SEO snapshot is invalid.');
        }
        return self::decode($json,'published');
    }

    /** @return array<string,mixed> */
    private static function decode(string $json,string $kind):array
    {
        try{$value=json_decode($json,true,8,JSON_THROW_ON_ERROR);}catch(Throwable){throw new RuntimeException(ucfirst($kind).' page SEO snapshot is invalid.');}
        if(!is_array($value)||array_is_list($value))throw new RuntimeException(ucfirst($kind).' page SEO snapshot is invalid.');
        try{return self::normalize($value);}catch(RuntimeException){throw new RuntimeException(ucfirst($kind).' page SEO snapshot is invalid.');}
    }

    /** @param array<string,mixed> $value */
    private static function encode(array $value):string{return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}

    private static function text(mixed $value,int $min,int $max,string $label,int $nonEmptyMin=2):string
    {
        if(!is_string($value)||trim($value)!==$value||strlen($value)>$max||preg_match('//u',$value)!==1
            ||preg_match('/[\x00-\x1f\x7f<>]/',$value)===1||($value!==''&&strlen($value)<max($min,$nonEmptyMin))){
            throw new RuntimeException('Use a plain bounded '.$label.' without markup or control characters.');
        }
        return $value;
    }

    private static function boolean(mixed $value):bool
    {
        if(is_bool($value))return $value;
        if($value==='1')return true;if($value==='0')return false;
        throw new RuntimeException('Invalid page SEO fields.');
    }

    /** @return array{id:int,slug:string,title:string,status:string} */
    private function page(int $pageId,bool $lock):array
    {
        if($pageId<1)throw new RuntimeException('Choose an existing public page.');
        $q=$this->pdo->prepare('SELECT id,slug,title,status FROM ac_pages WHERE id=? LIMIT 1'.($lock?' FOR UPDATE':''));$q->execute([$pageId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($row))throw new RuntimeException('Choose an existing public page.');
        return ['id'=>(int)$row['id'],'slug'=>(string)$row['slug'],'title'=>(string)$row['title'],'status'=>(string)$row['status']];
    }

    /** @return null|array<string,mixed> */
    private function row(int $pageId,bool $lock):?array
    {
        $q=$this->pdo->prepare('SELECT revision,draft_json,published_revision,published_json,published_at FROM ac_page_seo WHERE page_id=?'.($lock?' FOR UPDATE':''));$q->execute([$pageId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;
    }

    private function requireManager(int $actorId):void
    {
        if($actorId<1)throw new RuntimeException('Page SEO management permission required.');
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1");$q->execute([$actorId]);
        if(!in_array($q->fetchColumn(),['owner','admin'],true))throw new RuntimeException('Page SEO management permission required.');
    }
}
