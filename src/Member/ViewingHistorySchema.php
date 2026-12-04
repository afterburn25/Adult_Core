<?php

declare(strict_types=1);

namespace AdultCore\Member;

use PDO;
use RuntimeException;

/** Optional, member-controlled recent-view state. */
final class ViewingHistorySchema
{
    public const VERSION='m38_member_viewing_history_v1';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $required=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $required->execute([MemberCollectionsSchema::VERSION]);
        if((int)$required->fetchColumn()!==1)throw new RuntimeException('Apply current release migrations before viewing history.');
        if(self::installed($pdo)){self::verifyForward($pdo);return;}
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_member_viewing_preferences (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            history_enabled TINYINT(1) NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL,
            FOREIGN KEY (user_id) REFERENCES ac_users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_member_viewing_history (
            user_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            viewed_at DATETIME NOT NULL,
            PRIMARY KEY (user_id,content_id),
            INDEX member_viewing_recent (user_id,viewed_at,content_id),
            FOREIGN KEY (user_id) REFERENCES ac_users(id) ON DELETE CASCADE,
            FOREIGN KEY (content_id) REFERENCES ac_content(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::verifyTables($pdo);
        $marker=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $marker->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(!self::installed($pdo))throw new RuntimeException('Viewing history migration marker is missing.');
        self::verifyTables($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $pdo->exec('DROP TABLE IF EXISTS ac_member_viewing_history');
        $pdo->exec('DROP TABLE IF EXISTS ac_member_viewing_preferences');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(self::installed($pdo)||self::tableCount($pdo)!==0)throw new RuntimeException('Viewing history rollback is incomplete.');
    }

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    private static function verifyTables(PDO $pdo):void
    {
        if(self::tableCount($pdo)!==2)throw new RuntimeException('Viewing history tables are missing.');
        $expected=[
            'ac_member_viewing_preferences'=>[
                'user_id'=>['bigint','NO'], 'history_enabled'=>['tinyint','NO'], 'updated_at'=>['datetime','NO'],
            ],
            'ac_member_viewing_history'=>[
                'user_id'=>['bigint','NO'], 'content_id'=>['bigint','NO'], 'viewed_at'=>['datetime','NO'],
            ],
        ];
        foreach($expected as $table=>$shape){
            $q=$pdo->prepare('SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);$columns=[];
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$columns[(string)$row['COLUMN_NAME']]=[$row['DATA_TYPE'],$row['IS_NULLABLE']];
            if(count($columns)!==count($shape))throw new RuntimeException('Viewing history table shape is invalid.');
            foreach($shape as $name=>$definition)if(($columns[$name]??null)!==$definition)throw new RuntimeException('Viewing history table shape is invalid.');
            $engine=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $engine->execute([$table]);if(strtolower((string)$engine->fetchColumn())!=='innodb')throw new RuntimeException('Viewing history storage engine is invalid.');
        }
        $recent=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_member_viewing_history' AND INDEX_NAME='member_viewing_recent'")->fetchColumn();
        $foreign=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME IN ('ac_member_viewing_preferences','ac_member_viewing_history') AND k.REFERENCED_TABLE_NAME IN ('ac_users','ac_content') AND r.DELETE_RULE='CASCADE'")->fetchColumn();
        if($recent!==3||$foreign!==3)throw new RuntimeException('Viewing history indexes are invalid.');
    }

    private static function tableCount(PDO $pdo):int
    {
        return (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('ac_member_viewing_preferences','ac_member_viewing_history')")->fetchColumn();
    }

    private static function requireIdle(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)throw new RuntimeException('Viewing history schema requires an idle exception-mode connection.');
    }
}
