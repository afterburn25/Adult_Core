<?php
declare(strict_types=1);

namespace AdultCore\Design;

use RuntimeException;

/** Data-only layout document; no arbitrary HTML, CSS, scripts or external URLs. */
final class VisualLayout
{
    public const VERSION = 1;
    public const MAX_BYTES = 131072;
    public const BACKGROUNDS=['none','ink','slate','plum','burgundy','ivory'];
    public const FONTS=['inherit','sans','serif','mono'];
    public const COLORS=['inherit','white','ink','gold','rose','violet','muted'];
    public const WEIGHTS=['normal','medium','bold'];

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
        $rows=[];$total=0;$images=0;
        foreach ($value['rows'] as $row) {
            self::shape($row,['columns','gap'],['background','padding','background_hex','background_asset_id','background_fit','background_opacity','vertical_align','phone_order','hidden_on','tablet_gap','phone_gap','tablet_padding','phone_padding','effects','global_background','background_gradient','background_position','background_overlay']);
            self::items($row['columns'],1,6);
            $gap=self::integer($row['gap'],0,64);
            $columns=[];$width=0;
            foreach ($row['columns'] as $column) {
                self::shape($column,['width','elements'],['hidden_on']);
                $span=self::integer($column['width'],1,12);
                $width+=$span;
                self::items($column['elements'],0,20);
                $elements=[];
                foreach ($column['elements'] as $element) {
                    $normalizedElement=self::element($element);
                    foreach (self::walkElements([$normalizedElement]) as $node) {
                        if (++$total>200) throw new RuntimeException('Too many layout elements.');
                        $images+=match($node['type']) {
                            'image'=>1,'gallery','carousel'=>count($node['items']),default=>0
                        };
                        if ($images>200) throw new RuntimeException('Too many layout images.');
                    }
                    $elements[]=$normalizedElement;
                }
                $columns[]=self::visibility($column,['width'=>$span,'elements'=>$elements]);
            }
            if ($width!==12) throw new RuntimeException('Column widths must total twelve grid units.');
            $normalized=['columns'=>$columns,'gap'=>$gap];
            if (array_key_exists('background',$row)) $normalized['background']=self::choice($row['background'],self::BACKGROUNDS);
            if (array_key_exists('padding',$row)) $normalized['padding']=self::integer($row['padding'],0,64);
            if (array_key_exists('background_hex',$row)) $normalized['background_hex']=self::hex($row['background_hex']);
            if (array_key_exists('background_asset_id',$row)) {
                $normalized['background_asset_id']=self::integer($row['background_asset_id'],1,min(PHP_INT_MAX,9007199254740991));
                if (++$images>200) throw new RuntimeException('Too many layout images.');
            }
            if (array_key_exists('background_fit',$row)) $normalized['background_fit']=self::choice($row['background_fit'],['cover','contain']);
            if (array_key_exists('background_opacity',$row)) $normalized['background_opacity']=self::integer($row['background_opacity'],0,100);
            if (array_key_exists('vertical_align',$row)) $normalized['vertical_align']=self::choice($row['vertical_align'],['start','center','end','stretch']);
            if (array_key_exists('phone_order',$row)) $normalized['phone_order']=self::choice($row['phone_order'],['normal','reverse']);
            foreach (['tablet_gap','phone_gap','tablet_padding','phone_padding'] as $key) {
                if (array_key_exists($key,$row)) $normalized[$key]=self::integer($row[$key],0,64);
            }
            if (array_key_exists('global_background',$row)) $normalized['global_background']=self::choice($row['global_background'],GlobalColors::KEYS);
            if (array_key_exists('background_gradient',$row)) {
                $g=$row['background_gradient'];
                self::shape($g,['from','to','angle']);
                $angle=self::integer($g['angle'],0,315);
                if ($angle%45!==0) throw new RuntimeException('Gradient angle must use 45 degree increments.');
                $normalized['background_gradient']=['from'=>self::hex($g['from']),'to'=>self::hex($g['to']),'angle'=>$angle];
            }
            if (array_key_exists('background_position',$row)) {
                $p=$row['background_position'];
                self::shape($p,['x','y']);
                $x=self::integer($p['x'],0,100);$y=self::integer($p['y'],0,100);
                if ($x%5!==0||$y%5!==0) throw new RuntimeException('Background position must use 5 percent increments.');
                $normalized['background_position']=['x'=>$x,'y'=>$y];
            }
            if (array_key_exists('background_overlay',$row)) {
                $o=$row['background_overlay'];
                self::shape($o,['color','opacity']);
                $normalized['background_overlay']=['color'=>self::hex($o['color']),'opacity'=>self::integer($o['opacity'],0,100)];
            }
            $rows[]=self::effects($row,self::visibility($row,$normalized));
        }
        return ['version'=>self::VERSION,'rows'=>$rows];
    }

    /** Traverse already validated elements, including container children. */
    public static function walkElements(array $elements): iterable
    {
        foreach ($elements as $element) {
            yield $element;
            if ($element['type']==='container') yield from self::walkElements($element['elements']);
        }
    }

    private static function visibility(array $source,array $normalized): array
    {
        if (array_key_exists('hidden_on',$source)) {
            self::items($source['hidden_on'],0,3);
            $seen=[];
            foreach ($source['hidden_on'] as $device) {
                $device=self::choice($device,['desktop','tablet','phone']);
                if (isset($seen[$device])) throw new RuntimeException('Duplicate device visibility.');
                $seen[$device]=true;
            }
            $normalized['hidden_on']=array_keys($seen);
        }
        return $normalized;
    }

    private static function effects(array $source,array $normalized): array
    {
        if (!array_key_exists('effects',$source)) return $normalized;
        $effect=$source['effects'];
        self::shape($effect,['entrance','duration','delay','shadow','hover']);
        $duration=self::integer($effect['duration'],200,800);
        $delay=self::integer($effect['delay'],0,300);
        if ($duration%200!==0||$delay%100!==0) throw new RuntimeException('Invalid effect timing.');
        $normalized['effects']=[
            'entrance'=>self::choice($effect['entrance'],['none','fade','rise','zoom']),
            'duration'=>$duration,'delay'=>$delay,
            'shadow'=>self::choice($effect['shadow'],['none','soft','deep','glow']),
            'hover'=>self::choice($effect['hover'],['none','lift','grow'])
        ];
        return $normalized;
    }

    private static function element(mixed $value,bool $allowContainer=true): array
    {
        if (!is_array($value)) throw new RuntimeException('Invalid element.');
        $base=$value;
        unset($base['hidden_on'],$base['placement'],$base['effects']);
        $normalized=self::elementBody($base,$allowContainer);
        if (array_key_exists('placement',$value)) {
            if ($normalized['type']==='container') throw new RuntimeException('Only leaf widgets have canvas placement.');
            $p=$value['placement'];
            self::shape($p,['x','y','width','layer']);
            $width=self::integer($p['width'],10,100);
            $normalized['placement']=['x'=>self::integer($p['x'],0,100-$width),
                'y'=>self::integer($p['y'],0,90),'width'=>$width,'layer'=>self::integer($p['layer'],0,5)];
        }
        return self::effects($value,self::visibility($value,$normalized));
    }

    private static function elementBody(array $value,bool $allowContainer): array
    {
        if (!is_array($value)) throw new RuntimeException('Invalid element.');
        switch ($value['type']??null) {
            case 'text':
                self::shape($value,['type','text','size','align'],['font','color','weight','heading','color_hex','tablet_size','phone_size','typography','global_text_style','global_color']);
                if (!is_string($value['text'])||strlen($value['text'])>4000
                    ||preg_match('//u',$value['text'])!==1||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value['text']))
                    throw new RuntimeException('Invalid element text.');
                if (!in_array($value['align'],['left','center','right'],true))
                    throw new RuntimeException('Invalid text alignment.');
                $text=['type'=>'text','text'=>$value['text'],'size'=>self::integer($value['size'],12,96),'align'=>$value['align']];
                foreach (['font'=>self::FONTS,'color'=>self::COLORS,'weight'=>self::WEIGHTS,'heading'=>['body','h2','h3','h4']] as $key=>$choices) {
                    if (array_key_exists($key,$value)) $text[$key]=self::choice($value[$key],$choices);
                }
                if (array_key_exists('color_hex',$value)) $text['color_hex']=self::hex($value['color_hex']);
                foreach (['tablet_size','phone_size'] as $key) {
                    if (array_key_exists($key,$value)) $text[$key]=self::integer($value[$key],12,96);
                }
                if (array_key_exists('typography',$value)) $text['typography']=self::typography($value['typography']);
                if (array_key_exists('global_text_style',$value)) $text['global_text_style']=self::choice($value['global_text_style'],GlobalTextStyles::KEYS);
                if (array_key_exists('global_color',$value)) $text['global_color']=self::choice($value['global_color'],GlobalColors::KEYS);
                return $text;
            case 'image':
                self::shape($value,['type','asset_id','width','alt'],['align','tablet_width','phone_width','rotation','offset_x','offset_y','layer','radius']);
                if (!is_string($value['alt'])||strlen($value['alt'])>240||preg_match('//u',$value['alt'])!==1
                    ||preg_match('/[\x00-\x1f\x7f]/',$value['alt']))
                    throw new RuntimeException('Invalid image description.');
                $image=['type'=>'image','asset_id'=>self::integer($value['asset_id'],1,min(PHP_INT_MAX,9007199254740991)),
                    'width'=>self::integer($value['width'],10,100),'alt'=>$value['alt']];
                if (array_key_exists('align',$value)) $image['align']=self::choice($value['align'],['left','center','right']);
                foreach (['tablet_width'=>[10,100],'phone_width'=>[10,100],'rotation'=>[-180,180],
                    'offset_x'=>[-48,48],'offset_y'=>[-48,48],'layer'=>[0,5],'radius'=>[0,48]] as $key=>[$min,$max]) {
                    if (array_key_exists($key,$value)) $image[$key]=self::integer($value[$key],$min,$max);
                }
                return $image;
            case 'button':
                self::shape($value,['type','label','target','variant','align']);
                $label=$value['label'];
                if (!is_string($label)||trim($label)===''||strlen($label)>120||preg_match('//u',$label)!==1
                    ||preg_match('/[\x00-\x1f\x7f]/',$label)) throw new RuntimeException('Invalid button label.');
                $target=$value['target'];
                if (!is_string($target)||(!in_array($target,['/','/join','/members/login','/members','/members/library'],true)
                    &&preg_match('#^/p/[a-z0-9][a-z0-9-]{0,79}$#D',$target)!==1)) {
                    throw new RuntimeException('Choose a local page or membership destination.');
                }
                return ['type'=>'button','label'=>$label,'target'=>$target,
                    'variant'=>self::choice($value['variant'],['solid','outline']),
                    'align'=>self::choice($value['align'],['left','center','right'])];
            case 'gallery':
                self::shape($value,['type','items','columns','gap']);
                self::items($value['items'],1,8);
                $items=[];
                foreach ($value['items'] as $item) {
                    self::shape($item,['asset_id','alt']);
                    $image=self::element(['type'=>'image','asset_id'=>$item['asset_id'],'alt'=>$item['alt'],'width'=>100]);
                    $items[]=['asset_id'=>$image['asset_id'],'alt'=>$image['alt']];
                }
                return ['type'=>'gallery','items'=>$items,'columns'=>self::integer($value['columns'],1,4),
                    'gap'=>self::integer($value['gap'],0,32)];
            case 'divider':
                self::shape($value,['type','width','weight','color']);
                return ['type'=>'divider','width'=>self::integer($value['width'],10,100),
                    'weight'=>self::integer($value['weight'],1,8),
                    'color'=>self::choice($value['color'],self::COLORS)];
            case 'tabs':
                self::shape($value,['type','items','variant']);
                self::items($value['items'],1,8);
                $items=[];
                foreach ($value['items'] as $item) {
                    self::shape($item,['title','body']);
                    $items[]=['title'=>self::plainText($item['title'],120,true),'body'=>self::plainText($item['body'],2000,false)];
                }
                return ['type'=>'tabs','items'=>$items,'variant'=>self::choice($value['variant'],['plain','outlined','filled'])];
            case 'carousel':
                self::shape($value,['type','items','height','fit']);
                self::items($value['items'],1,8);
                $items=[];
                foreach ($value['items'] as $item) {
                    self::shape($item,['asset_id','alt']);
                    $image=self::element(['type'=>'image','asset_id'=>$item['asset_id'],'alt'=>$item['alt'],'width'=>100]);
                    $items[]=['asset_id'=>$image['asset_id'],'alt'=>$image['alt']];
                }
                $height=self::integer($value['height'],160,640);
                if ($height%20!==0) throw new RuntimeException('Carousel height must use 20 pixel increments.');
                return ['type'=>'carousel','items'=>$items,'height'=>$height,'fit'=>self::choice($value['fit'],['contain','cover'])];
            case 'member_links':
                self::shape($value,['type','title','body','actions','background','align']);
                self::items($value['actions'],1,5);
                $actions=[];
                foreach ($value['actions'] as $action) {
                    $action=self::choice($action,['join','login','account','library','recover']);
                    if (in_array($action,$actions,true)) throw new RuntimeException('Duplicate member action.');
                    $actions[]=$action;
                }
                return ['type'=>'member_links','title'=>self::plainText($value['title'],120,true),
                    'body'=>self::plainText($value['body'],2000,false),'actions'=>$actions,
                    'background'=>self::choice($value['background'],self::BACKGROUNDS),
                    'align'=>self::choice($value['align'],['left','center','right'])];
            case 'benefits':
                self::shape($value,['type','title','items','variant']);
                self::items($value['items'],1,8);
                $items=[];
                foreach ($value['items'] as $item) $items[]=self::plainText($item,240,true);
                return ['type'=>'benefits','title'=>self::plainText($value['title'],120,true),'items'=>$items,
                    'variant'=>self::choice($value['variant'],['plain','check','outlined'])];
            case 'accordion':
                self::shape($value,['type','items','variant']);
                self::items($value['items'],1,8);
                $items=[];
                foreach ($value['items'] as $item) {
                    self::shape($item,['title','body','open']);
                    if (!is_bool($item['open'])) throw new RuntimeException('Invalid accordion state.');
                    $items[]=['title'=>self::plainText($item['title'],120,true),
                        'body'=>self::plainText($item['body'],2000,false),'open'=>$item['open']];
                }
                return ['type'=>'accordion','items'=>$items,
                    'variant'=>self::choice($value['variant'],['plain','outlined','filled'])];
            case 'callout':
                self::shape($value,['type','title','body','background','align']);
                return ['type'=>'callout','title'=>self::plainText($value['title'],120,true),
                    'body'=>self::plainText($value['body'],2000,false),
                    'background'=>self::choice($value['background'],self::BACKGROUNDS),
                    'align'=>self::choice($value['align'],['left','center','right'])];
            case 'container':
                if (!$allowContainer) throw new RuntimeException('Containers cannot contain another container.');
                self::shape($value,['type','elements','direction','gap','padding','background'],['canvas_height']);
                self::items($value['elements'],0,12);
                $children=[];
                foreach ($value['elements'] as $child) $children[]=self::element($child,false);
                $container=['type'=>'container','elements'=>$children,
                    'direction'=>self::choice($value['direction'],['stack','row','free']),
                    'gap'=>self::integer($value['gap'],0,64),
                    'padding'=>self::integer($value['padding'],0,64),
                    'background'=>self::choice($value['background'],self::BACKGROUNDS)];
                if (array_key_exists('canvas_height',$value)) {
                    $height=self::integer($value['canvas_height'],160,800);
                    if ($height%20!==0) throw new RuntimeException('Canvas height must use 20 pixel increments.');
                    $container['canvas_height']=$height;
                }
                return $container;
            case 'spacer':
                self::shape($value,['type','height']);
                return ['type'=>'spacer','height'=>self::integer($value['height'],4,160)];
            default:
                throw new RuntimeException('Unsupported layout element.');
        }
    }

    private static function typography(mixed $value): array
    {
        self::shape($value,['line_height','letter_spacing','style','transform','decoration']);
        return [
            'line_height'=>self::integer($value['line_height'],10,22),
            'letter_spacing'=>self::integer($value['letter_spacing'],-2,8),
            'style'=>self::choice($value['style'],['normal','italic']),
            'transform'=>self::choice($value['transform'],['none','uppercase','lowercase','capitalize']),
            'decoration'=>self::choice($value['decoration'],['none','underline','line-through'])
        ];
    }

    private static function plainText(mixed $value,int $max,bool $singleLine): string
    {
        if (!is_string($value)||strlen($value)>$max||preg_match('//u',$value)!==1
            ||preg_match($singleLine?'/[\x00-\x1f\x7f]/':'/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)
            ||($singleLine&&trim($value)==='')) throw new RuntimeException('Invalid widget text.');
        return $value;
    }

    private static function shape(mixed $value,array $keys,array $optional=[]): void
    {
        if (!is_array($value)||array_diff($keys,array_keys($value))!==[]||array_diff(array_keys($value),array_merge($keys,$optional))!==[])
            throw new RuntimeException('Invalid layout fields.');
    }

    private static function hex(mixed $value): string
    {
        if (!is_string($value)||preg_match('/^#[0-9a-fA-F]{6}$/D',$value)!==1) throw new RuntimeException('Invalid custom color.');
        return strtolower($value);
    }

    private static function choice(mixed $value,array $choices): string
    {
        if (!is_string($value)||!in_array($value,$choices,true)) throw new RuntimeException('Invalid layout style.');
        return $value;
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
