<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use AdultCore\Design\DesignSchema;
use AdultCore\Member\MemberNotificationSchema;
use PDO;
use RuntimeException;

/** Additive storage for private theme drafts, immutable publication snapshots and history. */
final class ThemeCustomizationSchema
{
    public const VERSION='m40_theme_customization_persistence_v1';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        foreach ([DesignSchema::VERSION,MemberNotificationSchema::VERSION] as $required) {
            $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');$q->execute([$required]);
            if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Apply current design and release schemas before theme customization persistence.');
        }
        if (self::installed($pdo)) {self::verifyForward($pdo);return;}
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_theme_customizations (
            theme_id VARCHAR(64) NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            draft_json MEDIUMTEXT NOT NULL,
            published_revision INT UNSIGNED NULL,
            published_json MEDIUMTEXT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_theme_customization_history (
            theme_id VARCHAR(64) NOT NULL,
            revision INT UNSIGNED NOT NULL,
            customization_json MEDIUMTEXT NOT NULL,
            saved_at DATETIME NOT NULL,
            PRIMARY KEY(theme_id,revision)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::verifyTables($pdo);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');$q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!self::installed($pdo)) throw new RuntimeException('Theme customization migration marker is missing.');
        self::verifyTables($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $pdo->exec('DROP TABLE IF EXISTS ac_theme_customization_history');
        $pdo->exec('DROP TABLE IF EXISTS ac_theme_customizations');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo)||self::tableCount($pdo,'ac_theme_customizations')!==0
            ||self::tableCount($pdo,'ac_theme_customization_history')!==0) {
            throw new RuntimeException('Theme customization rollback is incomplete.');
        }
    }

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    private static function verifyTables(PDO $pdo):void
    {
        $expected=[
            'ac_theme_customizations'=>[
                'theme_id'=>['varchar','NO',64],'revision'=>['int','NO',null],'draft_json'=>['mediumtext','NO',null],
                'published_revision'=>['int','YES',null],'published_json'=>['mediumtext','YES',null],'updated_at'=>['datetime','NO',null],
            ],
            'ac_theme_customization_history'=>[
                'theme_id'=>['varchar','NO',64],'revision'=>['int','NO',null],
                'customization_json'=>['mediumtext','NO',null],'saved_at'=>['datetime','NO',null],
            ],
        ];
        foreach ($expected as $table=>$columns) {
            if (self::tableCount($pdo,$table)!==1) throw new RuntimeException('Theme customization table is missing.');
            $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=".$pdo->quote($table))->fetchColumn();
            if (strtolower((string)$engine)!=='innodb') throw new RuntimeException('Theme customization table engine is invalid.');
            $actual=self::columns($pdo,$table);
            if (count($actual)!==count($columns)) throw new RuntimeException('Theme customization table shape is invalid.');
            foreach ($columns as $name=>[$type,$nullable,$length]) {
                $row=$actual[$name]??null;
                if (!is_array($row)||$row['DATA_TYPE']!==$type||$row['IS_NULLABLE']!==$nullable
                    ||($length!==null&&(int)$row['CHARACTER_MAXIMUM_LENGTH']!==$length)) {
                    throw new RuntimeException('Theme customization table shape is invalid.');
                }
            }
        }
        if (self::indexCount($pdo,'ac_theme_customizations','PRIMARY','theme_id',0)!==1
            ||self::indexCount($pdo,'ac_theme_customization_history','PRIMARY','theme_id',0)!==1
            ||self::indexCount($pdo,'ac_theme_customization_history','PRIMARY','revision',0)!==1) {
            throw new RuntimeException('Theme customization indexes are invalid.');
        }
    }

    /** @return array<string,array<string,mixed>> */
    private static function columns(PDO $pdo,string $table):array
    {
        $q=$pdo->prepare('SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);$columns=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $columns[(string)$row['COLUMN_NAME']]=$row;
        return $columns;
    }
    private static function tableCount(PDO $pdo,string $table):int
    {$q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$table]);return (int)$q->fetchColumn();}
    private static function indexCount(PDO $pdo,string $table,string $index,string $column,int $nonUnique):int
    {$q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND COLUMN_NAME=? AND NON_UNIQUE=?');$q->execute([$table,$index,$column,$nonUnique]);return (int)$q->fetchColumn();}
    private static function requireIdle(PDO $pdo):void
    {if ($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION) throw new RuntimeException('Theme customization schema requires an idle exception-mode connection.');}
}
