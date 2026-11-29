<?php

declare(strict_types=1);

namespace AdultCore\Package;

use RuntimeException;

/** Optional signed, inclusive-minimum/exclusive-maximum dependency constraints. */
final class DependencyVersions
{
    public static function requirements(array $manifest): array
    {
        if(!array_key_exists('dependency_versions',$manifest))return [];
        $list=$manifest['dependency_versions'];
        if(!is_array($list)||!array_is_list($list)||count($list)>40){
            throw new RuntimeException('Invalid signed dependency version list.');
        }
        $result=[];
        foreach($list as $entry){
            if(!is_array($entry)||count($entry)!==3||!is_string($entry['id']??null)
                ||$entry['id']===$manifest['id']||!in_array($entry['id'],$manifest['dependencies'],true)
                ||isset($result[$entry['id']])||!self::version($entry['min']??null)
                ||!self::version($entry['max_exclusive']??null)
                ||!version_compare($entry['min'],$entry['max_exclusive'],'<')){
                throw new RuntimeException('Invalid signed dependency version constraint.');
            }
            $result[$entry['id']]=['min'=>$entry['min'],'max_exclusive'=>$entry['max_exclusive']];
        }
        return $result;
    }

    private static function version(mixed $value):bool
    {
        return is_string($value)&&preg_match('/^(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})$/D',$value)===1;
    }

    public static function allows(array $range,string $version):bool
    {
        return self::version($version)&&version_compare($version,$range['min'],'>=')
            &&version_compare($version,$range['max_exclusive'],'<');
    }
}
