<?php

declare(strict_types=1);

use AdultCore\Auth\AdminAccounts;
use AdultCore\Capability\HostInspector;
use AdultCore\Database\Schema;
use AdultCore\Installer\InstallService;
use AdultCore\Installer\InstallationGate;
use AdultCore\Licensing\CajunWebClient;
use AdultCore\Licensing\LicenseManager;

$root=count($argv)===3?realpath($argv[2]):false;
if ($root===false || !is_file($root.'/src/Support/Autoload.php')) {
    throw new RuntimeException('The extracted package root is required.');
}
require $root.'/src/Support/Autoload.php';

if (PHP_SAPI !== 'cli' || getenv('AC_TEST_DB_CONFIRM') !== 'YES_THIS_IS_A_DISPOSABLE_DATABASE'
    || getenv('AC_TEST_DB_HOST') !== '127.0.0.1' || getenv('AC_TEST_DB_NAME') !== 'adultcore_ci'
    || count($argv) !== 3 || !isset(CajunWebClient::products()[$argv[1]])) {
    throw new RuntimeException('Only the explicit disposable CI acceptance fixture is supported.');
}
$sku=$argv[1];
$identity=CajunWebClient::identity($sku);
$check=static function(bool $ok,string $label):void {
    if (!$ok) throw new RuntimeException('Packaged installer acceptance: '.$label);
};
$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$user=(string)getenv('AC_TEST_DB_USER');
$pass=(string)getenv('AC_TEST_DB_PASSWORD');
$pdo=new PDO('mysql:host=127.0.0.1;port='.$port.';dbname=adultcore_ci;charset=utf8mb4',
    $user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$tables=static fn()=> $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
$check($tables()===[],'Database must be completely empty before fixture');
$gate=new InstallationGate($root);
$check($gate->status()===InstallationGate::SETUP_REQUIRED,'Unpacked distribution has fresh installer');
$inputs=[
    'license_key'=>'ABCD-EF12-3456-7890','license_domain'=>'127.0.0.1',
    'db_host'=>'127.0.0.1','db_port'=>$port,'db_name'=>'adultcore_ci','db_user'=>$user,'db_password'=>$pass,
    'site_name'=>'Disposable package test','admin_email'=>'owner@example.test',
    'admin_password'=>'fixture-admin-password-123',
];
$calls=[];
$issuer=new CajunWebClient(static function(string $body)use($sku,&$calls):array{
    $request=json_decode($body,true,8,JSON_THROW_ON_ERROR);
    if (($request['domain']??null)!=='127.0.0.1'||($request['license_key']??null)!=='ABCD-EF12-3456-7890') {
        throw new RuntimeException('Incorrect synthetic issuer request.');
    }
    $product=$request['product_id']??null;
    $calls[]=$product;
    return ['status'=>200,'body'=>json_encode(['authorized'=>$product===$sku],JSON_THROW_ON_ERROR)];
});
$service=new InstallService($root,$issuer);
try {
    if($identity['edition']==='pro'){
        $saved=getenv('AFTERBURN_PRO_AGENT_TOKEN');
        putenv('AFTERBURN_PRO_AGENT_TOKEN='.str_repeat('z',40));
        try{
            $denied=false;
            try{$service->install($inputs,'lite');}
            catch(RuntimeException $e){$denied=str_contains($e->getMessage(),'lacks required capabilities:');}
            $check($denied&&$tables()===[]&&$gate->status()===InstallationGate::SETUP_REQUIRED
                &&!file_exists($root.'/config/license.php'),'Pro grant without valid agent does not downgrade or write state');
        }finally{putenv('AFTERBURN_PRO_AGENT_TOKEN='.$saved);}
        $calls=[];
        $check(in_array('pro_agent',(new HostInspector($root))->inspect($root.'/public')['capabilities'],true),
            'Real authenticated loopback agent capability');
    }
    $service->install($inputs,$identity['edition']==='pro'?'lite':'pro');
    $check($calls===array_keys(CajunWebClient::products()),'Every SKU checked exactly once');
    Schema::verify($pdo);
    $license=(new LicenseManager($root,$issuer))->config();
    $check($license!==null&&$license['sku']===$sku&&$license['edition']===$identity['edition']
        &&$license['term']===$identity['term'],'Persisted product and term agree with grant');
    $check($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()===$identity['edition'],
        'Actual SQL edition matches license rather than legacy suggestion');
    $check($gate->status()===InstallationGate::CLEANUP_REQUIRED,'Installer removal required before access');
    $hidden=$root.'/install-removed-fixture';
    $check(rename($root.'/install',$hidden),'Remove browser installer from required path');
    $check($gate->status()===InstallationGate::READY,'Site ready only after installer removal');
    $check((new LicenseManager($root,$issuer))->status('127.0.0.1')==='valid','Persisted signed license valid');
    $check((new AdminAccounts($pdo))->verifyCredentials($inputs['admin_email'],$inputs['admin_password'])!==null,
        'Administrator password works in actual installed SQL schema');
    $check((fileperms($root.'/config/license.php')&0077)===0,'Private generated license permissions');
    echo json_encode(['sku'=>$sku,'edition'=>$identity['edition'],'term'=>$identity['term'],
        'installed'=>true,'issuer'=>'synthetic','database'=>'disposable','production_ready'=>false],JSON_THROW_ON_ERROR),"\n";
} finally {
    // Only these five base-schema tables may have been created in a database
    // verified completely empty before this run. Never drop unknown tables.
    $expected=['ac_admin_mfa','ac_installations','ac_settings','ac_users','ac_schema_migrations'];
    $existing=$tables();
    if(array_diff($existing,$expected)!==[])throw new RuntimeException('Unexpected SQL tables; refusing cleanup.');
    foreach($expected as $table)if(in_array($table,$existing,true))$pdo->exec('DROP TABLE `'.$table.'`');
    $check($tables()===[],'Disposable schema cleaned after fixture');
}
