<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/**
 * Candidate additive journal schema. Deliberately not registered in install
 * or upgrade yet: no production caller may create retirement records until
 * the complete retirement/recovery lifecycle and migration are qualified.
 */
final class DesignImageRetirementJournalSchema
{
    public const TABLE='ac_design_image_retirements';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([DesignSchema::VERSION]);
        if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Design Image schema is required.');
        // No FK to the active asset: recovery evidence must survive a future
        // intentional removal of its active row.
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_design_image_retirements (
            asset_id BIGINT UNSIGNED NOT NULL,
            cycle INT UNSIGNED NOT NULL,
            record_json TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            restored_at DATETIME NULL,
            PRIMARY KEY(asset_id,cycle)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::verify($pdo);
    }

    public static function verify(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $q=$pdo->query("SELECT ENGINE,TABLE_TYPE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_design_image_retirements'");
        $table=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($table)||strtolower((string)$table['ENGINE'])!=='innodb'||$table['TABLE_TYPE']!=='BASE TABLE') {
            throw new RuntimeException('Invalid retirement journal table.');
        }
        $q=$pdo->query("SELECT COLUMN_NAME,DATA_TYPE,COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_design_image_retirements'");
        $columns=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $columns[$row['COLUMN_NAME']]=$row;
        $expected=['asset_id'=>'bigint','cycle'=>'int','record_json'=>'text','created_at'=>'datetime','restored_at'=>'datetime'];
        if (count($columns)!==count($expected)) throw new RuntimeException('Invalid retirement journal columns.');
        foreach ($expected as $name=>$type) {
            $row=$columns[$name]??null;
            if (!is_array($row)||$row['DATA_TYPE']!==$type||$row['IS_NULLABLE']!==($name==='restored_at'?'YES':'NO')
                ||(in_array($name,['asset_id','cycle'],true)&&!str_contains(strtolower((string)$row['COLUMN_TYPE']),'unsigned'))) {
                throw new RuntimeException('Invalid retirement journal column.');
            }
        }
        $q=$pdo->query("SELECT COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_design_image_retirements' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");
        $keys=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($keys)!==2||$keys[0]['COLUMN_NAME']!=='asset_id'||$keys[1]['COLUMN_NAME']!=='cycle'
            ||(int)$keys[0]['NON_UNIQUE']!==0||(int)$keys[1]['NON_UNIQUE']!==0) {
            throw new RuntimeException('Invalid retirement journal primary key.');
        }
    }

    private static function requireIdle(PDO $pdo):void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION||$pdo->inTransaction()) {
            throw new RuntimeException('Retirement journal schema requires an idle installed database.');
        }
    }
}
