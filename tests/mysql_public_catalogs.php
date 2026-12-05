<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Design\DesignSchema;
use AdultCore\Http\PublicCatalogAssetController;
use AdultCore\Membership\PublicMembershipSchema;
use AdultCore\Website\PublicCatalogSchema;
use AdultCore\Website\PublicCatalogs;
use AdultCore\Website\PublicTeaserSchema;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'){
    fwrite(STDERR,"Refusing public catalog test without disposable database confirmation.\n");exit(2);
}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user===''||$port<1||$port>65535){
    throw new RuntimeException('Disposable public catalog database configuration incomplete.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('MySQL public catalog test failed: '.$label);++$checks;
};
$tables=['ac_public_catalogs','ac_public_teasers','ac_pages','ac_design_assets','ac_users','ac_schema_migrations'];
$tmp=sys_get_temp_dir().'/adult-core-public-catalogs-'.bin2hex(random_bytes(6));$dir=$tmp.'/storage/design-assets';mkdir($dir,0700,true);
$filename=str_repeat('c',40).'.png';
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==',true);
$sameSize=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DAAAAEAQEARwbK3gAAAABJRU5ErkJggg==',true);
if(!is_string($png)||!is_string($sameSize)||strlen($png)!==strlen($sameSize))throw new RuntimeException('PNG fixtures invalid.');
file_put_contents($dir.'/'.$filename,$png);
try{
    $pdo->exec("CREATE TABLE ac_schema_migrations(version VARCHAR(80) NOT NULL PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_users(id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) NOT NULL,role VARCHAR(24) NOT NULL,status VARCHAR(24) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_design_assets(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,filename VARCHAR(90) NOT NULL UNIQUE,mime VARCHAR(24) NOT NULL,byte_size INT UNSIGNED NOT NULL,public_ok TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_pages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,slug VARCHAR(120) NOT NULL UNIQUE,status VARCHAR(24) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $mark=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
    foreach([DesignSchema::VERSION,PublicMembershipSchema::VERSION] as $version)$mark->execute([$version]);
    PublicTeaserSchema::migrate($pdo);
    $legacyTeaser='[{"title":"Studio public preview","summary":"An editorial preview selected for public visitors.","preview_asset_id":null,"preview_asset_sha256":null}]';
    $pdo->prepare('UPDATE ac_public_teasers SET revision=1,draft_json=? WHERE section_key=?')->execute([$legacyTeaser,'galleries']);
    $beforeM45=$pdo->query("SELECT revision,draft_json,published_revision,published_json FROM ac_public_teasers WHERE section_key='galleries'")->fetch(PDO::FETCH_ASSOC);
    $insert=$pdo->prepare("INSERT INTO ac_users(email,role,status) VALUES (?,?,'active')");
    $insert->execute(['owner@example.test','owner']);$owner=(int)$pdo->lastInsertId();
    $insert->execute(['moderator@example.test','moderator']);$moderator=(int)$pdo->lastInsertId();
    $asset=$pdo->prepare('INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES (?,?,?,1,UTC_TIMESTAMP())');
    $asset->execute([$filename,'image/png',strlen($png)]);$assetId=(int)$pdo->lastInsertId();
    foreach(PublicCatalogs::SECTIONS as $section)$pdo->prepare("INSERT INTO ac_pages(slug,status) VALUES (?,'published')")->execute([$section]);

    PublicCatalogSchema::migrate($pdo);PublicCatalogSchema::migrate($pdo);PublicCatalogSchema::verifyForward($pdo);
    $check(PublicCatalogSchema::installed($pdo)&&(int)$pdo->query('SELECT COUNT(*) FROM ac_public_catalogs')->fetchColumn()===2,
        'm45 applies idempotently with exact singleton inventory');
    $afterM45=$pdo->query("SELECT revision,draft_json,published_revision,published_json FROM ac_public_teasers WHERE section_key='galleries'")->fetch(PDO::FETCH_ASSOC);
    $check($afterM45===$beforeM45,'m45 upgrade preserves a pre-existing m44 private draft byte-for-byte');
    try{$pdo->exec("UPDATE ac_public_catalogs SET published_json='[]' WHERE section_key='galleries'");throw new RuntimeException('accepted');}
    catch(PDOException){$check(true,'database constraint rejects partial publication tuple');}
    $repo=new PublicCatalogs($tmp,$pdo);
    try{$repo->saveDraft($moderator,'galleries',0,[]);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','moderator cannot manage public catalogs');}
    $bad=[['key'=>'private','title'=>'Buy for $10','category'=>'Editorial','description'=>'A safe looking description for public display.',
        'locked'=>false,'entry_action'=>'none','preview_asset_id'=>null,'preview_asset_sha256'=>null]];
    try{$repo->saveDraft($owner,'galleries',0,$bad);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','price copy is rejected before persistence');}
    $items=[];for($i=1;$i<=14;$i++)$items[]=[
        'key'=>'entry-'.$i,'title'=>'Public Entry '.$i,'category'=>$i%2===0?'Editorial':'Studio Notes',
        'description'=>'A deliberately public description selected by the site owner for visitors.',
        'locked'=>$i%3===0,'entry_action'=>$i%3===0?'member_library':'none',
        'preview_asset_id'=>$i===1?$assetId:null,'preview_asset_sha256'=>$i===1?hash('sha256',$png):null,
    ];
    $revision=$repo->saveDraft($owner,'galleries',0,$items);
    $check($revision===1&&$repo->published('galleries')['items']===[],'private draft remains absent from public reads');
    try{$repo->publish($owner,'galleries',1,'publish');throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','publication requires typed confirmation');}
    $repo->publish($owner,'galleries',1,PublicCatalogs::PUBLISH_CONFIRMATION);
    $first=$repo->published('galleries','','',1);$second=$repo->published('galleries','','',2);
    $check(count($first['items'])===12&&$first['has_next']&&!$first['has_previous']
        &&count($second['items'])===2&&!$second['has_next']&&$second['has_previous'],
        'stable pagination returns no total and only bounded public entries');
    $filtered=$repo->published('galleries','Editorial','Entry 1',1);
    $check(count($filtered['items'])===3&&$filtered['categories']===['Editorial','Studio Notes'],
        'bounded public category and search filter only the immutable snapshot');
    $fresh=new PublicCatalogs($tmp,new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]));
    $check(count($fresh->published('galleries')['items'])===12,'published catalog survives a fresh MySQL/MariaDB connection');
    $publishedJson=(string)$pdo->query("SELECT published_json FROM ac_public_catalogs WHERE section_key='galleries'")->fetchColumn();
    $malformed=json_decode($publishedJson,true,16,JSON_THROW_ON_ERROR);$malformed[0]['preview_asset_sha256']=null;
    $pdo->prepare("UPDATE ac_public_catalogs SET published_json=? WHERE section_key='galleries'")
        ->execute([json_encode($malformed,JSON_THROW_ON_ERROR)]);
    $malformedPageRefused=false;$malformedRouteRefused=false;
    try{$repo->published('galleries');}catch(RuntimeException){$malformedPageRefused=true;}
    try{$repo->publishedAsset('galleries','entry-1',$assetId);}catch(RuntimeException){$malformedRouteRefused=true;}
    $check($malformedPageRefused&&$malformedRouteRefused,
        'asset-without-digest published corruption fails closed at both page and asset-route boundaries');
    $pdo->prepare("UPDATE ac_public_catalogs SET published_json=? WHERE section_key='galleries'")->execute([$publishedJson]);
    $authorized=$repo->publishedAsset('galleries','entry-1',$assetId);
    $check(is_array($authorized)&&$repo->publishedAsset('videos','entry-1',$assetId)===null
        &&$repo->publishedAsset('galleries','entry-2',$assetId)===null,'asset binding is exact to section, public key and asset');
    if(!is_array($authorized))throw new RuntimeException('Authorized fixture missing.');
    $replacement=$dir.'/replacement.png';file_put_contents($replacement,$sameSize);ob_start();
    $served=PublicCatalogAssetController::class!==''&&\AdultCore\Http\PublicTeaserAssetController::streamAuthorized($tmp,$authorized,false,
        static function(string $path)use($replacement):void{if(!rename($replacement,$path))throw new RuntimeException('Swap failed.');});
    $body=ob_get_clean();
    $check($served&&$body===$png&&file_get_contents($dir.'/'.$filename)===$sameSize,
        'selected asset streams retained authorized bytes despite pathname replacement');
    file_put_contents($dir.'/'.$filename,$png);ob_start();
    $sameInode=\AdultCore\Http\PublicTeaserAssetController::streamAuthorized($tmp,$authorized,false,
        static function(string $path)use($sameSize):void{
            if(file_put_contents($path,$sameSize)!==strlen($sameSize))throw new RuntimeException('Overwrite failed.');
        });
    $sameInodeBody=ob_get_clean();
    $check($sameInode&&$sameInodeBody===$png&&file_get_contents($dir.'/'.$filename)===$sameSize,
        'same-inode overwrite after hashing cannot change the already verified response bytes');
    $stalePage=$repo->published('galleries');ob_start();
    $staleAuthorized=$repo->publishedAsset('galleries','entry-1',$assetId);
    $staleServed=is_array($staleAuthorized)
        &&\AdultCore\Http\PublicTeaserAssetController::streamAuthorized($tmp,$staleAuthorized,false);
    ob_end_clean();
    $check($stalePage['items'][0]['preview_asset_id']===null&&!$staleServed,
        'stale retained digest suppresses the page image and refuses exact-byte delivery');
    file_put_contents($dir.'/'.$filename,$png);$pdo->prepare('UPDATE ac_design_assets SET public_ok=0 WHERE id=?')->execute([$assetId]);
    $safe=$repo->published('galleries');
    $check($safe['items'][0]['preview_asset_id']===null&&$repo->publishedAsset('galleries','entry-1',$assetId)===null,
        'preview deapproval suppresses route and bytes while public copy remains');
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=1 WHERE id=?')->execute([$assetId]);
    $pdo->exec("UPDATE ac_pages SET status='draft' WHERE slug='galleries'");
    $check($repo->publishedAsset('galleries','entry-1',$assetId)===null,'draft CMS page prevents preview delivery');
    $pdo->exec("UPDATE ac_pages SET status='published' WHERE slug='galleries'");
    try{$repo->unpublish($owner,'galleries',1,PublicCatalogs::UNPUBLISH_CONFIRMATION);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','stale published revision cannot unpublish');}
    $repo->unpublish($owner,'galleries',2,PublicCatalogs::UNPUBLISH_CONFIRMATION);
    $check($repo->published('galleries')['items']===[]&&$repo->state($owner,'galleries')['draft']===$items,
        'typed unpublish removes snapshot and preserves private draft');
    try{PublicCatalogSchema::rollback($pdo);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','rollback refuses retained draft history');}
    $pdo->exec("UPDATE ac_public_catalogs SET revision=0,draft_json='[]',published_revision=NULL,published_json=NULL,published_at=NULL");
    PublicCatalogSchema::rollback($pdo);PublicCatalogSchema::verifyRollback($pdo);
    $check(!PublicCatalogSchema::installed($pdo),'m45 rollback verifies exact table and marker removal');
    echo "Passed {$checks} disposable MySQL/MariaDB public catalog checks.\n";
}finally{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach($tables as $table)$pdo->exec('DROP TABLE IF EXISTS '.$table);$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    @unlink($dir.'/'.$filename);@unlink($dir.'/replacement.png');@rmdir($dir);@rmdir($tmp.'/storage');@rmdir($tmp);
}
