<?php

declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/** Homepage visual settings are independent of CMS page text and member media. */
final class DesignRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,mixed> */
    public function current(): array
    {
        $row = $this->pdo->query('SELECT theme_key, accent_color, hero_asset_id, image_side, image_size FROM ac_design_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return ThemeCatalog::defaults();
        $theme = (string) ($row['theme_key'] ?? '');
        $accent = (string) ($row['accent_color'] ?? '');
        $side = (string) ($row['image_side'] ?? '');
        $size = (string) ($row['image_size'] ?? '');
        try { ThemeCatalog::validate($theme, $accent, $side, $size); }
        catch (RuntimeException) { return ThemeCatalog::defaults(); }
        $row['hero_asset_id'] = isset($row['hero_asset_id']) ? (int)$row['hero_asset_id'] : null;
        $coordinates = CutoutPlacement::defaults();
        if (CutoutPlacement::installed($this->pdo)) {
            $columns = $this->pdo->query('SELECT cutout_x, cutout_y, cutout_width FROM ac_design_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            if (is_array($columns)) {
                try {
                    $coordinates = CutoutPlacement::validate(
                        (string)$columns['cutout_x'], (string)$columns['cutout_y'], (string)$columns['cutout_width']
                    );
                } catch (RuntimeException) {
                    // Broken persisted coordinates are never reflected into public CSS.
                }
            }
        }
        $highlights=HighlightSchema::defaults();
        if (HighlightSchema::installed($this->pdo)) {
            $saved=$this->pdo->query('SELECT highlight_1_title,highlight_1_body,
                highlight_2_title,highlight_2_body,highlight_3_title,highlight_3_body
                FROM ac_design_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            if (is_array($saved)) {
                try {
                    $highlights=HighlightSchema::validate([
                        ['title'=>(string)$saved['highlight_1_title'],
                         'body'=>(string)$saved['highlight_1_body']],
                        ['title'=>(string)$saved['highlight_2_title'],
                         'body'=>(string)$saved['highlight_2_body']],
                        ['title'=>(string)$saved['highlight_3_title'],
                         'body'=>(string)$saved['highlight_3_body']],
                    ]);
                } catch (RuntimeException) {
                    // Malformed stored text cannot become executable markup.
                }
            }
        }
        return array_merge($row,$coordinates,['highlights'=>$highlights]);
    }

    /** @return list<array<string,mixed>> */
    public function assets(): array
    {
        return $this->pdo->query('SELECT id,mime,byte_size,public_ok,created_at FROM ac_design_assets ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fixed-size, descending keyset page for the authenticated live media library.
     * No file names or storage paths are projected into the browser.
     * @return array{assets:list<array{id:int,mime:string,byte_size:int,public_ok:bool}>,next_before:?int}
     */
    public function assetsPage(?int $before=null): array
    {
        if ($before!==null&&$before<1) throw new RuntimeException('Invalid image cursor.');
        $sql="SELECT id,mime,byte_size,public_ok FROM ac_design_assets
            WHERE id>0 AND mime IN ('image/png','image/webp','image/jpeg')
            AND byte_size BETWEEN 32 AND 5242880";
        if ($before!==null) $sql.=' AND id < :before';
        $statement=$this->pdo->prepare($sql.' ORDER BY id DESC LIMIT 51');
        if ($before!==null) $statement->bindValue(':before',$before,PDO::PARAM_INT);
        $statement->execute();
        $rows=$statement->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;
        $assets=[];
        foreach(array_slice($rows,0,50) as $row) {
            $assets[]=['id'=>(int)$row['id'],'mime'=>(string)$row['mime'],
                'byte_size'=>(int)$row['byte_size'],'public_ok'=>(int)$row['public_ok']===1];
        }
        return ['assets'=>$assets,'next_before'=>$more?$assets[count($assets)-1]['id']:null];
    }

    public function asset(int $id): ?array
    {
        if ($id <= 0) return null;
        $s = $this->pdo->prepare('SELECT id,filename,mime,byte_size,public_ok FROM ac_design_assets WHERE id=? LIMIT 1');
        $s->execute([$id]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** Do not expose unselected or private assets even if an ID becomes known. */
    public function publicAsset(int $id): ?array
    {
        $s = $this->pdo->prepare("SELECT a.id,a.filename,a.mime,a.byte_size FROM ac_design_assets a
           JOIN ac_design_settings d ON d.hero_asset_id=a.id AND d.id=1
           JOIN ac_pages p ON p.slug='home' AND p.status='published'
           WHERE a.id=? AND a.public_ok=1 LIMIT 1");
        $s->execute([$id]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) return $row;
        // Draft references alone never authorize delivery. The live snapshot
        // and the current public flag must both authorize the requested ID.
        $publication=new VisualLayoutPublication($this->pdo);
        $snapshot=$publication->snapshot();
        if ($snapshot===null||!in_array($id,VisualLayoutPublication::imageIds($snapshot['layout']),true)) return null;
        $s=$this->pdo->prepare("SELECT a.id,a.filename,a.mime,a.byte_size FROM ac_design_assets a
            JOIN ac_pages p ON p.slug='home' AND p.status='published'
            WHERE a.id=? AND a.public_ok=1 LIMIT 1");
        $s->execute([$id]);
        $row=$s->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:null;
    }

    public function save(string $theme, string $accent, string $side, string $size, ?int $assetId,
                         ?array $placement = null, ?array $highlights = null): void
    {
        ThemeCatalog::validate($theme, $accent, $side, $size);
        if ($highlights!==null) {
            if (!HighlightSchema::installed($this->pdo)) {
                throw new RuntimeException('Apply the additive homepage card migration in Site setup.');
            }
            $highlights=HighlightSchema::validate($highlights);
        }
        if ($assetId !== null && $this->asset($assetId) === null) {
            throw new RuntimeException('Choose an uploaded design image.');
        }
        if (!CutoutPlacement::installed($this->pdo)) {
            if ($placement !== null) {
                throw new RuntimeException('Apply the additive cutout-placement migration in Site setup before saving.');
            }
            // Existing integration clients may still save legacy settings before M12.
            $s = $this->pdo->prepare('UPDATE ac_design_settings SET theme_key=?,accent_color=?,image_side=?,image_size=?,hero_asset_id=?,updated_at=UTC_TIMESTAMP() WHERE id=1');
            $s->execute([$theme, strtolower($accent), $side, $size, $assetId]);
            return;
        }
        if ($placement === null) {
            $current = $this->current();
            $placement = [
                'cutout_x' => $current['cutout_x'],
                'cutout_y' => $current['cutout_y'],
                'cutout_width' => $current['cutout_width'],
            ];
        }
        $position = CutoutPlacement::validate(
            (string)($placement['cutout_x'] ?? ''),
            (string)($placement['cutout_y'] ?? ''),
            (string)($placement['cutout_width'] ?? '')
        );
        $s = $this->pdo->prepare('UPDATE ac_design_settings SET theme_key=?,accent_color=?,image_side=?,image_size=?,hero_asset_id=?,cutout_x=?,cutout_y=?,cutout_width=?,updated_at=UTC_TIMESTAMP() WHERE id=1');
        $s->execute([$theme, strtolower($accent), $side, $size, $assetId,
            $position['cutout_x'], $position['cutout_y'], $position['cutout_width']]);
        if ($highlights!==null) {
            $values=[];
            foreach ($highlights as $card) {
                $values[]=$card['title'];
                $values[]=$card['body'];
            }
            $s=$this->pdo->prepare('UPDATE ac_design_settings SET
                highlight_1_title=?,highlight_1_body=?,
                highlight_2_title=?,highlight_2_body=?,
                highlight_3_title=?,highlight_3_body=?
                WHERE id=1');
            $s->execute($values);
        }
    }
}
