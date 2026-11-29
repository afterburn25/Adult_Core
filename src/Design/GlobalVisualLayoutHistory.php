<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/** Shared region history is independent of CMS page IDs and publication. */
final class GlobalVisualLayoutHistory
{
    public const VERSION='m_global_visual_history_v1';
    public const RETAIN=30;

    public function __construct(private readonly PDO $pdo) {}

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        if (!GlobalVisualLayouts::installed($pdo)) throw new RuntimeException('Apply shared layout migration first.');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_global_visual_history (
            region VARCHAR(8) NOT NULL,
            revision INT UNSIGNED NOT NULL,
            layout_json MEDIUMTEXT NOT NULL,
            saved_at DATETIME NOT NULL,
            PRIMARY KEY(region,revision),
            CONSTRAINT ac_global_visual_history_fk FOREIGN KEY(region) REFERENCES ac_global_visual_layouts(region) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("INSERT IGNORE INTO ac_global_visual_history(region,revision,layout_json,saved_at)
            SELECT region,revision,layout_json,updated_at FROM ac_global_visual_layouts");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    public function record(string $region,int $revision,string $json): void
    {
        GlobalVisualLayouts::region($region);
        if (!self::installed($this->pdo)) return;
        if (!$this->pdo->inTransaction()) throw new RuntimeException('History requires an atomic draft write.');
        $q=$this->pdo->prepare('INSERT INTO ac_global_visual_history(region,revision,layout_json,saved_at) VALUES (?,?,?,UTC_TIMESTAMP())');
        $q->execute([$region,$revision,$json]);
        $q=$this->pdo->prepare('DELETE FROM ac_global_visual_history WHERE region=? AND revision<=?');
        $q->execute([$region,max(0,$revision-self::RETAIN)]);
    }

    public function all(string $region): array
    {
        GlobalVisualLayouts::region($region);
        if (!self::installed($this->pdo)) return [];
        $q=$this->pdo->prepare('SELECT revision,saved_at FROM ac_global_visual_history WHERE region=? ORDER BY revision DESC LIMIT 30');
        $q->execute([$region]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function restore(string $region,int $expectedRevision,int $sourceRevision): void
    {
        GlobalVisualLayouts::region($region);
        if (!self::installed($this->pdo)||$sourceRevision<1||$sourceRevision>=$expectedRevision) {
            throw new RuntimeException('Choose an earlier saved revision.');
        }
        $q=$this->pdo->prepare('SELECT layout_json FROM ac_global_visual_history WHERE region=? AND revision=?');
        $q->execute([$region,$sourceRevision]);
        $json=$q->fetchColumn();
        if (!is_string($json)) throw new RuntimeException('Saved shared layout revision not found.');
        (new GlobalVisualLayouts($this->pdo))->save($region,$json,$expectedRevision);
    }
}
