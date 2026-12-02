<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Auth\RolePolicy;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Retains complete ordered presentation revisions for creator-owned galleries.
 * A revision is presentation metadata only: it cannot approve media or content.
 */
final class CreatorGalleryPresentation
{
    public function __construct(private readonly PDO $pdo){}

    /**
     * @param list<array{media_id:int,position:int,description:string}> $items
     */
    public function save(int $contentId,int $actorId,array $items,int $coverMediaId,string $note):int
    {
        if($contentId<1||$actorId<1||$coverMediaId<1)
            throw new RuntimeException('Invalid creator gallery presentation.');
        $note=self::text($note,10,500,'Explain the gallery presentation change in 10–500 bytes.');
        if($items===[]||count($items)>40)
            throw new RuntimeException('A creator gallery presentation requires 1–40 media items.');
        $normalized=[];$positions=[];$coverFound=false;
        foreach($items as $item){
            if(!is_array($item)||!is_int($item['media_id']??null)||!is_int($item['position']??null)
                ||!is_string($item['description']??null))
                throw new RuntimeException('Invalid creator gallery presentation item.');
            $mediaId=$item['media_id'];$position=$item['position'];
            if($mediaId<1||$position<1||$position>count($items)
                ||isset($normalized[$mediaId])||isset($positions[$position]))
                throw new RuntimeException('Gallery positions must be unique and contiguous.');
            $description=self::text($item['description'],3,240,
                'Every gallery item requires a 3–240 byte accessible description.');
            $normalized[$mediaId]=['media_id'=>$mediaId,'position'=>$position,'description'=>$description];
            $positions[$position]=true;
            if($mediaId===$coverMediaId)$coverFound=true;
        }
        if(!$coverFound||count($positions)!==count($items))
            throw new RuntimeException('Choose exactly one cover from the complete gallery.');
        ksort($positions);
        if(array_keys($positions)!==range(1,count($items)))
            throw new RuntimeException('Gallery positions must be unique and contiguous.');
        uasort($normalized,static fn(array $a,array $b):int=>$a['position']<=>$b['position']);

        $this->pdo->beginTransaction();
        try{
            $this->requireOwner($actorId);
            $q=$this->pdo->prepare('SELECT creator_draft_id FROM ac_creator_content WHERE content_id=?');
            $q->execute([$contentId]);$draftId=(int)$q->fetchColumn();
            if($draftId<1)throw new RuntimeException('Creator content not found.');
            // Match publication's plan -> takedown -> content -> media order.
            $q=$this->pdo->prepare('SELECT status FROM ac_creator_drafts WHERE id=? FOR UPDATE');
            $q->execute([$draftId]);$planStatus=$q->fetchColumn();
            if($planStatus===false)throw new RuntimeException('Creator content ownership is unavailable.');
            if($planStatus!=='submitted')
                throw new RuntimeException('Creator content must be submitted before gallery presentation.');
            $q=$this->pdo->prepare("SELECT t.id FROM ac_creator_takedown_cases t
                LEFT JOIN ac_creator_takedown_appeals a ON a.case_id=t.id
                WHERE t.creator_draft_id=? AND (t.status='open'
                    OR (t.status='retained' AND (a.status IS NULL OR a.status<>'review_granted')))
                LIMIT 1 FOR UPDATE");
            $q->execute([$draftId]);
            if($q->fetchColumn()!==false)throw new RuntimeException('An active or retained creator takedown blocks gallery presentation.');
            $q=$this->pdo->prepare('SELECT status,visibility,review_status FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);$content=$q->fetch(PDO::FETCH_ASSOC);
            $editable=is_array($content)&&$content['review_status']==='pending'
                &&(($content['status']==='draft'&&$content['visibility']==='private')
                    ||($content['status']==='quarantined'&&in_array($content['visibility'],['members','paid'],true)));
            if(!$editable)throw new RuntimeException('Only a private draft or quarantined publication can change gallery presentation.');
            $q=$this->pdo->prepare('SELECT id FROM ac_media WHERE content_id=? ORDER BY id ASC FOR UPDATE');
            $q->execute([$contentId]);
            $actual=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
            $submitted=array_keys($normalized);sort($submitted);
            if($actual===[]||$actual!==$submitted)
                throw new RuntimeException('Gallery presentation must include every retained media record exactly once.');
            $q=$this->pdo->prepare('SELECT revision_number FROM ac_creator_gallery_revisions
                WHERE content_id=? ORDER BY revision_number DESC LIMIT 1 FOR UPDATE');
            $q->execute([$contentId]);$previous=$q->fetchColumn();
            $revision=$previous===false?1:((int)$previous+1);
            $q=$this->pdo->prepare('INSERT INTO ac_creator_gallery_revisions
                (content_id,revision_number,actor_id,note,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
            $q->execute([$contentId,$revision,$actorId,$note]);
            $revisionId=(int)$this->pdo->lastInsertId();
            $insert=$this->pdo->prepare('INSERT INTO ac_creator_gallery_items
                (revision_id,media_id,display_position,cover_token,description) VALUES (?,?,?,?,?)');
            foreach($normalized as $item){
                $insert->execute([$revisionId,$item['media_id'],$item['position'],
                    $item['media_id']===$coverMediaId?1:null,$item['description']]);
            }
            $this->audit($contentId,$actorId,'creator_gallery_layout_saved',
                'Owner/admin retained complete gallery presentation revision '.$revision.'.');
            $this->pdo->commit();
            return $revision;
        }catch(Throwable $error){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * The caller must already hold content/media locks. Returns ordered safe
     * presentation data, or throws if the latest revision is incomplete/stale.
     * @param list<int> $mediaIds
     * @return list<array{media_id:int,position:int,description:string,is_cover:bool}>
     */
    public function requireCurrent(int $contentId,array $mediaIds):array
    {
        try{
            $q=$this->pdo->prepare('SELECT creator_draft_id FROM ac_creator_content WHERE content_id=? LIMIT 1');
            $q->execute([$contentId]);
        }catch(PDOException $error){
            // Isolated legacy/non-creator installations can predate m23. Only
            // a genuinely absent ownership table means there can be no mapped
            // creator gallery; every other SQL failure remains fail-closed.
            if((string)$error->getCode()==='42S02')return [];
            throw $error;
        }
        if($q->fetchColumn()===false)return [];
        $q=$this->pdo->prepare('SELECT id FROM ac_creator_gallery_revisions
            WHERE content_id=? ORDER BY revision_number DESC LIMIT 1');
        $q->execute([$contentId]);$revisionId=(int)$q->fetchColumn();
        if($revisionId<1)throw new RuntimeException('Creator gallery presentation is incomplete or stale.');
        $q=$this->pdo->prepare('SELECT media_id,display_position,description,cover_token
            FROM ac_creator_gallery_items WHERE revision_id=? ORDER BY display_position ASC');
        $q->execute([$revisionId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $expected=array_values(array_unique(array_map('intval',$mediaIds)));sort($expected);
        $actual=[];$result=[];$coverCount=0;$position=0;
        foreach($rows as $row){
            $mediaId=(int)($row['media_id']??0);$itemPosition=(int)($row['display_position']??0);
            $description=$row['description']??null;$isCover=(int)($row['cover_token']??0)===1;
            if($mediaId<1||$itemPosition!==++$position||!is_string($description)
                ||self::text($description,3,240,
                    'Creator gallery presentation is incomplete or stale.')!==$description)
                throw new RuntimeException('Creator gallery presentation is incomplete or stale.');
            $actual[]=$mediaId;if($isCover)++$coverCount;
            $result[]=['media_id'=>$mediaId,'position'=>$itemPosition,
                'description'=>$description,'is_cover'=>$isCover];
        }
        $sorted=$actual;sort($sorted);
        if($expected===[]||$sorted!==$expected||count($actual)!==count($expected)||$coverCount!==1)
            throw new RuntimeException('Creator gallery presentation is incomplete or stale.');
        return $result;
    }

    /** @return list<array<string,mixed>> */
    public function reviewPage():array
    {
        $rows=$this->pdo->query("SELECT c.id AS content_id,c.title,c.status,c.visibility,c.review_status,
                (SELECT MAX(r.revision_number) FROM ac_creator_gallery_revisions r WHERE r.content_id=c.id) AS revision_number
            FROM ac_creator_content x JOIN ac_creator_drafts d ON d.id=x.creator_draft_id
            JOIN ac_content c ON c.id=x.content_id
            WHERE d.status='submitted' AND c.review_status='pending' AND ((c.status='draft' AND c.visibility='private')
                OR (c.status='quarantined' AND c.visibility IN ('members','paid')))
            ORDER BY c.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        $media=$this->pdo->prepare('SELECT id,mime_type,review_status FROM ac_media WHERE content_id=? ORDER BY id ASC LIMIT 41');
        $latest=$this->pdo->prepare('SELECT i.media_id,i.display_position,i.description,i.cover_token
            FROM ac_creator_gallery_revisions r JOIN ac_creator_gallery_items i ON i.revision_id=r.id
            WHERE r.content_id=? AND r.revision_number=(SELECT MAX(rr.revision_number)
                FROM ac_creator_gallery_revisions rr WHERE rr.content_id=r.content_id)
            ORDER BY i.display_position ASC LIMIT 41');
        foreach($rows as &$row){
            $media->execute([(int)$row['content_id']]);$row['media']=$media->fetchAll(PDO::FETCH_ASSOC);
            $latest->execute([(int)$row['content_id']]);$row['latest_items']=$latest->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($row);
        return $rows;
    }

    private function requireOwner(int $actorId):void
    {
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' FOR UPDATE");
        $q->execute([$actorId]);
        if(!RolePolicy::allows((string)$q->fetchColumn(),'content.publish'))
            throw new RuntimeException('Owner or administrator gallery presentation permission required.');
    }

    private function audit(int $contentId,int $actorId,string $action,string $note):void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions
            (content_id,report_id,actor_id,action,note,created_at) VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$actorId,$action,$note]);
    }

    private static function text(string $value,int $min,int $max,string $error):string
    {
        $value=trim($value);$bytes=strlen($value);
        if($bytes<$min||$bytes>$max||preg_match('/[\x00-\x1F\x7F]/',$value)===1
            ||preg_match('//u',$value)!==1)throw new RuntimeException($error);
        return $value;
    }
}
