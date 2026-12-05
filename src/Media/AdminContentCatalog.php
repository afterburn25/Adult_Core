<?php

declare(strict_types=1);

namespace AdultCore\Media;

use AdultCore\Creator\CreatorGalleryPresentationSchema;
use AdultCore\Creator\CreatorVideoRegistrationSchema;
use AdultCore\Moderation\MediaScanSchema;
use AdultCore\Moderation\ModerationSchema;
use PDO;
use RuntimeException;

/**
 * Bounded, read-only administrator projection over existing content authority.
 * It never returns storage keys, provider references, evidence documents or bytes.
 */
final class AdminContentCatalog
{
    private const PAGE_SIZE=24;
    private const STATUSES=['all','draft','published','quarantined','rejected'];
    private const REVIEWS=['all','pending','approved','rejected'];
    private const MEDIA=['all','image','video','empty'];
    private const SOURCES=['all','site','creator'];

    public function __construct(private readonly PDO $pdo){}

    /** @return array{q:string,status:string,review:string,media:string,source:string} */
    public static function filters(array $input):array
    {
        $q=$input['q']??'';
        if(!is_string($q))throw new RuntimeException('Invalid content library filters.');
        $q=trim($q);
        if(strlen($q)>80||preg_match('//u',$q)!==1
            ||preg_match('/[\x00-\x1F\x7F]/',$q)===1)
            throw new RuntimeException('Search must be valid text no longer than 80 bytes.');
        return [
            'q'=>$q,
            'status'=>self::enum($input['status']??'all',self::STATUSES),
            'review'=>self::enum($input['review']??'all',self::REVIEWS),
            'media'=>self::enum($input['media']??'all',self::MEDIA),
            'source'=>self::enum($input['source']??'all',self::SOURCES),
        ];
    }

    public static function cursor(mixed $value):?int
    {
        if($value===null||$value==='')return null;
        if(!is_string($value)||preg_match('/^[1-9][0-9]{0,17}$/D',$value)!==1)
            throw new RuntimeException('Invalid content library cursor.');
        $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!is_int($id))throw new RuntimeException('Invalid content library cursor.');
        return $id;
    }

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(DISTINCT version) FROM ac_schema_migrations WHERE version IN (?,?,?,?,?)');
        $q->execute([
            ModerationSchema::VERSION,MediaScanSchema::VERSION,
            CreatorGalleryPresentationSchema::VERSION,CreatorVideoRegistrationSchema::VERSION,
            ContentScheduleSchema::VERSION,
        ]);
        return (int)$q->fetchColumn()===5;
    }

    /**
     * @param array{q:string,status:string,review:string,media:string,source:string} $filters
     * @return array{items:list<array<string,mixed>>,next:?int}
     */
    public function page(array $filters,?int $before=null):array
    {
        $conditions=[];$params=[];
        if($filters['q']!==''){
            $conditions[]="c.title LIKE ? ESCAPE '='";
            $params[]='%'.strtr($filters['q'],['='=>'==','%'=>'=%','_'=>'=_']).'%';
        }
        if($filters['status']!=='all'){$conditions[]='c.status=?';$params[]=$filters['status'];}
        if($filters['review']!=='all'){$conditions[]='c.review_status=?';$params[]=$filters['review'];}
        if($filters['source']==='creator')$conditions[]='EXISTS (SELECT 1 FROM ac_creator_content sx WHERE sx.content_id=c.id)';
        if($filters['source']==='site')$conditions[]='NOT EXISTS (SELECT 1 FROM ac_creator_content sx WHERE sx.content_id=c.id)';
        if($filters['media']==='image')$conditions[]="EXISTS (SELECT 1 FROM ac_media mx WHERE mx.content_id=c.id AND mx.mime_type LIKE 'image/%')";
        if($filters['media']==='video')$conditions[]="EXISTS (SELECT 1 FROM ac_media mx WHERE mx.content_id=c.id AND mx.mime_type='video/mp4')";
        if($filters['media']==='empty')$conditions[]='NOT EXISTS (SELECT 1 FROM ac_media mx WHERE mx.content_id=c.id)';
        if($before!==null){$conditions[]='c.id<?';$params[]=$before;}
        $where=$conditions===[]?'':' WHERE '.implode(' AND ',$conditions);
        $limit=self::PAGE_SIZE+1;
        $sql="SELECT c.id,c.title,c.status,c.visibility,c.review_status,c.tier_id,c.created_at,
            EXISTS(SELECT 1 FROM ac_creator_content sx WHERE sx.content_id=c.id) AS creator_owned,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id) AS media_count,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND m.mime_type LIKE 'image/%') AS image_count,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND m.mime_type='video/mp4') AS video_count,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND m.review_status='pending') AS pending_media,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND m.review_status='approved') AS approved_media,
            (SELECT COUNT(*) FROM ac_media m WHERE m.content_id=c.id AND
                (SELECT sr.decision FROM ac_media_scan_receipts sr WHERE sr.media_id=m.id
                    ORDER BY sr.occurred_at DESC,sr.id DESC LIMIT 1)='clean') AS latest_clean_scans,
            (SELECT COUNT(*) FROM ac_performer_records p WHERE p.content_id=c.id) AS performer_count,
            (SELECT COUNT(*) FROM ac_performer_records p WHERE p.content_id=c.id
                AND p.review_status='approved' AND p.verified_at IS NOT NULL AND p.consent_at IS NOT NULL) AS approved_performers,
            (SELECT COUNT(*) FROM ac_content_reports r WHERE r.content_id=c.id AND r.status='open') AS open_reports,
            (SELECT COUNT(*) FROM ac_creator_takedown_cases t WHERE t.content_id=c.id
                AND t.status IN ('open','retained')) AS takedown_records,
            (SELECT MAX(gr.revision_number) FROM ac_creator_gallery_revisions gr WHERE gr.content_id=c.id) AS presentation_revision,
            (SELECT COUNT(*) FROM ac_creator_video_inputs vi WHERE vi.content_id=c.id
                AND vi.status IN ('pending','authorized')) AS active_video_inputs,
            (SELECT COUNT(*) FROM ac_creator_video_registrations vr JOIN ac_media vm ON vm.id=vr.media_id
                WHERE vm.content_id=c.id AND vr.status='registered') AS registered_videos,
            (SELECT cs.status FROM ac_content_schedules cs WHERE cs.content_id=c.id) AS schedule_status,
            (SELECT cs.revision FROM ac_content_schedules cs WHERE cs.content_id=c.id) AS schedule_revision,
            (SELECT cs.scheduled_at FROM ac_content_schedules cs WHERE cs.content_id=c.id) AS scheduled_at
            FROM ac_content c{$where} ORDER BY c.id DESC LIMIT {$limit}";
        $q=$this->pdo->prepare($sql);$q->execute($params);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>self::PAGE_SIZE;
        if($more)array_pop($rows);
        return ['items'=>$rows,'next'=>$more&&$rows!==[]?(int)$rows[count($rows)-1]['id']:null];
    }

    /** @param list<array<string,mixed>> $items @return array{shown:int,drafts:int,published:int,attention:int} */
    public static function summary(array $items):array
    {
        $summary=['shown'=>count($items),'drafts'=>0,'published'=>0,'attention'=>0];
        foreach($items as $item){
            if(($item['status']??null)==='draft')++$summary['drafts'];
            if(($item['status']??null)==='published')++$summary['published'];
            if((int)($item['open_reports']??0)>0||(int)($item['takedown_records']??0)>0
                ||($item['review_status']??null)!=='approved')++$summary['attention'];
        }
        return $summary;
    }

    /** @param list<string> $allowed */
    private static function enum(mixed $value,array $allowed):string
    {
        if(!is_string($value)||!in_array($value,$allowed,true))
            throw new RuntimeException('Invalid content library filters.');
        return $value;
    }
}
