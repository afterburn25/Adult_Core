<?php

declare(strict_types=1);

namespace AdultCore\Design;

use AdultCore\UI\Layout;

/**
 * Private controls for the authenticated editor rendered over the real page.
 * Persistence remains owned by DesignController; this class only projects a
 * validated draft into bounded forms and editor metadata.
 */
final class LivePageEditor
{
    /** @param array{revision:int,layout:array<string,mixed>} $draft */
    public static function render(
        array $draft,
        ?int $pageId,
        string $pageTitle,
        string $pageStatus,
        string $csrf,
        bool $published,
    ): string {
        $layout=VisualLayout::validate($draft['layout']);
        $revision=$draft['revision'];
        if (!is_int($revision)||$revision<0||($pageId===null&&$revision<1)) {
            throw new \InvalidArgumentException('Invalid live editor revision.');
        }
        $json=json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $scope=$pageId===null?'':'<input type="hidden" name="layout_page" value="'.$pageId.'">';
        $draftAction=$pageId===null?'layout_draft':'page_layout_draft';
        $publishAction=$pageId===null?'layout_publish':'page_layout_publish';
        $publicUrl=$pageId===null?'/':self::publicUrlFromRequest();
        $studioUrl='/admin/design'.($pageId===null?'':'?layout_page='.$pageId).'#visual-layout';
        $layers=self::layers($layout);
        $publicationLabel=$published?'Published snapshot exists':'No published layout snapshot';
        $publishDisabled=$revision<1||$layout['rows']===[]?' disabled aria-disabled="true"':'';

        return '<div class="live-page-editor" data-live-page-editor data-live-revision="'.$revision.'">'
            .'<header class="live-editor-toolbar" aria-label="Live page editor controls">'
            .'<div class="live-editor-identity"><strong>LIVE PAGE EDITOR</strong><span>'.Layout::escape($pageTitle)
            .' · '.Layout::escape($pageStatus).' · Draft r'.$revision.'</span></div>'
            .'<button type="button" class="live-editor-mobile-panel" data-live-mobile-panel="layers" aria-pressed="false">Layers</button>'
            .'<button type="button" class="live-editor-mobile-panel" data-live-mobile-panel="inspector" aria-pressed="false">Properties</button>'
            .'<div class="live-editor-devices" aria-label="Responsive preview">'
            .'<button type="button" data-live-device="desktop" aria-pressed="true">Desktop</button>'
            .'<button type="button" data-live-device="tablet" aria-pressed="false">Tablet</button>'
            .'<button type="button" data-live-device="phone" aria-pressed="false">Mobile</button></div>'
            .'<div class="live-editor-history"><button type="button" data-live-undo disabled>Undo</button>'
            .'<button type="button" data-live-redo disabled>Redo</button></div>'
            .'<button type="button" data-live-preview aria-pressed="false">Preview</button>'
            .'<button type="submit" form="live-editor-save" class="live-editor-save">Save draft</button>'
            .'<button type="submit" form="live-editor-publish" class="live-editor-publish"'.$publishDisabled.'>Publish saved draft</button>'
            .'<a href="'.Layout::escape($publicUrl).'">Exit</a></header>'
            .'<aside class="live-editor-panel live-editor-layers" aria-label="Page layers"><div class="live-editor-panel-heading">'
            .'<div><strong>Layers</strong><span>Actual rendered page</span></div><button type="button" data-live-collapse="layers" aria-label="Collapse layers">‹</button></div>'
            .'<nav class="live-editor-layer-tree" aria-label="Editable layout layers">'.$layers.'</nav>'
            .'<div class="live-editor-panel-footer"><a href="'.Layout::escape($studioUrl).'">Open structural builder</a>'
            .'<span>Add, remove, reorder, and nest components there.</span></div></aside>'
            .'<aside class="live-editor-panel live-editor-inspector" aria-label="Selected component properties">'
            .'<div class="live-editor-panel-heading"><div><strong>Properties</strong><span data-live-selection-label>No component selected</span></div>'
            .'<button type="button" data-live-collapse="inspector" aria-label="Collapse properties">›</button></div>'
            .'<div class="live-editor-inspector-empty" data-live-empty>Click an editable component on the page.</div>'
            .'<div class="live-editor-fields" data-live-fields hidden>'
            .'<label>Text<textarea rows="5" maxlength="4000" data-live-field="text"></textarea></label>'
            .'<label>Label<input maxlength="120" data-live-field="label"></label>'
            .'<label>Link target<select data-live-field="target"><option value="/">Home</option><option value="/join">Join</option><option value="/members/login">Member sign in</option><option value="/members">Member account</option><option value="/members/library">Member library</option><option value="/p/galleries">Galleries</option><option value="/p/videos">Videos</option><option value="/p/about">About</option><option value="/p/updates">Updates</option><option value="/p/membership">Membership</option><option value="/p/contact">Contact</option></select></label>'
            .'<label>Alternative text<input maxlength="240" data-live-field="alt"></label>'
            .'<label>Alignment<select data-live-field="align"><option value="left">Left</option><option value="center">Center</option><option value="right">Right</option></select></label>'
            .'<label>Text size <span class="live-editor-field-unit">px</span><input type="number" min="12" max="96" step="1" data-live-field="size"></label>'
            .'<label>Image width <span class="live-editor-field-unit">%</span><input type="number" min="10" max="100" step="1" data-live-field="width"></label>'
            .'<p class="live-editor-tip">Text can also be edited directly on the page. Changes remain private until saved and explicitly published.</p></div></aside>'
            .'<form id="live-editor-save" method="post" action="/admin/design?live=1" hidden>'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'.$scope
            .'<input type="hidden" name="design_action" value="'.$draftAction.'">'
            .'<input type="hidden" name="layout_revision" value="'.$revision.'">'
            .'<textarea name="layout_json" data-live-layout-json>'.Layout::escape($json).'</textarea></form>'
            .'<form id="live-editor-publish" method="post" action="/admin/design?live=1" hidden>'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'.$scope
            .'<input type="hidden" name="design_action" value="'.$publishAction.'">'
            .'<input type="hidden" name="layout_revision" value="'.$revision.'">'
            .'<input type="hidden" name="confirm_publication" value="1"></form>'
            .'<div class="live-editor-status" role="status" aria-live="polite" data-live-status>'
            .Layout::escape($publicationLabel).'</div></div>';
    }

    /** @param array<string,mixed> $layout */
    private static function layers(array $layout): string
    {
        if ($layout['rows']===[]) {
            return '<p class="live-editor-empty">This draft has no layout rows. Open the structural builder to add the first section.</p>';
        }
        $html='<ol>';
        foreach ($layout['rows'] as $rowIndex=>$row) {
            $html.='<li><button type="button" data-live-select-row="'.$rowIndex.'"><span>Section '.($rowIndex+1).'</span>'
                .'<small>'.count($row['columns']).' column'.(count($row['columns'])===1?'':'s').'</small></button><ol>';
            foreach ($row['columns'] as $columnIndex=>$column) {
                $html.='<li><button type="button" data-live-select-column="'.$rowIndex.':'.$columnIndex.'"><span>Column '.($columnIndex+1).'</span>'
                    .'<small>'.$column['width'].'/12</small></button><ol>';
                foreach ($column['elements'] as $elementIndex=>$element) {
                    $type=(string)$element['type'];
                    $label=match($type){
                        'text'=>(string)($element['text']??'Text'),
                        'button'=>(string)($element['label']??'Button'),
                        'image'=>(string)($element['alt']??'Image'),
                        default=>ucwords(str_replace('_',' ',$type)),
                    };
                    $label=trim($label);if($label==='')$label=ucfirst($type);
                    if(strlen($label)>42&&preg_match('/^.{1,39}/us',$label,$short)===1)$label=$short[0].'…';
                    $html.='<li><button type="button" data-live-select="'.$rowIndex.':'.$columnIndex.':'.$elementIndex.'">'
                        .'<span>'.Layout::escape($label).'</span><small>'.Layout::escape($type).'</small></button></li>';
                }
                $html.='</ol></li>';
            }
            $html.='</ol></li>';
        }
        return $html.'</ol>';
    }

    private static function publicUrlFromRequest(): string
    {
        $path=parse_url((string)($_SERVER['REQUEST_URI']??'/'),PHP_URL_PATH);
        return is_string($path)&&preg_match('#^/p/[a-z0-9][a-z0-9-]{0,79}$#D',$path)===1?$path:'/';
    }
}
