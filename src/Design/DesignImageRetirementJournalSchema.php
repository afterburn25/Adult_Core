<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use RuntimeException;

/** Additive, retained custody for numbered Design Image retirement records. */
final class DesignImageRetirementJournalSchema
{
    public const VERSION = 'm47_design_image_retirement_journal_v1';
    public const TABLE='ac_design_image_retirements';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!self::hasMigration($pdo, DesignSchema::VERSION)) {
            throw new RuntimeException('Design Image schema is required.');
        }
        if (self::installed($pdo)) {
            self::verifyForward($pdo);
            return;
        }
        if (self::tableExists($pdo)) {
            // An interrupted migration can leave a canonical empty table.
            // Never adopt records created outside the registered migration.
            self::verifyTable($pdo);
            self::requireEmptyJournal($pdo);
        }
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
        self::verifyTable($pdo);
        $q = $pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function installed(PDO $pdo): bool
    {
        return self::hasMigration($pdo, self::VERSION);
    }

    public static function verifyForward(PDO $pdo): void
    {
        self::requireIdle($pdo);
        if (!self::installed($pdo)) {
            throw new RuntimeException('Design Image retirement migration marker is missing.');
        }
        self::verifyTable($pdo);
    }

    public static function verify(PDO $pdo): void
    {
        self::verifyForward($pdo);
    }

    public static function rollback(PDO $pdo): void
    {
        self::requireIdle($pdo);
        if (self::tableExists($pdo)) {
            self::verifyTable($pdo);
            self::requireEmptyJournal($pdo);
            $pdo->exec('DROP TABLE ac_design_image_retirements');
        }
        $q = $pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo): void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo) || self::tableExists($pdo)) {
            throw new RuntimeException('Design Image retirement migration rollback is incomplete.');
        }
    }

    private static function verifyTable(PDO $pdo): void
    {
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
        $foreignKeys = $pdo->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_design_image_retirements'
              AND CONSTRAINT_TYPE='FOREIGN KEY' LIMIT 1")->fetchColumn();
        if ($foreignKeys !== false) {
            throw new RuntimeException('Retirement records must remain independent of active asset rows.');
        }
    }

    private static function hasMigration(PDO $pdo, string $version): bool
    {
        $q = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([$version]);
        return (int) $q->fetchColumn() === 1;
    }

    private static function tableExists(PDO $pdo): bool
    {
        return $pdo->query("SELECT 1 FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_design_image_retirements' LIMIT 1")->fetchColumn() !== false;
    }

    private static function requireEmptyJournal(PDO $pdo): void
    {
        if ($pdo->query('SELECT 1 FROM ac_design_image_retirements LIMIT 1')->fetchColumn() !== false) {
            throw new RuntimeException('A populated retirement journal requires preservation.');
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
