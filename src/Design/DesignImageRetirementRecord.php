<?php
declare(strict_types=1);

namespace AdultCore\Design;

use RuntimeException;

/** Immutable, bounded recovery evidence; never a retirement authorization. */
final class DesignImageRetirementRecord
{
    public const SCHEMA='adult-core-design-image-retirement-v1';
    public const MAX_BYTES=2048;

    /** @return array{schema:string,asset_id:int,filename:string,mime:string,byte_size:int,public_ok:bool,created_at:string,sha256:string} */
    public static function decode(string $json,int $expectedId):array
    {
        if ($expectedId<1||$json===''||strlen($json)>self::MAX_BYTES) throw new RuntimeException('Invalid retirement record size or identity.');
        $row=json_decode($json,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($row)) throw new RuntimeException('Invalid retirement record.');
        $keys=array_keys($row);sort($keys,SORT_STRING);
        if ($keys!==['asset_id','byte_size','created_at','filename','mime','public_ok','schema','sha256']
            ||($row['schema']??null)!==self::SCHEMA||($row['asset_id']??null)!==$expectedId) {
            throw new RuntimeException('Invalid retirement record fields or identity.');
        }
        $ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
        if (!is_string($row['mime'])||!isset($ext[$row['mime']])||!is_string($row['filename'])
            ||preg_match('/^[a-f0-9]{40}\\.'.$ext[$row['mime']].'$/D',$row['filename'])!==1
            ||!is_int($row['byte_size'])||$row['byte_size']<32||$row['byte_size']>DesignImages::MAX_BYTES
            ||!is_bool($row['public_ok'])||!self::validDate($row['created_at'])||!is_string($row['sha256'])
            ||preg_match('/^[a-f0-9]{64}$/D',$row['sha256'])!==1) {
            throw new RuntimeException('Invalid retirement record metadata.');
        }
        return ['schema'=>self::SCHEMA,'asset_id'=>$expectedId,'filename'=>$row['filename'],'mime'=>$row['mime'],
            'byte_size'=>$row['byte_size'],'public_ok'=>$row['public_ok'],'created_at'=>$row['created_at'],'sha256'=>$row['sha256']];
    }

    private static function validDate(mixed $value):bool
    {
        if (!is_string($value)||preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})$/D',$value,$m)!==1) return false;
        return (int)$m[1]>=1000&&checkdate((int)$m[2],(int)$m[3],(int)$m[1])
            &&(int)$m[4]<24&&(int)$m[5]<60&&(int)$m[6]<60;
    }

    public static function fromCustody(int $id,array $asset,array $custody):array
    {
        $flag=$asset['public_ok']??null;
        $size=filter_var($asset['byte_size']??null,FILTER_VALIDATE_INT);
        if (!in_array($flag,[0,1,'0','1'],true)||!is_int($size)
            ||($custody['bytes']??null)!==$size
            ||($custody['relative_path']??null)!=='storage/design-assets/'.($asset['filename']??'')) {
            throw new RuntimeException('Retirement custody evidence does not match the asset.');
        }
        return self::decode(json_encode(['schema'=>self::SCHEMA,'asset_id'=>$id,
            'filename'=>$asset['filename']??null,'mime'=>$asset['mime']??null,'byte_size'=>$size,
            'public_ok'=>(int)$flag===1,'created_at'=>$asset['created_at']??null,'sha256'=>$custody['sha256']??null],JSON_THROW_ON_ERROR),$id);
    }
}
