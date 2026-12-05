<?php

declare(strict_types=1);

namespace AdultCore\Design;

use AdultCore\Media\ContentScheduleSchema;
use PDO;
use RuntimeException;

/** Additive draft settings/history for the existing visual-navigation authority. */
final class GlobalNavigationSchema
{
    public const VERSION='m42_global_navigation_builder_v1';
    private const DEFAULT_SETTINGS='{"format":"adult-core-global-navigation-v1","signin":{"visible":true,"label":"Sign in"},"membership":{"visible":true,"label":"Get access"},"member":{"visible":true,"label":"Member account"},"desktop":{"layout":"balanced","density":"comfortable"},"mobile":{"layout":"scroll","actions":"inline"},"position":"standard","sticky":false,"transparent":false}';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!ContentScheduleSchema::installed($pdo)||!VisualNavigation::installed($pdo)) {
            throw new RuntimeException('Apply current release and visual navigation schemas first.');
        }
        if (self::installed($pdo)) {self::verifyForward($pdo);return;}
        if (!self::columnExists($pdo,'settings_json')) {
            $pdo->exec('ALTER TABLE ac_visual_navigation ADD COLUMN settings_json MEDIUMTEXT NULL AFTER menu_json');
        }
        if (!self::columnExists($pdo,'published_settings_json')) {
            $pdo->exec('ALTER TABLE ac_visual_navigation ADD COLUMN published_settings_json MEDIUMTEXT NULL AFTER published_json');
        }
        if (!self::columnExists($pdo,'updated_at')) {
            $pdo->exec('ALTER TABLE ac_visual_navigation ADD COLUMN updated_at DATETIME NULL AFTER published_settings_json');
        }
        $default=$pdo->quote(self::DEFAULT_SETTINGS);
        $pdo->exec("UPDATE ac_visual_navigation SET settings_json=$default WHERE settings_json IS NULL");
        $pdo->exec('UPDATE ac_visual_navigation SET updated_at=UTC_TIMESTAMP() WHERE updated_at IS NULL');
        $pdo->exec('ALTER TABLE ac_visual_navigation MODIFY settings_json MEDIUMTEXT NOT NULL, MODIFY updated_at DATETIME NOT NULL');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_visual_navigation_history (
            revision INT UNSIGNED NOT NULL PRIMARY KEY,
            menu_json MEDIUMTEXT NOT NULL,
            settings_json MEDIUMTEXT NOT NULL,
            saved_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec('INSERT IGNORE INTO ac_visual_navigation_history(revision,menu_json,settings_json,saved_at)
            SELECT revision,menu_json,settings_json,updated_at FROM ac_visual_navigation WHERE id=1');
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!self::installed($pdo)||self::tableCount($pdo,'ac_visual_navigation_history')!==1) {
            throw new RuntimeException('Global navigation builder schema is incomplete.');
        }
        foreach (['settings_json'=>'NO','published_settings_json'=>'YES','updated_at'=>'NO'] as $column=>$nullable) {
            $q=$pdo->prepare('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
            $q->execute(['ac_visual_navigation',$column]);
            if ($q->fetchColumn()!==$nullable) throw new RuntimeException('Global navigation builder columns are invalid.');
        }
        $columns=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_visual_navigation_history'")->fetchColumn();
        if ((int)$columns!==4) throw new RuntimeException('Global navigation history shape is invalid.');
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo)) self::requireLegacyCompatible($pdo);
        $pdo->exec('DROP TABLE IF EXISTS ac_visual_navigation_history');
        foreach (['updated_at','published_settings_json','settings_json'] as $column) {
            if (self::columnExists($pdo,$column)) $pdo->exec('ALTER TABLE ac_visual_navigation DROP COLUMN '.$column);
        }
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo)||self::tableCount($pdo,'ac_visual_navigation_history')!==0) {
            throw new RuntimeException('Global navigation builder rollback is incomplete.');
        }
        foreach (['settings_json','published_settings_json','updated_at'] as $column) {
            if (self::columnExists($pdo,$column)) throw new RuntimeException('Global navigation builder rollback left columns behind.');
        }
    }

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    private static function requireLegacyCompatible(PDO $pdo):void
    {
        $row=$pdo->query('SELECT menu_json,published_json,settings_json,published_settings_json FROM ac_visual_navigation WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new RuntimeException('Global navigation record is missing.');
        foreach (['menu_json','published_json'] as $key) {
            if ($row[$key]===null) continue;
            try {$items=json_decode((string)$row[$key],true,8,JSON_THROW_ON_ERROR);} catch (\JsonException) {throw new RuntimeException('Global navigation cannot be rolled back safely.');}
            if (!is_array($items)) throw new RuntimeException('Global navigation cannot be rolled back safely.');
            foreach ($items as $item) if (!is_array($item)||isset($item['url'])||(($item['type']??'internal')!=='internal')) {
                throw new RuntimeException('Remove external navigation links before rolling back.');
            }
        }
        foreach (['settings_json','published_settings_json'] as $key) {
            if ($row[$key]!==null&&(string)$row[$key]!==self::DEFAULT_SETTINGS) {
                throw new RuntimeException('Restore default navigation presentation before rolling back.');
            }
        }
    }

    private static function columnExists(PDO $pdo,string $column):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $q->execute(['ac_visual_navigation',$column]);return (int)$q->fetchColumn()===1;
    }

    private static function tableCount(PDO $pdo,string $table):int
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);return (int)$q->fetchColumn();
    }

    private static function requireIdle(PDO $pdo):void
    {
        if ($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION) {
            throw new RuntimeException('Global navigation schema requires an idle exception-mode connection.');
        }
    }
}
