<?php
declare(strict_types=1);

namespace AdultCore\Design;

use RuntimeException;

/** Data-only layout document; no arbitrary HTML, CSS, scripts or external URLs. */
final class VisualLayout
{
    public const VERSION = 1;
    public const MAX_BYTES = 131072;

    public static function empty(): array
    {
        return ['version'=>self::VERSION,'rows'=>[]];
    }

    public static function decode(string $json): array
    {
        if (strlen($json)>self::MAX_BYTES) throw new RuntimeException('Layout is too large.');
        try { $value=json_decode($json,true,16,JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new RuntimeException('Invalid layout JSON.'); }
        return self::validate($value);
    }

    public static function validate(mixed $value): array
    {
        self::shape($value,['version','rows']);
        if ($value['version']!==self::VERSION) throw new RuntimeException('Unsupported layout version.');
        self::items($value['rows'],0,30);
        $rows=[];$total=0;
        foreach ($value['rows'] as $row) {
            self::shape($row,['columns','gap']);
            self::items($row['columns'],1,6);
            $gap=self::integer($row['gap'],0,64);
            $columns=[];$width=0;
            foreach ($row['columns'] as $column) {
                self::shape($column,['width','elements']);
                $span=self::integer($column['width'],1,12);
                $width+=$span;
                self::items($column['elements'],0,20);
                $elements=[];
                foreach ($column['elements'] as $element) {
                    if (++$total>200) throw new RuntimeException('Too many layout elements.');
                    $elements[]=self::element($element);
                }
                $columns[]=['width'=>$span,'elements'=>$elements];
            }
            if ($width!==12) throw new RuntimeException('Column widths must total twelve grid units.');
            $rows[]=['columns'=>$columns,'gap'=>$gap];
        }
        return ['version'=>self::VERSION,'rows'=>$rows];
    }

    private static function element(mixed $value): array
    {
        if (!is_array($value)) throw new RuntimeException('Invalid element.');
        switch ($value['type']??null) {
            case 'text':
                self::shape($value,['type','text','size','align']);
                if (!is_string($value['text'])||strlen($value['text'])>4000
                    ||preg_match('//u',$value['text'])!==1||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value['text']))
                    throw new RuntimeException('Invalid element text.');
                if (!in_array($value['align'],['left','center','right'],true))
                    throw new RuntimeException('Invalid text alignment.');
                return ['type'=>'text','text'=>$value['text'],'size'=>self::integer($value['size'],12,96),'align'=>$value['align']];
            case 'image':
                self::shape($value,['type','asset_id','width','alt']);
                if (!is_string($value['alt'])||strlen($value['alt'])>240||preg_match('//u',$value['alt'])!==1
                    ||preg_match('/[\x00-\x1f\x7f]/',$value['alt']))
                    throw new RuntimeException('Invalid image description.');
                return ['type'=>'image','asset_id'=>self::integer($value['asset_id'],1,PHP_INT_MAX),
                    'width'=>self::integer($value['width'],10,100),'alt'=>$value['alt']];
            case 'spacer':
                self::shape($value,['type','height']);
                return ['type'=>'spacer','height'=>self::integer($value['height'],4,160)];
            default:
                throw new RuntimeException('Unsupported layout element.');
        }
    }

    private static function shape(mixed $value,array $keys): void
    {
        if (!is_array($value)||count($value)!==count($keys)||array_diff($keys,array_keys($value))!==[])
            throw new RuntimeException('Invalid layout fields.');
    }

    private static function items(mixed $value,int $min,int $max): void
    {
        if (!is_array($value)||!array_is_list($value)||count($value)<$min||count($value)>$max)
            throw new RuntimeException('Invalid layout collection.');
    }

    private static function integer(mixed $value,int $min,int $max): int
    {
        if (!is_int($value)||$value<$min||$value>$max) throw new RuntimeException('Invalid layout dimension.');
        return $value;
    }
}
