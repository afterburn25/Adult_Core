<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Creator\CreatorVideoReview;
use AdultCore\Creator\CreatorVideoReviewSchema;
use AdultCore\Creator\SignedCreatorVideoScan;
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallInput;
use RuntimeException;
use Throwable;

/** Disabled unless a private, contracted creator-video scanner is configured. */
final class CreatorVideoScanWebhookController
{
    public function __construct(private readonly string $root){}

    public function handle(string $method):void
    {
        header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
        if($method!=='POST'){header('Allow: POST');http_response_code(405);echo '{"error":"method"}';return;}
        if(!InstallInput::secureRequest($_SERVER)){http_response_code(403);echo '{"error":"secure transport required"}';return;}
        $file=$this->root.'/config/creator-video-scan.php';
        if(!is_file($file)||is_link($file)){http_response_code(404);echo '{"error":"not configured"}';return;}
        try{
            $cfg=require $file;
            if(!is_array($cfg)||($cfg['enabled']??false)!==true||!is_string($cfg['provider']??null)
                ||!is_string($cfg['hmac_secret_hex']??null))throw new RuntimeException('Video scanner unavailable.');
            $type=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]));
            if($type!=='application/json'||(int)($_SERVER['CONTENT_LENGTH']??0)>8192){
                http_response_code(415);echo '{"error":"unsupported payload"}';return;
            }
            $body=file_get_contents('php://input',false,null,0,8193);
            if(!is_string($body)||strlen($body)>8192)throw new RuntimeException('Invalid video scan payload.');
            $claim=SignedCreatorVideoScan::verify($body,(string)($_SERVER['HTTP_X_AC_TIMESTAMP']??''),
                (string)($_SERVER['HTTP_X_AC_SIGNATURE']??''),$cfg['hmac_secret_hex']);
            $pdo=Connection::open($this->root);
            if(!CreatorVideoReviewSchema::installed($pdo))throw new RuntimeException('Video review schema unavailable.');
            $created=(new CreatorVideoReview($this->root,$pdo))->applyScan($cfg['provider'],$claim);
            http_response_code($created?202:200);
            echo json_encode(['accepted'=>true,'duplicate'=>!$created],JSON_THROW_ON_ERROR);
        }catch(Throwable){http_response_code(401);echo '{"error":"creator video scan rejected"}';}
    }
}
