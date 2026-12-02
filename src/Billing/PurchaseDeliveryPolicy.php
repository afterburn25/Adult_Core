<?php

declare(strict_types=1);

namespace AdultCore\Billing;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * Read-only, default-off activation record for purchased MP4 delivery.
 *
 * The record contains no processor secret and cannot create a purchase. It
 * only selects the already-reviewed provider namespace whose independently
 * authenticated paid/refund/chargeback ledger may be used by the protected
 * route. Missing, linked, mutable, public or malformed records deny quietly.
 */
final class PurchaseDeliveryPolicy
{
    public const SCHEMA='adult-core-purchase-delivery-v1';

    public static function approvedProvider(string $root):?string
    {
        try {
            return self::load($root);
        } catch (Throwable) {
            return null;
        }
    }

    private static function load(string $root):?string
    {
        $config=$root.'/config';
        clearstatcache(true,$config);
        $dir=@lstat($config);
        if(!is_array($dir)||($dir['mode']&0170000)!==0040000||($dir['mode']&0022)!==0)
            throw new RuntimeException('Unsafe purchase delivery configuration directory.');

        $path=$config.'/purchase-delivery.json';
        if(!file_exists($path)&&!is_link($path))return null;
        clearstatcache(true,$path);
        $named=@lstat($path);
        if(!is_array($named)||($named['mode']&0170000)!==0100000||($named['mode']&0077)!==0
            ||$named['nlink']!==1||$named['size']<2||$named['size']>4096)
            throw new RuntimeException('Unsafe purchase delivery activation record.');

        $fp=@fopen($path,'rb');
        if(!is_resource($fp))throw new RuntimeException('Purchase delivery activation record unavailable.');
        try{
            $opened=fstat($fp);
            if(!is_array($opened)||$opened['ino']!==$named['ino']||$opened['dev']!==$named['dev']
                ||($opened['mode']&0170000)!==0100000||($opened['mode']&0077)!==0
                ||$opened['nlink']!==1||$opened['size']!==$named['size'])
                throw new RuntimeException('Purchase delivery activation record changed before read.');
            $raw=stream_get_contents($fp,4097);
            clearstatcache(true,$path);$after=@lstat($path);$end=fstat($fp);
            if(!is_string($raw)||strlen($raw)!==$opened['size']||!is_array($after)||!is_array($end))
                throw new RuntimeException('Purchase delivery activation record read failed.');
            foreach(['mode','nlink','ino','dev','size','mtime','ctime'] as $field)
                if($opened[$field]!==$after[$field]||$opened[$field]!==$end[$field])
                    throw new RuntimeException('Purchase delivery activation record changed during read.');
        }finally{fclose($fp);}

        try{$record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Invalid purchase delivery activation JSON.');}
        if(!is_array($record)||array_keys($record)!==[
            'schema','enabled','provider','approval_record_sha256','activated_at_utc'
        ]||$record['schema']!==self::SCHEMA||!is_bool($record['enabled']))
            throw new RuntimeException('Invalid purchase delivery activation record.');
        if($record['enabled']!==true)return null;
        if(!is_string($record['provider'])
            ||preg_match('/^[a-z][a-z0-9_-]{1,39}$/D',$record['provider'])!==1
            ||!is_string($record['approval_record_sha256'])
            ||preg_match('/^[a-f0-9]{64}$/D',$record['approval_record_sha256'])!==1
            ||!is_string($record['activated_at_utc'])
            ||preg_match('/^20[0-9]{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]Z$/D',$record['activated_at_utc'])!==1)
            throw new RuntimeException('Incomplete purchase delivery approval record.');
        $when=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$record['activated_at_utc']);
        if(!$when||$when->format('Y-m-d\TH:i:s\Z')!==$record['activated_at_utc'])
            throw new RuntimeException('Invalid purchase delivery activation time.');
        return $record['provider'];
    }
}
