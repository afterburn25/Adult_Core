<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Website\PageSeo;
use AdultCore\Website\PageSeoSchema;
use AdultCore\Website\PublicCatalogSchema;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'){
    fwrite(STDERR,"Refusing page SEO test without disposable database confirmation.\n");exit(2);
}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user===''||$port<1||$port>65535){
    throw new RuntimeException('Disposable page SEO database configuration incomplete.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);$checks=0;
$check=static function(bool $okay,string $message)use(&$checks):void{
    if(!$okay)throw new RuntimeException('MySQL page SEO: '.$message);++$checks;
};
$tables=['ac_page_seo','ac_pages','ac_users','ac_schema_migrations'];
try{
    $pdo->exec("CREATE TABLE ac_schema_migrations(version VARCHAR(80) NOT NULL PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_users(id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) NOT NULL,role VARCHAR(24) NOT NULL,status VARCHAR(24) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_pages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,slug VARCHAR(80) NOT NULL UNIQUE,title VARCHAR(190) NOT NULL,status VARCHAR(16) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $mark=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');$mark->execute([PublicCatalogSchema::VERSION]);
    $u=$pdo->prepare("INSERT INTO ac_users(email,role,status) VALUES (?,?,'active')");
    $u->execute(['owner@example.test','owner']);$owner=(int)$pdo->lastInsertId();$u->execute(['moderator@example.test','moderator']);$moderator=(int)$pdo->lastInsertId();
    $p=$pdo->prepare("INSERT INTO ac_pages(slug,title,status) VALUES (?,?,?)");
    $p->execute(['home','Welcome','published']);$home=(int)$pdo->lastInsertId();
    $p->execute(['about','About','published']);$about=(int)$pdo->lastInsertId();
    $p->execute(['private-draft','Private draft','draft']);

    PageSeoSchema::migrate($pdo);PageSeoSchema::migrate($pdo);PageSeoSchema::verifyForward($pdo);
    $check(PageSeoSchema::installed($pdo)&&(int)$pdo->query('SELECT COUNT(*) FROM ac_page_seo')->fetchColumn()===0,
        'm46 applies idempotently without publishing existing pages or creating drafts');
    $seo=new PageSeo($pdo);$state=$seo->state($owner,$home);
    $check($state['revision']===0&&$state['published']===null&&$state['draft']===PageSeo::defaults(),
        'new page starts with private compatible defaults and no snapshot');
    try{$seo->saveDraft($moderator,$home,0,PageSeo::defaults());throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','moderator cannot manage page SEO');}
    $draft=['meta_title'=>'Welcome after dark','meta_description'=>'A deliberately public introduction for search visitors.',
        'social_title'=>'Welcome after dark','social_description'=>'A deliberately public social preview for visitors.','indexable'=>true];
    $revision=$seo->saveDraft($owner,$home,0,$draft);
    $check($revision===1&&$seo->publishedForPage($home)===null,'private draft is absent from public reads');
    try{$seo->publish($owner,$home,1,'publish');throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','publication requires exact typed confirmation');}
    $seo->publish($owner,$home,1,PageSeo::PUBLISH_CONFIRMATION);
    $check($seo->publishedForPage($home)===$draft,'published snapshot returns exact bounded fields');
    $fresh=new PageSeo(new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]));
    $check($fresh->publishedForPage($home)===$draft,'snapshot survives a fresh MySQL or MariaDB connection');
    try{$seo->saveDraft($owner,$home,1,$draft);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','stale draft revision is refused');}
    $aboutDraft=PageSeo::defaults();$aboutDraft['indexable']=false;
    $seo->saveDraft($owner,$about,0,$aboutDraft);$seo->publish($owner,$about,1,PageSeo::PUBLISH_CONFIRMATION);
    $discoverable=$seo->discoverablePages();
    $check(array_column($discoverable,'slug')===['home'],'sitemap projection excludes CMS drafts and explicitly noindex pages');
    $pdo->exec("UPDATE ac_pages SET status='draft' WHERE slug='home'");
    $check($seo->discoverablePages()===[],'CMS unpublish immediately removes a page from discovery');
    $pdo->exec("UPDATE ac_pages SET status='published' WHERE slug='home'");
    try{$seo->unpublish($owner,$about,1,PageSeo::UNPUBLISH_CONFIRMATION);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','stale published revision cannot remove snapshot');}
    $seo->unpublish($owner,$about,2,PageSeo::UNPUBLISH_CONFIRMATION);
    $check(array_column($seo->discoverablePages(),'slug')===['home','about']
        &&$seo->state($owner,$about)['draft']===$aboutDraft,'typed removal preserves draft and restores compatible page defaults');
    try{$pdo->exec("UPDATE ac_page_seo SET published_at=NULL WHERE page_id={$home}");throw new RuntimeException('accepted');}
    catch(PDOException){$check(true,'database rejects a partial publication tuple');}
    try{PageSeoSchema::rollback($pdo);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','rollback refuses retained SEO drafts and snapshots');}
    $pdo->exec('DELETE FROM ac_page_seo');PageSeoSchema::rollback($pdo);PageSeoSchema::verifyRollback($pdo);
    $check(!PageSeoSchema::installed($pdo),'m46 rollback verifies exact table and marker removal');
    $pdo->exec("CREATE TABLE ac_page_seo (
        page_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,revision INT UNSIGNED NOT NULL,draft_json TEXT NOT NULL,
        published_revision INT UNSIGNED NULL,published_json TEXT NULL,updated_at DATETIME NOT NULL,published_at DATETIME NULL,
        CONSTRAINT page_seo_publication_tuple CHECK (1=1),
        CONSTRAINT page_seo_page_fk FOREIGN KEY(page_id) REFERENCES ac_pages(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $mark->execute([PageSeoSchema::VERSION]);
    try{PageSeoSchema::verifyForward($pdo);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','m46 verification rejects a named lookalike publication constraint');}
    $pdo->prepare('DELETE FROM ac_schema_migrations WHERE version=?')->execute([PageSeoSchema::VERSION]);
    $pdo->exec('DROP TABLE ac_page_seo');
    echo "Passed {$checks} disposable MySQL/MariaDB page SEO checks.\n";
}finally{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach($tables as $table)$pdo->exec('DROP TABLE IF EXISTS '.$table);$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
