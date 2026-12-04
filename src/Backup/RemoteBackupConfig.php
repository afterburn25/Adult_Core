<?php

declare(strict_types=1);

namespace AdultCore\Backup;

use RuntimeException;

/** Owner-private, default-off S3-compatible backup configuration. */
final class RemoteBackupConfig
{
    /** @return array<string,mixed>|null */
    public static function load(string $root):?array
    {
        $path=$root.'/config/backup-remote.php';
        clearstatcache(true,$path);
        if(!file_exists($path)&&!is_link($path))return null;
        $parent=dirname($path);$parentInfo=@lstat($parent);$before=@lstat($path);
        if(is_link($parent)||is_link($path)||!is_readable($path)
            ||!is_array($parentInfo)||($parentInfo['mode']&0170000)!==0040000
            ||!is_array($before)||($before['mode']&0170000)!==0100000
            ||($before['nlink']??0)!==1||($before['size']??0)<1||($before['size']??0)>32768
            ||(DIRECTORY_SEPARATOR==='/'&&((($parentInfo['mode']&0077)!==0)||(($before['mode']&0077)!==0)))){
            throw new RuntimeException('Private remote backup configuration is unsafe.');
        }
        $config=(static function(string $privateFile):mixed{return require $privateFile;})($path);
        clearstatcache(true,$path);$after=@lstat($path);
        if(!is_array($after))throw new RuntimeException('Private remote backup configuration changed while loading.');
        foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field){
            if(($before[$field]??null)!==($after[$field]??null))
                throw new RuntimeException('Private remote backup configuration changed while loading.');
        }
        if(!is_array($config)||($config['enabled']??false)!==true)return null;
        self::validate($config);
        return $config;
    }

    public static function ready(string $root):bool
    {
        try{return self::load($root)!==null&&function_exists('curl_init')&&extension_loaded('openssl');}
        catch(\Throwable){return false;}
    }

    /** @param array<string,mixed> $config */
    public static function validate(array $config):void
    {
        self::validateEndpoint($config['host']??null,$config['region']??null,$config['bucket']??null,
            $config['access_key']??null,$config['secret_key']??null);
        $prefix=$config['prefix']??null;$retain=$config['retain']??null;$timeout=$config['timeout_seconds']??null;
        if(!is_string($prefix)||strlen($prefix)<1||strlen($prefix)>200
            ||preg_match('~^(?!/)(?!.*//)(?!.*(?:^|/)\.\.?(?:/|$))[A-Za-z0-9._/-]+$~D',$prefix)!==1
            ||str_ends_with($prefix,'/')||!is_int($retain)||$retain<1||$retain>365
            ||!is_int($timeout)||$timeout<300||$timeout>86400){
            throw new RuntimeException('Invalid remote backup configuration.');
        }
    }

    public static function validateEndpoint(mixed $host,mixed $region,mixed $bucket,mixed $accessKey,mixed $secretKey):void
    {
        if(!is_string($host)||strlen($host)>253
            ||preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)!==1
            ||!is_string($region)||preg_match('/^[a-z0-9-]{1,40}$/D',$region)!==1
            ||!is_string($bucket)||preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D',$bucket)!==1
            ||str_contains($bucket,'..')||filter_var($bucket,FILTER_VALIDATE_IP)!==false
            ||!is_string($accessKey)||preg_match('/^[A-Za-z0-9_-]{8,128}$/D',$accessKey)!==1
            ||!is_string($secretKey)||strlen($secretKey)<16||strlen($secretKey)>256
            ||preg_match('/[\x00-\x20\x7f]/',$secretKey)){
            throw new RuntimeException('Invalid remote backup endpoint configuration.');
        }
    }
}
