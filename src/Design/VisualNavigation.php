<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Custom labels/order never override CMS publication or menu visibility. */
final class VisualNavigation
{
    public const VERSION='m_visual_navigation_v1';
    public function __construct(private readonly PDO $pdo) {}

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        if (!\AdultCore\Website\PageNavigationSchema::installed($pdo)) throw new RuntimeException('Apply page navigation migration first.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_visual_navigation (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            menu_json MEDIUMTEXT NOT NULL,
            published_revision INT UNSIGNED NULL,
            published_json MEDIUMTEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("INSERT IGNORE INTO ac_visual_navigation(id,revision,menu_json) VALUES (1,1,'[]')");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public static function decode(string $json): array
    {
        if (strlen($json)>8192) throw new RuntimeException('Navigation exceeds size limit.');
        try {$items=json_decode($json,true,8,JSON_THROW_ON_ERROR);}
        catch (\JsonException) {throw new RuntimeException('Invalid navigation JSON.');}
        if (!is_array($items)||!array_is_list($items)||count($items)>30) throw new RuntimeException('Choose up to 30 menu links.');
        $seen=[];$result=[];
        foreach ($items as $item) {
            if (!is_array($item)||count($item)!==2||!isset($item['page_id'],$item['label'])
                ||!is_int($item['page_id'])||$item['page_id']<1||$item['page_id']>9007199254740991
                ||isset($seen[$item['page_id']])||!is_string($item['label'])||strlen($item['label'])>80
                ||preg_match('//u',$item['label'])!==1||preg_match('/[\x00-\x1f\x7f]/',$item['label'])) {
                throw new RuntimeException('Invalid or duplicate navigation link.');
            }
            $seen[$item['page_id']]=true;
            $result[]=['page_id'=>$item['page_id'],'label'=>trim($item['label'])];
        }
        return $result;
    }

    public function candidates(): array
    {
        return $this->pdo->query("SELECT id,slug,title FROM ac_pages WHERE slug<>'home' AND status='published' AND show_in_menu=1 ORDER BY nav_position,title,id LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function load(): array
    {
        if (!self::installed($this->pdo)) throw new RuntimeException('Apply visual navigation migration first.');
        $row=$this->pdo->query('SELECT revision,menu_json,published_revision,published_json FROM ac_visual_navigation WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Navigation draft unavailable.');
        return ['revision'=>(int)$row['revision'],'items'=>self::decode((string)$row['menu_json']),
            'published_revision'=>$row['published_revision']===null?null:(int)$row['published_revision']];
    }

    public function save(string $json,int $revision): void
    {
        if ($revision<1||$revision>=4294967295||!self::installed($this->pdo)) throw new RuntimeException('Invalid navigation revision.');
        $items=self::decode($json);
        $q=$this->pdo->prepare("SELECT id FROM ac_pages WHERE id=? AND slug<>'home'");
        foreach ($items as $item) {
            $q->execute([$item['page_id']]);
            if (!$q->fetchColumn()) throw new RuntimeException('Choose an existing non-home page.');
        }
        $q=$this->pdo->prepare('UPDATE ac_visual_navigation SET menu_json=?,revision=revision+1 WHERE id=1 AND revision=?');
        $q->execute([json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$revision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Navigation changed in another session.');
    }

    public function publish(int $revision): void
    {
        if ($revision<1||!self::installed($this->pdo)) throw new RuntimeException('Invalid navigation revision.');
        $this->pdo->beginTransaction();
        try {
            $row=$this->pdo->query('SELECT revision,menu_json FROM ac_visual_navigation WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$revision) throw new RuntimeException('Navigation changed in another session.');
            self::decode((string)$row['menu_json']);
            $q=$this->pdo->prepare('UPDATE ac_visual_navigation SET published_revision=?,published_json=? WHERE id=1');
            $q->execute([$revision,$row['menu_json']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function reset(int $revision): void
    {
        if ($revision<1||!self::installed($this->pdo)) throw new RuntimeException('Invalid navigation revision.');
        $q=$this->pdo->prepare('UPDATE ac_visual_navigation SET published_revision=NULL,published_json=NULL WHERE id=1 AND published_revision=?');
        $q->execute([$revision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Published navigation changed.');
    }

    /** Null means use default menu. An empty published menu means Home only. */
    public function publishedMenu(): ?array
    {
        if (!self::installed($this->pdo)) return null;
        $json=$this->pdo->query('SELECT published_json FROM ac_visual_navigation WHERE id=1')->fetchColumn();
        if (!is_string($json)) return null;
        $items=self::decode($json);
        $q=$this->pdo->prepare("SELECT slug,title FROM ac_pages WHERE id=? AND slug<>'home' AND status='published' AND show_in_menu=1");
        $menu=[];
        foreach ($items as $item) {
            $q->execute([$item['page_id']]);
            $page=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($page)) continue;
            $menu[]=['slug'=>$page['slug'],'title'=>$item['label']===''?$page['title']:$item['label']];
        }
        return $menu;
    }
}
