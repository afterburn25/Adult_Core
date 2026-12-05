<?php

declare(strict_types=1);

namespace AdultCore\Media;

use AdultCore\Theme\ThemeCustomizationSchema;
use PDO;
use RuntimeException;

/** Additive schedule custody; publication authority remains ModerationRepository. */
final class ContentScheduleSchema
{
    public const VERSION='m41_content_scheduled_publication_v1';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([ThemeCustomizationSchema::VERSION]);
        if ((int)$q->fetchColumn()!==1) {
            throw new RuntimeException('Apply current release schemas before scheduled publication.');
        }
        if (self::installed($pdo)) {self::verifyForward($pdo);return;}
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_content_schedules (
            content_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            status VARCHAR(16) NOT NULL,
            scheduled_at DATETIME NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            expected_title_sha256 CHAR(64) NOT NULL,
            visibility VARCHAR(16) NOT NULL,
            note VARCHAR(500) NOT NULL,
            claim_token CHAR(64) NULL,
            attempts SMALLINT UNSIGNED NOT NULL,
            last_error VARCHAR(64) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            completed_at DATETIME NULL,
            INDEX content_schedule_due (status,scheduled_at),
            INDEX content_schedule_actor (actor_id,status),
            CONSTRAINT content_schedule_content FOREIGN KEY (content_id) REFERENCES ac_content(id),
            CONSTRAINT content_schedule_actor_fk FOREIGN KEY (actor_id) REFERENCES ac_users(id),
            CONSTRAINT content_schedule_status CHECK (status IN ('scheduled','processing','published','failed','cancelled')),
            CONSTRAINT content_schedule_visibility CHECK (visibility IN ('members','paid')),
            CONSTRAINT content_schedule_attempts CHECK (attempts<=5)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::verifyTable($pdo);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!self::installed($pdo)) throw new RuntimeException('Scheduled publication migration marker is missing.');
        self::verifyTable($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        $pdo->exec('DROP TABLE IF EXISTS ac_content_schedules');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo)||self::tableCount($pdo)!==0) {
            throw new RuntimeException('Scheduled publication rollback is incomplete.');
        }
    }

    public static function installed(PDO $pdo):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        return (int)$q->fetchColumn()===1;
    }

    private static function verifyTable(PDO $pdo):void
    {
        if (self::tableCount($pdo)!==1) throw new RuntimeException('Scheduled publication table is missing.');
        $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_content_schedules'")->fetchColumn();
        if (strtolower((string)$engine)!=='innodb') throw new RuntimeException('Scheduled publication table engine is invalid.');
        $expected=[
            'content_id'=>['bigint','NO',null],'revision'=>['int','NO',null],
            'status'=>['varchar','NO',16],'scheduled_at'=>['datetime','NO',null],
            'actor_id'=>['bigint','NO',null],'expected_title_sha256'=>['char','NO',64],
            'visibility'=>['varchar','NO',16],'note'=>['varchar','NO',500],
            'claim_token'=>['char','YES',64],'attempts'=>['smallint','NO',null],
            'last_error'=>['varchar','YES',64],'created_at'=>['datetime','NO',null],
            'updated_at'=>['datetime','NO',null],'completed_at'=>['datetime','YES',null],
        ];
        $q=$pdo->query("SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_content_schedules'");
        $actual=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$actual[(string)$row['COLUMN_NAME']]=$row;
        if(count($actual)!==count($expected))throw new RuntimeException('Scheduled publication table shape is invalid.');
        foreach($expected as $name=>[$type,$nullable,$length]){
            $row=$actual[$name]??null;
            if(!is_array($row)||$row['DATA_TYPE']!==$type||$row['IS_NULLABLE']!==$nullable
                ||($length!==null&&(int)$row['CHARACTER_MAXIMUM_LENGTH']!==$length))
                throw new RuntimeException('Scheduled publication table shape is invalid.');
        }
        foreach([['PRIMARY','content_id',0],['content_schedule_due','status',1],
            ['content_schedule_due','scheduled_at',1],['content_schedule_actor','actor_id',1]] as [$index,$column,$nonUnique]){
            $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND COLUMN_NAME=? AND NON_UNIQUE=?');
            $q->execute(['ac_content_schedules',$index,$column,$nonUnique]);
            if((int)$q->fetchColumn()!==1)throw new RuntimeException('Scheduled publication indexes are invalid.');
        }
    }

    private static function tableCount(PDO $pdo):int
    {$q=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_content_schedules'");return (int)$q->fetchColumn();}
    private static function requireIdle(PDO $pdo):void
    {if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)throw new RuntimeException('Scheduled publication schema requires an idle exception-mode connection.');}
}
