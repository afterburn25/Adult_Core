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
    /** @param list<int> $publicAssetIds */
    public static function render(array $document,array $publicAssetIds=[],?int $pageId=null): string
    {
        $layout=VisualLayout::validate($document);
        if ($pageId!==null&&$pageId<1) throw new \InvalidArgumentException('Invalid visual page ID.');
        $assetPrefix=$pageId===null?'/design/asset/':'/design/page-asset/'.$pageId.'/';
        $html='<section class="structured-layout site-container" aria-label="Page content">';
        foreach ($layout['rows'] as $row) {
            $html.='<div class="structured-row vl-gap-'.$row['gap'].' vl-bg-'.($row['background']??'none')
                .' vl-pad-'.($row['padding']??0).'">';
            foreach ($row['columns'] as $column) {
                $html.='<div class="structured-column vl-col-'.$column['width'].'">';
                foreach ($column['elements'] as $element) {
                    switch ($element['type']) {
                        case 'text':
                            $tag=($element['heading']??'body')==='body'?'div':$element['heading'];
                            $html.='<'.$tag.' class="structured-text vl-font-'.$element['size'].' vl-align-'.$element['align']
                                .' vl-family-'.($element['font']??'inherit').' vl-color-'.($element['color']??'inherit')
                                .' vl-weight-'.($element['weight']??'normal').'">'
                                .Layout::escape($element['text']).'</'.$tag.'>';
                            break;
                        case 'image':
                            if (!in_array($element['asset_id'],$publicAssetIds,true)) break;
                            $html.='<img class="structured-image vl-width-'.$element['width'].' vl-image-'.($element['align']??'center').'" loading="lazy" decoding="async" src="'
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
                        case 'spacer':
                            $html.='<div class="structured-spacer vl-height-'.$element['height'].'" aria-hidden="true"></div>';
                            break;
                    }
                }
                $html.='</div>';
            }
            $html.='</div>';
        }
        return $html.'</section>';
    }
}
