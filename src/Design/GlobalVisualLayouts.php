<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Site-wide decorative sections, separate from page and membership navigation. */
final class GlobalVisualLayouts
{
    public const VERSION='m_global_visual_layouts_v1';
    public const REGIONS=['header','footer'];

    public function __construct(private readonly PDO $pdo) {}

    public static function region(mixed $value): string
    {
        if (!is_string($value)||!in_array($value,self::REGIONS,true)) throw new RuntimeException('Invalid global layout region.');
        return $value;
    }

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        if (!VisualLayoutDrafts::installed($pdo)) throw new RuntimeException('Apply visual layout drafts first.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_global_visual_layouts (
            region VARCHAR(8) NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            layout_json MEDIUMTEXT NOT NULL,
            published_revision INT UNSIGNED NULL,
            published_json MEDIUMTEXT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_global_visual_layouts(region,revision,layout_json,updated_at) VALUES (?,1,?,UTC_TIMESTAMP())');
        foreach (self::REGIONS as $region) $q->execute([$region,json_encode(VisualLayout::empty(),JSON_THROW_ON_ERROR)]);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public function load(string $region): array
    {
        self::region($region);
        if (!self::installed($this->pdo)) throw new RuntimeException('Apply global layout migration first.');
        $q=$this->pdo->prepare('SELECT revision,layout_json FROM ac_global_visual_layouts WHERE region=?');
        $q->execute([$region]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Global layout draft unavailable.');
        return ['revision'=>(int)$row['revision'],'layout'=>VisualLayout::decode((string)$row['layout_json'])];
    }

    private function validateImages(array $layout,bool $public): void
    {
        $repo=new DesignRepository($this->pdo);
        foreach (VisualLayoutPublication::imageIds($layout) as $id) {
            $asset=$repo->asset($id);
            if ($asset===null) throw new RuntimeException('Choose an existing local design image.');
            if ($public&&(int)$asset['public_ok']!==1) throw new RuntimeException('A layout image is not approved for public decorative use.');
        }
    }

    public function save(string $region,string $json,int $revision): void
    {
        self::region($region);
        if (!self::installed($this->pdo)||$revision<1||$revision>=4294967295) throw new RuntimeException('Invalid global layout revision.');
        $layout=VisualLayout::decode($json);
        $this->validateImages($layout,false);
        $canonical=json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($canonical)>VisualLayout::MAX_BYTES) throw new RuntimeException('Layout is too large.');
        (new VisualLayoutHistory($this->pdo))->atomic(function () use ($canonical,$region,$revision): void {
            $q=$this->pdo->prepare('UPDATE ac_global_visual_layouts SET layout_json=?,revision=revision+1,updated_at=UTC_TIMESTAMP() WHERE region=? AND revision=?');
            $q->execute([$canonical,$region,$revision]);
            if ($q->rowCount()!==1) throw new RuntimeException('Global layout changed in another session. Reload before saving.');
            (new GlobalVisualLayoutHistory($this->pdo))->record($region,$revision+1,$canonical);
        });
    }

    public function snapshot(string $region): ?array
    {
        self::region($region);
        if (!self::installed($this->pdo)) return null;
        $q=$this->pdo->prepare('SELECT published_revision,published_json FROM ac_global_visual_layouts WHERE region=?');
        $q->execute([$region]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)||$row['published_revision']===null||$row['published_json']===null) return null;
        return ['revision'=>(int)$row['published_revision'],'layout'=>VisualLayout::decode((string)$row['published_json'])];
    }

    public function publish(string $region,int $revision): void
    {
        self::region($region);
        if (!self::installed($this->pdo)||$revision<1) throw new RuntimeException('Invalid global layout revision.');
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT revision,layout_json FROM ac_global_visual_layouts WHERE region=? FOR UPDATE');
            $q->execute([$region]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$revision) throw new RuntimeException('Global layout changed in another session.');
            $layout=VisualLayout::decode((string)$row['layout_json']);
            if ($layout['rows']===[]) throw new RuntimeException('Add a row before publishing.');
            $this->validateImages($layout,true);
            $q=$this->pdo->prepare('UPDATE ac_global_visual_layouts SET published_revision=?,published_json=? WHERE region=?');
            $q->execute([$revision,$row['layout_json'],$region]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function unpublish(string $region,int $revision): void
    {
        self::region($region);
        if (!self::installed($this->pdo)||$revision<1) throw new RuntimeException('Invalid global layout revision.');
        $q=$this->pdo->prepare('UPDATE ac_global_visual_layouts SET published_revision=NULL,published_json=NULL WHERE region=? AND published_revision=?');
        $q->execute([$region,$revision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Published global layout changed. Reload before removing it.');
    }

    public function publicAsset(string $region,int $id): ?array
    {
        $snapshot=$this->snapshot($region);
        if ($snapshot===null||!in_array($id,VisualLayoutPublication::imageIds($snapshot['layout']),true)) return null;
        $asset=(new DesignRepository($this->pdo))->asset($id);
        return $asset!==null&&(int)$asset['public_ok']===1?$asset:null;
    }
}
