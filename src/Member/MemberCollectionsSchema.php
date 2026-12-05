<?php

declare(strict_types=1);

namespace AdultCore\Member;

use AdultCore\Auth\StaffPasswordRecoverySchema;
use PDO;
use RuntimeException;

/** Member-owned saved-content references; never stores private content metadata. */
final class MemberCollectionsSchema
{
    public const VERSION='m37_member_favorites_collections_v1';

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!StaffPasswordRecoverySchema::installed($pdo)) {
            throw new RuntimeException('Apply the current release migrations before member collections.');
        }
        if (self::installed($pdo)) {
            self::verifyForward($pdo);
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_member_favorites (
            user_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (user_id,content_id),
            KEY idx_member_favorites_recent (user_id,created_at,content_id),
            FOREIGN KEY (user_id) REFERENCES ac_users(id) ON DELETE CASCADE,
            FOREIGN KEY (content_id) REFERENCES ac_content(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_member_collections (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(80) NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_member_collection_name (user_id,name),
            KEY idx_member_collections_recent (user_id,updated_at,id),
            FOREIGN KEY (user_id) REFERENCES ac_users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_member_collection_items (
            collection_id BIGINT UNSIGNED NOT NULL,
            content_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (collection_id,content_id),
            KEY idx_member_collection_items_recent (collection_id,created_at,content_id),
            FOREIGN KEY (collection_id) REFERENCES ac_member_collections(id) ON DELETE CASCADE,
            FOREIGN KEY (content_id) REFERENCES ac_content(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::verifyTables($pdo);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!self::installed($pdo)) throw new RuntimeException('Member collections migration marker is missing.');
        self::verifyTables($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $pdo->exec('DROP TABLE IF EXISTS ac_member_collection_items');
        $pdo->exec('DROP TABLE IF EXISTS ac_member_collections');
        $pdo->exec('DROP TABLE IF EXISTS ac_member_favorites');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo) || self::tableCount($pdo)!==0) {
            throw new RuntimeException('Member collections rollback is incomplete.');
        }
    }

    private static function verifyTables(PDO $pdo):void
    {
        if (self::tableCount($pdo)!==3) throw new RuntimeException('Member collections tables are missing.');
        $expected=[
            'ac_member_favorites'=>['user_id','content_id','created_at'],
            'ac_member_collections'=>['id','user_id','name','created_at','updated_at'],
            'ac_member_collection_items'=>['collection_id','content_id','created_at'],
        ];
        foreach ($expected as $table=>$columns) {
            $q=$pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
            $q->execute([$table]);
            if ($q->fetchAll(PDO::FETCH_COLUMN)!==$columns) {
                throw new RuntimeException('Member collections table shape is invalid.');
            }
            $engine=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $engine->execute([$table]);
            if (strtolower((string)$engine->fetchColumn())!=='innodb') {
                throw new RuntimeException('Member collections table engine is invalid.');
            }
        }
        $foreign=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
            WHERE k.TABLE_SCHEMA=DATABASE()
              AND k.TABLE_NAME IN ('ac_member_favorites','ac_member_collections','ac_member_collection_items')
              AND k.REFERENCED_TABLE_NAME IS NOT NULL AND r.DELETE_RULE='CASCADE'")->fetchColumn();
        $primary=(int)$pdo->query("SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE()
              AND TABLE_NAME IN ('ac_member_favorites','ac_member_collections','ac_member_collection_items')
              AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0")->fetchColumn();
        $unique=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_member_collections'
              AND INDEX_NAME='uq_member_collection_name' AND NON_UNIQUE=0")->fetchColumn();
        if ($foreign!==5 || $primary!==3 || $unique!==2) {
            throw new RuntimeException('Member collections indexes are invalid.');
        }
    }

    private static function tableCount(PDO $pdo):int
    {
        return (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
              ('ac_member_favorites','ac_member_collections','ac_member_collection_items')")->fetchColumn();
    }

    private static function requireIdle(PDO $pdo):void
    {
        if ($pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION) {
            throw new RuntimeException('Member collections schema requires an idle exception-mode connection.');
        }
    }
}
