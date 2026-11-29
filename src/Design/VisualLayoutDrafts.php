<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/** Private drafts only; no public routes or publication side effects. */
final class VisualLayoutDrafts
{
    public const VERSION='m_visual_layout_drafts_v1';

    public function __construct(private readonly PDO $pdo) {}

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_visual_layout_drafts (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            layout_json MEDIUMTEXT NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_visual_layout_drafts(id,revision,layout_json,updated_at) VALUES (1,1,?,UTC_TIMESTAMP())');
        $q->execute([json_encode(VisualLayout::empty(),JSON_THROW_ON_ERROR)]);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public function load(): array
    {
        $row=$this->pdo->query('SELECT revision,layout_json FROM ac_visual_layout_drafts WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Layout draft is unavailable.');
        return ['revision'=>(int)$row['revision'],'layout'=>VisualLayout::decode((string)$row['layout_json'])];
    }

    public function save(string $json,int $revision): void
    {
        if ($revision<1||$revision>=4294967295) throw new RuntimeException('Invalid draft revision.');
        $layout=VisualLayout::decode($json);
        $assets=new DesignRepository($this->pdo);
        $seen=[];
        foreach ($layout['rows'] as $row) foreach ($row['columns'] as $col) foreach ($col['elements'] as $element) {
            if ($element['type']!=='image') continue;
            $id=$element['asset_id'];
            if (!isset($seen[$id])) {
                if ($assets->asset($id)===null) throw new RuntimeException('Choose an existing local design image.');
                $seen[$id]=true;
            }
        }
        $canonical=json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($canonical)>VisualLayout::MAX_BYTES) throw new RuntimeException('Layout is too large.');
        $history=new VisualLayoutHistory($this->pdo);
        $history->atomic(function () use ($canonical,$revision,$history): void {
            $q=$this->pdo->prepare('UPDATE ac_visual_layout_drafts SET layout_json=?,revision=revision+1,updated_at=UTC_TIMESTAMP() WHERE id=1 AND revision=?');
            $q->execute([$canonical,$revision]);
            if ($q->rowCount()!==1) throw new RuntimeException('Draft changed in another session. Reload before saving.');
            $history->record(null,$revision+1,$canonical);
        });
    }
}
