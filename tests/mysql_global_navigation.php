<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Design\GlobalNavigationSchema;
use AdultCore\Design\VisualNavigation;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'){fwrite(STDERR,"Refusing navigation test without disposable database confirmation.\n");exit(2);}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user===''||$port<1||$port>65535)throw new RuntimeException('Disposable navigation database configuration incomplete.');
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('MySQL global navigation test failed: '.$label);++$checks;};
$tables=['ac_visual_navigation_history','ac_visual_navigation','ac_pages','ac_schema_migrations'];
try{
    $pdo->exec('CREATE TABLE ac_schema_migrations(version VARCHAR(80) NOT NULL PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("CREATE TABLE ac_pages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,slug VARCHAR(80) NOT NULL,title VARCHAR(190) NOT NULL,status VARCHAR(16) NOT NULL,show_in_menu TINYINT NOT NULL,nav_position SMALLINT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $marker=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');
    $marker->execute(['m17_page_navigation_v1']);$marker->execute(['m41_content_scheduled_publication_v1']);
    VisualNavigation::migrate($pdo);GlobalNavigationSchema::migrate($pdo);GlobalNavigationSchema::migrate($pdo);GlobalNavigationSchema::verifyForward($pdo);
    $check(GlobalNavigationSchema::installed($pdo),'m42 migrates idempotently and verifies');
    $pdo->exec("INSERT INTO ac_pages(slug,title,status,show_in_menu,nav_position) VALUES
        ('home','Home','published',1,0),('about','About','published',1,10),('hidden','Hidden','published',0,20),('draft','Draft','draft',1,30)");
    $about=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='about'")->fetchColumn();
    $hidden=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='hidden'")->fetchColumn();
    $settings=VisualNavigation::defaultSettings();$settings['signin']=['visible'=>true,'label'=>'Member access'];
    $settings['membership']=['visible'=>false,'label'=>'Join VIP'];$settings['desktop']=['layout'=>'left','density'=>'compact'];
    $settings['mobile']=['layout'=>'wrap','actions'=>'stacked'];$settings['position']='overlay';$settings['sticky']=true;$settings['transparent']=true;
    $items=[['page_id'=>$about,'label'=>'Our story'],['page_id'=>$hidden,'label'=>'Never public'],
        ['type'=>'external','url'=>'https://support.example.test/help','label'=>'External support']];
    $navigation=new VisualNavigation($pdo);$navigation->save(json_encode($items,JSON_THROW_ON_ERROR),1,$settings);
    $check($navigation->load()['revision']===2&&count($navigation->history())===2,'draft save is optimistic and appends bounded history');
    try{$navigation->save('[]',1,$settings);throw new RuntimeException('stale accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='stale accepted','stale draft save fails closed');}
    $navigation->publish(2);$published=$navigation->published();
    $check(is_array($published)&&count($published['items'])===2&&$published['items'][0]['slug']==='about'
        &&$published['items'][1]['external_url']==='https://support.example.test/help','publication rechecks internal visibility while retaining validated external link');
    $check($published['settings']===$settings,'immutable publication snapshot retains bounded responsive settings');
    $navigation->save('[]',2,VisualNavigation::defaultSettings());$navigation->restore(3,2);
    $check($navigation->load()['revision']===4&&count($navigation->load()['items'])===3,'history restore creates a new private revision');
    try{GlobalNavigationSchema::rollback($pdo);throw new RuntimeException('unsafe rollback accepted');}catch(RuntimeException $e){$check($e->getMessage()!=='unsafe rollback accepted','rollback refuses external links and non-default presentation state');}
    $default=json_encode(VisualNavigation::defaultSettings(),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $q=$pdo->prepare('UPDATE ac_visual_navigation SET menu_json=?,published_json=NULL,settings_json=?,published_settings_json=NULL WHERE id=1');$q->execute(['[]',$default]);
    GlobalNavigationSchema::rollback($pdo);GlobalNavigationSchema::verifyRollback($pdo);
    $check(!GlobalNavigationSchema::installed($pdo)&&VisualNavigation::installed($pdo),'m42 rollback preserves legacy visual navigation authority');
    echo "Passed {$checks} disposable MySQL/MariaDB global navigation checks.\n";
}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach($tables as $table)$pdo->exec('DROP TABLE IF EXISTS '.$table);$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
