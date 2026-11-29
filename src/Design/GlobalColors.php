<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;
use Throwable;

final class GlobalColors
{
    public const VERSION='m_global_colors_v1';
    public const KEYS=['primary','secondary','surface','text','accent'];

    public function __construct(private readonly PDO $pdo) {}

    public static function defaults(): array
    {
        return ['primary'=>'#d9ae75','secondary'=>'#b76b80','surface'=>'#17131b','text'=>'#f6f5fc','accent'=>'#a78bfa'];
    }

    public static function validate(mixed $value): array
    {
        if (!is_array($value)||count($value)!==count(self::KEYS)||array_diff(self::KEYS,array_keys($value))!==[]) {
            throw new RuntimeException('Invalid global color palette.');
        }
        $result=[];
        foreach (self::KEYS as $key) {
            if (!is_string($value[$key])||preg_match('/^#[0-9a-fA-F]{6}$/D',$value[$key])!==1) {
                throw new RuntimeException('Invalid global palette color.');
            }
            $result[$key]=strtolower($value[$key]);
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
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_global_colors (
            id TINYINT UNSIGNED PRIMARY KEY, revision INT UNSIGNED NOT NULL,
            draft_json TEXT NOT NULL, published_revision INT UNSIGNED NULL, published_json TEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare('INSERT IGNORE INTO ac_global_colors(id,revision,draft_json) VALUES (1,1,?)');
        $q->execute([json_encode(self::defaults(),JSON_THROW_ON_ERROR)]);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
    }

    private static function decode(string $json): array
    {
        if (strlen($json)>4096) throw new RuntimeException('Global colors exceed size limit.');
        return self::validate(json_decode($json,true,8,JSON_THROW_ON_ERROR));
    }

    public function load(): array
    {
        if (!self::installed($this->pdo)) throw new RuntimeException('Apply global text style migration first.');
        $row=$this->pdo->query('SELECT revision,draft_json,published_revision FROM ac_global_colors WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Missing global color record.');
        return ['revision'=>(int)$row['revision'],'styles'=>self::decode($row['draft_json']),
            'published_revision'=>$row['published_revision']===null?null:(int)$row['published_revision']];
    }

    public function published(): array
    {
        if (!self::installed($this->pdo)) return self::defaults();
        $raw=$this->pdo->query('SELECT published_json FROM ac_global_colors WHERE id=1')->fetchColumn();
        return is_string($raw)?self::decode($raw):self::defaults();
    }

    public function save(array $styles,int $revision): void
    {
        $this->load();
        if ($revision<1||$revision>=4294967295) throw new RuntimeException('Invalid global color revision.');
        $json=json_encode(self::validate($styles),JSON_THROW_ON_ERROR);
        $q=$this->pdo->prepare('UPDATE ac_global_colors SET draft_json=?,revision=revision+1 WHERE id=1 AND revision=?');
        $q->execute([$json,$revision]);
        if ($q->rowCount()!==1) throw new RuntimeException('Global colors changed. Reload before saving.');
    }

    public function publish(int $revision): void
    {
        $this->load();
        $this->pdo->beginTransaction();
        try {
            $row=$this->pdo->query('SELECT revision,draft_json FROM ac_global_colors WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)||(int)$row['revision']!==$revision) throw new RuntimeException('Global colors changed. Reload before publishing.');
            self::decode($row['draft_json']);
            $q=$this->pdo->prepare('UPDATE ac_global_colors SET published_revision=revision,published_json=draft_json WHERE id=1');
            $q->execute();
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public static function css(array $styles): string
    {
        $rules=[];
        foreach (self::validate($styles) as $key=>$color) {
            $rules[]='.structured-row.vl-global-bg-'.$key.'{background-color:'.$color.'}';
            $rules[]='.structured-text.vl-global-color-'.$key.'{color:'.$color.'}';
        }
        return implode("\n",$rules);
    }
}
