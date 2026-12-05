<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Database\Connection;
use AdultCore\Design\DesignImages;
use AdultCore\Media\ImageMetadataPolicy;
use AdultCore\Website\PublicTeaserSchema;
use AdultCore\Website\PublicTeasers;
use Closure;
use Throwable;

/** Public delivery only for a currently published page/snapshot asset binding. */
final class PublicTeaserAssetController
{
    public function __construct(
        private readonly string $root,
        private readonly ?Closure $beforeStream=null,
    ) {}

    public function handle(string $path,string $method):void
    {
        if(!in_array($method,['GET','HEAD'],true)){
            header('Allow: GET, HEAD');http_response_code(405);return;
        }
        if(preg_match('#^/public-teaser-asset/(galleries|videos|updates)/([1-9][0-9]{0,17})$#D',$path,$match)!==1){
            http_response_code(404);return;
        }
        try{
            $pdo=Connection::open($this->root);
            if(!PublicTeaserSchema::installed($pdo)){http_response_code(404);return;}
            $asset=(new PublicTeasers($this->root,$pdo))->publishedAsset($match[1],(int)$match[2]);
            if($asset===null){http_response_code(404);return;}
            if(!self::streamAuthorized($this->root,$asset,$method==='HEAD',$this->beforeStream)){
                http_response_code(404);
            }
        }catch(Throwable){http_response_code(404);}
    }

    /**
     * Authorize and deliver one selected snapshot asset from one regular-file
     * handle. The path is never reopened after the retained digest is checked.
     *
     * @param array{filename:mixed,mime:mixed,byte_size:mixed,sha256:mixed} $asset
     */
    public static function streamAuthorized(string $root,array $asset,bool $head=false,?Closure $beforeStream=null):bool
    {
        $filename=(string)($asset['filename']??'');$mime=(string)($asset['mime']??'');
        $expectedSize=(int)($asset['byte_size']??0);$expectedDigest=(string)($asset['sha256']??'');
        if(preg_match('/^[a-f0-9]{40}\.(?:png|webp|jpg)$/D',$filename)!==1
            ||!in_array($mime,['image/png','image/webp','image/jpeg'],true)
            ||$expectedSize<32||$expectedSize>DesignImages::MAX_BYTES
            ||preg_match('/^[a-f0-9]{64}$/D',$expectedDigest)!==1)return false;
        $storage=$root.'/storage';$dir=$storage.'/design-assets';$path=$dir.'/'.$filename;
        if(!is_dir($storage)||is_link($storage)||!is_dir($dir)||is_link($dir)||is_link($path))return false;
        $handle=@fopen($path,'rb');if(!is_resource($handle))return false;
        try{
            $stat=@fstat($handle);
            if(!is_array($stat)||(($stat['mode']??0)&0170000)!==0100000
                ||(int)($stat['size']??-1)!==$expectedSize)return false;
            $bytes=stream_get_contents($handle);
            if(!is_string($bytes)||strlen($bytes)!==$expectedSize
                ||!hash_equals($expectedDigest,hash('sha256',$bytes)))return false;
            $actual=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $dimensions=@getimagesizefromstring($bytes);
            if($actual!==$mime||!is_array($dimensions)||($dimensions['mime']??'')!==$mime
                ||($dimensions[0]??0)<1||($dimensions[1]??0)<1
                ||$dimensions[0]>4096||$dimensions[1]>4096)return false;
            ImageMetadataPolicy::assertAllowedBytes($bytes,$mime);
            if($beforeStream!==null)$beforeStream($path);
            $extension=match($mime){'image/png'=>'png','image/webp'=>'webp','image/jpeg'=>'jpg'};
            header('Content-Type: '.$mime);header('Content-Length: '.(string)$expectedSize);
            header('Content-Disposition: inline; filename="public-teaser.'.$extension.'"');
            header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');
            // Emit the bounded bytes that were actually inspected and hashed.
            // A same-inode overwrite or pathname replacement after the hook
            // cannot change this immutable in-request value.
            if(!$head)echo $bytes;
            return true;
        }finally{fclose($handle);}
    }
}
