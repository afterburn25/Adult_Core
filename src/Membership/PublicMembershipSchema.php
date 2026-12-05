<?php

declare(strict_types=1);

namespace AdultCore\Membership;

use AdultCore\Design\GlobalNavigationSchema;
use PDO;
use RuntimeException;

/** Additive private draft plus explicit public tier-name snapshot custody. */
final class PublicMembershipSchema
{
    public const VERSION='m43_public_membership_snapshot_v1';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!GlobalNavigationSchema::installed($pdo)||!self::migrationInstalled($pdo,MembershipSchema::VERSION)) {
            throw new RuntimeException('Apply current release and membership schemas first.');
        }
        if (self::installed($pdo)) {self::verifyForward($pdo);return;}
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_public_membership (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            draft_json TEXT NOT NULL,
            published_revision INT UNSIGNED NULL,
            published_json TEXT NULL,
            updated_at DATETIME NOT NULL,
            published_at DATETIME NULL,
            CONSTRAINT public_membership_singleton CHECK (id=1),
            CONSTRAINT public_membership_publication_tuple CHECK (
                (published_revision IS NULL AND published_json IS NULL AND published_at IS NULL)
                OR (published_revision IS NOT NULL AND published_json IS NOT NULL AND published_at IS NOT NULL)
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("INSERT IGNORE INTO ac_public_membership
            (id,revision,draft_json,published_revision,published_json,updated_at,published_at)
            VALUES (1,0,'[]',NULL,NULL,UTC_TIMESTAMP(),NULL)");
        self::verifyTable($pdo);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (!self::installed($pdo)) throw new RuntimeException('Public membership migration marker is missing.');
        self::verifyTable($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(self::tableCount($pdo)===1){
            $row=$pdo->query('SELECT revision,draft_json,published_revision,published_json,published_at FROM ac_public_membership WHERE id=1')
                ->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||(int)$row['revision']!==0||(string)$row['draft_json']!=='[]'
                ||$row['published_revision']!==null||$row['published_json']!==null||$row['published_at']!==null
                ||(int)$pdo->query('SELECT COUNT(*) FROM ac_public_membership')->fetchColumn()!==1){
                throw new RuntimeException('Public membership rollback requires the untouched empty snapshot.');
            }
        }
        $pdo->exec('DROP TABLE IF EXISTS ac_public_membership');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if (self::installed($pdo)||self::tableCount($pdo)!==0) {
            throw new RuntimeException('Public membership rollback is incomplete.');
        }
    }

    public static function installed(PDO $pdo):bool
    {
        return self::migrationInstalled($pdo,self::VERSION);
    }

    private static function verifyTable(PDO $pdo):void
    {
        if (self::tableCount($pdo)!==1) throw new RuntimeException('Public membership table is missing.');
        $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_membership'")->fetchColumn();
        if (strtolower((string)$engine)!=='innodb') throw new RuntimeException('Public membership table engine is invalid.');
        $expected=[
            'id'=>['tinyint','NO',null], 'revision'=>['int','NO',null],
            'draft_json'=>['text','NO',null], 'published_revision'=>['int','YES',null],
            'published_json'=>['text','YES',null], 'updated_at'=>['datetime','NO',null],
            'published_at'=>['datetime','YES',null],
        ];
        $q=$pdo->query("SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_membership'");
        $actual=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$actual[(string)$row['COLUMN_NAME']]=$row;
        if(count($actual)!==count($expected))throw new RuntimeException('Public membership table shape is invalid.');
        foreach($expected as $name=>[$type,$nullable,$length]){
            $row=$actual[$name]??null;
            if(!is_array($row)||$row['DATA_TYPE']!==$type||$row['IS_NULLABLE']!==$nullable
                ||($length!==null&&(int)$row['CHARACTER_MAXIMUM_LENGTH']!==$length)) {
                throw new RuntimeException('Public membership table shape is invalid.');
            }
        }
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_membership'
              AND INDEX_NAME='PRIMARY' AND COLUMN_NAME='id' AND NON_UNIQUE=0");
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Public membership primary key is invalid.');
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_membership'
              AND CONSTRAINT_NAME='public_membership_publication_tuple' AND CONSTRAINT_TYPE='CHECK'");
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Public membership publication constraint is invalid.');
        $row=$pdo->query('SELECT id,revision,draft_json,published_revision,published_json,published_at FROM ac_public_membership WHERE id=1')
            ->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||(int)$row['id']!==1||(int)$row['revision']<0||!is_string($row['draft_json'])) {
            throw new RuntimeException('Public membership singleton is invalid.');
        }
        $emptyPublication=$row['published_revision']===null&&$row['published_json']===null&&$row['published_at']===null;
        $completePublication=preg_match('/^[1-9][0-9]*$/D',(string)$row['published_revision'])===1
            &&(int)$row['published_revision']<=(int)$row['revision']
            &&is_string($row['published_json'])&&$row['published_json']!==''
            &&is_string($row['published_at'])&&$row['published_at']!=='';
        if(!$emptyPublication&&!$completePublication)throw new RuntimeException('Public membership publication tuple is invalid.');
        if((int)$pdo->query('SELECT COUNT(*) FROM ac_public_membership')->fetchColumn()!==1){
            throw new RuntimeException('Public membership singleton is invalid.');
        }
    }

    private static function migrationInstalled(PDO $pdo,string $version):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');$q->execute([$version]);
        return (int)$q->fetchColumn()===1;
    }

    private static function tableCount(PDO $pdo):int
    {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_membership'");
        return (int)$q->fetchColumn();
    }

    private static function requireIdle(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION) {
            throw new RuntimeException('Public membership schema requires an idle exception-mode connection.');
        }
    }
}
