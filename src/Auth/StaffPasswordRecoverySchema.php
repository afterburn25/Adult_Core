<?php

declare(strict_types=1);

namespace AdultCore\Auth;

use AdultCore\Billing\BillingSchema;
use PDO;
use RuntimeException;

/** Additive MFA-bound privileged password recovery state. */
final class StaffPasswordRecoverySchema
{
    public const VERSION='m36_staff_mfa_password_recovery_v1';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        foreach ([StaffSchema::VERSION,BillingSchema::VERSION] as $required) {
            $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $q->execute([$required]);
            if ((int)$q->fetchColumn()!==1) {
                throw new RuntimeException('Apply staff and current release migrations before privileged recovery.');
            }
        }
        if (self::installed($pdo)) {
            self::verifyForward($pdo);
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_staff_password_resets (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            token_sha256 CHAR(64) NULL UNIQUE,
            issued_at DATETIME NULL,
            expires_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            FOREIGN KEY (user_id) REFERENCES ac_users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::verifyTable($pdo);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!self::installed($pdo)) throw new RuntimeException('Privileged recovery migration marker is missing.');
        self::verifyTable($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $pdo->exec('DROP TABLE IF EXISTS ac_staff_password_resets');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo) || self::tableCount($pdo)!==0) {
            throw new RuntimeException('Privileged recovery rollback is incomplete.');
        }
    }

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    private static function verifyTable(PDO $pdo):void
    {
        if (self::tableCount($pdo)!==1) throw new RuntimeException('Privileged recovery table is missing.');
        $q=$pdo->query("SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_staff_password_resets'");
        $columns=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $columns[(string)$row['COLUMN_NAME']]=$row;
        $expected=[
            'user_id'=>['bigint','NO',null],
            'token_sha256'=>['char','YES',64],
            'issued_at'=>['datetime','YES',null],
            'expires_at'=>['datetime','YES',null],
            'created_at'=>['datetime','NO',null],
        ];
        if (count($columns)!==count($expected)) throw new RuntimeException('Privileged recovery table shape is invalid.');
        foreach ($expected as $name=>[$type,$nullable,$length]) {
            $row=$columns[$name]??null;
            if (!is_array($row) || $row['DATA_TYPE']!==$type || $row['IS_NULLABLE']!==$nullable
                || ($length!==null && (int)$row['CHARACTER_MAXIMUM_LENGTH']!==$length)) {
                throw new RuntimeException('Privileged recovery table shape is invalid.');
            }
        }
        $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_staff_password_resets'")->fetchColumn();
        $primary=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_staff_password_resets'
                AND INDEX_NAME='PRIMARY' AND COLUMN_NAME='user_id' AND NON_UNIQUE=0")->fetchColumn();
        $unique=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_staff_password_resets'
                AND COLUMN_NAME='token_sha256' AND NON_UNIQUE=0")->fetchColumn();
        $foreign=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
            WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME='ac_staff_password_resets'
              AND k.COLUMN_NAME='user_id' AND k.REFERENCED_TABLE_NAME='ac_users'
              AND k.REFERENCED_COLUMN_NAME='id' AND r.DELETE_RULE='CASCADE'")->fetchColumn();
        if (strtolower((string)$engine)!=='innodb' || $primary!==1 || $unique!==1 || $foreign!==1) {
            throw new RuntimeException('Privileged recovery table indexes are invalid.');
        }
    }

    private static function tableCount(PDO $pdo):int
    {
        return (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_staff_password_resets'")->fetchColumn();
    }

    private static function requireIdle(PDO $pdo):void
    {
        if ($pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION) {
            throw new RuntimeException('Privileged recovery schema requires an idle exception-mode connection.');
        }
    }
}
