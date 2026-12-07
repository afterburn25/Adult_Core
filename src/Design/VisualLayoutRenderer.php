<?php
declare(strict_types=1);

namespace AdultCore\Design;

use AdultCore\UI\Layout;

/**
 * Pure layout rendering. The caller must supply IDs independently authorized
 * for public decorative use. This class grants no access to stored images.
 */
final class VisualLayoutRenderer
{
    /** Generate only fixed selectors and strictly validated six-digit colors. */
    public static function colorsCss(array $document): string
    {
        $rules=[];
        foreach (VisualLayout::validate($document)['rows'] as $row) {
            if (isset($row['background_hex'])) {
                $hex=substr($row['background_hex'],1);
                $rules['bg-'.$hex]='.structured-row.vl-custom-bg-'.$hex.'{background-color:#'.$hex.'}';
            }
            if (isset($row['background_gradient'])) {
                $g=$row['background_gradient'];
                $key=self::gradientKey($g);
                $rules['gradient-'.$key]='.structured-row.vl-gradient-'.$key.'{background-image:linear-gradient('.$g['angle'].'deg,'.$g['from'].','.$g['to'].')}';
            }
            if (isset($row['background_overlay'])) {
                $hex=substr($row['background_overlay']['color'],1);
                $rules['overlay-'.$hex]='.structured-row-overlay.vl-overlay-'.$hex.'{background-color:#'.$hex.'}';
            }
            foreach ($row['columns'] as $column) foreach (VisualLayout::walkElements($column['elements']) as $element) {
                if ($element['type']==='text'&&isset($element['color_hex'])) {
                    $hex=substr($element['color_hex'],1);
                    $rules['text-'.$hex]='.structured-text.vl-custom-text-'.$hex.'{color:#'.$hex.'}';
                }
            }
        }
        return implode("\n",$rules);
    }

    private static function gradientKey(array $gradient): string
    {
        return substr($gradient['from'],1).'-'.substr($gradient['to'],1).'-'.$gradient['angle'];
    }

    private static function backgroundPositionClasses(array $row): string
    {
        $p=$row['background_position']??['x'=>50,'y'=>50];
        return ' vl-bg-x-'.$p['x'].' vl-bg-y-'.$p['y'];
    }

    private static function typographyClasses(array $element): string
    {
        if (!isset($element['typography'])) return '';
        $t=$element['typography'];
        $spacing=$t['letter_spacing'];
        return ' vl-leading-'.$t['line_height'].' vl-tracking-'.($spacing<0?'n'.abs($spacing):'p'.$spacing)
            .' vl-font-style-'.$t['style'].' vl-text-transform-'.$t['transform'].' vl-decoration-'.$t['decoration'];
    }

    private static function responsiveClasses(array $element,string $suffix): string
    {
        $classes='';
        foreach (['tablet','phone'] as $device) {
            $key=$device.'_'.$suffix;
            if (isset($element[$key])) $classes.=' vl-'.$key.'-'.$element[$key];
        }
        return $classes;
    }

    private static function imageClasses(array $element): string
    {
        $classes=self::responsiveClasses($element,'width');
        foreach (['rotation','offset_x','offset_y','layer','radius'] as $key) {
            if (isset($element[$key])) {
                $n=$element[$key];
                $classes.=' vl-'.$key.'-'.($n<0?'n'.abs($n):'p'.$n);
            }
        }
        return $classes;
    }

    private static function visibilityClasses(array $node): string
    {
        $classes='';
        foreach ($node['hidden_on']??[] as $device) $classes.=' vl-hide-'.$device;
        return $classes;
    }

    private static function effectClasses(array $node): string
    {
        if (!isset($node['effects'])) return '';
        $e=$node['effects'];
        return ' vl-entrance-'.$e['entrance'].' vl-duration-'.$e['duration'].' vl-delay-'.$e['delay']
            .' vl-shadow-'.$e['shadow'].' vl-hover-'.$e['hover'];
    }

    private static function renderElement(array $element,array $publicAssetIds,string $assetPrefix,bool $wrapVisibility=true): string
    {
        $html='';
        switch ($element['type']) {
            case 'text':
                $tag=($element['heading']??'body')==='body'?'div':$element['heading'];
                $html.='<'.$tag.' class="structured-text vl-font-'.$element['size'].' vl-align-'.$element['align']
                    .' vl-family-'.($element['font']??'inherit').' vl-color-'.($element['color']??'inherit')
                    .' vl-weight-'.($element['weight']??'normal')
                    .(isset($element['color_hex'])?' vl-custom-text-'.substr($element['color_hex'],1):'')
                    .self::responsiveClasses($element,'size').self::typographyClasses($element)
                    .(isset($element['global_text_style'])?' vl-global-text-'.$element['global_text_style']:'')
                    .(isset($element['global_color'])?' vl-global-color-'.$element['global_color']:'').'">'
                    .Layout::escape($element['text']).'</'.$tag.'>';
                break;
            case 'image':
                if (!in_array($element['asset_id'],$publicAssetIds,true)) break;
                $html.='<img class="structured-image vl-width-'.$element['width'].' vl-image-'.($element['align']??'center').self::imageClasses($element).'" loading="lazy" decoding="async" src="'
                    .$assetPrefix.$element['asset_id'].'" alt="'.Layout::escape($element['alt']).'">';
                break;
            case 'button':
                $html.='<div class="vl-align-'.$element['align'].'"><a class="structured-button vl-button-'.$element['variant']
                    .'" href="'.Layout::escape($element['target']).'">'.Layout::escape($element['label']).'</a></div>';
                break;
            case 'gallery':
                $html.='<div class="structured-gallery vl-gallery-'.$element['columns'].' vl-gap-'.$element['gap'].'">';
                foreach ($element['items'] as $image) {
                    if (!in_array($image['asset_id'],$publicAssetIds,true)) continue;
                    $html.='<img loading="lazy" decoding="async" src="'.$assetPrefix.$image['asset_id'].'" alt="'.Layout::escape($image['alt']).'">';
                }
                $html.='</div>';
                break;
            case 'divider':
                $html.='<hr class="structured-divider vl-width-'.$element['width'].' vl-rule-'.$element['weight']
                    .' vl-color-'.$element['color'].'">';
                break;
            case 'tabs':
                $html.='<div class="structured-tabs vl-tabs-'.$element['variant'].'" data-visual-tabs>';
                foreach ($element['items'] as $item) {
                    $html.='<section data-tab-panel><h3 data-tab-title>'.Layout::escape($item['title'])
                        .'</h3><div class="structured-widget-body">'.Layout::escape($item['body']).'</div></section>';
                }
                $html.='</div>';
                break;
            case 'carousel':
                $slides='';
                foreach ($element['items'] as $image) {
                    if (!in_array($image['asset_id'],$publicAssetIds,true)) continue;
                    $slides.='<div class="structured-carousel-slide"><img loading="lazy" decoding="async" src="'
                        .$assetPrefix.$image['asset_id'].'" alt="'.Layout::escape($image['alt']).'"></div>';
                }
                if ($slides!=='') $html.='<div class="structured-carousel vl-carousel-height-'.$element['height']
                    .' vl-carousel-'.$element['fit'].'" data-visual-carousel><div class="structured-carousel-track" tabindex="0" aria-label="Image carousel, scroll to browse">'.$slides.'</div></div>';
                break;
            case 'member_links':
                $actions=['join'=>['/join','Get access'],'login'=>['/members/login','Sign in'],
                    'account'=>['/members','My account'],'library'=>['/members/library','My library'],
                    'recover'=>['/members/recover','Recover account']];
                $html.='<section class="structured-member-links vl-bg-'.$element['background'].' vl-align-'.$element['align'].'">'
                    .'<h3>'.Layout::escape($element['title']).'</h3><div class="structured-widget-body">'.Layout::escape($element['body']).'</div>'
                    .'<nav class="structured-member-actions" aria-label="Membership links">';
                foreach ($element['actions'] as $action) {
                    [$target,$label]=$actions[$action];
                    $html.='<a class="structured-button vl-button-outline" href="'.$target.'">'.$label.'</a>';
                }
                $html.='</nav></section>';
                break;
            case 'benefits':
                $html.='<section class="structured-benefits vl-benefits-'.$element['variant'].'"><h3>'.Layout::escape($element['title']).'</h3><ul>';
                foreach ($element['items'] as $item) $html.='<li>'.Layout::escape($item).'</li>';
                $html.='</ul></section>';
                break;
            case 'accordion':
                $html.='<div class="structured-accordion vl-accordion-'.$element['variant'].'">';
                foreach ($element['items'] as $item) {
                    $html.='<details'.($item['open']?' open':'').'><summary>'.Layout::escape($item['title'])
                        .'</summary><div class="structured-widget-body">'.Layout::escape($item['body']).'</div></details>';
                }
                $html.='</div>';
                break;
            case 'callout':
                $html.='<aside class="structured-callout vl-bg-'.$element['background'].' vl-align-'.$element['align'].'">'
                    .'<strong>'.Layout::escape($element['title']).'</strong>'
                    .'<div class="structured-widget-body">'.Layout::escape($element['body']).'</div></aside>';
                break;
            case 'container':
                $free=$element['direction']==='free';
                $html.='<div class="structured-container vl-container-'.$element['direction'].' vl-gap-'.$element['gap']
                    .' vl-pad-'.$element['padding'].' vl-bg-'.$element['background']
                    .($free?' vl-canvas-height-'.($element['canvas_height']??360):'').'">';
                foreach ($element['elements'] as $index=>$child) {
                    $classes='';
                    if ($free) {
                        $p=$child['placement']??['x'=>0,'y'=>min(90,$index*10),'width'=>50,'layer'=>0];
                        $classes=' vl-canvas-x-'.$p['x'].' vl-canvas-y-'.$p['y'].' vl-canvas-width-'.$p['width'].' vl-canvas-layer-'.$p['layer'];
                    }
                    $html.='<div class="structured-container-item'.$classes.self::visibilityClasses($child).'">'.self::renderElement($child,$publicAssetIds,$assetPrefix,false).'</div>';
                }
                $html.='</div>';
                break;
            case 'spacer':
                $html.='<div class="structured-spacer vl-height-'.$element['height'].'" aria-hidden="true"></div>';
                break;
        }
        if ($html!==''&&isset($element['effects'])) {
            $html='<div class="structured-widget-effect'.self::effectClasses($element).'">'.$html.'</div>';
        }
        if ($html!==''&&$wrapVisibility&&($element['hidden_on']??[])!==[]) {
            $html='<div class="structured-widget'.self::visibilityClasses($element).'">'.$html.'</div>';
        }
        return $html;
    }

    /** @param list<int> $publicAssetIds */
    public static function render(array $document,array $publicAssetIds=[],?int $pageId=null,?string $region=null): string
    {
        $layout=VisualLayout::validate($document);
        if ($pageId!==null&&$pageId<1) throw new \InvalidArgumentException('Invalid visual page ID.');
        if ($region!==null) {
            GlobalVisualLayouts::region($region);
            if ($pageId!==null) throw new \InvalidArgumentException('Ambiguous layout scope.');
        }
        $assetPrefix=$region!==null?'/design/global-asset/'.$region.'/':($pageId===null?'/design/asset/':'/design/page-asset/'.$pageId.'/');
        return self::renderValidated($layout,$publicAssetIds,$assetPrefix);
    }

    /**
     * Render a private authenticated Design Studio projection. The prefix is
     * fixed here rather than caller-supplied, so validated layout data cannot
     * select a public, remote or package-controlled asset route.
     *
     * @param list<int> $privateAssetIds
     */
    public static function renderAdminPreview(array $document,array $privateAssetIds=[]):string
    {
        $assetIds=[];
        foreach ($privateAssetIds as $id) {
            if (!is_int($id)||$id<1||$id>9007199254740991) {
                throw new \InvalidArgumentException('Invalid private preview asset ID.');
            }
            $assetIds[$id]=true;
        }
        return self::renderValidated(VisualLayout::validate($document),array_keys($assetIds),'/admin/design/asset/');
    }

    /**
     * Render the private draft into the authenticated live page editor. The
     * numeric coordinates are generated from the validated server document;
     * they are never accepted as asset paths, markup, or publication grants.
     *
     * @param list<int> $privateAssetIds
     */
    public static function renderAdminEditor(array $document,array $privateAssetIds=[]):string
    {
        $assetIds=[];
        foreach ($privateAssetIds as $id) {
            if (!is_int($id)||$id<1||$id>9007199254740991) {
                throw new \InvalidArgumentException('Invalid live editor asset ID.');
            }
            $assetIds[$id]=true;
        }
        return self::renderValidated(
            VisualLayout::validate($document),array_keys($assetIds),'/admin/design/asset/',true,
        );
    }

    /** @param list<int> $assetIds */
    private static function renderValidated(array $layout,array $assetIds,string $assetPrefix,bool $editor=false):string
    {
        $html='<section class="structured-layout site-container'.($editor?' live-editable-layout':'').'" aria-label="Page content"'
            .($editor?' data-live-layout-canvas':'').'>';
        foreach ($layout['rows'] as $rowIndex=>$row) {
            $html.='<div class="structured-row vl-gap-'.$row['gap'].' vl-bg-'.($row['background']??'none')
                .' vl-pad-'.($row['padding']??0)
                .(isset($row['background_hex'])?' vl-custom-bg-'.substr($row['background_hex'],1):'')
                .(isset($row['global_background'])?' vl-global-bg-'.$row['global_background']:'')
                .(isset($row['background_gradient'])?' vl-gradient-'.self::gradientKey($row['background_gradient']):'')
                .(isset($row['vertical_align'])?' vl-vertical-'.$row['vertical_align']:'')
                .(isset($row['phone_order'])?' vl-phone-order-'.$row['phone_order']:'')
                .self::responsiveClasses($row,'gap').self::responsiveClasses($row,'padding').self::visibilityClasses($row).self::effectClasses($row).'"'
                .($editor?' data-live-row="'.$rowIndex.'" tabindex="0"':'').'>';
            if (isset($row['background_asset_id'])&&in_array($row['background_asset_id'],$assetIds,true)) {
                $html.='<img class="structured-row-background vl-fit-'.($row['background_fit']??'cover')
                    .' vl-opacity-'.($row['background_opacity']??100).self::backgroundPositionClasses($row).'" src="'.$assetPrefix.$row['background_asset_id']
                    .'" alt="" aria-hidden="true" loading="lazy" decoding="async">';
            }
            if (isset($row['background_overlay'])) {
                $overlay=$row['background_overlay'];
                $html.='<span class="structured-row-overlay vl-overlay-'.substr($overlay['color'],1)
                    .' vl-overlay-opacity-'.$overlay['opacity'].'" aria-hidden="true"></span>';
            }
            foreach ($row['columns'] as $columnIndex=>$column) {
                $html.='<div class="structured-column vl-col-'.$column['width'].self::visibilityClasses($column).'"'
                    .($editor?' data-live-column="'.$rowIndex.':'.$columnIndex.'" tabindex="0"':'').'>';
                foreach ($column['elements'] as $elementIndex=>$element) {
                    $rendered=self::renderElement($element,$assetIds,$assetPrefix);
                    if ($editor&&$rendered!=='') {
                        $rendered='<div class="live-editable-node" data-live-node="'.$rowIndex.':'.$columnIndex.':'.$elementIndex.'"'
                            .' data-live-type="'.Layout::escape((string)$element['type']).'" tabindex="0">'.$rendered.'</div>';
                    }
                    $html.=$rendered;
                }
                $html.='</div>';
            }
            $html.='</div>';
        }
        return $html.'</section>';
    }
}
