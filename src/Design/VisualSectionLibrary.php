<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Local design sections are private copies, not live shared references. */
final class VisualSectionLibrary
{
    public const VERSION='m_visual_section_library_v1';
    public const MAX_SECTIONS=50;
    public const MAX_SECTION_BYTES=16384;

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
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_visual_sections (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(80) NOT NULL,
            layout_json MEDIUMTEXT NOT NULL,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public static function validateName(string $name): string
    {
        if (strlen($name)>80||preg_match('//u',$name)!==1||preg_match('/[\x00-\x1f\x7f]/',$name)) {
            throw new RuntimeException('Invalid section name.');
        }
        $name=trim($name);
        if ($name==='') throw new RuntimeException('Enter a section name.');
        return $name;
    }

    public static function validateSection(mixed $row): array
    {
        $layout=VisualLayout::validate(['version'=>VisualLayout::VERSION,'rows'=>[$row]]);
        $json=json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($json)>self::MAX_SECTION_BYTES) throw new RuntimeException('Section exceeds the 16 KiB library limit.');
        return $layout['rows'][0];
    }

    /** Copies only the specified revision of a saved page; no publication side effects. */
    public function saveFromDraft(?int $pageId,int $revision,int $rowIndex,string $name,?string $region=null): int
    {
        if (!self::installed($this->pdo)) throw new RuntimeException('Apply the section library migration first.');
        $name=self::validateName($name);
        if ($region!==null) {
            GlobalVisualLayouts::region($region);
            if ($pageId!==null) throw new RuntimeException('Ambiguous section source.');
        }
        $this->pdo->beginTransaction();
        try {
            // Serialize library insertions on the permanent homepage draft row.
            $this->pdo->query('SELECT id FROM ac_visual_layout_drafts WHERE id=1 FOR UPDATE')->fetchColumn();
            $draft=$region!==null?(new GlobalVisualLayouts($this->pdo))->load($region):($pageId===null?(new VisualLayoutDrafts($this->pdo))->load():(new PageVisualLayouts($this->pdo))->load($pageId));
            if ($draft['revision']!==$revision||!isset($draft['layout']['rows'][$rowIndex])) {
                throw new RuntimeException('Saved layout changed; reload before copying a section.');
            }
            $id=$this->insertLocked($name,$draft['layout']['rows'][$rowIndex]);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Caller holds the homepage draft lock inside a transaction. */
    private function insertLocked(string $name,array $row): int
    {
        $row=self::validateSection($row);
        $assets=new DesignRepository($this->pdo);
        foreach (VisualLayoutPublication::imageIds(['version'=>1,'rows'=>[$row]]) as $id) {
            if ($assets->asset($id)===null) throw new RuntimeException('Section refers to a missing design image.');
        }
        if ((int)$this->pdo->query('SELECT COUNT(*) FROM ac_visual_sections')->fetchColumn()>=self::MAX_SECTIONS) {
            throw new RuntimeException('Section library is full. Remove a saved section first.');
        }
        $q=$this->pdo->prepare('INSERT INTO ac_visual_sections(name,layout_json,created_at) VALUES (?,?,UTC_TIMESTAMP())');
        $q->execute([$name,json_encode(['version'=>1,'rows'=>[$row]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        return (int)$this->pdo->lastInsertId();
    }

    public function rename(int $id,string $expectedName,string $name): void
    {
        if ($id<1||!self::installed($this->pdo)) throw new RuntimeException('Invalid section selection.');
        $name=self::validateName($name);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT name FROM ac_visual_sections WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            $current=$q->fetchColumn();
            if (!is_string($current)) throw new RuntimeException('Saved section not found.');
            if ($current!==$expectedName) throw new RuntimeException('Section name changed. Reload before renaming.');
            if ($current!==$name) {
                $q=$this->pdo->prepare('UPDATE ac_visual_sections SET name=? WHERE id=?');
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
        if ($id<1||!self::installed($this->pdo)) throw new RuntimeException('Invalid section selection.');
        $name=self::validateName($name);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->query('SELECT id FROM ac_visual_layout_drafts WHERE id=1 FOR UPDATE')->fetchColumn();
            $q=$this->pdo->prepare('SELECT layout_json FROM ac_visual_sections WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            $json=$q->fetchColumn();
            if (!is_string($json)) throw new RuntimeException('Saved section not found.');
            $layout=VisualLayout::decode($json);
            if (count($layout['rows'])!==1) throw new RuntimeException('Invalid stored section.');
            $copy=$this->insertLocked($name,$layout['rows'][0]);
            $this->pdo->commit();
            return $copy;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function all(): array
    {
        if (!self::installed($this->pdo)) return [];
        $rows=$this->pdo->query('SELECT id,name,layout_json FROM ac_visual_sections ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
        $result=[];
        foreach ($rows as $row) {
            $layout=VisualLayout::decode((string)$row['layout_json']);
            if (count($layout['rows'])!==1) throw new RuntimeException('Invalid stored section.');
            $result[]=['id'=>(int)$row['id'],'name'=>self::validateName((string)$row['name']),'row'=>self::validateSection($layout['rows'][0])];
        }
        return $result;
    }

    public function delete(int $id): void
    {
        if ($id<1||!self::installed($this->pdo)) throw new RuntimeException('Invalid section selection.');
        $q=$this->pdo->prepare('DELETE FROM ac_visual_sections WHERE id=?');
        $q->execute([$id]);
        if ($q->rowCount()!==1) throw new RuntimeException('Saved section not found.');
    }
}
