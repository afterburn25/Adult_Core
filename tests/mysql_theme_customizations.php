<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Design\DesignSchema;
use AdultCore\Member\MemberNotificationSchema;
use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemeCustomizationSchema;
use AdultCore\Theme\ThemeCustomizations;
use AdultCore\Theme\ThemePackageBlueprint;
if (getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE') {
    fwrite(STDERR,"Refusing theme customization test without disposable database confirmation.\n");exit(2);
}
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if (!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user===''||$port<1||$port>65535) {
    throw new RuntimeException('Disposable MySQL theme customization test configuration incomplete.');
}
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
Schema::assertFresh($pdo);
$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void {if (!$ok) throw new RuntimeException('MySQL theme customization test failed: '.$label);++$checks;};
$tables=['ac_theme_customization_history','ac_theme_customizations','ac_design_settings','ac_design_assets','ac_schema_migrations'];
try {
    $pdo->exec('CREATE TABLE ac_schema_migrations (version VARCHAR(80) NOT NULL PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    DesignSchema::migrate($pdo);
    $q=$pdo->prepare('INSERT INTO ac_schema_migrations(version,applied_at) VALUES (?,UTC_TIMESTAMP())');$q->execute([MemberNotificationSchema::VERSION]);
    ThemeCustomizationSchema::migrate($pdo);ThemeCustomizationSchema::migrate($pdo);ThemeCustomizationSchema::verifyForward($pdo);
    $check(ThemeCustomizationSchema::installed($pdo),'m40 migrates idempotently and verifies on MySQL/MariaDB');
    $pdo->exec("INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at) VALUES ('".str_repeat('a',40).".webp','image/webp',100,1,UTC_TIMESTAMP())");
    $asset=(int)$pdo->lastInsertId();
    $blueprint=['schema'=>ThemePackageBlueprint::SCHEMA,'pages'=>[],'slots'=>[]];
    foreach (ThemePackageBlueprint::REQUIRED_SLOTS as $role=>$definition) {
        $slot=['id'=>$role,'role'=>$role,'type'=>$definition['type']];
        if ($definition['cardinality']==='list') $slot['assets']=[]; else $slot['asset']=null;
        $blueprint['slots'][]=$slot;
    }
    $responsive=[];foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) $responsive[$breakpoint]=['x'=>0,'y'=>0,'scale'=>100,'alignment'=>'center','visible'=>true,'layer'=>0];
    $customization=['schema'=>ThemeCustomization::SCHEMA,'theme_id'=>'neon-nights','slots'=>[
        'hero_cutout_primary'=>[globalAssignment($asset,$responsive)],
    ]];
    $repo=new ThemeCustomizations($pdo);
    $check($repo->save('neon-nights',$customization,0,$blueprint)===1,'first private draft saves');
    $repo->publish('neon-nights',1,$blueprint);
    $snapshot=$repo->load('neon-nights',$blueprint)['published'];
    $customization['slots']['hero_cutout_primary'][0]['responsive']['mobile']['visible']=false;
    $repo->save('neon-nights',$customization,1,$blueprint);
    $loaded=$repo->load('neon-nights',$blueprint);
    $check($loaded['revision']===2&&$loaded['published']===$snapshot&&$loaded['customization']!==$snapshot['customization'],
        'published bytes remain immutable while the optimistic draft advances');
    $check($repo->restore('neon-nights',2,1,$blueprint)===3&&count($repo->history('neon-nights'))===3,
        'history restore creates a new private revision');
    try {$repo->save('neon-nights',$customization,2,$blueprint);throw new RuntimeException('stale write accepted');}
    catch (RuntimeException $e) {$check($e->getMessage()!=='stale write accepted','stale revision fails closed');}
    ThemeCustomizationSchema::rollback($pdo);ThemeCustomizationSchema::verifyRollback($pdo);
    $check(!ThemeCustomizationSchema::installed($pdo),'m40 rollback removes only its tables and marker');
    echo "Passed {$checks} disposable MySQL/MariaDB theme customization checks.\n";
} finally {
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach ($tables as $table) $pdo->exec('DROP TABLE IF EXISTS '.$table);$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}

/** @param array<string,array<string,mixed>> $responsive @return array<string,mixed> */
function globalAssignment(int $asset,array $responsive):array
{
    return ['source'=>['kind'=>'design','asset_id'=>$asset],'responsive'=>$responsive,'effects'=>[
        'opacity'=>100,'brightness'=>100,'contrast'=>100,'shadow'=>'soft','glow'=>'none','outline'=>'none','soft_fade'=>'none',
    ]];
}
