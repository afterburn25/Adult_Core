<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

final class SiteDesignBundle
{
    public const MAX_BYTES=1048576;
    public const MAX_LAYOUTS=30;

    public function __construct(private readonly PDO $pdo) {}

    public static function validate(mixed $value): array
    {
        if (!is_array($value)||count($value)!==4||array_diff(['version','layouts','colors','text_styles'],array_keys($value))!==[]
            ||$value['version']!==1||!is_array($value['layouts'])||!array_is_list($value['layouts'])
            ||count($value['layouts'])>self::MAX_LAYOUTS) throw new RuntimeException('Invalid site design bundle.');
        $layouts=[];$seen=[];
        foreach ($value['layouts'] as $entry) {
            if (!is_array($entry)||count($entry)!==3||array_diff(['scope','name','layout'],array_keys($entry))!==[]
                ||!is_string($entry['scope'])||preg_match('#^(home|header|footer|page/[a-z0-9][a-z0-9-]{0,79})$#D',$entry['scope'])!==1
                ||isset($seen[$entry['scope']])||!is_string($entry['name'])) throw new RuntimeException('Invalid bundle layout entry.');
            $seen[$entry['scope']]=true;
            $layout=VisualLayout::validate($entry['layout']);
            if ($layout['rows']===[]||VisualLayoutPublication::imageIds($layout)!==[]) throw new RuntimeException('Bundle layouts must be nonempty and contain no local image IDs.');
            $name=VisualSectionLibrary::validateName($entry['name']);
            $layouts[]=['scope'=>$entry['scope'],'name'=>$name,'layout'=>$layout];
        }
        return ['version'=>1,'layouts'=>$layouts,'colors'=>GlobalColors::validate($value['colors']),
            'text_styles'=>GlobalTextStyles::validate($value['text_styles'])];
    }

    public static function decode(string $json): array
    {
        if (strlen($json)>self::MAX_BYTES) throw new RuntimeException('Site design bundle exceeds one megabyte.');
        try {$value=json_decode($json,true,24,JSON_THROW_ON_ERROR);}
        catch (\JsonException) {throw new RuntimeException('Invalid site design bundle JSON.');}
        $bundle=self::validate($value);
        self::encode($bundle);
        return $bundle;
    }

    public static function encode(array $bundle): string
    {
        $json=json_encode(self::validate($bundle),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($json)>self::MAX_BYTES) throw new RuntimeException('Site design bundle exceeds one megabyte.');
        foreach ($bundle['layouts'] as $entry) {
            if (strlen(json_encode($entry['layout'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))>VisualLayout::MAX_BYTES) {
                throw new RuntimeException('A bundle layout exceeds the layout size limit.');
            }
        }
        return $json;
    }

    public function exportPublished(): array
    {
        if (!VisualLayoutDrafts::installed($this->pdo)||!PageVisualLayouts::publicationInstalled($this->pdo)
            ||!GlobalVisualLayouts::installed($this->pdo)) throw new RuntimeException('Complete visual layout setup before exporting.');
        $layouts=[];
        $add=static function(string $scope,string $name,?array $snapshot) use (&$layouts): void {
            if ($snapshot===null) return;
            if (count($layouts)>=self::MAX_LAYOUTS) throw new RuntimeException('More than thirty published layouts; export individual templates instead.');
            $layout=VisualPageTemplates::portable($snapshot['layout']);
            if ($layout['rows']!==[]) $layouts[]=['scope'=>$scope,'name'=>$name,'layout'=>$layout];
        };
        if ((new \AdultCore\Website\PageRepository($this->pdo))->published('home')!==null) {
            $add('home','Homepage',(new VisualLayoutPublication($this->pdo))->snapshot());
        }
        $global=new GlobalVisualLayouts($this->pdo);
        foreach (GlobalVisualLayouts::REGIONS as $region) $add($region,ucfirst($region),$global->snapshot($region));
        $q=$this->pdo->query("SELECT p.id,p.slug FROM ac_pages p JOIN ac_page_visual_layouts l ON l.page_id=p.id
            WHERE p.slug<>'home' AND p.status='published' AND l.published_revision IS NOT NULL AND l.published_json IS NOT NULL
            ORDER BY p.id LIMIT 31");
        $pages=new PageVisualLayouts($this->pdo);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $page) {
            $slug=(string)$page['slug'];
            $add('page/'.$slug,$slug,$pages->snapshot((int)$page['id']));
        }
        $bundle=['version'=>1,'layouts'=>$layouts,'colors'=>(new GlobalColors($this->pdo))->published(),
            'text_styles'=>(new GlobalTextStyles($this->pdo))->published()];
        self::encode($bundle);
        return $bundle;
    }

    /** Import to private templates and style drafts; do not publish or create CMS pages. */
    public function import(string $json,int $colorRevision,int $textRevision): int
    {
        $bundle=self::decode($json);
        if (!VisualPageTemplates::installed($this->pdo)||!GlobalColors::installed($this->pdo)
            ||!GlobalTextStyles::installed($this->pdo)) throw new RuntimeException('Apply all visual design migrations before importing.');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->query('SELECT id FROM ac_visual_layout_drafts WHERE id=1 FOR UPDATE')->fetchColumn();
            $count=(int)$this->pdo->query('SELECT COUNT(*) FROM ac_visual_page_templates')->fetchColumn();
            if ($count+count($bundle['layouts'])>VisualPageTemplates::MAX_TEMPLATES) throw new RuntimeException('Insufficient space in private template library.');
            $insert=$this->pdo->prepare('INSERT INTO ac_visual_page_templates(name,layout_json,created_at) VALUES (?,?,UTC_TIMESTAMP())');
            foreach ($bundle['layouts'] as $entry) {
                $insert->execute([$entry['name'],json_encode($entry['layout'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
            }
            (new GlobalColors($this->pdo))->save($bundle['colors'],$colorRevision);
            (new GlobalTextStyles($this->pdo))->save($bundle['text_styles'],$textRevision);
            $this->pdo->commit();
            return count($bundle['layouts']);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
