<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use RuntimeException;

/**
 * Pure, inert candidate builder for the private creator-image wizard.
 *
 * It never uploads, persists, publishes or activates anything. The caller must
 * still verify local design assets and save through ThemeCustomizations.
 */
final class ThemeCreatorBatch
{
    public const MAX_UPLOADS=8;

    /**
     * @param array<string,mixed> $blueprint
     * @return array<string,array<string,mixed>>
     */
    public static function slots(array $blueprint):array
    {
        $public=array_fill_keys(ThemePublicPresentation::creatorRoles(),true);
        $result=[];
        foreach (($blueprint['slots']??[]) as $slot) {
            $role=is_array($slot)?($slot['role']??null):null;
            $required=is_string($role)?(ThemePackageBlueprint::REQUIRED_SLOTS[$role]??null):null;
            if (!is_string($role)||!is_array($required)||$required['type']!=='creator_cutout'||!isset($public[$role])) continue;
            $result[$role]=[
                'role'=>$role,
                'cardinality'=>$required['cardinality'],
                'responsive'=>$slot['responsive'],
                'effects'=>$slot['effects'],
                'layer'=>$slot['layer'],
            ];
        }
        if ($result===[]) throw new RuntimeException('The verified theme has no replaceable public creator slots.');
        return $result;
    }

    /**
     * Remove preview-only package demos from creator roles before a wizard can
     * carry state forward. Background roles and their package bytes are not
     * inspected or changed.
     *
     * @param array<string,mixed> $blueprint
     * @param array<string,mixed> $customization
     * @return array<string,mixed>
     */
    public static function withoutDemoAssignments(string $themeId,array $blueprint,array $customization):array
    {
        $customization=ThemeCustomization::decode($customization,$themeId,$blueprint);
        $demos=[];
        foreach (ThemePackageBlueprint::assetCatalog($blueprint,true) as $key=>$asset) {
            if (($asset['demo']??false)!==true||!is_string($asset['path']??null)) continue;
            foreach (array_keys(self::slots($blueprint)) as $role) {
                if ($key==='demo-'.$role||str_starts_with($key,'demo-'.$role.'-')) $demos[$role][$asset['path']]=true;
            }
        }
        foreach (array_keys(self::slots($blueprint)) as $role) {
            $kept=[];
            foreach (($customization['slots'][$role]??[]) as $assignment) {
                $source=$assignment['source']??[];
                if (($source['kind']??null)==='package'&&isset($demos[$role][$source['asset']??''])) continue;
                $kept[]=$assignment;
            }
            if ($kept===[]) unset($customization['slots'][$role]); else $customization['slots'][$role]=$kept;
        }
        ksort($customization['slots'],SORT_STRING);
        return ThemeCustomization::decode($customization,$themeId,$blueprint);
    }

    /**
     * @param array<string,mixed> $blueprint
     * @param array<string,mixed> $customization
     * @return list<array{role:string,index:int,label:string,cardinality:string}>
     */
    public static function positions(array $blueprint,array $customization,int $uploadCount):array
    {
        if ($uploadCount<0||$uploadCount>self::MAX_UPLOADS) throw new RuntimeException('Invalid creator upload count.');
        $result=[];
        foreach (self::slots($blueprint) as $role=>$slot) {
            $count=$slot['cardinality']==='single'?1:max(1,min(8,max(count($customization['slots'][$role]??[]),$uploadCount)));
            for ($index=0;$index<$count;++$index) {
                $result[]=['role'=>$role,'index'=>$index,'label'=>self::label($role,$index,$slot['cardinality']),'cardinality'=>$slot['cardinality']];
            }
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $blueprint
     * @param array<string,mixed> $base
     * @param array<string,mixed> $selections
     * @param list<int> $allowedAssetIds
     * @return array<string,mixed>
     */
    public static function assign(string $themeId,array $blueprint,array $base,array $selections,array $allowedAssetIds):array
    {
        $raw=ThemeCustomization::decode($base,$themeId,$blueprint);
        $base=self::withoutDemoAssignments($themeId,$blueprint,$raw);
        $allowed=array_fill_keys($allowedAssetIds,true);
        $positions=self::positions($blueprint,$base,count($allowedAssetIds));
        $expected=[];
        foreach ($positions as $position) $expected[$position['role']][$position['index']]=true;
        foreach ($selections as $role=>$items) {
            if (!is_string($role)||!isset($expected[$role])||!is_array($items)) throw new RuntimeException('Unknown creator slot assignment.');
            foreach ($items as $index=>$value) {
                if ((!is_int($index)&&(!is_string($index)||preg_match('/^[0-7]$/D',$index)!==1))
                    ||!isset($expected[$role][(int)$index])||!is_string($value)) {
                    throw new RuntimeException('Unknown creator slot assignment.');
                }
            }
        }
        $slots=self::slots($blueprint);$next=[];
        foreach ($positions as $position) {
            $role=$position['role'];$index=$position['index'];$choice=$selections[$role][$index]??null;
            if (!is_string($choice)) throw new RuntimeException('Choose an image for every declared creator position.');
            $current=$base['slots'][$role][$index]??null;
            if ($choice==='keep') {
                if (is_array($current)) $next[$role][]=$current;
                continue;
            }
            if ($choice==='none') continue;
            if (preg_match('/^design:([1-9][0-9]{0,17})$/D',$choice,$match)!==1) throw new RuntimeException('Choose a valid uploaded creator image.');
            $assetId=(int)$match[1];
            if (!isset($allowed[$assetId])) throw new RuntimeException('Creator image is not part of this private upload batch.');
            $template=$raw['slots'][$role][$index]??null;
            $assignment=is_array($current)?$current:(is_array($template)?$template:self::defaultAssignment($slots[$role]));
            $assignment['source']=['kind'=>'design','asset_id'=>$assetId];
            $next[$role][]=$assignment;
        }
        foreach (array_keys($slots) as $role) {
            if (isset($next[$role])) $base['slots'][$role]=array_values($next[$role]); else unset($base['slots'][$role]);
        }
        ksort($base['slots'],SORT_STRING);
        return ThemeCustomization::decode($base,$themeId,$blueprint);
    }

    /** @param array<string,mixed> $slot @return array<string,mixed> */
    private static function defaultAssignment(array $slot):array
    {
        $responsive=[];
        foreach (ThemeCustomization::BREAKPOINTS as $breakpoint) {
            $responsive[$breakpoint]=$slot['responsive'][$breakpoint]+['layer'=>$slot['layer']['z_index']];
        }
        return ['responsive'=>$responsive,'effects'=>$slot['effects']+['brightness'=>100,'contrast'=>100,'soft_fade'=>'none']];
    }

    private static function label(string $role,int $index,string $cardinality):string
    {
        $label=ucwords(str_replace('_',' ',$role));
        return $cardinality==='list'?$label.' #'.($index+1):$label;
    }
}
