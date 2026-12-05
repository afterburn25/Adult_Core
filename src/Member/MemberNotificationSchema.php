<?php

declare(strict_types=1);

namespace AdultCore\Member;

use PDO;
use RuntimeException;

/** Additive, site-local on-site notification preferences and publication events. */
final class MemberNotificationSchema
{
    public const VERSION='m39_member_onsite_notifications_v1';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        foreach ([MemberProfileSchema::VERSION,ViewingHistorySchema::VERSION] as $required) {
            $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $q->execute([$required]);
            if ((int)$q->fetchColumn()!==1) {
                throw new RuntimeException('Apply current member and release schemas before on-site notifications.');
            }
        }
        if (self::installed($pdo)) {
            self::verifyForward($pdo);
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_member_content_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            content_id BIGINT UNSIGNED NOT NULL,
            event_type VARCHAR(16) NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX ix_member_content_events_content (content_id,id),
            FOREIGN KEY (content_id) REFERENCES ac_content(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_member_notification_preferences (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            new_content_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_seen_event_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            updated_at DATETIME NOT NULL,
            FOREIGN KEY (user_id) REFERENCES ac_users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::verifyTables($pdo);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!self::installed($pdo)) throw new RuntimeException('Member notification migration marker is missing.');
        self::verifyTables($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $pdo->exec('DROP TABLE IF EXISTS ac_member_notification_preferences');
        $pdo->exec('DROP TABLE IF EXISTS ac_member_content_events');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo) || self::tableCount($pdo,'ac_member_notification_preferences')!==0
            || self::tableCount($pdo,'ac_member_content_events')!==0) {
            throw new RuntimeException('Member notification rollback is incomplete.');
        }
    }

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    private static function verifyTables(PDO $pdo):void
    {
        foreach (['ac_member_content_events','ac_member_notification_preferences'] as $table) {
            if (self::tableCount($pdo,$table)!==1) {
                throw new RuntimeException('Member notification table is missing.');
            }
            $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=".$pdo->quote($table))->fetchColumn();
            if (strtolower((string)$engine)!=='innodb') {
                throw new RuntimeException('Member notification table engine is invalid.');
            }
        }
        $events=self::columns($pdo,'ac_member_content_events');
        self::requireColumns($events,[
            'id'=>['bigint','NO',null],
            'content_id'=>['bigint','NO',null],
            'event_type'=>['varchar','NO',16],
            'created_at'=>['datetime','NO',null],
        ]);
        $preferences=self::columns($pdo,'ac_member_notification_preferences');
        self::requireColumns($preferences,[
            'user_id'=>['bigint','NO',null],
            'new_content_enabled'=>['tinyint','NO',null],
            'last_seen_event_id'=>['bigint','NO',null],
            'revision'=>['int','NO',null],
            'updated_at'=>['datetime','NO',null],
        ]);
        $eventPrimary=self::indexCount($pdo,'ac_member_content_events','PRIMARY','id',0);
        $preferencePrimary=self::indexCount($pdo,'ac_member_notification_preferences','PRIMARY','user_id',0);
        $eventForeign=self::foreignCount($pdo,'ac_member_content_events','content_id','ac_content','id','RESTRICT');
        $preferenceForeign=self::foreignCount($pdo,'ac_member_notification_preferences','user_id','ac_users','id','CASCADE');
        if ($eventPrimary!==1 || $preferencePrimary!==1 || $eventForeign!==1 || $preferenceForeign!==1) {
            throw new RuntimeException('Member notification indexes are invalid.');
        }
    }

    /** @return array<string,array<string,mixed>> */
    private static function columns(PDO $pdo,string $table):array
    {
        $q=$pdo->prepare('SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        $columns=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $columns[(string)$row['COLUMN_NAME']]=$row;
        return $columns;
    }

    /** @param array<string,array<string,mixed>> $actual @param array<string,array{string,string,?int}> $expected */
    private static function requireColumns(array $actual,array $expected):void
    {
        if (count($actual)!==count($expected)) throw new RuntimeException('Member notification table shape is invalid.');
        foreach ($expected as $name=>[$type,$nullable,$length]) {
            $row=$actual[$name]??null;
            if (!is_array($row) || $row['DATA_TYPE']!==$type || $row['IS_NULLABLE']!==$nullable
                || ($length!==null && (int)$row['CHARACTER_MAXIMUM_LENGTH']!==$length)) {
                throw new RuntimeException('Member notification table shape is invalid.');
            }
        }
    }

    private static function tableCount(PDO $pdo,string $table):int
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        return (int)$q->fetchColumn();
    }

    private static function indexCount(PDO $pdo,string $table,string $index,string $column,int $nonUnique):int
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND COLUMN_NAME=? AND NON_UNIQUE=?');
        $q->execute([$table,$index,$column,$nonUnique]);
        return (int)$q->fetchColumn();
    }

    private static function foreignCount(PDO $pdo,string $table,string $column,string $target,string $targetColumn,string $deleteRule):int
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
            WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? AND k.COLUMN_NAME=?
              AND k.REFERENCED_TABLE_NAME=? AND k.REFERENCED_COLUMN_NAME=? AND r.DELETE_RULE=?');
        $q->execute([$table,$column,$target,$targetColumn,$deleteRule]);
        return (int)$q->fetchColumn();
    }

    private static function requireIdle(PDO $pdo):void
    {
        if ($pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION) {
            throw new RuntimeException('Member notification schema requires an idle exception-mode connection.');
        }
    }
}
