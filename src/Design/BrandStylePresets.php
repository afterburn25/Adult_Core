<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

/** Trusted coordinated starting points for the existing private global-style drafts. */
final class BrandStylePresets
{
    public const PRESETS=[
        'noir-gold'=>[
            'name'=>'Noir Atelier','description'=>'Editorial serif headlines, warm gold accents and a deep neutral canvas.',
            'best_for'=>'Luxury editorial and premium creator brands',
        ],
        'velvet-plum'=>[
            'name'=>'Velvet Club','description'=>'Expressive serif display type with plum surfaces and luminous pink accents.',
            'best_for'=>'Personality-led clubs and dramatic launches',
        ],
        'midnight-teal'=>[
            'name'=>'Midnight Studio','description'=>'Crisp modern typography, cinematic navy surfaces and clear teal focus.',
            'best_for'=>'Video libraries and contemporary studios',
        ],
        'rose-ivory'=>[
            'name'=>'Rose Editorial','description'=>'Refined editorial type, light ivory surfaces and restrained rose details.',
            'best_for'=>'Magazine-inspired and softer luxury brands',
        ],
    ];

    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,array{name:string,description:string,best_for:string,colors:array,text_styles:array}> */
    public static function all(): array
    {
        $result=[];
        foreach (self::PRESETS as $id=>$metadata) $result[$id]=$metadata+self::values($id);
        return $result;
    }

    /** @return array{colors:array,text_styles:array} */
    public static function values(string $id): array
    {
        $values=match ($id) {
            'noir-gold'=>[
                'colors'=>['primary'=>'#d9ae75','secondary'=>'#8f6b55','surface'=>'#171314','text'=>'#f7f0e8','accent'=>'#e6bd82'],
                'text_styles'=>[
                    'body'=>['font'=>'sans','weight'=>'normal','color'=>'#f7f0e8','line_height'=>17],
                    'heading'=>['font'=>'serif','weight'=>'bold','color'=>'#fff8ef','line_height'=>11],
                    'caption'=>['font'=>'sans','weight'=>'bold','color'=>'#d9ae75','line_height'=>14],
                ],
            ],
            'velvet-plum'=>[
                'colors'=>['primary'=>'#f19ad0','secondary'=>'#a96bad','surface'=>'#1b1028','text'=>'#fff5fc','accent'=>'#ffb8df'],
                'text_styles'=>[
                    'body'=>['font'=>'sans','weight'=>'normal','color'=>'#f7eaf5','line_height'=>17],
                    'heading'=>['font'=>'serif','weight'=>'bold','color'=>'#fff5fc','line_height'=>11],
                    'caption'=>['font'=>'sans','weight'=>'bold','color'=>'#f19ad0','line_height'=>14],
                ],
            ],
            'midnight-teal'=>[
                'colors'=>['primary'=>'#6ce0d3','secondary'=>'#4a93a3','surface'=>'#071c2a','text'=>'#ecfffc','accent'=>'#8cf0e5'],
                'text_styles'=>[
                    'body'=>['font'=>'sans','weight'=>'normal','color'=>'#dff5f4','line_height'=>17],
                    'heading'=>['font'=>'sans','weight'=>'bold','color'=>'#f4fffe','line_height'=>11],
                    'caption'=>['font'=>'mono','weight'=>'bold','color'=>'#6ce0d3','line_height'=>14],
                ],
            ],
            'rose-ivory'=>[
                'colors'=>['primary'=>'#b76b80','secondary'=>'#d29aaa','surface'=>'#f5ebdf','text'=>'#3b2630','accent'=>'#944963'],
                'text_styles'=>[
                    'body'=>['font'=>'serif','weight'=>'normal','color'=>'#4c3540','line_height'=>17],
                    'heading'=>['font'=>'serif','weight'=>'bold','color'=>'#35202a','line_height'=>11],
                    'caption'=>['font'=>'sans','weight'=>'bold','color'=>'#944963','line_height'=>14],
                ],
            ],
            default=>throw new RuntimeException('Unknown brand style recipe.'),
        };
        return [
            'colors'=>GlobalColors::validate($values['colors']),
            'text_styles'=>GlobalTextStyles::validate($values['text_styles']),
        ];
    }

    /**
     * Replace both private drafts under one optimistic transaction.
     * Published snapshots and the active built-in theme remain untouched.
     */
    public function apply(string $id,int $colorsRevision,int $stylesRevision): void
    {
        if ($colorsRevision<1||$colorsRevision>=4294967295||$stylesRevision<1||$stylesRevision>=4294967295) {
            throw new RuntimeException('Invalid brand style revision.');
        }
        if (!GlobalColors::installed($this->pdo)||!GlobalTextStyles::installed($this->pdo)) {
            throw new RuntimeException('Apply the global color and text style migrations first.');
        }
        $preset=self::values($id);
        $colorsJson=json_encode($preset['colors'],JSON_THROW_ON_ERROR);
        $stylesJson=json_encode($preset['text_styles'],JSON_THROW_ON_ERROR);
        $this->pdo->beginTransaction();
        try {
            $colors=$this->pdo->query('SELECT revision FROM ac_global_colors WHERE id=1 FOR UPDATE')->fetchColumn();
            $styles=$this->pdo->query('SELECT revision FROM ac_global_text_styles WHERE id=1 FOR UPDATE')->fetchColumn();
            if ((int)$colors!==$colorsRevision||(int)$styles!==$stylesRevision) {
                throw new RuntimeException('Brand style drafts changed. Reload before applying a recipe.');
            }
            $q=$this->pdo->prepare('UPDATE ac_global_colors SET draft_json=?,revision=revision+1 WHERE id=1 AND revision=?');
            $q->execute([$colorsJson,$colorsRevision]);
            if ($q->rowCount()!==1) throw new RuntimeException('Global colors changed. Reload before applying a recipe.');
            $q=$this->pdo->prepare('UPDATE ac_global_text_styles SET draft_json=?,revision=revision+1 WHERE id=1 AND revision=?');
            $q->execute([$stylesJson,$stylesRevision]);
            if ($q->rowCount()!==1) throw new RuntimeException('Global styles changed. Reload before applying a recipe.');
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
