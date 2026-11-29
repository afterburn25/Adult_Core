<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

final class GlobalTextStyles
{
    public const VERSION='m_global_text_styles_v1';
    public const KEYS=['body','heading','caption'];

    public function __construct(private readonly PDO $pdo) {}

    public static function defaults(): array
    {
        return [
            'body'=>['font'=>'sans','weight'=>'normal','color'=>'inherit','line_height'=>16],
            'heading'=>['font'=>'serif','weight'=>'bold','color'=>'inherit','line_height'=>12],
            'caption'=>['font'=>'sans','weight'=>'medium','color'=>'inherit','line_height'=>14]
        ];
    }

    public static function validate(mixed $value): array
    {
        if (!is_array($value)||count($value)!==3||array_diff(self::KEYS,array_keys($value))!==[]) {
            throw new RuntimeException('Invalid global style set.');
        }
        $result=[];
        foreach (self::KEYS as $key) {
            $s=$value[$key];
            if (!is_array($s)||count($s)!==4||array_diff(['font','weight','color','line_height'],array_keys($s))!==[]
                ||!in_array($s['font'],['inherit','sans','serif','mono'],true)
                ||!in_array($s['weight'],VisualLayout::WEIGHTS,true)
                ||!is_string($s['color'])||($s['color']!=='inherit'&&preg_match('/^#[0-9a-fA-F]{6}$/D',$s['color'])!==1)
                ||!is_int($s['line_height'])||$s['line_height']<10||$s['line_height']>22) {
                throw new RuntimeException('Invalid global text style.');
            }
            $result[$key]=['font'=>$s['font'],'weight'=>$s['weight'],'color'=>strtolower($s['color']),'line_height'=>$s['line_height']];
        }
        return $result;
    }

    public static function installed(PDO $pdo): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_global_text_styles (
            id TINYINT UNSIGNED PRIMARY KEY, revision INT UNSIGNED NOT NULL,
            draft_json TEXT NOT NULL, published_revision INT UNSIGNED NULL, published_json TEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_global_text_styles(id,revision,draft_json) VALUES (1,1,?)');
        $q->execute([json_encode(self::defaults(),JSON_THROW_ON_ERROR)]);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    private static function decode(string $json): array
    {
        if (strlen($json)>4096) throw new RuntimeException('Global styles exceed size limit.');
        return self::validate(json_decode($json,true,8,JSON_THROW_ON_ERROR));
    }

    public function load(): array
    {
        if (!self::installed($this->pdo)) throw new RuntimeException('Apply global text style migration first.');
        $row=$this->pdo->query('SELECT revision,draft_json,published_revision FROM ac_global_text_styles WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Missing global style record.');
        return ['revision'=>(int)$row['revision'],'styles'=>self::decode($row['draft_json']),
            'published_revision'=>$row['published_revision']===null?null:(int)$row['published_revision']];
    }

    public function published(): array
    {
        if (!self::installed($this->pdo)) return self::defaults();
        $raw=$this->pdo->query('SELECT published_json FROM ac_global_text_styles WHERE id=1')->fetchColumn();
        return is_string($raw)?self::decode($raw):self::defaults();
    }

    public function save(array $styles,int $revision): void
    {
        $this->load();
        if ($revision<1||$revision>=4294967295) throw new RuntimeException('Invalid global style revision.');
        $json=json_encode(self::validate($styles),JSON_THROW_ON_ERROR);
        $q=$this->pdo->prepare('UPDATE ac_global_text_styles SET draft_json=?,revision=revision+1 WHERE id=1 AND revision=?');
        $q->execute([$json,$revision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Global styles changed. Reload before saving.');
    }

    public function publish(int $revision): void
    {
        $this->load();
        $this->pdo->beginTransaction();
        try {
            $row=$this->pdo->query('SELECT revision,draft_json FROM ac_global_text_styles WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$revision) throw new RuntimeException('Global styles changed. Reload before publishing.');
            self::decode($row['draft_json']);
            $q=$this->pdo->prepare('UPDATE ac_global_text_styles SET published_revision=revision,published_json=draft_json WHERE id=1');
            $q->execute();
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public static function css(array $styles): string
    {
        $fonts=['inherit'=>'inherit','sans'=>'system-ui,sans-serif','serif'=>'Georgia,serif','mono'=>'monospace'];
        $weights=['normal'=>400,'medium'=>500,'bold'=>700];
        $rules=[];
        foreach (self::validate($styles) as $key=>$s) {
            $rules[]='.structured-text.vl-global-text-'.$key.'{font-family:'.$fonts[$s['font']]
                .';font-weight:'.$weights[$s['weight']].';color:'.$s['color'].';line-height:'.($s['line_height']/10).'}';
        }
        return implode("\n",$rules);
    }
}
