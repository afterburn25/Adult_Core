<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Billing\BillingAdapterIngress;
use AdultCore\Billing\BillingSchema;
use AdultCore\Billing\SignedBillingEvent;
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallInput;
use PDOException;
use RuntimeException;
use Throwable;

/** Default-off ingress for a separately contracted and reviewed processor adapter. */
final class BillingWebhookController
{
    public function __construct(private readonly string $root){}

    public function handle(string $method):void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if($method!=='POST'){
            header('Allow: POST');http_response_code(405);echo '{"error":"method"}';return;
        }
        if(!InstallInput::secureRequest($_SERVER)){
            http_response_code(403);echo '{"error":"secure transport required"}';return;
        }
        $file=$this->root.'/config/payment-adapter.php';
        if(!is_file($file)||is_link($file)){
            http_response_code(404);echo '{"error":"not configured"}';return;
        }
        try{
            $config=$this->loadConfiguration($file);
            if(!is_array($config)||($config['enabled']??false)!==true
                ||!is_string($config['provider']??null)
                ||preg_match('/^[a-z][a-z0-9_-]{2,39}$/D',$config['provider'])!==1
                ||!is_string($config['hmac_secret_hex']??null))
                throw new RuntimeException('Billing adapter unavailable.');
            $contentType=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]));
            if($contentType!=='application/json'||(int)($_SERVER['CONTENT_LENGTH']??0)>16384){
                http_response_code(415);echo '{"error":"unsupported payload"}';return;
            }
            $body=file_get_contents('php://input',false,null,0,16385);
            if(!is_string($body)||strlen($body)>16384)
                throw new RuntimeException('Invalid billing adapter payload.');
            $event=SignedBillingEvent::verify(
                $body,(string)($_SERVER['HTTP_X_AC_TIMESTAMP']??''),
                (string)($_SERVER['HTTP_X_AC_SIGNATURE']??''),$config['hmac_secret_hex']
            );
        }catch(Throwable){
            // Never expose provider identity, secret checks or payload details.
            http_response_code(401);echo '{"error":"billing event rejected"}';return;
        }
        try{
            $pdo=Connection::open($this->root);
            if(!BillingSchema::installed($pdo)){
                header('Retry-After: 60');http_response_code(503);
                echo '{"error":"billing event unavailable"}';return;
            }
        }catch(Throwable){
            header('Retry-After: 60');http_response_code(503);
            echo '{"error":"billing event unavailable"}';return;
        }
        try{
            $created=(new BillingAdapterIngress($pdo))->apply(
                $config['provider'],$event,hash('sha256',$body)
            );
            http_response_code($created?202:200);
            echo json_encode(['accepted'=>true,'duplicate'=>!$created],JSON_THROW_ON_ERROR);
        }catch(PDOException $error){
            $sqlState=(string)($error->errorInfo[0]??$error->getCode());
            if($sqlState==='23000'){
                http_response_code(409);echo '{"error":"billing event not applicable"}';return;
            }
            header('Retry-After: 60');http_response_code(503);
            echo '{"error":"billing event unavailable"}';
        }catch(RuntimeException){
            http_response_code(409);echo '{"error":"billing event not applicable"}';
        }catch(Throwable){
            header('Retry-After: 60');http_response_code(503);
            echo '{"error":"billing event unavailable"}';
        }
    }

    /** @return array<string,mixed> */
    private function loadConfiguration(string $file):array
    {
        clearstatcache(true,$file);
        $parent=dirname($file);
        $parentInfo=@lstat($parent);
        $before=@lstat($file);
        if(is_link($parent)||is_link($file)||!is_readable($file)
            ||!is_array($parentInfo)||($parentInfo['mode']&0170000)!==0040000
            ||!is_array($before)||($before['mode']&0170000)!==0100000
            ||($before['nlink']??0)!==1
            ||(DIRECTORY_SEPARATOR==='/'
                &&((($parentInfo['mode']&0077)!==0)||(($before['mode']&0077)!==0))))
            throw new RuntimeException('Billing adapter unavailable.');
        $config=(static function(string $privateFile):mixed{return require $privateFile;})($file);
        clearstatcache(true,$file);
        $after=@lstat($file);
        if(!is_array($after))throw new RuntimeException('Billing adapter unavailable.');
        foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field){
            if(($before[$field]??null)!==($after[$field]??null))
                throw new RuntimeException('Billing adapter unavailable.');
        }
        if(!is_array($config))throw new RuntimeException('Billing adapter unavailable.');
        return $config;
    }
}
