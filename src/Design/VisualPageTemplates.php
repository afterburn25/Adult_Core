<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Templates are independent local copies; portable exports omit installation-specific images. */
final class VisualPageTemplates
{
    public const VERSION='m_visual_page_templates_v1';
    public const MAX_TEMPLATES=30;

    public function __construct(private readonly PDO $pdo) {}

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        if (!VisualLayoutDrafts::installed($pdo)) throw new RuntimeException('Apply visual draft migration first.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_visual_page_templates (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(80) NOT NULL,
            layout_json MEDIUMTEXT NOT NULL,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    private function requireInstalled(): void
    {
        if (!self::installed($this->pdo)) throw new RuntimeException('Apply page template migration first.');
    }

    public function draft(?int $pageId,?string $region): array
    {
        if ($region!==null&&$pageId!==null) throw new RuntimeException('Ambiguous template scope.');
        return $region!==null?(new GlobalVisualLayouts($this->pdo))->load($region):
            ($pageId===null?(new VisualLayoutDrafts($this->pdo))->load():(new PageVisualLayouts($this->pdo))->load($pageId));
    }

    private function insert(string $name,array $layout): int
    {
        $this->requireInstalled();
        $name=VisualSectionLibrary::validateName($name);
        $layout=VisualLayout::validate($layout);
        if ($layout['rows']===[]) throw new RuntimeException('A template must contain at least one row.');
        $json=json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($json)>VisualLayout::MAX_BYTES) throw new RuntimeException('Template exceeds size limit.');
        $repo=new DesignRepository($this->pdo);
        foreach (VisualLayoutPublication::imageIds($layout) as $id) {
            if ($repo->asset($id)===null) throw new RuntimeException('Template refers to a missing design image.');
        }
        // Serialize insertions on the permanent homepage draft row.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->query('SELECT id FROM ac_visual_layout_drafts WHERE id=1 FOR UPDATE')->fetchColumn();
            if ((int)$this->pdo->query('SELECT COUNT(*) FROM ac_visual_page_templates')->fetchColumn()>=self::MAX_TEMPLATES) {
                throw new RuntimeException('Page template library is full.');
            }
            $q=$this->pdo->prepare('INSERT INTO ac_visual_page_templates(name,layout_json,created_at) VALUES (?,?,UTC_TIMESTAMP())');
            $q->execute([$name,$json]);
            $id=(int)$this->pdo->lastInsertId();
            $this->pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function saveFromDraft(?int $pageId,?string $region,int $revision,string $name): int
    {
        $draft=$this->draft($pageId,$region);
        if ($draft['revision']!==$revision) throw new RuntimeException('Saved layout changed. Reload before copying.');
        return $this->insert($name,$draft['layout']);
    }

    public function all(): array
    {
        if (!self::installed($this->pdo)) return [];
        return $this->pdo->query('SELECT id,name,created_at FROM ac_visual_page_templates ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function get(int $id): array
    {
        $this->requireInstalled();
        $q=$this->pdo->prepare('SELECT name,layout_json FROM ac_visual_page_templates WHERE id=?');
        $q->execute([$id]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Template not found.');
        return ['name'=>(string)$row['name'],'layout'=>VisualLayout::decode((string)$row['layout_json'])];
    }

    public function apply(int $id,?int $pageId,?string $region,int $revision): void
    {
        if ($region!==null&&$pageId!==null) throw new RuntimeException('Ambiguous template scope.');
        $json=json_encode($this->get($id)['layout'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if ($region!==null) (new GlobalVisualLayouts($this->pdo))->save($region,$json,$revision);
        elseif ($pageId===null) (new VisualLayoutDrafts($this->pdo))->save($json,$revision);
        else (new PageVisualLayouts($this->pdo))->save($pageId,$json,$revision);
    }

    public function rename(int $id,string $expectedName,string $name): void
    {
        $this->requireInstalled();
        $name=VisualSectionLibrary::validateName($name);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT name FROM ac_visual_page_templates WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            $current=$q->fetchColumn();
            if (!is_string($current)) throw new RuntimeException('Template not found.');
            if ($current!==$expectedName) throw new RuntimeException('Template name changed. Reload before renaming.');
            if ($current!==$name) {
                $q=$this->pdo->prepare('UPDATE ac_visual_page_templates SET name=? WHERE id=?');
                $q->execute([$name,$id]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function duplicate(int $id,string $name): int
    {
        return $this->insert($name,$this->get($id)['layout']);
    }

    public function delete(int $id): void
    {
        $this->requireInstalled();
        $q=$this->pdo->prepare('DELETE FROM ac_visual_page_templates WHERE id=?');
        $q->execute([$id]);
        if ($q->rowCount()!==1) throw new RuntimeException('Template not found.');
    }

    private static function portableElements(array $elements): array
    {
        $result=[];
        foreach ($elements as $element) {
            if (in_array($element['type'],['image','gallery','carousel'],true)) continue;
            if ($element['type']==='container') $element['elements']=self::portableElements($element['elements']);
            $result[]=$element;
        }
        return $result;
    }

    public static function portable(array $document): array
    {
        $layout=VisualLayout::validate($document);
        foreach ($layout['rows'] as &$row) {
            unset($row['background_asset_id'],$row['background_fit'],$row['background_opacity'],$row['background_position']);
            foreach ($row['columns'] as &$column) $column['elements']=self::portableElements($column['elements']);
            unset($column);
        }
        unset($row);
        return VisualLayout::validate($layout);
    }

    public function import(string $name,string $json): int
    {
        $layout=VisualLayout::decode($json);
        if (VisualLayoutPublication::imageIds($layout)!==[]) throw new RuntimeException('Portable templates cannot contain local image IDs. Add images after importing.');
        return $this->insert($name,$layout);
    }
}
