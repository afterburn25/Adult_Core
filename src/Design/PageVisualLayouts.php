<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Separate private layouts keyed by stable non-home CMS page IDs. */
final class PageVisualLayouts
{
    public const VERSION='m_page_visual_layouts_v1';
    public const PUBLICATION_VERSION='m_page_visual_publication_v1';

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

    public static function publicationInstalled(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::PUBLICATION_VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migratePublication(PDO $pdo): void
    {
        if (!self::installed($pdo)) throw new RuntimeException('Apply page visual drafts first.');
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_page_visual_layouts' AND COLUMN_NAME=?");
        foreach (['published_revision'=>'INT UNSIGNED NULL','published_json'=>'MEDIUMTEXT NULL'] as $column=>$definition) {
            $q->execute([$column]);
            if ((int)$q->fetchColumn()===0) $pdo->exec("ALTER TABLE ac_page_visual_layouts ADD COLUMN {$column} {$definition}");
        }
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::PUBLICATION_VERSION]);
    }

    /** A public snapshot requires the CMS page itself to remain published. */
    public function snapshot(int $pageId,bool $publicOnly=true): ?array
    {
        if ($pageId<1||!self::publicationInstalled($this->pdo)) return null;
        $q=$this->pdo->prepare("SELECT l.published_revision,l.published_json FROM ac_page_visual_layouts l
            JOIN ac_pages p ON p.id=l.page_id WHERE l.page_id=? AND p.slug<>'home'"
            .($publicOnly?" AND p.status='published'":""));
        $q->execute([$pageId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)||$row['published_revision']===null||$row['published_json']===null) return null;
        return ['revision'=>(int)$row['published_revision'],'layout'=>VisualLayout::decode((string)$row['published_json'])];
    }

    public function publish(int $pageId,int $revision): void
    {
        $this->page($pageId);
        if ($revision<1||!self::publicationInstalled($this->pdo)) throw new RuntimeException('Page layout publication is not configured.');
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT revision,layout_json FROM ac_page_visual_layouts WHERE page_id=? FOR UPDATE');
            $q->execute([$pageId]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$revision) throw new RuntimeException('Page layout changed in another session. Reload before publishing.');
            $layout=VisualLayout::decode((string)$row['layout_json']);
            if ($layout['rows']===[]) throw new RuntimeException('Add a row before publishing.');
            $assets=new DesignRepository($this->pdo);
            foreach (VisualLayoutPublication::imageIds($layout) as $id) {
                $asset=$assets->asset($id);
                if ($asset===null||(int)$asset['public_ok']!==1) throw new RuntimeException('A layout image is not approved for public decorative use.');
            }
            $q=$this->pdo->prepare('UPDATE ac_page_visual_layouts SET published_revision=?,published_json=? WHERE page_id=?');
            $q->execute([$revision,(string)$row['layout_json'],$pageId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function unpublish(int $pageId,int $revision): void
    {
        $this->page($pageId);
        if ($revision<1||!self::publicationInstalled($this->pdo)) throw new RuntimeException('Page layout publication is not configured.');
        $q=$this->pdo->prepare('UPDATE ac_page_visual_layouts SET published_revision=NULL,published_json=NULL WHERE page_id=? AND published_revision=?');
        $q->execute([$pageId,$revision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Published page layout changed. Reload before removing it.');
    }

    public function publicAsset(int $pageId,int $assetId): ?array
    {
        $snapshot=$this->snapshot($pageId);
        if ($snapshot===null||!in_array($assetId,VisualLayoutPublication::imageIds($snapshot['layout']),true)) return null;
        $asset=(new DesignRepository($this->pdo))->asset($assetId);
        return $asset!==null&&(int)$asset['public_ok']===1?$asset:null;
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
        $history=new VisualLayoutHistory($this->pdo);
        $history->atomic(function () use ($pageId,$canonical,$expectedRevision,$history): void {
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
            $history->record($pageId,$expectedRevision+1,$canonical);
        });
    }
}
