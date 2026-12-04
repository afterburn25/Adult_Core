<?php

declare(strict_types=1);

namespace AdultCore\Backup;

use RuntimeException;
use Throwable;

/** Installation-authenticated local state of the last attempted deep remote check. */
final class RemoteBackupMonitorReceipt
{
    private const FILE='.remote-backup-monitor.json';
    private const SCHEMA='adult-core-remote-backup-monitor-v2';
    private const LEGACY_SCHEMA='adult-core-remote-backup-monitor-v1';
    private const MAX_BYTES=2048;
    private const ARCHIVE='/^adult-core-\d{8}T\d{6}Z(?:\.\d{6})?-[a-f0-9]{12}\.acfull$/D';

    /** @param array<string,mixed> $result @return array<string,mixed> */
    public static function publish(string $installedRoot,array $result,int $maxAgeHours,
        ?\DateTimeImmutable $now=null):array
    {
        if(array_keys($result)!==['archive','sha256','created_at','age_seconds','recognized_objects']
            ||!is_string($result['archive'])||preg_match(self::ARCHIVE,$result['archive'])!==1
            ||!is_string($result['sha256'])||preg_match('/^[a-f0-9]{64}$/D',$result['sha256'])!==1
            ||!self::archiveTimestamp($result['created_at'])||!is_int($result['age_seconds'])
            ||$result['age_seconds']<0||!is_int($result['recognized_objects'])
            ||$result['recognized_objects']<1||$result['recognized_objects']>5000
            ||$maxAgeHours<1||$maxAgeHours>8760)
            throw new RuntimeException('Remote backup monitor result cannot be recorded.');
        $root=self::root($installedRoot);
        $now??=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        $archiveTime=\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP',$result['created_at']);
        if($archiveTime===false)throw new RuntimeException('Remote backup monitor result timestamp is invalid.');
        $calculatedAge=$now->getTimestamp()-$archiveTime->getTimestamp();
        if($calculatedAge < -300||$calculatedAge>$maxAgeHours*3600
            ||abs(max(0,$calculatedAge)-$result['age_seconds'])>300)
            throw new RuntimeException('Remote backup monitor result freshness cannot be recorded.');
        $record=['schema'=>self::SCHEMA,'status'=>'success','archive'=>$result['archive'],'sha256'=>$result['sha256'],
            'archive_created_at'=>$result['created_at'],
            'checked_at'=>$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'max_age_hours'=>$maxAgeHours,'recognized_objects'=>$result['recognized_objects']];
        return self::persist($root,$record);
    }

    /** Record only that a fully attempted remote check failed; never persist provider error details. @return array<string,mixed> */
    public static function publishFailure(string $installedRoot,int $maxAgeHours,
        ?\DateTimeImmutable $now=null):array
    {
        if($maxAgeHours<1||$maxAgeHours>8760)
            throw new RuntimeException('Remote backup monitor failure cannot be recorded.');
        $root=self::root($installedRoot);
        $now??=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        $record=['schema'=>self::SCHEMA,'status'=>'failure',
            'checked_at'=>$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'max_age_hours'=>$maxAgeHours];
        return self::persist($root,$record);
    }

    /** @param array<string,mixed> $record @return array<string,mixed> */
    private static function persist(string $root,array $record):array
    {
        $storage=$root.'/storage';$parent=self::privateStorage($storage);
        $record['mac']=self::mac($root,$record,self::SCHEMA);
        $raw=json_encode($record,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        if(strlen($raw)>self::MAX_BYTES)throw new RuntimeException('Remote backup monitor receipt is too large.');
        $path=$storage.'/'.self::FILE;$previous=self::safeExisting($path);
        $temporary=$storage.'/.remote-backup-monitor.tmp-'.bin2hex(random_bytes(12));
        $old=umask(0077);try{$handle=@fopen($temporary,'x+b');}finally{umask($old);}
        if(!is_resource($handle))throw new RuntimeException('Cannot create remote backup monitor receipt update.');
        try{
            if(!chmod($temporary,0600)||fwrite($handle,$raw)!==strlen($raw)||!fflush($handle)
                ||(function_exists('fsync')&&!fsync($handle)))
                throw new RuntimeException('Cannot persist remote backup monitor receipt update.');
            $opened=fstat($handle);$named=@lstat($temporary);
            if(!self::privateFile($opened)||!self::privateFile($named)||is_link($temporary)
                ||$opened['dev']!==$named['dev']||$opened['ino']!==$named['ino']
                ||$opened['size']!==strlen($raw))
                throw new RuntimeException('Remote backup monitor receipt update is unsafe.');
        }catch(Throwable $error){fclose($handle);@unlink($temporary);throw $error;}
        fclose($handle);
        try{
            clearstatcache(true,$storage);$currentParent=@lstat($storage);
            if(!is_array($currentParent)||$currentParent['dev']!==$parent['dev']
                ||$currentParent['ino']!==$parent['ino'])
                throw new RuntimeException('Remote backup monitor storage changed during publication.');
            $current=self::safeExisting($path);
            if(!self::sameExisting($previous,$current))
                throw new RuntimeException('Remote backup monitor receipt changed during publication.');
            if(DIRECTORY_SEPARATOR!=='/'&&is_array($current)&&!unlink($path))
                throw new RuntimeException('Cannot replace remote backup monitor receipt on this development host.');
            if(!rename($temporary,$path)||!chmod($path,0600))
                throw new RuntimeException('Cannot publish remote backup monitor receipt.');
            if(DIRECTORY_SEPARATOR==='/'&&function_exists('fsync')){
                $directory=@fopen($storage,'rb');
                if(!is_resource($directory))throw new RuntimeException('Cannot open remote backup monitor storage for synchronization.');
                try{if(!fsync($directory))throw new RuntimeException('Cannot synchronize remote backup monitor storage.');}
                finally{fclose($directory);}
            }
            $verified=self::inspect($root);
            if(!is_array($verified)||$verified!==$record)
                throw new RuntimeException('Remote backup monitor receipt did not verify after publication.');
            return $verified;
        }finally{if(file_exists($temporary)||is_link($temporary))@unlink($temporary);}
    }

    /** @return null|array<string,mixed> */
    public static function inspect(string $installedRoot):?array
    {
        $root=self::root($installedRoot);$path=$root.'/storage/'.self::FILE;
        clearstatcache(true,$path);
        if(!file_exists($path)&&!is_link($path))return null;
        $before=@lstat($path);
        if(!self::privateFile($before)||is_link($path)||!is_readable($path)
            ||$before['size']<1||$before['size']>self::MAX_BYTES)
            throw new RuntimeException('Remote backup monitor receipt path is unsafe.');
        $handle=@fopen($path,'rb');
        if(!is_resource($handle))throw new RuntimeException('Remote backup monitor receipt cannot be read.');
        try{$opened=fstat($handle);$raw=stream_get_contents($handle,self::MAX_BYTES+1);$after=fstat($handle);}
        finally{fclose($handle);}
        clearstatcache(true,$path);$named=@lstat($path);
        if(!self::privateFile($opened)||!self::privateFile($after)||!self::privateFile($named)
            ||!is_string($raw)||strlen($raw)!==$opened['size'])
            throw new RuntimeException('Remote backup monitor receipt read is incomplete.');
        foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field){
            if($before[$field]!==$opened[$field]||$opened[$field]!==$after[$field]
                ||$after[$field]!==$named[$field])
                throw new RuntimeException('Remote backup monitor receipt changed during read.');
        }
        try{$record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
        catch(\JsonException $error){throw new RuntimeException('Remote backup monitor receipt is malformed.',0,$error);}
        $schema=is_array($record)&&is_string($record['schema']??null)?$record['schema']:'';
        $legacy=$schema===self::LEGACY_SCHEMA;
        $success=$legacy||($schema===self::SCHEMA&&($record['status']??null)==='success');
        $failure=$schema===self::SCHEMA&&($record['status']??null)==='failure';
        $expected=$legacy
            ?['schema','archive','sha256','archive_created_at','checked_at','max_age_hours','recognized_objects','mac']
            :($success
                ?['schema','status','archive','sha256','archive_created_at','checked_at','max_age_hours','recognized_objects','mac']
                :['schema','status','checked_at','max_age_hours','mac']);
        if(!is_array($record)||array_is_list($record)||(!$success&&!$failure)||array_keys($record)!==$expected
            ||!self::checkedTimestamp($record['checked_at'])||!is_int($record['max_age_hours'])
            ||$record['max_age_hours']<1||$record['max_age_hours']>8760
            ||($success&&(!is_string($record['archive'])||preg_match(self::ARCHIVE,$record['archive'])!==1
                ||!is_string($record['sha256'])||preg_match('/^[a-f0-9]{64}$/D',$record['sha256'])!==1
                ||!self::archiveTimestamp($record['archive_created_at'])||!is_int($record['recognized_objects'])
                ||$record['recognized_objects']<1||$record['recognized_objects']>5000))
            ||!is_string($record['mac'])||preg_match('/^[a-f0-9]{64}$/D',$record['mac'])!==1
            ||!hash_equals($record['mac'],self::mac($root,array_slice($record,0,-1,true),$schema)))
            throw new RuntimeException('Remote backup monitor receipt authentication failed.');
        return $record;
    }

    /** @return array{pass:bool,detail:string} */
    public static function health(string $installedRoot,?\DateTimeImmutable $now=null):array
    {
        $failure=['pass'=>false,'detail'=>'No current authenticated full remote-backup verification receipt is available. Run the installed monitor and investigate any nonzero result.'];
        try{
            $record=self::inspect($installedRoot);
            if(!is_array($record))return $failure;
            if(($record['status']??'success')!=='success')return $failure;
            $archive=\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP',$record['archive_created_at']);
            $checked=\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z',$record['checked_at'],new \DateTimeZone('UTC'));
            if($archive===false||$checked===false)return $failure;
            $now??=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));$current=$now->getTimestamp();
            $archiveAge=$current-$archive->getTimestamp();$checkAge=$current-$checked->getTimestamp();
            $maximum=$record['max_age_hours']*3600;
            if($archiveAge < -300||$checkAge < -300||$checked->getTimestamp()+300<$archive->getTimestamp()
                ||$archiveAge>$maximum||$checkAge>$maximum)return $failure;
            return ['pass'=>true,'detail'=>'A locally authenticated receipt records a complete remote archive verification within its configured freshness limit. This local check makes no provider request and does not prove scheduler or alert delivery.'];
        }catch(Throwable){return $failure;}
    }

    private static function root(string $installedRoot):string
    {
        $root=realpath($installedRoot);
        if($root===false||$root==='/'||!is_dir($root)||is_link($installedRoot))
            throw new RuntimeException('Remote backup monitor receipt has an unsafe application root.');
        return str_replace('\\','/',$root);
    }

    /** @return array<string,int> */
    private static function privateStorage(string $storage):array
    {
        clearstatcache(true,$storage);$info=@lstat($storage);
        if(!is_array($info)||is_link($storage)||($info['mode']&0170000)!==0040000
            ||!is_writable($storage)||(DIRECTORY_SEPARATOR==='/'&&($info['mode']&0077)!==0))
            throw new RuntimeException('Remote backup monitor receipt requires private writable storage.');
        return $info;
    }

    /** @return null|array<string,int> */
    private static function safeExisting(string $path):?array
    {
        clearstatcache(true,$path);
        if(!file_exists($path)&&!is_link($path))return null;
        $info=@lstat($path);
        if(!self::privateFile($info)||is_link($path))
            throw new RuntimeException('Remote backup monitor receipt target is unsafe.');
        return $info;
    }

    private static function sameExisting(?array $before,?array $after):bool
    {
        if($before===null||$after===null)return $before===$after;
        foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field)if($before[$field]!==$after[$field])return false;
        return true;
    }

    private static function privateFile(mixed $info):bool
    {
        return is_array($info)&&($info['mode']&0170000)===0100000&&$info['nlink']===1
            &&(DIRECTORY_SEPARATOR!=='/'||($info['mode']&0077)===0);
    }

    /** @param array<string,mixed> $record */
    private static function mac(string $root,array $record,string $schema):string
    {
        $path=$root.'/config/app-key.php';clearstatcache(true,$path);$before=@lstat($path);
        if(!self::privateFile($before)||is_link($path))
            throw new RuntimeException('Remote backup monitor receipt key is unavailable.');
        $key=@require $path;
        clearstatcache(true,$path);$after=@lstat($path);
        if(!self::privateFile($after)||!self::sameExisting($before,$after)||is_link($path))
            throw new RuntimeException('Remote backup monitor receipt key changed during use.');
        if(!is_string($key)||preg_match('/^[a-f0-9]{64}$/D',$key)!==1)
            throw new RuntimeException('Remote backup monitor receipt key is unavailable.');
        $binary=hex2bin($key);
        if(!is_string($binary))throw new RuntimeException('Remote backup monitor receipt key is invalid.');
        if(!in_array($schema,[self::SCHEMA,self::LEGACY_SCHEMA],true))
            throw new RuntimeException('Remote backup monitor receipt schema is invalid.');
        return hash_hmac('sha256',$schema."\n".json_encode($record,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$binary);
    }

    private static function archiveTimestamp(mixed $value):bool
    {
        $date=is_string($value)&&strlen($value)===25
            ?\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP',$value):false;
        return $date!==false&&$date->format('Y-m-d\\TH:i:sP')===$value&&$date->getOffset()===0;
    }

    private static function checkedTimestamp(mixed $value):bool
    {
        $date=is_string($value)&&strlen($value)===20
            ?\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z',$value,new \DateTimeZone('UTC')):false;
        return $date!==false&&$date->format('Y-m-d\\TH:i:s\\Z')===$value;
    }
}
