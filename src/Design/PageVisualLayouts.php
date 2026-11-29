<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/** Separate private layouts keyed by stable non-home CMS page IDs. */
final class PageVisualLayouts
{
    public const VERSION='m_page_visual_layouts_v1';

    public function __construct(private readonly PDO $pdo) {}

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        if (!VisualLayoutDrafts::installed($pdo)) throw new RuntimeException('Apply visual layout drafts first.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_page_visual_layouts (
            page_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            layout_json MEDIUMTEXT NOT NULL,
            updated_at DATETIME NOT NULL,
            CONSTRAINT ac_page_visual_layout_page_fk FOREIGN KEY (page_id)
                REFERENCES ac_pages(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public function page(int $pageId): array
    {
        if ($pageId<1||!self::installed($this->pdo)) throw new RuntimeException('Page layout editing is not configured.');
        $q=$this->pdo->prepare("SELECT id,slug,title,status FROM ac_pages WHERE id=? AND slug<>'home' LIMIT 1");
        $q->execute([$pageId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Choose an existing non-home page.');
        return $row;
    }

    public function load(int $pageId): array
    {
        $this->page($pageId);
        $q=$this->pdo->prepare('SELECT revision,layout_json FROM ac_page_visual_layouts WHERE page_id=?');
        $q->execute([$pageId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return ['revision'=>0,'layout'=>VisualLayout::empty()];
        return ['revision'=>(int)$row['revision'],'layout'=>VisualLayout::decode((string)$row['layout_json'])];
    }

    public function save(int $pageId,string $json,int $expectedRevision): void
    {
        $this->page($pageId);
        if ($expectedRevision<0||$expectedRevision>=4294967295) throw new RuntimeException('Invalid page layout revision.');
        $layout=VisualLayout::decode($json);
        $assets=new DesignRepository($this->pdo);
        foreach (VisualLayoutPublication::imageIds($layout) as $id) {
            if ($assets->asset($id)===null) throw new RuntimeException('Choose an existing local design image.');
        }
        $canonical=json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($canonical)>VisualLayout::MAX_BYTES) throw new RuntimeException('Layout is too large.');
        if ($expectedRevision===0) {
            $q=$this->pdo->prepare("INSERT INTO ac_page_visual_layouts(page_id,revision,layout_json,updated_at)
                SELECT id,1,?,UTC_TIMESTAMP() FROM ac_pages WHERE id=? AND slug<>'home'");
            try { $q->execute([$canonical,$pageId]); }
            catch (\PDOException $e) {
                if (($e->errorInfo[1]??null)===1062) throw new RuntimeException('Page layout changed in another session. Reload before saving.');
                throw $e;
            }
        } else {
            $q=$this->pdo->prepare('UPDATE ac_page_visual_layouts SET layout_json=?,revision=revision+1,updated_at=UTC_TIMESTAMP() WHERE page_id=? AND revision=?');
            $q->execute([$canonical,$pageId,$expectedRevision]);
        }
        if ($q->rowCount()!==1) throw new RuntimeException('Page layout changed in another session. Reload before saving.');
    }
}
