<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Database\Connection;
use AdultCore\Website\PublicCatalogSchema;
use AdultCore\Website\PublicCatalogs;
use Closure;
use Throwable;

/** Exact-bound public delivery for one published catalog preview image. */
final class PublicCatalogAssetController
{
    public function __construct(private readonly string $root,private readonly ?Closure $beforeStream=null) {}

    public function handle(string $path,string $method):void
    {
        if(!in_array($method,['GET','HEAD'],true)){header('Allow: GET, HEAD');http_response_code(405);return;}
        if(preg_match('#^/public-catalog-asset/(galleries|videos)/([a-z0-9][a-z0-9-]{0,39})/([1-9][0-9]{0,17})$#D',$path,$match)!==1){
            http_response_code(404);return;
        }
        try{
            $pdo=Connection::open($this->root);if(!PublicCatalogSchema::installed($pdo)){http_response_code(404);return;}
            $asset=(new PublicCatalogs($this->root,$pdo))->publishedAsset($match[1],$match[2],(int)$match[3]);
            if($asset===null||!PublicTeaserAssetController::streamAuthorized($this->root,$asset,$method==='HEAD',$this->beforeStream)){
                http_response_code(404);
            }
        }catch(Throwable){http_response_code(404);}
    }
}
