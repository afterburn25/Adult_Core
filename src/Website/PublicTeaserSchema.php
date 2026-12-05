<?php

declare(strict_types=1);

namespace AdultCore\Website;

use AdultCore\Design\DesignSchema;
use AdultCore\Membership\PublicMembershipSchema;
use PDO;
use RuntimeException;

/** Additive custody for three explicit owner-published public teaser snapshots. */
final class PublicTeaserSchema
{
    public const VERSION='m44_public_teaser_snapshots_v1';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(!self::migrationInstalled($pdo,DesignSchema::VERSION)
            ||!self::migrationInstalled($pdo,PublicMembershipSchema::VERSION)){
            throw new RuntimeException('Apply current design and public membership schemas first.');
        }
        if(self::installed($pdo)){self::verifyForward($pdo);return;}
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_public_teasers (
            section_key VARCHAR(16) NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            draft_json TEXT NOT NULL,
            published_revision INT UNSIGNED NULL,
            published_json TEXT NULL,
            updated_at DATETIME NOT NULL,
            published_at DATETIME NULL,
            CONSTRAINT public_teaser_section CHECK (section_key IN ('galleries','videos','updates')),
            CONSTRAINT public_teaser_publication_tuple CHECK (
                (published_revision IS NULL AND published_json IS NULL AND published_at IS NULL)
                OR (published_revision IS NOT NULL AND published_json IS NOT NULL AND published_at IS NOT NULL)
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $q=$pdo->prepare("INSERT IGNORE INTO ac_public_teasers
            (section_key,revision,draft_json,published_revision,published_json,updated_at,published_at)
            VALUES (?,0,'[]',NULL,NULL,UTC_TIMESTAMP(),NULL)");
        foreach(['galleries','videos','updates'] as $section)$q->execute([$section]);
        self::verifyTable($pdo);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(!self::installed($pdo))throw new RuntimeException('Public teaser migration marker is missing.');
        self::verifyTable($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(self::tableCount($pdo)===1){
            $rows=$pdo->query('SELECT section_key,revision,draft_json,published_revision,published_json,published_at
                FROM ac_public_teasers ORDER BY section_key')->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)!==3)throw new RuntimeException('Public teaser rollback requires untouched empty snapshots.');
            foreach($rows as $row){
                if(!in_array($row['section_key'],['galleries','updates','videos'],true)
                    ||(int)$row['revision']!==0||(string)$row['draft_json']!=='[]'
                    ||$row['published_revision']!==null||$row['published_json']!==null||$row['published_at']!==null){
                    throw new RuntimeException('Public teaser rollback requires untouched empty snapshots.');
                }
            }
        }
        $pdo->exec('DROP TABLE IF EXISTS ac_public_teasers');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(self::installed($pdo)||self::tableCount($pdo)!==0){
            throw new RuntimeException('Public teaser rollback is incomplete.');
        }
    }

    public static function installed(PDO $pdo):bool
    {
        return self::migrationInstalled($pdo,self::VERSION);
    }

    private static function migrationInstalled(PDO $pdo,string $version):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');$q->execute([$version]);
        return (int)$q->fetchColumn()===1;
    }

    private static function verifyTable(PDO $pdo):void
    {
        if(self::tableCount($pdo)!==1)throw new RuntimeException('Public teaser table is missing.');
        $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_teasers'")->fetchColumn();
        if(strtolower((string)$engine)!=='innodb')throw new RuntimeException('Public teaser table engine is invalid.');
        $expected=[
            'section_key'=>['varchar','NO',16], 'revision'=>['int','NO',null],
            'draft_json'=>['text','NO',null], 'published_revision'=>['int','YES',null],
            'published_json'=>['text','YES',null], 'updated_at'=>['datetime','NO',null],
            'published_at'=>['datetime','YES',null],
        ];
        $q=$pdo->query("SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_teasers'");
        $actual=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$actual[(string)$row['COLUMN_NAME']]=$row;
        if(count($actual)!==count($expected))throw new RuntimeException('Public teaser table shape is invalid.');
        foreach($expected as $name=>[$type,$nullable,$length]){
            $row=$actual[$name]??null;
            if(!is_array($row)||$row['DATA_TYPE']!==$type||$row['IS_NULLABLE']!==$nullable
                ||($length!==null&&(int)$row['CHARACTER_MAXIMUM_LENGTH']!==$length)){
                throw new RuntimeException('Public teaser table shape is invalid.');
            }
        }
        $primary=$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_teasers'
              AND INDEX_NAME='PRIMARY' AND COLUMN_NAME='section_key' AND NON_UNIQUE=0")->fetchColumn();
        if((int)$primary!==1)throw new RuntimeException('Public teaser primary key is invalid.');
        foreach(['public_teaser_section','public_teaser_publication_tuple'] as $constraint){
            $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_teasers'
                  AND CONSTRAINT_NAME=? AND CONSTRAINT_TYPE='CHECK'");
            $q->execute([$constraint]);
            if((int)$q->fetchColumn()!==1)throw new RuntimeException('Public teaser constraint is invalid.');
        }
        $rows=$pdo->query('SELECT section_key,revision,draft_json,published_revision,published_json,published_at
            FROM ac_public_teasers ORDER BY section_key')->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==3||array_column($rows,'section_key')!==['galleries','updates','videos']){
            throw new RuntimeException('Public teaser section inventory is invalid.');
        }
        foreach($rows as $row){
            if((int)$row['revision']<0||!is_string($row['draft_json'])){
                throw new RuntimeException('Public teaser row is invalid.');
            }
            $empty=$row['published_revision']===null&&$row['published_json']===null&&$row['published_at']===null;
            $complete=preg_match('/^[1-9][0-9]*$/D',(string)$row['published_revision'])===1
                &&(int)$row['published_revision']<=(int)$row['revision']
                &&is_string($row['published_json'])&&$row['published_json']!==''
                &&is_string($row['published_at'])&&$row['published_at']!=='';
            if(!$empty&&!$complete)throw new RuntimeException('Public teaser publication tuple is invalid.');
        }
    }

    private static function tableCount(PDO $pdo):int
    {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_public_teasers'");
        return (int)$q->fetchColumn();
    }

    private static function requireIdle(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION){
            throw new RuntimeException('Public teaser schema requires an idle exception-mode connection.');
        }
    }
}
