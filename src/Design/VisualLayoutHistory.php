<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Private snapshots; restoration always creates another draft, never publishes. */
final class VisualLayoutHistory
{
    public const VERSION='m_visual_layout_history_v1';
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
        if (!VisualLayoutDrafts::installed($pdo)||!PageVisualLayouts::installed($pdo)) {
            throw new RuntimeException('Apply visual page draft migrations first.');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_visual_layout_history (
            page_scope BIGINT UNSIGNED NOT NULL,
            revision INT UNSIGNED NOT NULL,
            layout_json MEDIUMTEXT NOT NULL,
            saved_at DATETIME NOT NULL,
            PRIMARY KEY(page_scope,revision),
            CONSTRAINT ac_visual_history_page_fk FOREIGN KEY(page_scope) REFERENCES ac_pages(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("INSERT IGNORE INTO ac_visual_layout_history(page_scope,revision,layout_json,saved_at)
            SELECT p.id,d.revision,d.layout_json,d.updated_at FROM ac_visual_layout_drafts d
            JOIN ac_pages p ON p.slug='home' WHERE d.id=1");
        $pdo->exec("INSERT IGNORE INTO ac_visual_layout_history(page_scope,revision,layout_json,saved_at)
            SELECT page_id,revision,layout_json,updated_at FROM ac_page_visual_layouts");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    private function scope(?int $pageId): int
    {
        if ($pageId!==null) {
            (new PageVisualLayouts($this->pdo))->page($pageId);
            return $pageId;
        }
        $id=(int)$this->pdo->query("SELECT id FROM ac_pages WHERE slug='home' LIMIT 1")->fetchColumn();
        if ($id<1) throw new RuntimeException('Homepage does not exist.');
        return $id;
    }

    /** Called inside the same transaction as the successful revision-checked write. */
    public function record(?int $pageId,int $revision,string $json): void
    {
        if (!self::installed($this->pdo)) return;
        if (!$this->pdo->inTransaction()) throw new RuntimeException('History requires an atomic draft write.');
        $scope=$this->scope($pageId);
        $q=$this->pdo->prepare('INSERT INTO ac_visual_layout_history(page_scope,revision,layout_json,saved_at) VALUES (?,?,?,UTC_TIMESTAMP())');
        $q->execute([$scope,$revision,$json]);
        $q=$this->pdo->prepare('DELETE FROM ac_visual_layout_history WHERE page_scope=? AND revision<=?');
        $q->execute([$scope,max(0,$revision-self::RETAIN)]);
    }

    public function all(?int $pageId): array
    {
        if (!self::installed($this->pdo)) return [];
        $scope=$this->scope($pageId);
        $q=$this->pdo->prepare('SELECT revision,saved_at FROM ac_visual_layout_history WHERE page_scope=? ORDER BY revision DESC LIMIT 30');
        $q->execute([$scope]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function restore(?int $pageId,int $expectedRevision,int $sourceRevision): void
    {
        if (!self::installed($this->pdo)||$sourceRevision<1||$sourceRevision>=$expectedRevision) {
            throw new RuntimeException('Choose an earlier saved revision.');
        }
        $scope=$this->scope($pageId);
        $q=$this->pdo->prepare('SELECT layout_json FROM ac_visual_layout_history WHERE page_scope=? AND revision=?');
        $q->execute([$scope,$sourceRevision]);
        $json=$q->fetchColumn();
        if (!is_string($json)) throw new RuntimeException('Saved layout revision not found.');
        if ($pageId===null) (new VisualLayoutDrafts($this->pdo))->save($json,$expectedRevision);
        else (new PageVisualLayouts($this->pdo))->save($pageId,$json,$expectedRevision);
    }

    /** Compose history with the draft update or roll back both on failure. */
    public function atomic(callable $operation): void
    {
        $nested=$this->pdo->inTransaction();
        if ($nested) $this->pdo->exec('SAVEPOINT ac_visual_draft_write');
        else $this->pdo->beginTransaction();
        try {
            $operation();
            if ($nested) $this->pdo->exec('RELEASE SAVEPOINT ac_visual_draft_write');
            else $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                if ($nested) {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ac_visual_draft_write');
                    $this->pdo->exec('RELEASE SAVEPOINT ac_visual_draft_write');
                } else $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
