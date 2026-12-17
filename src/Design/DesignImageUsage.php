<?php
declare(strict_types=1);

namespace AdultCore\Design;

use AdultCore\Theme\ThemeCustomization;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Bounded, advisory inventory of retained Design Image references.
 * No filesystem reads, mutation, public authorization or deletion decision.
 */
final class DesignImageUsage
{
    private const MAX_DOCUMENTS=4096;
    private const PAGE_DOCUMENTS=16;
    private const MAX_TOTAL_BYTES=8_388_608;

    public function __construct(private readonly PDO $pdo) {}

    /** @return array{asset_id:int,complete:bool,counts:array<string,int>} */
    public function inspect(int $id): array
    {
        // The advisory HTTP path owns a consistent snapshot across pages.
        // The retirement preflight already owns its transaction and acquires
        // the asset lock before this method's first consistent read.
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$this->pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION) {
            throw new RuntimeException('Design Image inventory requires an installed database connection.');
        }
        if ($this->pdo->inTransaction()) return $this->scan($id);
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->beginTransaction();
        try {
            return $this->scan($id);
        } finally {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        }
    }

    /** @return array{asset_id:int,complete:bool,counts:array<string,int>} */
    private function scan(int $id): array
    {
        if ($id<1||(new DesignRepository($this->pdo))->asset($id)===null) {
            throw new RuntimeException('Design image not found.');
        }
        $counts=['hero'=>0,'layout_drafts'=>0,'layout_publications'=>0,'layout_history'=>0,
            'templates'=>0,'sections'=>0,'theme_drafts'=>0,'theme_publications'=>0,'theme_history'=>0];
        $complete=true;
        $bytes=0;
        $documents=0;
        try {
            $q=$this->pdo->prepare('SELECT COUNT(*) FROM ac_design_settings WHERE hero_asset_id=?');
            $q->execute([$id]);
            $count=$q->fetchColumn();
            if ($count===false) {$complete=false;} else {$counts['hero']=(int)$count;}
            $q->closeCursor();
        } catch (Throwable) {
            // A missing legacy reference authority is also an incomplete inventory.
            $complete=false;
        }
        // Fixed internal identifiers; never interpolate a requested column or table.
        // Retired themes and unpublished pages still retain meaningful references.
        $sources=[
            ['layout_drafts','ac_visual_layout_drafts','layout_json','id',false],
            ['layout_drafts','ac_page_visual_layouts','layout_json','page_id',false],
            ['layout_drafts','ac_global_visual_layouts','layout_json','region',false],
            ['layout_publications','ac_visual_layout_drafts','published_json','id',false],
            ['layout_publications','ac_page_visual_layouts','published_json','page_id',false],
            ['layout_publications','ac_global_visual_layouts','published_json','region',false],
            ['layout_history','ac_visual_layout_history','layout_json','page_scope,revision DESC',false],
            ['layout_history','ac_global_visual_history','layout_json','region,revision DESC',false],
            ['templates','ac_visual_page_templates','layout_json','id',false],
            ['sections','ac_visual_sections','layout_json','id',false],
            ['theme_drafts','ac_theme_customizations','draft_json','theme_id',true],
            ['theme_publications','ac_theme_customizations','published_json','theme_id',true],
            ['theme_history','ac_theme_customization_history','customization_json','theme_id,revision DESC',true],
        ];
        foreach ($sources as [$category,$table,$column,$order,$theme]) {
            try {
                // The order is a unique primary key (including revision for
                // history). A consistent snapshot makes bounded offset pages
                // deterministic. Buffer at most 16 * 128 KiB per query.
                $offset=0;
                while (true) {
                    // One sentinel beyond the remaining budget distinguishes an
                    // exactly-full inventory from a truncated one.
                    $limit=min(self::PAGE_DOCUMENTS,self::MAX_DOCUMENTS-$documents+1);
                    $q=$this->pdo->query('SELECT CASE WHEN OCTET_LENGTH('.$column.')<=131072 THEN '.$column.' ELSE NULL END AS document'
                        .($theme?',theme_id':'').' FROM '.$table.' WHERE '.$column.' IS NOT NULL ORDER BY '.$order
                        .' LIMIT '.$limit.' OFFSET '.$offset);
                    $returned=0;
                    try {
                        while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
                            ++$returned;
                            if (++$documents>self::MAX_DOCUMENTS) {$complete=false;break 3;}
                            $json=$row['document'];
                            if (!is_string($json)) {$complete=false;continue;}
                            $bytes+=strlen($json);
                            if ($bytes>self::MAX_TOTAL_BYTES) {$complete=false;break 3;}
                            try {
                                $ids=$theme?self::retainedThemeIds($json,(string)$row['theme_id'])
                                    :VisualLayoutPublication::imageIds(VisualLayout::decode($json));
                                if (in_array($id,$ids,true)) $counts[$category]++;
                            } catch (Throwable) {$complete=false;}
                        }
                    } finally {$q->closeCursor();}
                    if ($returned<$limit) break;
                    $offset+=$returned;
                }
            } catch (Throwable) {
                // Missing migrations, unreadable data and scan limits must never
                // be represented as a complete negative result.
                $complete=false;
            }
        }
        return ['asset_id'=>$id,'complete'=>$complete,'counts'=>$counts];
    }

    /**
     * Inventory retained local references even when the signed package is no
     * longer installed. Not a blueprint validator or render authorization.
     * @return list<int>
     */
    public static function retainedThemeIds(string $json,string $themeId): array
    {
        if ($json===''||strlen($json)>ThemeCustomization::MAX_BYTES) throw new RuntimeException('Invalid theme inventory.');
        $doc=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($doc)||($doc['schema']??null)!==ThemeCustomization::SCHEMA
            ||($doc['theme_id']??null)!==$themeId||!is_array($doc['slots']??null)) {
            throw new RuntimeException('Invalid theme inventory.');
        }
        $keys=array_keys($doc);sort($keys,SORT_STRING);
        if ($keys!==['schema','slots','theme_id']) throw new RuntimeException('Invalid theme inventory fields.');
        foreach ($doc['slots'] as $role=>$assignments) {
            if (!is_string($role)||!is_array($assignments)||!array_is_list($assignments)||count($assignments)>8) {
                throw new RuntimeException('Invalid theme inventory.');
            }
            foreach ($assignments as $assignment) {
                $source=is_array($assignment)?($assignment['source']??null):null;
                if (!is_array($source)||!in_array($source['kind']??null,['design','package','none'],true)) {
                    throw new RuntimeException('Invalid theme image reference.');
                }
                // The source discriminator and exact keys must agree even for
                // retired packages. A contradictory asset_id is not an unused image.
                $keys=array_keys($source);sort($keys,SORT_STRING);
                $valid=match ($source['kind']) {
                    'design'=>$keys===['asset_id','kind']&&is_int($source['asset_id']??null)&&$source['asset_id']>0,
                    'package'=>$keys===['asset','kind']&&is_string($source['asset']??null)&&$source['asset']!=='',
                    'none'=>$keys===['kind'],
                };
                if (!$valid) throw new RuntimeException('Invalid theme image reference fields.');
            }
        }
        return ThemeCustomization::designAssetIds($doc);
    }
}
