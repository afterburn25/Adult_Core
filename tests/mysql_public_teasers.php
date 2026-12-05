<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Design\DesignSchema;
use AdultCore\Http\PublicTeaserAssetController;
use AdultCore\Membership\PublicMembershipSchema;
use AdultCore\Website\PublicTeaserSchema;
use AdultCore\Website\PublicTeasers;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'){
    fwrite(STDERR,"Refusing public teaser test without disposable database confirmation.\n");exit(2);
}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user===''||$port<1||$port>65535){
    throw new RuntimeException('Disposable public teaser database configuration incomplete.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('MySQL public teaser test failed: '.$label);++$checks;
};
$tables=['ac_public_teasers','ac_pages','ac_design_assets','ac_users','ac_schema_migrations'];
$tmp=sys_get_temp_dir().'/adult-core-public-teasers-'.bin2hex(random_bytes(6));
$dir=$tmp.'/storage/design-assets';mkdir($dir,0700,true);
$filename=str_repeat('a',40).'.png';$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==',true);
if(!is_string($png))throw new RuntimeException('PNG fixture invalid.');file_put_contents($dir.'/'.$filename,$png);
$sameSize=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DAAAAEAQEARwbK3gAAAABJRU5ErkJggg==',true);
if(!is_string($sameSize)||strlen($sameSize)!==strlen($png))throw new RuntimeException('Tamper PNG fixture invalid.');
try{
    $pdo->exec("CREATE TABLE ac_schema_migrations(version VARCHAR(80) NOT NULL PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_users(id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) NOT NULL,role VARCHAR(24) NOT NULL,status VARCHAR(24) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_design_assets(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,filename VARCHAR(90) NOT NULL UNIQUE,mime VARCHAR(24) NOT NULL,byte_size INT UNSIGNED NOT NULL,public_ok TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE ac_pages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,slug VARCHAR(120) NOT NULL UNIQUE,status VARCHAR(24) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $mark=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
    $mark->execute([DesignSchema::VERSION]);$mark->execute([PublicMembershipSchema::VERSION]);
    $insertUser=$pdo->prepare("INSERT INTO ac_users(email,role,status) VALUES (?,?,'active')");
    $insertUser->execute(['owner@example.test','owner']);$owner=(int)$pdo->lastInsertId();
    $insertUser->execute(['moderator@example.test','moderator']);$moderator=(int)$pdo->lastInsertId();
    $asset=$pdo->prepare('INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES (?,?,?,1,UTC_TIMESTAMP())');
    $asset->execute([$filename,'image/png',strlen($png)]);$assetId=(int)$pdo->lastInsertId();
    foreach(PublicTeasers::SECTIONS as $section)$pdo->prepare("INSERT INTO ac_pages(slug,status) VALUES (?,'published')")->execute([$section]);

    PublicTeaserSchema::migrate($pdo);PublicTeaserSchema::migrate($pdo);PublicTeaserSchema::verifyForward($pdo);
    $check(PublicTeaserSchema::installed($pdo)&&(int)$pdo->query('SELECT COUNT(*) FROM ac_public_teasers')->fetchColumn()===3,
        'm44 applies idempotently with its exact singleton inventory');
    try{$pdo->exec("UPDATE ac_public_teasers SET published_json='[]' WHERE section_key='galleries'");throw new RuntimeException('accepted');}
    catch(PDOException){$check(true,'database constraint rejects partial publication tuple');}
    $repo=new PublicTeasers($tmp,$pdo);
    try{$repo->saveDraft($moderator,'galleries',0,[]);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','moderator cannot manage public teasers');}
    foreach([
        ['Title 2','A valid looking summary that contains a forbidden count.'],
        ['Join VIP','A forbidden access claim must not enter the public snapshot.'],
        ['Safe title','Buy this private item through checkout now.'],
    ] as [$title,$summary]){
        try{$repo->saveDraft($owner,'galleries',0,[['title'=>$title,'summary'=>$summary,'preview_asset_id'=>null,'preview_asset_sha256'=>null]]);throw new RuntimeException('accepted');}
        catch(RuntimeException $e){$check($e->getMessage()!=='accepted','unsafe public copy is rejected before persistence');}
    }
    $items=[['title'=>'Studio public preview','summary'=>'An editorial preview selected for public visitors.',
        'preview_asset_id'=>$assetId,'preview_asset_sha256'=>hash('sha256',$png)]];
    $revision=$repo->saveDraft($owner,'galleries',0,$items);
    $check($revision===1&&$repo->published('galleries')===[],'private draft remains absent from public reads');
    try{$repo->publish($owner,'galleries',1,'publish');throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','publication requires exact typed confirmation');}
    $repo->publish($owner,'galleries',1,PublicTeasers::PUBLISH_CONFIRMATION);
    $check($repo->published('galleries')===$items&&$repo->publishedAsset('galleries',$assetId)!==null,
        'explicit snapshot and approved exact-byte asset persist publicly');
    $fresh=new PublicTeasers($tmp,new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]));
    $check($fresh->published('galleries')===$items,'published snapshot survives a fresh MySQL/MariaDB connection');
    $authorized=$repo->publishedAsset('galleries',$assetId);
    if(!is_array($authorized))throw new RuntimeException('Published asset fixture missing.');
    $replacement=$dir.'/replacement.png';file_put_contents($replacement,$sameSize);ob_start();
    $served=PublicTeaserAssetController::streamAuthorized($tmp,$authorized,false,
        static function(string $path)use($replacement):void{
            if(!rename($replacement,$path))throw new RuntimeException('Unable to perform atomic race fixture swap.');
        });
    $body=ob_get_clean();
    $check($served&&$body===$png&&file_get_contents($dir.'/'.$filename)===$sameSize,
        'path replacement after authorization cannot change bytes streamed from the retained open handle');
    file_put_contents($dir.'/'.$filename,$png);
    file_put_contents($dir.'/'.$filename,$sameSize);
    $tampered=$repo->publishedAsset('galleries',$assetId);ob_start();
    $tamperedServed=is_array($tampered)&&PublicTeaserAssetController::streamAuthorized($tmp,$tampered,false);
    ob_end_clean();
    $check(!$tamperedServed,
        'same-size same-declared-MIME byte substitution fails the retained SHA-256 binding');
    file_put_contents($dir.'/'.$filename,$png);
    $pdo->exec("UPDATE ac_public_teasers SET published_json='{}' WHERE section_key='galleries'");
    try{$repo->published('galleries');throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','complete but malformed published JSON fails closed');}
    $restore=$pdo->prepare('UPDATE ac_public_teasers SET published_json=? WHERE section_key=?');
    $restore->execute([json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),'galleries']);
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=0 WHERE id=?')->execute([$assetId]);
    $safe=$repo->published('galleries');
    $check(isset($safe[0])&&array_key_exists('preview_asset_id',$safe[0])
        &&$safe[0]['preview_asset_id']===null
        &&$safe[0]['title']===$items[0]['title']&&$safe[0]['summary']===$items[0]['summary']
        &&$repo->publishedAsset('galleries',$assetId)===null,
        'asset deapproval suppresses preview bytes while retaining truthful public copy');
    $pdo->prepare('UPDATE ac_design_assets SET public_ok=1 WHERE id=?')->execute([$assetId]);
    $pdo->exec("UPDATE ac_pages SET status='draft' WHERE slug='galleries'");
    $check($repo->publishedAsset('galleries',$assetId)===null,'draft public page prevents preview asset disclosure');
    $pdo->exec("UPDATE ac_pages SET status='published' WHERE slug='galleries'");
    try{$repo->unpublish($owner,'galleries',1,PublicTeasers::UNPUBLISH_CONFIRMATION);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','stale published revision cannot unpublish');}
    $repo->unpublish($owner,'galleries',2,PublicTeasers::UNPUBLISH_CONFIRMATION);
    $check($repo->published('galleries')===[]&&$repo->state($owner,'galleries')['draft']===$items,
        'typed unpublish removes only the public snapshot and preserves private draft');
    try{PublicTeaserSchema::rollback($pdo);throw new RuntimeException('accepted');}
    catch(RuntimeException $e){$check($e->getMessage()!=='accepted','rollback refuses retained draft history');}
    $pdo->exec("UPDATE ac_public_teasers SET revision=0,draft_json='[]',published_revision=NULL,published_json=NULL,published_at=NULL");
    PublicTeaserSchema::rollback($pdo);PublicTeaserSchema::verifyRollback($pdo);
    $check(!PublicTeaserSchema::installed($pdo),'m44 rollback verifies exact table and marker removal');
    echo "Passed {$checks} disposable MySQL/MariaDB public teaser checks.\n";
}finally{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach($tables as $table)$pdo->exec('DROP TABLE IF EXISTS '.$table);$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    @unlink($dir.'/'.$filename);@unlink($dir.'/replacement.png');@rmdir($dir);@rmdir($tmp.'/storage');@rmdir($tmp);
}
