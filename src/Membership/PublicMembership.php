<?php

declare(strict_types=1);

namespace AdultCore\Membership;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Explicit manager-published public tier-name snapshots.
 *
 * Entitlement state is only a fail-closed eligibility recheck. It never
 * publishes prices, benefits, member/content counts or private metadata.
 */
final class PublicMembership
{
    public const MAX_TIERS=12;
    public const PUBLISH_CONFIRMATION='PUBLISH MEMBERSHIP NAMES';
    public const UNPUBLISH_CONFIRMATION='UNPUBLISH MEMBERSHIP NAMES';

    public function __construct(private readonly PDO $pdo) {}

    /** @return array{revision:int,draft_ids:list<int>,published_revision:?int,published:list<array{id:int,name:string,active:bool,current_name:string}>,tiers:list<array{id:int,name:string,is_active:int}>} */
    public function state(int $actorId):array
    {
        $this->requireManager($actorId);
        $row=$this->row(false);
        $draft=self::decodeDraft((string)$row['draft_json']);
        $published=self::decodePublished($row['published_json']);
        $tiers=$this->tiers();$byId=[];
        foreach($tiers as $tier)$byId[$tier['id']]=$tier;
        $publishedState=[];
        foreach($published as $item){
            $current=$byId[$item['id']]??null;
            $publishedState[]=$item+[
                'active'=>is_array($current)&&(int)$current['is_active']===1,
                'current_name'=>is_array($current)?(string)$current['name']:'',
            ];
        }
        return [
            'revision'=>(int)$row['revision'],'draft_ids'=>$draft,
            'published_revision'=>$row['published_revision']===null?null:(int)$row['published_revision'],
            'published'=>$publishedState,'tiers'=>$tiers,
        ];
    }

    /** @param list<int> $tierIds */
    public function saveDraft(int $actorId,int $expectedRevision,array $tierIds):int
    {
        $this->requireManager($actorId);
        $ids=self::canonicalIds($tierIds,true);
        $this->pdo->beginTransaction();
        try{
            $row=$this->row(true);
            if((int)$row['revision']!==$expectedRevision)throw new RuntimeException('Public membership draft changed; reload before saving.');
            $this->requireActiveTiers($ids);
            $next=$expectedRevision+1;
            $q=$this->pdo->prepare('UPDATE ac_public_membership SET revision=?,draft_json=?,updated_at=UTC_TIMESTAMP() WHERE id=1 AND revision=?');
            $q->execute([$next,json_encode($ids,JSON_THROW_ON_ERROR),$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Public membership draft changed; reload before saving.');
            $this->pdo->commit();return $next;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function publish(int $actorId,int $expectedRevision,string $confirmation):void
    {
        $this->requireManager($actorId);
        if(!hash_equals(self::PUBLISH_CONFIRMATION,$confirmation)) {
            throw new RuntimeException('Type the public membership publication confirmation exactly.');
        }
        $this->pdo->beginTransaction();
        try{
            $row=$this->row(true);
            if((int)$row['revision']!==$expectedRevision)throw new RuntimeException('Public membership draft changed; reload before publishing.');
            $ids=self::decodeDraft((string)$row['draft_json']);
            if($ids===[])throw new RuntimeException('Save at least one active tier name before publishing.');
            $tiers=$this->requireActiveTiers($ids);$snapshot=[];
            foreach($ids as $id)$snapshot[]=['id'=>$id,'name'=>$tiers[$id]];
            $json=json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $next=$expectedRevision+1;
            $q=$this->pdo->prepare('UPDATE ac_public_membership SET revision=?,published_revision=?,published_json=?,published_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=1 AND revision=?');
            $q->execute([$next,$next,$json,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Public membership draft changed; reload before publishing.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function unpublish(int $actorId,int $expectedPublishedRevision,string $confirmation):void
    {
        $this->requireManager($actorId);
        if(!hash_equals(self::UNPUBLISH_CONFIRMATION,$confirmation)) {
            throw new RuntimeException('Type the public membership removal confirmation exactly.');
        }
        $this->pdo->beginTransaction();
        try{
            $row=$this->row(true);$revision=(int)$row['revision'];
            $q=$this->pdo->prepare('UPDATE ac_public_membership SET revision=?,published_revision=NULL,published_json=NULL,published_at=NULL,updated_at=UTC_TIMESTAMP() WHERE id=1 AND revision=? AND published_revision=? AND published_json IS NOT NULL');
            $q->execute([$revision+1,$revision,$expectedPublishedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Published membership snapshot changed; reload before removing it.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** @return list<string> */
    public function publishedNames():array
    {
        $row=$this->row(false);$published=self::decodePublished($row['published_json']);
        if($published===[])return [];
        $ids=array_column($published,'id');$placeholders=implode(',',array_fill(0,count($ids),'?'));
        $q=$this->pdo->prepare('SELECT id FROM ac_membership_tiers WHERE is_active=1 AND id IN ('.$placeholders.')');
        $q->execute($ids);$active=[];
        while(($id=$q->fetchColumn())!==false)$active[(int)$id]=true;
        $names=[];
        foreach($published as $item)if(isset($active[$item['id']]))$names[]=$item['name'];
        return $names;
    }

    /** @return array<string,mixed> */
    private function row(bool $lock):array
    {
        $q=$this->pdo->query('SELECT revision,draft_json,published_revision,published_json,published_at FROM ac_public_membership WHERE id=1'.($lock?' FOR UPDATE':''));
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new RuntimeException('Public membership record is unavailable.');
        self::assertPublicationTuple($row);
        return $row;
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
            throw new RuntimeException('Published membership snapshot is invalid.');
        }
    }

    /** @return list<array{id:int,name:string,is_active:int}> */
    private function tiers():array
    {
        $q=$this->pdo->query('SELECT id,name,is_active FROM ac_membership_tiers ORDER BY id ASC LIMIT 50');$tiers=[];
        while(($row=$q->fetch(PDO::FETCH_ASSOC))!==false)$tiers[]=[
            'id'=>(int)$row['id'],'name'=>(string)$row['name'],'is_active'=>(int)$row['is_active'],
        ];
        return $tiers;
    }

    /** @param list<int> $ids @return array<int,string> */
    private function requireActiveTiers(array $ids):array
    {
        if($ids===[])return [];
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        $q=$this->pdo->prepare('SELECT id,name FROM ac_membership_tiers WHERE is_active=1 AND id IN ('.$placeholders.') FOR UPDATE');
        $q->execute($ids);$found=[];
        while(($row=$q->fetch(PDO::FETCH_ASSOC))!==false){
            $name=TierCatalog::validateName((string)$row['name']);$found[(int)$row['id']]=$name;
        }
        if(count($found)!==count($ids))throw new RuntimeException('Choose only currently active tier names for public membership.');
        return $found;
    }

    /** @param list<int> $ids @return list<int> */
    private static function canonicalIds(array $ids,bool $allowEmpty):array
    {
        if(count($ids)>self::MAX_TIERS||(!$allowEmpty&&$ids===[]))throw new RuntimeException('Choose 1–12 active tier names.');
        $seen=[];$canonical=[];
        foreach($ids as $id){
            if(!is_int($id)||$id<1||isset($seen[$id]))throw new RuntimeException('Invalid public membership tier order.');
            $seen[$id]=true;$canonical[]=$id;
        }
        return $canonical;
    }

    /** @return list<int> */
    private static function decodeDraft(string $json):array
    {
        try{$value=json_decode($json,true,8,JSON_THROW_ON_ERROR);}catch(Throwable){throw new RuntimeException('Public membership draft is invalid.');}
        if(!is_array($value)||!array_is_list($value))throw new RuntimeException('Public membership draft is invalid.');
        try{return self::canonicalIds($value,true);}catch(RuntimeException){throw new RuntimeException('Public membership draft is invalid.');}
    }

    /** @return list<array{id:int,name:string}> */
    private static function decodePublished(mixed $json):array
    {
        if($json===null)return [];
        if(!is_string($json))throw new RuntimeException('Published membership snapshot is invalid.');
        try{$value=json_decode($json,true,8,JSON_THROW_ON_ERROR);}catch(Throwable){throw new RuntimeException('Published membership snapshot is invalid.');}
        if(!is_array($value)||!array_is_list($value)||count($value)<1||count($value)>self::MAX_TIERS) {
            throw new RuntimeException('Published membership snapshot is invalid.');
        }
        $ids=[];$items=[];
        foreach($value as $item){
            if(!is_array($item)||array_is_list($item)){throw new RuntimeException('Published membership snapshot is invalid.');}
            $keys=array_keys($item);sort($keys,SORT_STRING);
            if($keys!==['id','name']||!is_int($item['id']??null)||$item['id']<1||isset($ids[$item['id']])||!is_string($item['name']??null)) {
                throw new RuntimeException('Published membership snapshot is invalid.');
            }
            try{$name=TierCatalog::validateName($item['name']);}catch(RuntimeException){throw new RuntimeException('Published membership snapshot is invalid.');}
            $ids[$item['id']]=true;$items[]=['id'=>$item['id'],'name'=>$name];
        }
        return $items;
    }

    private function requireManager(int $actorId):void
    {
        if($actorId<1)throw new RuntimeException('Public membership management permission required.');
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1");$q->execute([$actorId]);
        if(!in_array($q->fetchColumn(),['owner','admin'],true))throw new RuntimeException('Public membership management permission required.');
    }
}
