<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use JsonException;
use RuntimeException;

/** Strict, inert persistence contract for private theme customization state. */
final class ThemeCustomization
{
    public const SCHEMA='adult-core-theme-customization-v1';
    public const MAX_BYTES=131_072;
    public const BREAKPOINTS=['desktop','tablet','mobile'];

    private const ALIGNMENTS=['start','center','end'];
    private const SHADOWS=['none','soft','strong'];
    private const GLOWS=['none','soft','strong'];
    private const OUTLINES=['none','light','dark','accent'];
    private const SOFT_FADES=['none','soft','strong'];
    private const MAX_EDITOR_LABEL_BYTES=80;

    /** @return array{schema:string,theme_id:string,slots:array<string,list<array<string,mixed>>>} */
    public static function empty(string $themeId):array
    {
        self::assertThemeId($themeId);
        return ['schema'=>self::SCHEMA,'theme_id'=>$themeId,'slots'=>[]];
    }

    /** @param array<string,mixed>|string $value @param array<string,mixed> $blueprint
     * @return array{schema:string,theme_id:string,slots:array<string,list<array<string,mixed>>>}
     */
    public static function decode(array|string $value,string $themeId,array $blueprint):array
    {
        self::assertThemeId($themeId);
        if (is_string($value)) {
            if ($value===''||strlen($value)>self::MAX_BYTES||str_contains($value,"\0")) {
                throw new RuntimeException('Theme customization is empty, oversized or contains invalid bytes.');
            }
            try {$value=json_decode($value,true,32,JSON_THROW_ON_ERROR);}
            catch (JsonException) {throw new RuntimeException('Theme customization contains invalid JSON.');}
        }
        if (!is_array($value)||array_is_list($value)) throw new RuntimeException('Invalid theme customization.');
        self::assertExactKeys($value,['schema','slots','theme_id'],'theme customization');
        if (($value['schema']??null)!==self::SCHEMA||($value['theme_id']??null)!==$themeId) {
            throw new RuntimeException('Theme customization identity does not match the selected theme.');
        }
        $definitions=self::slotDefinitions($blueprint);
        $slots=$value['slots']??null;
        if (!is_array($slots)||array_is_list($slots)) throw new RuntimeException('Invalid theme customization slots.');
        $normalized=[];
        foreach ($slots as $role=>$assignments) {
            if (!is_string($role)||!isset($definitions[$role])||!is_array($assignments)||!array_is_list($assignments)) {
                throw new RuntimeException('Unknown theme customization slot.');
            }
            $maximum=$definitions[$role]['cardinality']==='single'?1:8;
            if (count($assignments)>$maximum) throw new RuntimeException('Theme customization slot has too many assignments.');
            $slot=[];
            foreach ($assignments as $assignment) {
                $item=self::assignment($assignment,$definitions[$role]);
                if ($item!==null) $slot[]=$item;
                elseif ($definitions[$role]['cardinality']==='list') {
                    // List positions are stable identities. A bounded none
                    // placeholder removes only this index and must not compact
                    // later overrides or signed theme defaults.
                    $slot[]=['source'=>['kind'=>'none']];
                }
            }
            if ($slot!==[]) $normalized[$role]=$slot;
        }
        ksort($normalized,SORT_STRING);
        $result=['schema'=>self::SCHEMA,'theme_id'=>$themeId,'slots'=>$normalized];
        if (strlen(self::encode($result))>self::MAX_BYTES) throw new RuntimeException('Theme customization is too large.');
        return $result;
    }

    /** @param array<string,mixed> $customization */
    public static function encode(array $customization):string
    {
        return json_encode($customization,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string,mixed> $customization @return list<int> */
    public static function designAssetIds(array $customization):array
    {
        $ids=[];
        foreach (($customization['slots']??[]) as $assignments) {
            foreach ($assignments as $assignment) {
                if (($assignment['source']['kind']??null)==='design') $ids[]=(int)$assignment['source']['asset_id'];
            }
        }
        $ids=array_values(array_unique($ids));sort($ids,SORT_NUMERIC);return $ids;
    }

    /** @param mixed $value @param array{type:string,cardinality:string,assets:list<string>} $definition
     * @return null|array{source:array<string,mixed>,responsive:array<string,array<string,mixed>>,effects:array<string,mixed>}
     */
    private static function assignment(mixed $value,array $definition):?array
    {
        if (!is_array($value)||array_is_list($value)) throw new RuntimeException('Invalid theme customization assignment.');
        $source=$value['source']??null;
        if (!is_array($source)||array_is_list($source)||!is_string($source['kind']??null)
            ||!in_array($source['kind'],['none','package','design'],true)) {
            throw new RuntimeException('Invalid theme customization source.');
        }
        if ($source['kind']==='none') {
            self::assertExactKeys($value,['source'],'empty theme customization assignment');
            self::assertExactKeys($source,['kind'],'empty theme customization source');
            return null;
        }
        $keys=array_keys($value);sort($keys,SORT_STRING);
        if ($keys!==['effects','responsive','source']&&$keys!==['editor','effects','responsive','source']) {
            throw new RuntimeException('Invalid theme customization assignment fields.');
        }
        if ($source['kind']==='package') {
            self::assertExactKeys($source,['asset','kind'],'package theme customization source');
            $asset=$source['asset']??null;
            if (!is_string($asset)||!in_array($asset,$definition['assets'],true)) {
                throw new RuntimeException('Theme customization package asset is not declared by this signed slot.');
            }
            $source=['kind'=>'package','asset'=>$asset];
        } else {
            self::assertExactKeys($source,['asset_id','kind'],'design theme customization source');
            if (!is_int($source['asset_id']??null)||$source['asset_id']<1) {
                throw new RuntimeException('Invalid local design image assignment.');
            }
            $source=['kind'=>'design','asset_id'=>$source['asset_id']];
        }
        $responsive=$value['responsive']??null;
        if (!is_array($responsive)||array_is_list($responsive)) throw new RuntimeException('Invalid theme customization responsive settings.');
        self::assertExactKeys($responsive,self::BREAKPOINTS,'theme customization responsive settings');
        $normalizedResponsive=[];
        foreach (self::BREAKPOINTS as $breakpoint) {
            $transform=$responsive[$breakpoint]??null;
            if (!is_array($transform)||array_is_list($transform)) throw new RuntimeException('Invalid theme customization breakpoint.');
            self::assertExactKeys($transform,['alignment','layer','scale','visible','x','y'],'theme customization breakpoint');
            if (!is_int($transform['x']??null)||$transform['x'] < -100||$transform['x'] > 200
                ||!is_int($transform['y']??null)||$transform['y'] < -100||$transform['y'] > 200
                ||!is_int($transform['scale']??null)||$transform['scale'] < 10||$transform['scale'] > 300
                ||!is_int($transform['layer']??null)||$transform['layer'] < -100||$transform['layer'] > 100
                ||!in_array($transform['alignment']??null,self::ALIGNMENTS,true)
                ||!is_bool($transform['visible']??null)) {
                throw new RuntimeException('Invalid theme customization breakpoint values.');
            }
            $normalizedResponsive[$breakpoint]=[
                'x'=>$transform['x'],'y'=>$transform['y'],'scale'=>$transform['scale'],
                'alignment'=>$transform['alignment'],'visible'=>$transform['visible'],'layer'=>$transform['layer'],
            ];
        }
        $effects=$value['effects']??null;
        if (!is_array($effects)||array_is_list($effects)) throw new RuntimeException('Invalid theme customization effects.');
        self::assertExactKeys($effects,['brightness','contrast','glow','opacity','outline','shadow','soft_fade'],'theme customization effects');
        if (!is_int($effects['opacity']??null)||$effects['opacity']<0||$effects['opacity']>100
            ||!is_int($effects['brightness']??null)||$effects['brightness']<0||$effects['brightness']>200
            ||!is_int($effects['contrast']??null)||$effects['contrast']<0||$effects['contrast']>200
            ||!in_array($effects['shadow']??null,self::SHADOWS,true)
            ||!in_array($effects['glow']??null,self::GLOWS,true)
            ||!in_array($effects['outline']??null,self::OUTLINES,true)
            ||!in_array($effects['soft_fade']??null,self::SOFT_FADES,true)) {
            throw new RuntimeException('Invalid theme customization effect values.');
        }
        $result=['source'=>$source,'responsive'=>$normalizedResponsive,'effects'=>[
            'opacity'=>$effects['opacity'],'brightness'=>$effects['brightness'],'contrast'=>$effects['contrast'],
            'shadow'=>$effects['shadow'],'glow'=>$effects['glow'],'outline'=>$effects['outline'],
            'soft_fade'=>$effects['soft_fade'],
        ]];
        if (array_key_exists('editor',$value)) {
            $editor=$value['editor'];
            if (!is_array($editor)||array_is_list($editor)) throw new RuntimeException('Invalid theme customization editor metadata.');
            self::assertExactKeys($editor,['label','locked'],'theme customization editor metadata');
            $label=$editor['label']??null;$locked=$editor['locked']??null;
            if (!is_string($label)||strlen($label)>self::MAX_EDITOR_LABEL_BYTES||str_contains($label,"\0")
                ||preg_match('/[\x00-\x1F\x7F]/D',$label)===1||!is_bool($locked)) {
                throw new RuntimeException('Invalid theme customization editor metadata values.');
            }
            $label=trim($label);
            if ($label!==''||$locked) $result['editor']=['label'=>$label,'locked'=>$locked];
        }
        return $result;
    }

    /** @param array<string,mixed> $blueprint
     * @return array<string,array{type:string,cardinality:string,assets:list<string>}>
     */
    private static function slotDefinitions(array $blueprint):array
    {
        if (!in_array($blueprint['schema']??null,
                [ThemePackageBlueprint::SCHEMA,ThemeBlueprintV2::SCHEMA],true)
            ||!is_array($blueprint['slots']??null)||!array_is_list($blueprint['slots'])) {
            throw new RuntimeException('A validated signed theme blueprint is required.');
        }
        $definitions=ThemePackageBlueprint::slotDefinitions($blueprint['schema']);
        $result=[];
        foreach ($blueprint['slots'] as $slot) {
            $role=is_array($slot)?($slot['role']??null):null;
            if (!is_string($role)||!isset($definitions[$role])||isset($result[$role])) {
                throw new RuntimeException('Theme blueprint slot vocabulary is invalid.');
            }
            $required=$definitions[$role];
            if (($slot['id']??null)!==$role||($slot['type']??null)!==$required['type']) {
                throw new RuntimeException('Theme blueprint slot identity is invalid.');
            }
            $assets=[];
            if ($required['cardinality']==='list') {
                if (!is_array($slot['assets']??null)||!array_is_list($slot['assets'])) throw new RuntimeException('Theme blueprint slot assets are invalid.');
                foreach ($slot['assets'] as $value) {
                    $asset=ThemePackageBlueprint::assetReference($value);
                    if ($asset===null) throw new RuntimeException('Theme blueprint slot assets are invalid.');
                    $assets[]=$asset['path'];self::assertPackageAsset($asset['path'],$required['type']);
                }
            } elseif (($asset=ThemePackageBlueprint::assetReference($slot['asset']??null))!==null) {
                $assets[]=$asset['path'];self::assertPackageAsset($asset['path'],$required['type']);
            }
            elseif (($slot['asset']??null)!==null) throw new RuntimeException('Theme blueprint slot asset is invalid.');
            if (count($assets)>8||count(array_unique($assets))!==count($assets)) {
                throw new RuntimeException('Theme blueprint slot assets are invalid.');
            }
            $result[$role]=['type'=>$required['type'],'cardinality'=>$required['cardinality'],'assets'=>$assets];
        }
        $actual=array_keys($result);$required=array_keys(ThemePackageBlueprint::REQUIRED_SLOTS);
        if (array_diff($required,$actual)!==[]) throw new RuntimeException('Theme blueprint slot vocabulary is incomplete.');
        return $result;
    }

    private static function assertThemeId(string $themeId):void
    {
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/D',$themeId)!==1) throw new RuntimeException('Invalid stable theme identifier.');
    }

    private static function assertPackageAsset(string $asset,string $type):void
    {
        if (strlen($asset)>160||!str_starts_with($asset,'assets/')||str_contains($asset,'\\')
            ||str_contains($asset,'//')||preg_match('#(^|/)\.\.?(/|$)#',$asset)
            ||preg_match('#^[A-Za-z0-9_./-]+$#D',$asset)!==1
            ||preg_match($type==='creator_cutout'?'/\.(?:png|webp)$/iD':'/\.(?:png|jpe?g|webp)$/iD',$asset)!==1) {
            throw new RuntimeException('Theme blueprint slot asset is not a safe signed local path.');
        }
    }

    /** @param array<string,mixed> $value @param list<string> $expected */
    private static function assertExactKeys(array $value,array $expected,string $label):void
    {
        $keys=array_keys($value);sort($keys,SORT_STRING);sort($expected,SORT_STRING);
        if ($keys!==$expected) throw new RuntimeException('Invalid '.$label.' fields.');
    }
}
