<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Publication is an explicit snapshot of a saved draft, never a live draft read. */
final class VisualLayoutPublication
{
    public const VERSION='m_visual_layout_publication_v1';

    public function __construct(private readonly PDO $pdo) {}

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        if (!VisualLayoutDrafts::installed($pdo)) throw new RuntimeException('Apply the layout drafts migration first.');
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_visual_layout_drafts' AND COLUMN_NAME=?");
        foreach (['published_revision'=>'INT UNSIGNED NULL','published_json'=>'MEDIUMTEXT NULL'] as $column=>$definition) {
            $q->execute([$column]);
            if ((int)$q->fetchColumn()===0) $pdo->exec("ALTER TABLE ac_visual_layout_drafts ADD COLUMN {$column} {$definition}");
        }
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    /** Read only the independently saved snapshot, not the draft. */
    public function snapshot(): ?array
    {
        if (!self::installed($this->pdo)) return null;
        $row=$this->pdo->query('SELECT published_revision,published_json FROM ac_visual_layout_drafts WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)||$row['published_json']===null||$row['published_revision']===null) return null;
        return ['revision'=>(int)$row['published_revision'],'layout'=>VisualLayout::decode((string)$row['published_json'])];
    }

    /** @return list<int> IDs in a validated document, not permission grants. */
    public static function imageIds(array $document): array
    {
        $ids=[];
        foreach (VisualLayout::validate($document)['rows'] as $row) {
            if (isset($row['background_asset_id'])) $ids[$row['background_asset_id']]=$row['background_asset_id'];
            foreach ($row['columns'] as $column) foreach (VisualLayout::walkElements($column['elements']) as $element) {
                if ($element['type']==='image') $ids[$element['asset_id']]=$element['asset_id'];
                if (in_array($element['type'],['gallery','carousel'],true)) foreach ($element['items'] as $item) $ids[$item['asset_id']]=$item['asset_id'];
            }
        }
        return array_values($ids);
    }

    public function publish(int $expectedRevision): void
    {
        if ($expectedRevision<1||!self::installed($this->pdo)) throw new RuntimeException('Layout publication is not configured.');
        $this->pdo->beginTransaction();
        try {
            $row=$this->pdo->query('SELECT revision,layout_json FROM ac_visual_layout_drafts WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$expectedRevision)
                throw new RuntimeException('Draft changed in another session. Reload before publishing.');
            $layout=VisualLayout::decode((string)$row['layout_json']);
            if ($layout['rows']===[]) throw new RuntimeException('Add a row before publishing.');
            $asset=new DesignRepository($this->pdo);
            foreach (self::imageIds($layout) as $id) {
                $record=$asset->asset($id);
                if ($record===null||(int)$record['public_ok']!==1)
                    throw new RuntimeException('A layout image is not approved for public decorative use.');
            }
            $q=$this->pdo->prepare('UPDATE ac_visual_layout_drafts SET published_revision=?,published_json=? WHERE id=1');
            $q->execute([$expectedRevision,(string)$row['layout_json']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function unpublish(int $expectedPublishedRevision): void
    {
        if ($expectedPublishedRevision<1||!self::installed($this->pdo)) throw new RuntimeException('Layout publication is not configured.');
        $q=$this->pdo->prepare('UPDATE ac_visual_layout_drafts SET published_revision=NULL,published_json=NULL WHERE id=1 AND published_revision=?');
        $q->execute([$expectedPublishedRevision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Published layout changed. Reload before removing it.');
    }
}
