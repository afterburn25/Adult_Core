<?php

declare(strict_types=1);

namespace AdultCore\Website;

use PDO;
use RuntimeException;

/** Additive custody for private per-page SEO drafts and explicit snapshots. */
final class PageSeoSchema
{
    public const VERSION='m46_public_page_seo_v1';

    public static function migrate(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(!self::migrationInstalled($pdo,PublicCatalogSchema::VERSION)){
            throw new RuntimeException('Apply the public catalog schema first.');
        }
        if(self::installed($pdo)){self::verifyForward($pdo);return;}
        $pdo->exec("CREATE TABLE IF NOT EXISTS ac_page_seo (
            page_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            revision INT UNSIGNED NOT NULL,
            draft_json TEXT NOT NULL,
            published_revision INT UNSIGNED NULL,
            published_json TEXT NULL,
            updated_at DATETIME NOT NULL,
            published_at DATETIME NULL,
            CONSTRAINT page_seo_publication_tuple CHECK (
                (published_revision IS NULL AND published_json IS NULL AND published_at IS NULL)
                OR (published_revision IS NOT NULL AND published_json IS NOT NULL AND published_at IS NOT NULL)
            ),
            CONSTRAINT page_seo_page_fk FOREIGN KEY(page_id) REFERENCES ac_pages(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::verifyTable($pdo);
        $q=$pdo->prepare('INSERT IGNORE INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
        $q->execute([self::VERSION]);
        self::verifyForward($pdo);
    }

    public static function verifyForward(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(!self::installed($pdo))throw new RuntimeException('Page SEO migration marker is missing.');
        self::verifyTable($pdo);
    }

    public static function rollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(self::tableCount($pdo)===1&&(int)$pdo->query('SELECT COUNT(*) FROM ac_page_seo')->fetchColumn()!==0){
            throw new RuntimeException('Page SEO rollback requires no retained drafts or snapshots.');
        }
        $pdo->exec('DROP TABLE IF EXISTS ac_page_seo');
        $q=$pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?');$q->execute([self::VERSION]);
        self::verifyRollback($pdo);
    }

    public static function verifyRollback(PDO $pdo):void
    {
        self::requireIdle($pdo);
        if(self::installed($pdo)||self::tableCount($pdo)!==0)throw new RuntimeException('Page SEO rollback is incomplete.');
    }

    public static function installed(PDO $pdo):bool{return self::migrationInstalled($pdo,self::VERSION);}

    private static function migrationInstalled(PDO $pdo,string $version):bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');$q->execute([$version]);
        return (int)$q->fetchColumn()===1;
    }

    private static function verifyTable(PDO $pdo):void
    {
        if(self::tableCount($pdo)!==1)throw new RuntimeException('Page SEO table is missing.');
        $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_page_seo'")->fetchColumn();
        if(strtolower((string)$engine)!=='innodb')throw new RuntimeException('Page SEO table engine is invalid.');
        $expected=[
            'page_id'=>['bigint','NO',null,true], 'revision'=>['int','NO',null,true],
            'draft_json'=>['text','NO',null,false], 'published_revision'=>['int','YES',null,true],
            'published_json'=>['text','YES',null,false], 'updated_at'=>['datetime','NO',null,false],
            'published_at'=>['datetime','YES',null,false],
        ];
        $q=$pdo->query("SELECT COLUMN_NAME,DATA_TYPE,COLUMN_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_page_seo'");
        $actual=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$actual[(string)$row['COLUMN_NAME']]=$row;
        if(count($actual)!==count($expected))throw new RuntimeException('Page SEO table shape is invalid.');
        foreach($expected as $name=>[$type,$nullable,$length,$unsigned]){
            $row=$actual[$name]??null;
            if(!is_array($row)||$row['DATA_TYPE']!==$type||$row['IS_NULLABLE']!==$nullable
                ||($length!==null&&(int)$row['CHARACTER_MAXIMUM_LENGTH']!==$length)
                ||(str_contains(strtolower((string)$row['COLUMN_TYPE']),'unsigned')!==$unsigned)){
                throw new RuntimeException('Page SEO table shape is invalid.');
            }
        }
        $primary=$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_page_seo'
              AND INDEX_NAME='PRIMARY' AND COLUMN_NAME='page_id' AND NON_UNIQUE=0")->fetchColumn();
        if((int)$primary!==1)throw new RuntimeException('Page SEO primary key is invalid.');
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='ac_page_seo'
              AND CONSTRAINT_NAME='page_seo_publication_tuple' AND CONSTRAINT_TYPE='CHECK'");
        $q->execute();if((int)$q->fetchColumn()!==1)throw new RuntimeException('Page SEO publication constraint is invalid.');
        $q=$pdo->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='page_seo_publication_tuple' LIMIT 1");
        $clause=$q->fetchColumn();$normalized=is_string($clause)?strtolower(str_replace(
            ['`',' ',"\t","\r","\n",'(',')'], '',$clause)):'';
        $expectedClause='published_revisionisnullandpublished_jsonisnullandpublished_atisnull'
            .'orpublished_revisionisnotnullandpublished_jsonisnotnullandpublished_atisnotnull';
        if($normalized!==$expectedClause)throw new RuntimeException('Page SEO publication constraint is invalid.');
        $foreign=$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k
            INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
            WHERE k.CONSTRAINT_SCHEMA=DATABASE() AND k.TABLE_NAME='ac_page_seo'
              AND k.CONSTRAINT_NAME='page_seo_page_fk' AND k.COLUMN_NAME='page_id'
              AND k.REFERENCED_TABLE_NAME='ac_pages' AND k.REFERENCED_COLUMN_NAME='id'
              AND r.DELETE_RULE='CASCADE'")->fetchColumn();
        if((int)$foreign!==1)throw new RuntimeException('Page SEO page foreign key is invalid.');
        $rows=$pdo->query('SELECT page_id,revision,draft_json,published_revision,published_json,published_at FROM ac_page_seo')->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){
            if((int)$row['page_id']<1||(int)$row['revision']<1||!is_string($row['draft_json'])||$row['draft_json']===''){
                throw new RuntimeException('Page SEO row is invalid.');
            }
            $empty=$row['published_revision']===null&&$row['published_json']===null&&$row['published_at']===null;
            $complete=preg_match('/^[1-9][0-9]*$/D',(string)$row['published_revision'])===1
                &&(int)$row['published_revision']<=(int)$row['revision']
                &&is_string($row['published_json'])&&$row['published_json']!==''
                &&is_string($row['published_at'])&&$row['published_at']!=='';
            if(!$empty&&!$complete)throw new RuntimeException('Page SEO publication tuple is invalid.');
        }
    }

    private static function tableCount(PDO $pdo):int
    {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ac_page_seo'");return (int)$q->fetchColumn();
    }

    private static function requireIdle(PDO $pdo):void
    {
        if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION){
            throw new RuntimeException('Page SEO schema requires an idle exception-mode connection.');
        }
    }
}
