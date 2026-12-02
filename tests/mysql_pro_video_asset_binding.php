<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Schema;
use AdultCore\Installer\InstallationState;
use AdultCore\Pro\PrivateHlsIntegrity;
use AdultCore\Pro\VideoAssetBinding;
use AdultCore\Pro\PrivateVideoDelivery;
use AdultCore\Release\SourceHttpRequestLock;
use AdultCore\Licensing\CajunWebClient;
use AdultCore\Licensing\LicenseState;
use AdultCore\Verification\PerformerConsentScope;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE')
    throw new RuntimeException('Disposable database confirmation required.');
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=getenv('AC_TEST_DB_PORT')?:'3306';
$name=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($name)||!is_string($user)||!is_string($pass)||$name===''||$user==='')
    throw new RuntimeException('Disposable database credentials required.');
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",$user,$pass,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
Schema::assertFresh($pdo);
$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException($label);
    ++$checks;
};
$reject=static function(callable $fn,string $label)use($check):void{
    try{$fn();}catch(RuntimeException){$check(true,$label);return;}
    $check(false,$label);
};
$remove=static function(string $p)use(&$remove):void{
    if(is_link($p)||is_file($p)){unlink($p);return;}
    if(!is_dir($p))return;
    foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $e)$remove($e->getPathname());
    rmdir($p);
};
$root=sys_get_temp_dir().'/ac-video-binding-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
    // Real SQL, minimal isolated tables matching the existing production columns.
    $pdo->exec("CREATE TABLE ac_installations (id TINYINT UNSIGNED PRIMARY KEY,edition VARCHAR(8) NOT NULL,installed_at DATETIME NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_media (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        content_id BIGINT UNSIGNED NOT NULL,private_storage_key VARCHAR(190) NOT NULL UNIQUE,
        mime_type VARCHAR(120) NOT NULL,review_status VARCHAR(24) NOT NULL DEFAULT 'pending') ENGINE=InnoDB");
    // Minimal SQL-compatible member, moderation, age and consent fixture
    // for the *real* default-deny Entitlements and PrivateVideoAccess policy.
    $pdo->exec("CREATE TABLE ac_users (id BIGINT UNSIGNED PRIMARY KEY,
        role VARCHAR(20) NOT NULL,status VARCHAR(20) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_content (id BIGINT UNSIGNED PRIMARY KEY,
        title VARCHAR(190) NOT NULL,
        status VARCHAR(20) NOT NULL,visibility VARCHAR(20) NOT NULL,
        tier_id BIGINT UNSIGNED NULL,review_status VARCHAR(20) NOT NULL,
        requires_consent TINYINT NOT NULL,expected_performers INT NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_content_reports (content_id BIGINT UNSIGNED NOT NULL,
        status VARCHAR(20) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_performer_records (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,content_id BIGINT UNSIGNED NOT NULL,
        review_status VARCHAR(20) NOT NULL,
        verified_at DATETIME NULL,consent_at DATETIME NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_schema_migrations (version VARCHAR(100) PRIMARY KEY,applied_at DATETIME NOT NULL) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO ac_schema_migrations VALUES ('m34_performer_consent_media_scope_v1',UTC_TIMESTAMP())");
    $pdo->exec("CREATE TABLE ac_verification_receipts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        provider VARCHAR(40) NOT NULL,event_id VARCHAR(120) NOT NULL,claim_type VARCHAR(32) NOT NULL,
        subject_id BIGINT UNSIGNED NOT NULL,decision VARCHAR(16) NOT NULL,reference_sha256 CHAR(64) NOT NULL,
        occurred_at DATETIME NOT NULL,received_at DATETIME NOT NULL,UNIQUE KEY provider_event(provider,event_id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_performer_consent_scopes (receipt_id BIGINT UNSIGNED PRIMARY KEY,
        performer_id BIGINT UNSIGNED NOT NULL,content_id BIGINT UNSIGNED NOT NULL,
        media_set_sha256 CHAR(64) NULL,created_at DATETIME NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_member_email_confirmations (
        user_id BIGINT UNSIGNED NOT NULL,confirmed_at DATETIME NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_age_verifications (
        user_id BIGINT UNSIGNED NOT NULL,verified_at DATETIME NOT NULL,
        expires_at DATETIME NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE ac_member_password_resets (
        user_id BIGINT UNSIGNED NOT NULL,session_generation INT NOT NULL) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO ac_installations VALUES (1,'pro',UTC_TIMESTAMP())");
    mkdir($root.'/storage',0700);mkdir($root.'/config',0700);
    $dir=$root.'/storage/pro-video-work';mkdir($dir,0700);
    $key=bin2hex(random_bytes(32));$bundle=str_repeat('a',40);$download=str_repeat('b',40);
    file_put_contents($root.'/config/app-key.php','<?php return '.var_export($key,true).';');
    // Exercise the actual HTTP controller through Connection::open() with
    // disposable-only SQL credentials, never a user-controlled DSN.
    file_put_contents($root.'/config/database.php','<?php return '.var_export([
        'driver'=>'mysql','host'=>$host,'port'=>(int)$port,'database'=>$name,
        'username'=>$user,'password'=>$pass
    ],true).';');
    $state=$root.'/storage/install-state.json';
    $stage=$dir.'/'.$bundle.'.hls';mkdir($stage,0700);
    // Synthetic integrity fixtures only: this test checks storage and SQL,
    // not decoder behavior, consent evidence, or production media approval.
    $master="#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1000\nlow/index.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=2000\nhigh/index.m3u8\n";
    $write=static function(string $path,string $bytes):void{file_put_contents($path,$bytes);chmod($path,0600);};
    $write($stage.'/master.m3u8',$master);
    foreach(['low','high'] as $variant){
        mkdir($stage.'/'.$variant,0700);
        $write($stage.'/'.$variant.'/index.m3u8',"#EXTM3U\n#EXTINF:1,\nseg-00000.ts\n#EXT-X-ENDLIST\n");
        $write($stage.'/'.$variant.'/seg-00000.ts',str_repeat("\x47",188));
    }
    PrivateHlsIntegrity::seal($stage,$bundle,$key,1);
    $manifest=$stage.'/integrity.json';$manifestBytes=filesize($manifest);
    $mp4=pack('N',24).'ftyp'.str_repeat('x',VideoAssetBinding::CHUNK-8).'tail-bytes';
    $write($dir.'/'.$download.'.mp4',$mp4);
    $digest=hash('sha256',$mp4);
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (42,?,'application/vnd.apple.mpegurl','pending')")->execute([$bundle]);
    $id=(int)$pdo->lastInsertId();
    // Fixture identities are NOT real customers, verification-provider
    // decisions or payment confirmations. They exercise the actual SQL
    // authorization predicates under real MySQL/MariaDB.
    $memberId=17;$generation=4;
    $pdo->exec("INSERT INTO ac_users VALUES (17,'member','active')");
    $pdo->exec("INSERT INTO ac_content VALUES
        (42,'Fixture <video>','published','members',NULL,'approved',1,1)");
    $pdo->exec("INSERT INTO ac_performer_records (content_id,review_status,verified_at,consent_at) VALUES
        (42,'approved',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $performerId=(int)$pdo->lastInsertId();
    $scopePerformer=static function(int $performer,string $event)use($pdo):void{
        $scope=PerformerConsentScope::digestForContent($pdo,42);
        if(!is_string($scope))throw new RuntimeException('Synthetic binding consent scope unavailable.');
        $pdo->prepare("INSERT INTO ac_verification_receipts
            (provider,event_id,claim_type,subject_id,decision,reference_sha256,occurred_at,received_at)
            VALUES ('synthetic',?,'performer_consent',?,'verified',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
            ->execute([$event,$performer,hash('sha256',$event)]);
        $receipt=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO ac_performer_consent_scopes
            (receipt_id,performer_id,content_id,media_set_sha256,created_at)
            VALUES (?,?,42,?,UTC_TIMESTAMP())")->execute([$receipt,$performer,$scope]);
    };
    $scopePerformer($performerId,'binding_scope_0001');
    $pdo->exec("INSERT INTO ac_member_email_confirmations VALUES
        (17,UTC_TIMESTAMP())");
    $pdo->exec("INSERT INTO ac_age_verifications VALUES
        (17,UTC_TIMESTAMP(),NULL)");
    $pdo->exec("INSERT INTO ac_member_password_resets VALUES
        (17,4)");

    // Exercise one-time purchase authorization in the same real SQL safety
    // fixture. The production HTTP controllers remain opted out.
    $pdo->exec("UPDATE ac_content SET visibility='purchase' WHERE id=42");
    $defaultPolicy=new \AdultCore\Membership\Entitlements($pdo);
    $purchasePolicy=new \AdultCore\Membership\Entitlements($pdo,true);
    $check(!$purchasePolicy->canView(17,42),'Unprovisioned purchase ledger denies access');
    \AdultCore\Billing\WebhookInbox::migrate($pdo);
    \AdultCore\Billing\PurchaseLifecycle::migrate($pdo);
    $purchase=new \AdultCore\Billing\PurchaseLifecycle($pdo);
    $purchase->register('sandbox','fixture-order','fixture-payment',17,42,1299,'USD');
    $check(!$purchasePolicy->canView(17,42),'Pending purchase denies access');
    $purchase->applyVerified('sandbox','fixture-confirm','payment.confirmed',hash('sha256','fixture-confirm'),
        'fixture-order','fixture-payment',1299,'USD');
    $check($purchasePolicy->canView(17,42)&&!$defaultPolicy->canView(17,42),
        'Only explicitly opted-in internal policy recognizes confirmed purchase');
    $check(!$purchase->hasPaidPurchase(18,42)&&!$purchase->hasPaidPurchase(17,43),
        'Purchase cannot be transferred across member or content identity');
    $pdo->beginTransaction();
    try{
        $check(!$purchasePolicy->canView(17,42),'Stale transaction snapshot cannot authorize purchase');
    }finally{$pdo->rollBack();}
    $pdo->exec("UPDATE ac_age_verifications SET expires_at=UTC_TIMESTAMP() WHERE user_id=17");
    $check(!$purchasePolicy->canView(17,42),'Paid purchase cannot bypass expired age verification');
    $pdo->exec("UPDATE ac_age_verifications SET expires_at=NULL WHERE user_id=17");
    $pdo->exec("UPDATE ac_member_email_confirmations SET confirmed_at=NULL WHERE user_id=17");
    $check(!$purchasePolicy->canView(17,42),'Paid purchase cannot bypass email verification');
    $pdo->exec("UPDATE ac_member_email_confirmations SET confirmed_at=UTC_TIMESTAMP() WHERE user_id=17");
    $pdo->exec("UPDATE ac_performer_records SET consent_at=NULL WHERE content_id=42");
    $check(!$purchasePolicy->canView(17,42),'Paid purchase cannot bypass withdrawn performer consent');
    $pdo->exec("UPDATE ac_performer_records SET consent_at=UTC_TIMESTAMP() WHERE content_id=42");
    $pdo->exec("UPDATE ac_content SET requires_consent=0 WHERE id=42");
    $check(!$purchasePolicy->canView(17,42),'Purchase policy requires explicit consent coverage');
    $pdo->exec("UPDATE ac_content SET requires_consent=1 WHERE id=42");
    $pdo->exec("INSERT INTO ac_content_reports VALUES (42,'open')");
    $check(!$purchasePolicy->canView(17,42),'Paid purchase cannot bypass open safety report');
    $pdo->exec("DELETE FROM ac_content_reports WHERE content_id=42");
    $pdo->exec("UPDATE ac_content SET review_status='pending' WHERE id=42");
    $check(!$purchasePolicy->canView(17,42),'Paid purchase cannot bypass pending moderation');
    $pdo->exec("UPDATE ac_content SET review_status='approved' WHERE id=42");
    $pdo->exec("UPDATE ac_content SET tier_id=5 WHERE id=42");
    $check(!$purchasePolicy->canView(17,42),'Mixed purchase and membership tier configuration denies');
    $pdo->exec("UPDATE ac_content SET tier_id=NULL WHERE id=42");
    $check($purchasePolicy->canView(17,42),'All independent prerequisites restored');
    $purchase->applyVerified('sandbox','fixture-refund','payment.refunded',hash('sha256','fixture-refund'),
        'fixture-order','fixture-payment',1299,'USD');
    $check(!$purchasePolicy->canView(17,42),'Refund removes purchase authorization immediately');
    $purchase->applyVerified('sandbox','fixture-late-confirm','payment.confirmed',hash('sha256','fixture-late-confirm'),
        'fixture-order','fixture-payment',1299,'USD');
    $check(!$purchasePolicy->canView(17,42),'Late confirmation never restores refunded access');
    $pdo->exec("UPDATE ac_content SET visibility='members' WHERE id=42");
    $check($defaultPolicy->canView(17,42),'Existing member-only policy remains unchanged');

    $binding=new VideoAssetBinding($root,$pdo);
    $register=static fn()=> $binding->register($id,'local',$download,strlen($mp4),$digest,$manifestBytes);
    file_put_contents($state,InstallationState::encode('lite',$key));
    $reject($register,'Signed Lite installation cannot bind Pro video');
    file_put_contents($state,InstallationState::encode('pro',$key));
    $pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");
    $reject($register,'SQL edition mismatch denied');
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    // A signed, short-lived synthetic Pro cache verifies the real licensing
    // gate without contacting Cajun Web Pro or exposing a production key.
    $testDomain='stage.example.test';$testLicense='PRO-BINDING-FIXTURE';
    $testSku=CajunWebClient::SKU_PRO_ONCE;
    $_SERVER['HTTP_HOST']=$testDomain;
    file_put_contents($root.'/config/license.php',"<?php return ".var_export([
        'license_key'=>$testLicense,'domain'=>$testDomain,'sku'=>$testSku
    ],true).";");
    $validLicense=LicenseState::encode($testLicense,$testDomain,$key,'valid',time(),time(),$testSku);
    $deniedLicense=LicenseState::encode($testLicense,$testDomain,$key,'denied',time(),time(),$testSku);
    file_put_contents($root.'/storage/license-cache.json',$validLicense);
    $reject(static fn()=> $binding->register($id,'not-configured',$download,strlen($mp4),$digest,$manifestBytes),
        'Unknown storage profile denied');
    $reject(static fn()=> $binding->register($id,'local',$download,strlen($mp4),str_repeat('0',64),$manifestBytes),
        'Wrong trusted download digest denied');
    $register();
    $check(!$binding->hasApprovedBinding($id),
        'Pending video registration is never listed as playable');
    $receipt=$root.'/storage/pro-video-bindings/'.$id.'.json';
    $check(is_file($receipt)&&(fileperms($receipt)&0077)===0,'Private immutable binding created');
    $prior=file_get_contents($receipt);
    $reject($register,'Existing binding cannot be overwritten');
    $check(file_get_contents($receipt)===$prior&&$pdo->query("SELECT review_status FROM ac_media WHERE id=".$id)->fetchColumn()==='pending',
        'Registration preserves pending moderation state');
    $reject(static fn()=> $binding->readHls($id,'master.m3u8'),'Pending asset cannot deliver HLS bytes');
    $reject(static fn()=> $binding->readDownloadChunk($id,0),'Pending asset cannot deliver MP4 bytes');
    $delivery=new PrivateVideoDelivery($root,$pdo);
    $url='/video/'.$id.'/master.m3u8';
    $emissions=[];$emit=static function(string $bytes,string $mime)use(&$emissions):void{
        $emissions[]=[$bytes,$mime];
    };
    $reject(static fn()=> $delivery->deliverHls($url,$memberId,$generation,$emit),
        'Unapproved video cannot be emitted even with synthetic signed license and member eligibility');
    $check($emissions===[],'Pending video never passes bytes to trusted emitter');
    $pdo->exec("UPDATE ac_media SET review_status='approved' WHERE id=".$id);
    $check($binding->hasApprovedBinding($id),
        'Approved video with authenticated site-owned descriptor can appear in Pro gallery');
    $check($binding->readHls($id,'master.m3u8')===['bytes'=>$master,'mime_type'=>'application/vnd.apple.mpegurl'],
        'Approved test asset reads exact authenticated master bytes');
    $check($binding->readDownloadChunk($id,0)['bytes']===substr($mp4,0,VideoAssetBinding::CHUNK)
        &&$binding->readDownloadChunk($id,1)===['bytes'=>'tail-bytes','offset'=>VideoAssetBinding::CHUNK,'total_bytes'=>strlen($mp4)],
        'Bounded verified MP4 chunks match immutable identity');
    $lockDenied=false;
    $delivery->deliverHls($url,$memberId,$generation,
        static function(string $bytes,string $mime)use(&$emissions,$root,&$lockDenied):void{
            $emissions[]=[$bytes,$mime];
            try{
                $guard=SourceHttpRequestLock::exclusive($root);
                fclose($guard);
                $lockDenied=false;
            }catch(RuntimeException){$lockDenied=true;}
        });
    $check($emissions===[[$master,'application/vnd.apple.mpegurl']]
        &&$lockDenied===true,
        'Trusted server emitter sees authenticated master bytes under source-maintenance lifetime guard');
    $delivery->deliverHls('/video/'.$id.'/low/seg-00000.ts',$memberId,$generation,$emit);
    $check(count($emissions)===2
        &&$emissions[1]=== [str_repeat("\x47",188),'video/mp2t'],
        'Verified segment delivery returns only registered bytes with fixed MIME');

    $denyDelivery=static function(string $label,?string $path=null,?int $who=null,?int $epoch=null)
        use($reject,$check,$delivery,$url,$memberId,$generation,$emit,&$emissions):void{
        $before=count($emissions);
        $reject(static fn()=>$delivery->deliverHls(
            $path??$url,$who??$memberId,$epoch??$generation,$emit
        ),$label);
        $check(count($emissions)===$before,$label.' cannot emit any bytes');
    };
    $denyDelivery('Unauthorized member session generation denied',null,null,$generation+1);
    $denyDelivery('Unknown member cannot receive HLS',null,999);
    $denyDelivery('Unknown HLS path refused','/video/'.$id.'/secrets.json');
    $denyDelivery('Path traversal never accesses private media','/video/'.$id.'/../master.m3u8');
    $pdo->exec("DELETE FROM ac_age_verifications WHERE user_id=17");
    $denyDelivery('Revoked age verification blocks video');
    $pdo->exec("INSERT INTO ac_age_verifications VALUES (17,UTC_TIMESTAMP(),NULL)");
    $pdo->exec("DELETE FROM ac_performer_records WHERE content_id=42");
    $denyDelivery('Withdrawn performer consent blocks video');
    $pdo->exec("INSERT INTO ac_performer_records (content_id,review_status,verified_at,consent_at)
        VALUES (42,'approved',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $performerId=(int)$pdo->lastInsertId();
    $scopePerformer($performerId,'binding_scope_0002');
    $pdo->exec("INSERT INTO ac_content_reports VALUES (42,'open')");
    $denyDelivery('Open abuse report blocks video');
    $pdo->exec("DELETE FROM ac_content_reports");
    $pdo->exec("UPDATE ac_member_password_resets SET session_generation=5 WHERE user_id=17");
    $denyDelivery('Rotated member password invalidates stale session');
    $pdo->exec("UPDATE ac_member_password_resets SET session_generation=4 WHERE user_id=17");
    file_put_contents($root.'/storage/license-cache.json',$deniedLicense);
    $denyDelivery('Revoked Pro license blocks verified HLS');
    file_put_contents($root.'/storage/license-cache.json',$validLicense);
    $_SERVER['HTTP_HOST']='other.example.test';
    $denyDelivery('Another hostname cannot reuse a signed Pro license');
    $_SERVER['HTTP_HOST']=$testDomain;
    $check(count($emissions)===2,'All negative authorization scenarios emitted zero additional bytes');

    // Invoke the actual HTTP controller on real disposable MySQL/MariaDB
    // using a synthetic signed member cookie. Internal API tests above do
    // not substitute for checking the final session-to-response boundary.
    $_SERVER['HTTPS']='on';
    $_SERVER['HTTP_HOST']=$testDomain;
    $controller=new \AdultCore\Http\PrivateVideoController($root);
    $httpRequest=static function(string $path,string $method='GET',bool $range=false)
        use($controller):array {
        if($range)$_SERVER['HTTP_RANGE']='bytes=0-9';
        else unset($_SERVER['HTTP_RANGE']);
        http_response_code(200);
        ob_start();
        try {
            $controller->handle($path,$method);
            return ['code'=>http_response_code(),'bytes'=>(string)ob_get_contents()];
        } finally {
            ob_end_clean();
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            unset($_SERVER['HTTP_RANGE']);
        }
    };
    $anonymous=$httpRequest($url);
    $check($anonymous===['code'=>404,'bytes'=>''],
        'Anonymous HLS request returns no private media bytes');
    \AdultCore\Member\MemberSession::start($root,true);
    \AdultCore\Member\MemberSession::login($memberId,$generation);
    $cookie=session_id();
    session_write_close();
    $_COOKIE['adultcore_member']=$cookie;
    $playlist=$httpRequest($url);
    $check($playlist===['code'=>200,'bytes'=>$master],
        'Authenticated HTTP controller emits only verified master playlist bytes');
    $segment=$httpRequest('/video/'.$id.'/low/seg-00000.ts');
    $check($segment===['code'=>200,'bytes'=>str_repeat("\x47",188)],
        'Authenticated HTTP controller emits exact private HLS segment bytes');
    // Provider-scoped opt-in only: the production HTTP route remains
    // default-off until a private site approval record selects this namespace.
    $pdo->exec("UPDATE ac_content SET visibility='purchase' WHERE id=42");
    $purchase->register('sandbox','video-order','video-payment',17,42,1499,'USD');
    $purchasedDelivery=new PrivateVideoDelivery($root,$pdo,true,false,'sandbox');
    $purchaseEmissions=[];
    $purchaseEmit=static function(string $bytes,string $mime)use(&$purchaseEmissions):void{
        $purchaseEmissions[]=[$bytes,$mime];
    };
    $deliverPurchase=static fn()=>$purchasedDelivery->deliverHls($url,$memberId,$generation,$purchaseEmit);
    $defaultLibrary=new \AdultCore\Membership\MemberLibrary($pdo);
    $purchaseLibrary=new \AdultCore\Membership\MemberLibrary($pdo,true,false,'sandbox');
    $wrongProviderLibrary=new \AdultCore\Membership\MemberLibrary($pdo,true,false,'other_provider');
    $videoPolicy=new \AdultCore\Pro\PrivateVideoAccess($pdo,true,false,'sandbox');
    $eligible=static fn(int $asset):bool=>$videoPolicy->authorize($memberId,$generation,$asset,true)!==null
        &&$binding->hasApprovedBinding($asset);
    $check($purchaseLibrary->visible(17)===[]&&$purchaseLibrary->detail(17,42,$eligible)===null,
        'Pending purchase exposes no library metadata');
    $reject($deliverPurchase,'Pending one-time purchase cannot emit a playlist');
    $check($purchaseEmissions===[],'Pending purchase emitted no bytes');
    $purchase->applyVerified('sandbox','video-confirm','payment.confirmed',hash('sha256','video-confirm'),
        'video-order','video-payment',1499,'USD');
    $owned=$purchaseLibrary->visible(17);
    $check($owned===[['id'=>42,'title'=>'Fixture <video>','visibility'=>'purchase']],
        'Opted-in library lists only authorized purchase metadata');
    $check($wrongProviderLibrary->visible(17)===[]
        &&$wrongProviderLibrary->detail(17,42,$eligible)===null,
        'Purchase from a different provider namespace grants no metadata');
    $check($defaultLibrary->visible(17)===[]&&$defaultLibrary->detail(17,42,$eligible)===null,
        'Existing member HTTP library remains default-off');
    $check($purchaseLibrary->visible(18)===[]&&$purchaseLibrary->detail(18,42,$eligible)===null,
        'Unrelated member cannot discover purchase metadata');
    $pdo->exec("INSERT INTO ac_users VALUES (19,'admin','active')");
    $check($purchaseLibrary->visible(19)===[]&&$purchaseLibrary->detail(19,42,$eligible)===null,
        'Administrator role is not a purchase entitlement');
    $pdo->exec("DELETE FROM ac_users WHERE id=19");
    $detail=$purchaseLibrary->detail(17,42,$eligible);
    $check(is_array($detail)&&$detail['media']===[['id'=>$id,'mime_type'=>'application/vnd.apple.mpegurl']],
        'Purchased detail includes only approved Pro binding metadata');
    $withoutBinding=$purchaseLibrary->detail(17,42);
    $check(is_array($withoutBinding)&&$withoutBinding['media']===[],
        'No trusted Pro callback means no purchased playable media');
    $html=\AdultCore\Membership\MemberLibrary::renderDetail($detail,true,true);
    $listHtml=\AdultCore\Membership\MemberLibrary::render($owned,true);
    $check(str_contains($html,'Fixture &lt;video&gt;')
        &&str_contains($html,'data-private-download="/downloads/'.$id.'/video.mp4"')
        &&!str_contains($html,'data-private-hls=')
        &&!str_contains($html,$bundle)&&!str_contains($html,$download)
        &&str_contains($listHtml,'One-time purchase')&&!str_contains($listHtml,'Fixture <video>'),
        'Purchased gallery exposes only the bounded same-origin control and no storage keys');
    $check(!str_contains(\AdultCore\Membership\MemberLibrary::render($owned),'Fixture'),
        'Default renderer does not disclose purchased titles');
    $reject(static fn()=>\AdultCore\Membership\MemberLibrary::renderDetail($detail,true),
        'Default detail renderer refuses purchase metadata');
    $deliverPurchase();
    $check($purchaseEmissions===[[$master,'application/vnd.apple.mpegurl']],
        'Opted-in purchased video emits exact registered playlist');
    $check($httpRequest($url)===['code'=>404,'bytes'=>''],
        'Public-facing HTTP controller remains default-off for purchases');
    $purchasedDelivery->deliverHls('/video/'.$id.'/low/seg-00000.ts',$memberId,$generation,$purchaseEmit);
    $check($purchaseEmissions[1]===[str_repeat("\x47",188),'video/mp2t'],
        'Opted-in purchased video emits verified segment bytes');
    $reject(static fn()=>$purchasedDelivery->deliverHls($url,$memberId,$generation+1,$purchaseEmit),
        'Paid purchase does not bypass session generation');
    $pdo->exec("UPDATE ac_performer_records SET consent_at=NULL WHERE content_id=42");
    $reject($deliverPurchase,'Paid purchase does not bypass withdrawn performer consent');
    $pdo->exec("UPDATE ac_performer_records SET consent_at=UTC_TIMESTAMP() WHERE content_id=42");
    $rangeEmissions=[];
    $rangeEmit=static function(string $bytes,int $offset,int $total,string $sha256)use(&$rangeEmissions):void{
        $rangeEmissions[]=[$bytes,$offset,$total,$sha256];
    };
    $start=VideoAssetBinding::CHUNK-4;$end=VideoAssetBinding::CHUNK+3;
    $deliverRange=static fn()=>$purchasedDelivery->deliverPurchasedRange($id,$memberId,$generation,$start,$end,$rangeEmit);
    $reject(static fn()=>$delivery->deliverPurchasedRange($id,$memberId,$generation,$start,$end,$rangeEmit),
        'Default-off delivery cannot expose purchased MP4 bytes');
    $wrongProviderDelivery=new PrivateVideoDelivery($root,$pdo,true,false,'other_provider');
    $reject(static fn()=>$wrongProviderDelivery->deliverPurchasedRange(
        $id,$memberId,$generation,$start,$end,$rangeEmit
    ),'Purchase from a different provider namespace cannot emit MP4 bytes');
    // Direct controller acceptance for the registered but default-off route.
    $downloadController=new \AdultCore\Http\PrivateDownloadController($root,'sandbox');
    $disabledDownloadController=new \AdultCore\Http\PrivateDownloadController($root);
    $downloadPath='/downloads/'.$id.'/video.mp4';
    $httpDownload=static function(string $method='GET',?string $range=null,bool $enabled=true,bool $conditional=false)
        use($downloadController,$disabledDownloadController,$downloadPath):array{
        if($range!==null)$_SERVER['HTTP_RANGE']=$range;
        else unset($_SERVER['HTTP_RANGE']);
        if($conditional)$_SERVER['HTTP_IF_RANGE']='"fixture"';
        else unset($_SERVER['HTTP_IF_RANGE']);
        http_response_code(200);ob_start();
        try{
            ($enabled?$downloadController:$disabledDownloadController)->handle($downloadPath,$method);
            return ['code'=>http_response_code(),'bytes'=>(string)ob_get_contents()];
        }finally{
            ob_end_clean();
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            unset($_SERVER['HTTP_RANGE'],$_SERVER['HTTP_IF_RANGE']);
        }
    };
    $header='bytes='.$start.'-'.$end;
    $check($httpDownload('GET',$header)===['code'=>206,'bytes'=>substr($mp4,$start,8)],
        'Opted-in controller returns verified purchased MP4 range');
    $check($httpDownload('GET',$header,false)===['code'=>404,'bytes'=>''],
        'Default-off controller denies paid purchase');
    $check($httpDownload('GET',null)===['code'=>404,'bytes'=>''],
        'No range cannot trigger a full-object response');
    $check($httpDownload('GET',$header,true,true)===['code'=>404,'bytes'=>''],
        'Conditional request emits no bytes');
    $check($httpDownload('HEAD',$header)===['code'=>405,'bytes'=>''],
        'HEAD cannot disclose purchased object size');
    $check($httpDownload('GET','bytes=0-1,4-5')===['code'=>404,'bytes'=>''],
        'Multiple ranges denied without bytes');
    $check($httpDownload('GET','bytes='.strlen($mp4).'-'.strlen($mp4))===['code'=>404,'bytes'=>''],
        'Out-of-object range does not disclose object size in a 416');
    $deliverRange();
    $check($rangeEmissions===[[substr($mp4,$start,8),$start,strlen($mp4),$digest]],
        'Purchased cross-chunk range returns exact verified bytes and bounds');
    $reject(static fn()=>$purchasedDelivery->deliverPurchasedRange($id,$memberId,$generation,0,VideoAssetBinding::CHUNK,$rangeEmit),
        'Oversized range refused');
    $reject(static fn()=>$purchasedDelivery->deliverPurchasedRange($id,$memberId,$generation,strlen($mp4),strlen($mp4),$rangeEmit),
        'Out-of-object range refused');
    $write($dir.'/'.$download.'.mp4',substr($mp4,0,-1).'Z');
    $reject($deliverRange,'Corrupted intersecting chunk outside selected bytes still denies range');
    $write($dir.'/'.$download.'.mp4',$mp4);
    $check(count($rangeEmissions)===1,'Denied ranges never emit partial bytes or metadata');
    $purchase->applyVerified('sandbox','video-chargeback','payment.chargeback',hash('sha256','video-chargeback'),
        'video-order','video-payment',1499,'USD');
    $reject($deliverPurchase,'Chargeback immediately denies purchased playlist');
    $reject(static fn()=>$purchasedDelivery->deliverHls('/video/'.$id.'/low/seg-00000.ts',$memberId,$generation,$purchaseEmit),
        'Chargeback immediately denies purchased segment');
    $check(count($purchaseEmissions)===2,'All negative purchased delivery cases emitted no additional bytes');
    $check($purchaseLibrary->visible(17)===[]&&$purchaseLibrary->detail(17,42,$eligible)===null,
        'Chargeback removes purchased gallery title and detail immediately');
    $reject($deliverRange,'Chargeback immediately denies MP4 range');
    $check($httpDownload('GET',$header)===['code'=>404,'bytes'=>''],
        'Chargeback immediately denies purchased download controller');
    $check(count($rangeEmissions)===1,'Chargeback range emits nothing');
    $pdo->exec("UPDATE ac_content SET visibility='members' WHERE id=42");
    $check($httpRequest($url)===['code'=>200,'bytes'=>$master],
        'Existing members-only HTTP video remains unchanged');
    $reject($deliverRange,'Member-only playback access does not authorize purchased downloads');
    $head=$httpRequest($url,'HEAD');
    $check($head===['code'=>405,'bytes'=>''],
        'HEAD never exposes a protected HLS response');
    $range=$httpRequest($url,'GET',true);
    $check($range===['code'=>400,'bytes'=>''],
        'Unsupported media byte range fails closed without exposing object size');
    $badPath=$httpRequest('/video/'.$id.'/../master.m3u8');
    $check($badPath===['code'=>404,'bytes'=>''],
        'Noncanonical private media path cannot reach the provider');
    $oldHost=$_SERVER['HTTP_HOST'];
    $_SERVER['HTTP_HOST']='unlicensed.example.test';
    $wrongHost=$httpRequest($url);
    $_SERVER['HTTP_HOST']=$oldHost;
    $check($wrongHost===['code'=>404,'bytes'=>''],
        'Authenticated session cannot reuse another site license to stream media');

    $reject(static fn()=> $binding->readDownloadChunk($id,2),'Unregistered download chunk denied');
    $reject(static fn()=> $binding->readHls($id,'integrity.json'),'Manifest is not exposed as playback bytes');
    $write($stage.'/master.m3u8',str_replace('1000','9999',$master));
    $reject(static fn()=> $binding->readHls($id,'master.m3u8'),'Altered playlist denied');
    $write($stage.'/master.m3u8',$master);
    $write($dir.'/'.$download.'.mp4',substr($mp4,0,VideoAssetBinding::CHUNK).'evil-bytes');
    $reject(static fn()=> $binding->readDownloadChunk($id,1),'Same-length altered download chunk denied');
    $write($dir.'/'.$download.'.mp4',$mp4);
    $pdo->exec("UPDATE ac_media SET content_id=43 WHERE id=".$id);
    $reject(static fn()=> $binding->readHls($id,'master.m3u8'),'Remapped content cannot reuse binding');
    $pdo->exec("UPDATE ac_media SET content_id=42 WHERE id=".$id);
    $record=json_decode($prior,true,8,JSON_THROW_ON_ERROR);$record['provider']='foreign';
    $write($receipt,json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    $reject(static fn()=> $binding->readDownloadChunk($id,0),'Altered provider binding denied');
    $write($receipt,$prior);
    $hardlink=$root.'/storage/.linked-video-binding-test';
    if(!link($receipt,$hardlink))throw new RuntimeException('Cannot create video binding hardlink fixture.');
    try{
        $check(!$binding->hasApprovedBinding($id),
            'Hardlinked descriptor cannot appear as playable video');
        $reject(static fn()=>$binding->readHls($id,'master.m3u8'),
            'Hardlinked private video binding cannot authorize HLS delivery bytes');
        $reject(static fn()=>$binding->readDownloadChunk($id,0),
            'Hardlinked private video binding cannot authorize purchased download bytes');
    }finally{unlink($hardlink);}
    $check($binding->hasApprovedBinding($id)
        &&$binding->readHls($id,'master.m3u8')['bytes']===$master,
        'Removing private binding alias restores playable descriptor and video reads');
    $pdo->exec("UPDATE ac_media SET review_status='rejected' WHERE id=".$id);
    $check(!$binding->hasApprovedBinding($id),
        'Revoked media approval removes video player readiness');
    $reject(static fn()=> $binding->readDownloadChunk($id,0),'Revoked media approval blocks subsequent reads');
    $denyDelivery('Revoked media approval blocks previously authorized video delivery');
    $check(glob($root.'/storage/.video-binding-*')===[],'No unfinished binding stage left behind');
    echo "Passed {$checks} Pro private asset binding SQL checks.\n";
}finally{
    // The integration test owns ONLY its freshly created isolated tables.
    // Drop all synthetic membership/age/consent tables before the next
    // disposable MySQL/MariaDB acceptance job uses this connection.
    foreach ([
        'ac_purchase_intents','ac_payment_identities','ac_billing_events',
        'ac_member_password_resets','ac_age_verifications',
        'ac_performer_consent_scopes','ac_verification_receipts','ac_schema_migrations',
        'ac_member_email_confirmations','ac_performer_records',
        'ac_content_reports','ac_content','ac_users',
        'ac_media','ac_installations',
    ] as $table) {
        $pdo->exec('DROP TABLE IF EXISTS '.$table);
    }
    $remove($root);
}
