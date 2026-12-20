<?php

declare(strict_types=1);

namespace AdultCore\Design;

use AdultCore\Theme\ThemePublicPresentation;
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
        array $workspace=[],
    ): string {
        $layout=VisualLayout::validate($draft['layout']);
        $revision=$draft['revision'];
        if (!is_int($revision)||$revision<0||($pageId===null&&$revision<1)) {
            throw new \InvalidArgumentException('Invalid live editor revision.');
        }
        $json=json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $region=$workspace['layout_region']??null;
        if ($region!==null) {
            GlobalVisualLayouts::region($region);
            if ($pageId!==null) throw new \InvalidArgumentException('Ambiguous live editor scope.');
        }
        $scope=$region!==null?'<input type="hidden" name="layout_region" value="'.$region.'">'
            :($pageId===null?'':'<input type="hidden" name="layout_page" value="'.$pageId.'">');
        $draftAction=$region!==null?'global_layout_draft':($pageId===null?'layout_draft':'page_layout_draft');
        $publishAction=$region!==null?'global_layout_publish':($pageId===null?'layout_publish':'page_layout_publish');
        $privatePage=($workspace['private_page_editor']??false)===true;
        if ($privatePage&&($pageId===null||$pageStatus!=='draft'||$region!==null)) throw new \InvalidArgumentException('Invalid private page scope.');
        $publicUrl=$privatePage?'/admin/page?id='.$pageId:($pageId===null?'/':self::publicUrlFromRequest());
        $studioUrl='/admin/design'.($region!==null?'?layout_region='.$region:($pageId===null?'':'?layout_page='.$pageId)).'#visual-layout';
        $identity=$privatePage?'PRIVATE PAGE EDITOR':($region!==null?'SHARED '.strtoupper($region).' EDITOR':'LIVE PAGE EDITOR');
        $scopeTitle=$region!==null?'All public pages · decorative '.$region:$pageTitle;
        $scopeNotice=$privatePage?'This page is unpublished. Saving or preparing its layout snapshot does not publish the page itself. Manage page visibility separately.':($region!==null?'This shared draft affects every public page only after explicit publication. Core navigation and safety links cannot be edited here.':'Build the page here. Save the draft, then publish it separately when ready.');
        $workspace['library_revision']=$revision;
        $workspace['library_scope']=$scope;
        $workspaceMarkup=self::workspace($layout,$workspace,$studioUrl,$csrf);
        $themeForm=$region===null?self::themeForm($workspace,$csrf):'';
        $publicationLabel=$published?'Published snapshot exists':'No published layout snapshot';
        $publishDisabled=$revision<1||$layout['rows']===[]?' disabled aria-disabled="true"':'';

        return '<div class="live-page-editor" data-live-page-editor data-live-revision="'.$revision.'">'
            .'<header class="live-editor-toolbar" aria-label="Live page editor controls">'
            .'<div class="live-editor-identity"><strong>'.Layout::escape($identity).'</strong><span>'.Layout::escape($scopeTitle)
            .' · '.Layout::escape($pageStatus).' · Draft r'.$revision.'</span></div>'
            .'<button type="button" class="live-editor-mobile-panel" data-live-mobile-panel="layers" aria-pressed="false">Layers</button>'
            .'<button type="button" class="live-editor-mobile-panel" data-live-mobile-panel="inspector" aria-pressed="false">Properties</button>'
            .'<div class="live-editor-devices" aria-label="Responsive preview">'
            .'<button type="button" data-live-device="desktop" aria-pressed="true">Desktop</button>'
            .'<button type="button" data-live-device="tablet" aria-pressed="false">Tablet</button>'
            .'<button type="button" data-live-device="phone" aria-pressed="false">Mobile</button></div>'
            .'<div class="live-editor-history" aria-label="Private editing history"><button type="button" data-live-undo data-live-history-context="layout" disabled>Undo layout</button>'
            .'<button type="button" data-live-redo data-live-history-context="layout" disabled>Redo layout</button></div>'
            .'<div class="live-editor-actions"><button type="button" data-live-preview aria-pressed="false">Preview</button>'
            .'<button type="submit" form="live-editor-save" class="live-editor-save">Save draft</button>'
            .'<button type="submit" form="live-editor-publish" class="live-editor-publish"'.$publishDisabled.'>'.($privatePage?'Publish layout only':($region!==null?'Publish shared draft':'Publish saved draft')).'</button>'
            .'<a href="'.Layout::escape($publicUrl).'">Exit</a></div></header>'
            .'<aside class="live-editor-panel live-editor-layers" aria-label="Website workspace"><div class="live-editor-panel-heading">'
            .'<div><strong>Website</strong><span>Pages, structure, and assets</span></div><button type="button" data-live-collapse="layers" aria-label="Close workspace">‹</button></div>'
            .$workspaceMarkup
            .'<div class="live-editor-panel-footer"><strong>Private visual draft</strong>'
            .'<span>'.Layout::escape($scopeNotice).'</span>'
            .'<label class="live-editor-autosave-option"><input type="checkbox" data-live-autosave> Automatically save private layout changes</label>'
            .($themeForm!==''?'<label class="live-editor-autosave-option"><input type="checkbox" data-live-chronological-history> Undo and redo latest changes across layout and artwork</label>'
                .'<p>History is local to this editor session. New changes clear redo in both contexts; saves and publication remain separate.</p>':'')
            .'<p data-live-autosave-notice role="status" hidden></p>'
            .'<button type="button" data-live-recovery-show hidden>Show unsaved recovery copy</button>'
            .'<div data-live-recovery-panel hidden><label>Private recovery JSON (copy before reloading)<textarea data-live-recovery-json readonly rows="5"></textarea></label>'
            .'<button type="button" data-live-recovery-download>Download private recovery JSON</button>'
            .'<p>Keep this copy private. Downloading saves a file on this device only; it does not change the website. Reload to inspect the newer saved revision; never overwrite it blindly.</p></div>'
            .'<details data-live-recovery-import><summary>Recover a saved JSON file</summary>'
            .'<p>Review the current layout and revision first. This replaces only this private draft; it does not merge changes or publish. Choose a file from this site and layout.</p>'
            .'<form method="post" action="/admin/design?live=1" class="live-editor-recovery-import-form">'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'.$scope
            .'<input type="hidden" name="design_action" value="'.$draftAction.'">'
            .'<input type="hidden" name="layout_revision" value="'.$revision.'">'
            .'<input type="hidden" name="layout_recovery_import" value="1">'
            .'<label>Recovery file<input type="file" accept=".json,application/json" data-live-recovery-file></label>'
            .'<label>Recovery JSON<textarea name="layout_json" data-live-recovery-import-json rows="4" required maxlength="131072"></textarea></label>'
            .'<p data-live-recovery-import-status role="status"></p>'
            .'<label><input type="checkbox" name="confirm_recovery_import" value="1" required> Replace the current private draft with this recovery copy.</label>'
            .'<button type="submit">Save recovered private draft</button></form></details>'
            .(($workspace['layout_history_unavailable']??false)===true
                ?'<p data-live-layout-history-unavailable role="status">Saved layout history is unavailable. Reload or check Site Health before restoring.</p>'
                :self::revisionHistory($workspace['layout_history']??null,$revision,$scope,$csrf)).'</div></aside>'
            .'<aside class="live-editor-panel live-editor-inspector" aria-label="Selected component properties">'
            .'<div class="live-editor-panel-heading"><div><strong>Properties</strong><span data-live-selection-label>No component selected</span></div>'
            .'<button type="button" data-live-collapse="inspector" aria-label="Collapse properties">›</button></div>'
            .'<div class="live-editor-inspector-empty" data-live-empty>Click an editable component on the page.</div>'
            .'<div class="live-editor-structure-fields" data-live-structure-fields hidden></div>'
            .'<div class="live-editor-theme-fields" data-live-theme-inspector hidden></div>'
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
            .$themeForm
            .'<div class="live-editor-status" role="status" aria-live="polite" data-live-status>'
            .Layout::escape($publicationLabel).'</div></div>';
    }

    /** Project existing scoped history metadata only; restore remains server-authoritative. */
    private static function revisionHistory(?array $history,int $revision,string $scope,string $csrf):string
    {
        if ($history===null) return '';
        $options='';
        foreach (array_slice($history,0,30) as $entry) {
            $source=(int)($entry['revision']??0);
            if ($source<1||$source>=$revision) continue;
            $options.='<option value="'.$source.'">Revision '.$source.' — '.Layout::escape((string)($entry['saved_at']??'')).' UTC</option>';
        }
        $html='<details data-live-layout-history><summary>Saved layout revisions</summary>'
            .'<p>Restoring creates a new private draft. Published content stays unchanged.</p>';
        if ($options==='') return $html.'<p>No earlier saved revisions yet.</p></details>';
        return $html.'<form method="post" action="/admin/design?live=1" class="live-editor-history-form">'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'.$scope
            .'<input type="hidden" name="design_action" value="layout_restore">'
            .'<input type="hidden" name="layout_revision" value="'.$revision.'">'
            .'<label>Earlier saved draft<select name="source_revision" required><option value="">Choose revision</option>'.$options.'</select></label>'
            .'<label><input type="checkbox" name="confirm_restore" value="1" required> Replace current private draft with this revision.</label>'
            .'<button type="submit">Restore as private draft</button></form></details>';
    }

    /** @param array<string,mixed> $layout @param array<string,mixed> $workspace */
    private static function workspace(array $layout,array $workspace,string $studioUrl,string $csrf):string
    {
        $tabs=['pages'=>'Pages','components'=>'Components','sections'=>'Sections','layers'=>'Layers',
            'images'=>'Images','themes'=>'Themes','templates'=>'Templates','styles'=>'Global styles'];
        $tabMarkup='<div class="live-editor-workspace-tabs" role="tablist" aria-label="Website editor panels">';
        foreach($tabs as $id=>$title){
            $active=$id==='layers';
            $tabMarkup.='<button type="button" role="tab" id="live-editor-tab-'.$id.'" data-live-workspace-tab="'.$id.'"'
                .' aria-controls="live-editor-panel-'.$id.'" aria-selected="'.($active?'true':'false').'"'
                .($active?' class="is-active"':'').'>'.$title.'</button>';
        }
        $tabMarkup.='</div>';

        $current=is_string($workspace['current_slug']??null)?$workspace['current_slug']:'';
        $pages=is_array($workspace['pages']??null)?$workspace['pages']:[];
        usort($pages,static function(mixed $left,mixed $right):int{
            $a=is_array($left)?(string)($left['slug']??''):'';$b=is_array($right)?(string)($right['slug']??''):'';
            if($a==='home')return -1;if($b==='home')return 1;
            return strcasecmp(is_array($left)?(string)($left['title']??''):'',is_array($right)?(string)($right['title']??''):'');
        });
        $pageItems='';
        foreach(array_slice($pages,0,100) as $page){
            if(!is_array($page))continue;
            $slug=(string)($page['slug']??'');$id=(int)($page['id']??0);$status=(string)($page['status']??'');
            if($id<1||preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)!==1||!in_array($status,['draft','published'],true))continue;
            $title=trim((string)($page['title']??''));if($title==='')$title=$slug;
            $active=$slug===$current;
            $url=$status==='published'?($slug==='home'?'/?edit=1':'/p/'.rawurlencode($slug).'?edit=1')
                :($slug==='home'?'/admin/page?id='.$id:'/admin/page/preview?id='.$id.'&edit=1');
            $pageItems.='<li><a href="'.Layout::escape($url).'"'.($active?' aria-current="page"':'').'>'
                .'<span>'.Layout::escape($title).'</span><small>'.Layout::escape($status).'</small></a>'
                .'<a class="live-editor-page-settings" href="/admin/page?id='.$id.'" aria-label="Manage '.Layout::escape($title).'">Page settings</a></li>';
        }
        if($pageItems==='')$pageItems='<li class="live-editor-workspace-empty">No editable pages are available.</li>';
        $seoPanel='';
        $seoPageId=$workspace['seo_page_id']??null;
        if (is_int($seoPageId)&&$seoPageId>0&&($workspace['layout_region']??null)===null&&($workspace['live_navigation']??false)!==true) {
            if (($workspace['seo_available']??false)===true) {
                $seoUrl=($workspace['private_page_editor']??false)===true
                    ?'/admin/page/preview?id='.$seoPageId.'&edit=1&seo=1'
                    :($current==='home'?'/?edit=1&seo=1':'/p/'.rawurlencode($current).'?edit=1&seo=1');
                $seoPanel='<a class="live-editor-workspace-card" href="'.Layout::escape($seoUrl).'"'.(($workspace['seo_scope']??false)===true?' aria-current="page"':'').'><strong>Search &amp; social metadata</strong><span>Manage private SEO drafts for this page.</span></a>';
                if (($workspace['seo_scope']??false)===true&&is_string($workspace['seo_markup']??null)) {
                    $seoPanel.='<div class="live-editor-seo-workspace" data-live-seo-workspace><p>SEO publication is separate from layout and page publication. Save your visual layout before leaving this workspace.</p>'.$workspace['seo_markup'].'</div>';
                }
            } else {
                $seoPanel='<a class="live-editor-workspace-link" href="/admin/marketing/seo?page='.$seoPageId.'">Configure page SEO in Studio</a>';
            }
        }
        $pagesPanel='<section role="tabpanel" id="live-editor-panel-pages" aria-labelledby="live-editor-tab-pages" data-live-workspace-panel="pages" hidden>'
            .'<h3>Pages</h3><p>Switch between published pages and private visual drafts. Page settings control text, URL, visibility and history separately.</p>'
            .'<details class="live-editor-create-page"><summary>Create private page</summary>'
            .'<form class="live-editor-page-create-form" method="post" action="/admin/page" data-live-create-page>'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'"><input type="hidden" name="action" value="create_live_draft">'
            .'<label>Title<input name="title" maxlength="190" required></label>'
            .'<label>URL slug<input name="slug" maxlength="80" pattern="[a-z0-9][a-z0-9\\-]{0,79}" required placeholder="new-page"></label>'
            .'<label>Page copy (optional)<textarea name="body" maxlength="30000" rows="3"></textarea></label>'
            .'<p>New pages are unpublished and hidden from navigation.</p><button type="submit">Create and edit draft</button></form></details>'
            .self::pageDetailsForms($workspace['page_details']??null,$csrf,(int)($workspace['library_revision']??0))
            .$seoPanel.'<ul class="live-editor-page-list">'.$pageItems.'</ul><a class="live-editor-workspace-link" href="/admin/pages">Manage all pages</a></section>';

        $componentTypes=[
            'text'=>'Text','image'=>'Image','button'=>'Button','gallery'=>'Gallery','divider'=>'Divider','spacer'=>'Spacer',
            'tabs'=>'Tabs','carousel'=>'Carousel','member_links'=>'Member links','benefits'=>'Benefits',
            'accordion'=>'Accordion','callout'=>'Callout','container'=>'Container',
        ];
        $componentKeywords=[
            'text'=>'heading paragraph copy typography description',
            'image'=>'photo picture artwork graphic',
            'button'=>'link action cta',
            'gallery'=>'photos pictures grid album',
            'divider'=>'line separator rule',
            'spacer'=>'gap space whitespace',
            'tabs'=>'tabbed panels content',
            'carousel'=>'slider slideshow slides',
            'member_links'=>'membership account sign in navigation',
            'benefits'=>'membership features perks',
            'accordion'=>'faq questions collapsible disclosure',
            'callout'=>'notice highlight information message',
            'container'=>'group nested layout wrapper',
        ];
        $components='<div class="live-editor-component-search">'
            .'<label>Find a component<input type="search" data-live-component-search maxlength="80" placeholder="Search components" autocomplete="off" aria-controls="live-editor-component-list"></label>'
            .'<button type="button" data-live-component-clear disabled>Clear search</button>'
            .'<p role="status" aria-live="polite" data-live-component-results>'.count($componentTypes).' components available.</p></div>'
            .'<div id="live-editor-component-list" class="live-editor-component-list" data-live-component-list>';
        foreach($componentTypes as $type=>$title){
            $components.='<button type="button" draggable="true" data-live-component="'.$type.'" data-live-component-keywords="'.Layout::escape($componentKeywords[$type]).'"><strong>'
                .Layout::escape($title).'</strong><span>Drag to the page or click to add.</span></button>';
        }
        $components.='</div>';
        $componentsPanel='<section role="tabpanel" id="live-editor-panel-components" aria-labelledby="live-editor-tab-components" data-live-workspace-panel="components" hidden>'
            .'<h3>Components</h3><p>Drag a component into a column or container, or select a destination and click to add it. Use Properties to move an existing component without dragging.</p>'.$components.'</section>';

        $sections=self::sections($layout);
        $sectionsPanel='<section role="tabpanel" id="live-editor-panel-sections" aria-labelledby="live-editor-tab-sections" data-live-workspace-panel="sections" hidden>'
            .'<h3>Sections</h3><p>Add, select, reorder, duplicate, or remove rendered sections.</p>'
            .'<div class="live-editor-add-section" data-live-add-section>'
            .'<button type="button" data-live-add-columns="1">+ One column</button>'
            .'<button type="button" data-live-add-columns="2">+ Two columns</button>'
            .'<button type="button" data-live-add-columns="3">+ Three columns</button></div>'
            .'<div data-live-section-list>'.$sections.'</div>'.self::libraryForms($layout,$workspace,$csrf,'section').'</section>';
        $themeEditor=is_array($workspace['theme_editor']??null);
        $layersPanel='<section role="tabpanel" id="live-editor-panel-layers" aria-labelledby="live-editor-tab-layers" data-live-workspace-panel="layers">'
            .'<h3>Layers</h3><p>Select rendered layers. Collapse branches or use the selected page layer’s arrows (Alt + arrow keys) to reorder. On mobile, use Properties to edit the selected layer. Page and theme drafts remain separate.</p>'
            .'<h4>Page structure</h4><nav class="live-editor-layer-tree" aria-label="Editable layout layers" data-live-layer-tree>'.self::layers($layout).'</nav>'
            .($themeEditor?'<h4>Theme artwork</h4><nav class="live-editor-theme-layer-tree" aria-label="Editable theme artwork in Layers" data-live-theme-unified-layer-tree></nav>':'')
            .'</section>';

        $themeId=is_string($workspace['theme_id']??null)&&(preg_match('/^[a-z][a-z0-9-]{1,63}$/D',$workspace['theme_id'])===1)
            ?$workspace['theme_id']:null;
        $themePage=is_string($workspace['theme_page']??null)&&in_array($workspace['theme_page'],ThemePublicPresentation::studioPageIds(),true)
            ?$workspace['theme_page']:'home';
        if($themeId!==null){
            $slotUrl='/admin/design/theme-slots?theme='.rawurlencode($themeId).'&page='.rawurlencode($themePage);
            $wizardUrl='/admin/design/theme-slots/creator-wizard?theme='.rawurlencode($themeId);
            $images='<p><strong>Background artwork</strong> and <strong>creator cutouts</strong> remain independent.</p>'
                .'<a class="live-editor-workspace-card" href="'.Layout::escape($slotUrl).'"><strong>Theme image slots</strong><span>Replace, position, resize, layer, and style page artwork.</span></a>'
                .'<a class="live-editor-workspace-card" href="'.Layout::escape($wizardUrl).'"><strong>Replace Creator Images</strong><span>Use the guided transparent PNG/WebP workflow.</span></a>';
        }else{
            $images='<p>No active verified professional-theme image workspace is available for this page.</p>'
                .'<a class="live-editor-workspace-link" href="/admin/packages#professional-themes">Choose or install a theme</a>';
        }
        $assets=is_array($workspace['assets']??null)?$workspace['assets']:[];
        $assetOptions='<option value="">Choose an uploaded design image</option>';
        foreach(array_slice($assets,0,50) as $asset){
            if(!is_array($asset))continue;
            $id=(int)($asset['id']??0);$mime=(string)($asset['mime']??'');$bytes=(int)($asset['byte_size']??0);
            if($id<1||!in_array($mime,['image/png','image/webp','image/jpeg'],true)||$bytes<1)continue;
            $public=(int)($asset['public_ok']??0)===1;
            $assetOptions.='<option value="'.$id.'" data-live-asset-mime="'.Layout::escape($mime).'" data-live-asset-public="'.($public?'yes':'no').'">Image #'.$id.' · '.Layout::escape(str_replace('image/','',$mime))
                .' · '.number_format($bytes/1024,1).' KiB · '.($public?'Public-safe':'Private').'</option>';
        }
        $nextBefore=$workspace['assets_next_before']??null;
        $nextBefore=is_int($nextBefore)&&$nextBefore>0?(string)$nextBefore:'';
        $assetPicker='<div class="live-editor-media-library" data-live-media-pagination data-live-media-next-before="'.Layout::escape($nextBefore).'">'
            .'<label class="live-editor-asset-picker">Search uploaded images<input type="search" data-live-asset-search maxlength="100" placeholder="Image ID, type, or status"></label>'
            .'<label class="live-editor-asset-picker">Image format<select data-live-asset-format><option value="">All formats</option><option value="image/png">PNG</option><option value="image/webp">WebP</option><option value="image/jpeg">JPEG</option></select></label>'
            .'<label class="live-editor-asset-picker">Page image library<select data-live-asset-picker>'.$assetOptions.'</select></label>'
            .'<p data-live-asset-results role="status" aria-live="polite"></p>'
            .'<div class="live-editor-media-pagination" data-live-media-page-controls hidden>'
            .'<button type="button" data-live-media-newer disabled>Newer images</button>'
            .'<button type="button" data-live-media-older disabled>Older images</button>'
            .'<p data-live-media-page-status role="status" aria-live="polite"></p></div>'
            .'<img class="live-editor-media-preview" data-live-asset-preview alt="Selected private Design Image preview" hidden>'
            .'<button type="button" data-live-asset-usage-check disabled>Check saved image usage</button>'
            .'<p data-live-asset-usage-status role="status" aria-live="polite">Select an image to check retained references. This check cannot authorize deletion.</p>'
            .'<form method="post" action="/admin/design/upload?live=1" enctype="multipart/form-data" data-live-image-upload hidden>'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'
            .'<label class="live-editor-asset-picker">Upload decorative image<input type="file" name="design_image" accept="image/png,image/webp,image/jpeg" required></label>'
            .'<p>PNG, WebP or JPEG; maximum 5 MB and 4096 px. Metadata-free, non-explicit decorative artwork only.</p>'
            .'<label><input type="checkbox" name="public_use_confirm" value="1"> I confirm this is non-explicit, rights-cleared imagery suitable for the public website. Otherwise keep it private for preview.</label>'
            .'<button type="submit">Upload image</button><p data-live-upload-status role="status" aria-live="polite"></p></form>'
            .'<a class="live-editor-workspace-link" href="/admin/design#design-image-upload">Manage Design Images in Studio</a>'
            .'<a class="live-editor-workspace-link" href="/admin/design/image-recovery" target="_blank" rel="noopener noreferrer">Image recovery (opens in a new tab)</a></div>';
        $imagesPanel='<section role="tabpanel" id="live-editor-panel-images" aria-labelledby="live-editor-tab-images" data-live-workspace-panel="images" hidden><h3>Images</h3>'
            .$assetPicker.'<p>Select an image here before adding an image, gallery, or carousel component.</p>'.$images.'</section>';
        $themesPanel='<section role="tabpanel" id="live-editor-panel-themes" aria-labelledby="live-editor-tab-themes" data-live-workspace-panel="themes" hidden><h3>Theme artwork</h3>'
            .($themeEditor
                ?'<p>Select an environment or creator layer on the real page. Changes save to the existing private theme draft.</p>'
                    .'<div class="live-editor-theme-actions"><button type="button" data-live-theme-cutouts>Preview without creator cutouts</button>'
                    .'<button type="button" data-live-theme-undo disabled>Undo theme change</button><button type="button" data-live-theme-redo disabled>Redo theme change</button></div>'
                    .'<nav class="live-editor-theme-layer-tree" aria-label="Theme artwork layers" data-live-theme-layer-tree></nav>'
                    .'<button type="submit" form="live-editor-theme-save" class="live-editor-theme-save" data-live-theme-save disabled>Save theme imagery draft</button>'
                :'<p>No freshly verified active theme artwork is editable on this page.</p>')
            .'<a class="live-editor-workspace-card" href="/admin/packages#professional-themes"><strong>Professional Themes</strong><span>Open installed theme previews and activation.</span></a></section>';
        $templatesPanel='<section role="tabpanel" id="live-editor-panel-templates" aria-labelledby="live-editor-tab-templates" data-live-workspace-panel="templates" hidden><h3>Templates</h3>'
            .self::libraryForms($layout,$workspace,$csrf,'template')
            .self::siteBundleForms($workspace,$csrf)
            .(($workspace['layout_region']??null)===null?self::pageStarterLayouts():'')
            .'<a class="live-editor-workspace-card" href="'.Layout::escape($studioUrl).'"><strong>Visual page builder</strong></a></section>';
        $stylesPanel='<section role="tabpanel" id="live-editor-panel-styles" aria-labelledby="live-editor-tab-styles" data-live-workspace-panel="styles" hidden><h3>Global styles</h3>'
            .'<p>Site-wide colors, typography, navigation, header, and footer remain explicitly global.</p>'
            .self::globalStyleForms($workspace,$csrf)
            .self::brandStyleForm($workspace,$csrf)
            .(($workspace['global_regions_available']??false)===true
                ?'<a class="live-editor-workspace-card" href="/?edit=1&amp;layout_region=header"'.(($workspace['layout_region']??null)==='header'?' aria-current="page"':'').'><strong>Shared header</strong><span>Edit decorative content beneath the core navigation.</span></a>'
                    .'<a class="live-editor-workspace-card" href="/?edit=1&amp;layout_region=footer"'.(($workspace['layout_region']??null)==='footer'?' aria-current="page"':'').'><strong>Shared footer</strong><span>Edit decorative content above the required safety and legal links.</span></a>'
                    .(($workspace['layout_region']??null)!==null?'<a class="live-editor-workspace-card" href="/?edit=1"><strong>Return to homepage editor</strong></a>':'')
                :'')
            .'<a class="live-editor-workspace-card" href="/?edit=1&amp;navigation=1"'.(($workspace['live_navigation']??false)===true?' aria-current="page"':'').'><strong>Live navigation</strong><span>Edit the private menu and preview saved settings in the actual site header.</span></a>'
            .(($workspace['live_navigation']??false)===true&&is_string($workspace['navigation_markup']??null)
                ?'<div class="live-editor-navigation-workspace" data-live-navigation-workspace><p>The actual header previews the saved private menu. The builder preview updates before saving. Save page changes before leaving this scope.</p>'.$workspace['navigation_markup'].'</div>'
                :'')
            .'</section>';
        return $tabMarkup.$pagesPanel.$componentsPanel.$sectionsPanel.$layersPanel.$imagesPanel.$themesPanel.$templatesPanel.$stylesPanel;
    }

    private static function pageDetailsForms(?array $page,string $csrf,int $layoutRevision):string
    {
        if ($page===null) return '';
        $id=(int)($page['id']??0);$revision=(int)($page['revision']??0);
        $slug=(string)($page['slug']??'');$title=(string)($page['title']??'');
        $status=(string)($page['status']??'');
        if ($id<1||$revision<1||preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)!==1
            ||!in_array($status,['draft','published'],true)) return '';
        $common='<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'
            .'<input type="hidden" name="revision" value="'.$revision.'">';
        $html='<details data-live-page-details><summary>Current page settings</summary>';
        if ($status==='draft'&&$slug!=='home') {
            $html.='<form method="post" action="/admin/page?id='.$id.'" class="live-editor-page-details-form">'.$common
                .'<input type="hidden" name="action" value="rename_live_draft">'
                .'<label>Draft title<input name="title" maxlength="190" required value="'.Layout::escape($title).'"></label>'
                .'<label>Draft URL slug<input name="slug" maxlength="80" pattern="[a-z0-9][a-z0-9\\-]{0,79}" required value="'.Layout::escape($slug).'"></label>'
                .'<button type="submit">Rename private draft</button></form>';
        }
        if ($slug!=='home') {
            $publishing=$status==='draft';
            $confirmation=$publishing?'PUBLISH PAGE':'UNPUBLISH PAGE';
            $html.='<form method="post" action="/admin/page?id='.$id.'" class="live-editor-page-details-form" data-live-page-visibility>'.$common
                .'<input type="hidden" name="action" value="'.($publishing?'publish_live_page':'unpublish_live_page').'">'
                .'<p>'.($publishing
                    ?'Make the saved page publicly accessible at its URL. Existing published layout and SEO snapshots may become visible again; unsaved or private visual changes are not published. Publish the layout and SEO separately if needed.'
                    :'Remove the page from public access. Saved text, layout, SEO snapshots and history remain retained.').'</p>'
                .'<label>Type '.Layout::escape($confirmation).'<input name="page_confirmation" maxlength="14" autocomplete="off" required></label>'
                .'<button type="submit">'.($publishing?'Publish saved page':'Unpublish page').'</button></form>';
        }
        if ($slug!=='home'&&$layoutRevision>0) {
            $html.='<form method="post" action="/admin/page?id='.$id.'" class="live-editor-page-details-form">'.$common
                .'<input type="hidden" name="action" value="duplicate_live_visual_draft">'
                .'<input type="hidden" name="layout_revision" value="'.$layoutRevision.'">'
                .'<label>New visual page URL slug<input name="new_slug" maxlength="80" pattern="[a-z0-9][a-z0-9\\-]{0,79}" required></label>'
                .'<p>Copy saved page text and the saved private layout. Local Design Image references are reused; no media bytes, theme artwork, SEO, navigation or publication state are copied.</p>'
                .'<label><input type="checkbox" name="confirm_visual_copy" value="1" required> Create a separate unpublished visual draft.</label>'
                .'<button type="submit">Duplicate saved visual page</button></form>';
        }
        return $html.'<form method="post" action="/admin/page?id='.$id.'" class="live-editor-page-details-form">'.$common
            .'<input type="hidden" name="action" value="duplicate_live_draft">'
            .'<label>New page URL slug<input name="new_slug" maxlength="80" pattern="[a-z0-9][a-z0-9\\-]{0,79}" required></label>'
            .'<p>Copy the saved page title and text only. Layout, media, SEO, navigation and publication are not copied. The new page is private.</p>'
            .'<button type="submit">Duplicate page text as draft</button></form></details>';
    }

    private static function libraryForms(array $layout,array $workspace,string $csrf,string $kind):string
    {
        $isTemplate=$kind==='template';
        $records=$workspace[$isTemplate?'saved_templates':'saved_sections']??null;
        if (!is_array($records)) return '';
        $revision=(int)($workspace['library_revision']??0);
        $scope=(string)($workspace['library_scope']??'');
        $name=$isTemplate?'template':'section';
        $limit=$isTemplate?VisualPageTemplates::MAX_TEMPLATES:VisualSectionLibrary::MAX_SECTIONS;
        $html='<div class="live-editor-library" data-live-library="'.$name.'"><h4>'.($isTemplate?'Saved page templates':'Reusable sections').'</h4>'
            .'<p>'.count($records).' of '.$limit.' slots used. Save visual changes before changing the library.</p>';
        $start='<form class="live-editor-library-form" method="post" action="/admin/design?live=1">'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'.$scope;
        $rev='<input type="hidden" name="layout_revision" value="'.$revision.'">';
        if ($revision>0&&$layout['rows']!==[]) {
            $html.=$start.$rev.'<input type="hidden" name="design_action" value="'.$name.'_save">';
            if (!$isTemplate) {
                $html.='<label>Saved section<select name="section_row" required>';
                foreach ($layout['rows'] as $index=>$row) $html.='<option value="'.$index.'">Section '.($index+1).'</option>';
                $html.='</select></label>';
            }
            $html.='<label>Name<input name="'.$name.'_name" maxlength="80" required></label>'
                .'<button type="submit">Save '.($isTemplate?'layout as template':'reusable section').'</button></form>';
        }
        $options='';
        foreach (array_slice($records,0,$limit) as $record) {
            $id=(int)($record['id']??0);
            if ($id<1) continue;
            $label=Layout::escape((string)$record['name']);
            $options.='<option value="'.$id.'" data-live-library-original="'.$label.'">'.$label.'</option>';
            if (!$isTemplate) {
                $row=VisualSectionLibrary::validateSection($record['row']);
                $json=json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                $html.='<button type="button" data-live-insert-section="'.Layout::escape($json).'">Insert '.$label.'</button>';
            }
        }
        $management='';
        if ($options!=='') {
            $select='<label>Saved '.$name.'<select name="'.$name.'_id" required>'.$options.'</select></label>';
            if ($isTemplate) {
                $html.=$start.$rev.'<input type="hidden" name="design_action" value="template_apply">'.$select
                    .'<label><input type="checkbox" name="confirm_template" value="1" required> Replace the saved private layout.</label>'
                    .'<button type="submit">Apply saved template</button></form>';
            }
            $html.=$start.'<input type="hidden" name="design_action" value="'.$name.'_duplicate">'.$select
                .'<label>Copy name<input name="'.$name.'_name" maxlength="80" required></label><button type="submit">Duplicate '.$name.'</button></form>';
            $html.=$start.'<input type="hidden" name="design_action" value="'.$name.'_delete">'.$select
                .'<label><input type="checkbox" name="'.($isTemplate?'confirm_template':'confirm_delete').'" value="1" required> Remove library item only.</label>'
                .'<button type="submit">Delete '.$name.'</button></form>';
            $management.=$start.'<input type="hidden" name="design_action" value="'.$name.'_rename">'.$select
                .'<input type="hidden" name="'.$name.'_expected_name" data-live-library-expected-name>'
                .'<label>New name<input name="'.$name.'_name" maxlength="80" required></label>'
                .'<button type="submit">Rename '.$name.'</button></form>';
            if ($isTemplate) {
                $management.=$start.'<input type="hidden" name="design_action" value="template_export" data-live-template-export>'
                    .$select.'<button type="submit">Download portable template</button></form>';
            }
        }
        if ($isTemplate) {
            $management.=$start.'<input type="hidden" name="design_action" value="template_import">'
                .'<label>Template name<input name="template_name" maxlength="80" required></label>'
                .'<label>Portable template JSON<input type="file" accept=".json,application/json" data-live-template-file required></label>'
                .'<input type="hidden" name="template_json" data-live-template-json data-max-bytes="'.VisualLayout::MAX_BYTES.'">'
                .'<p role="status" data-live-template-file-status></p>'
                .'<button type="submit" disabled>Import portable template</button></form>';
        }
        if ($management!=='') {
            $html.='<details><summary>Manage '.($isTemplate?'saved templates':'saved sections').'</summary>'.$management.'</details>';
        }
        return $html.'</div>';
    }

    private static function pageStarterLayouts():string
    {
        $options='';
        foreach (ThemeStarterLayouts::all() as $id=>$starter) {
            $json=json_encode($starter['layout'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $options.='<option value="'.Layout::escape($id).'" data-live-starter-layout="'.Layout::escape($json).'">'
                .Layout::escape($starter['name']).'</option>';
        }
        return '<details data-live-page-starters><summary>Starter page layouts</summary>'
            .'<p>Load an image-free starting point into the private canvas. Use Undo to restore the previous layout. If autosave is on, the new layout can save as a private draft.</p>'
            .'<label>Starter layout<select data-live-starter-select><option value="">Choose a layout</option>'.$options.'</select></label>'
            .'<label><input type="checkbox" data-live-starter-confirm> Replace the current canvas layout.</label>'
            .'<button type="button" data-live-starter-apply disabled>Load starter layout</button></details>';
    }

    private static function siteBundleForms(array $workspace,string $csrf):string
    {
        $colors=$workspace['global_colors']['revision']??null;
        $styles=$workspace['global_styles']['revision']??null;
        if (!is_int($colors)||$colors<1||!is_int($styles)||$styles<1
            ||($workspace['global_regions_available']??false)!==true) {
            return '<a class="live-editor-workspace-link" href="/admin/design?site_bundle=1">Site design bundle setup</a>';
        }
        $scope=(string)($workspace['library_scope']??'');
        $start='<form method="post" action="/admin/design?frontend=1&amp;live=1" class="live-editor-library-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'">'.$scope;
        return '<details><summary>Portable site design bundle</summary>'
            .'<p>Download published visual layouts, colors and typography for reuse. Local image assignments are omitted.</p>'
            .$start.'<input type="hidden" name="design_action" value="site_bundle_export" data-live-template-export>'
            .'<button type="submit">Download published site design</button></form>'
            .$start.'<input type="hidden" name="design_action" value="site_bundle_import" data-live-replace-style-drafts>'
            .'<input type="hidden" name="colors_revision" value="'.$colors.'"><input type="hidden" name="styles_revision" value="'.$styles.'">'
            .'<label>Site design bundle JSON<input type="file" accept=".json,application/json" data-live-template-file required></label>'
            .'<input type="hidden" name="bundle_json" data-live-template-json data-bundle data-max-bytes="'.SiteDesignBundle::MAX_BYTES.'">'
            .'<p role="status" data-live-template-file-status></p>'
            .'<label><input type="checkbox" name="confirm_bundle" value="1" required> Add private templates and replace the saved color and typography drafts.</label>'
            .'<button type="submit" disabled>Import private site design</button></form></details>';
    }

    private static function brandStyleForm(array $workspace,string $csrf):string
    {
        $colors=$workspace['global_colors']['revision']??null;
        $styles=$workspace['global_styles']['revision']??null;
        if (!is_int($colors)||$colors<1||!is_int($styles)||$styles<1) return '';
        $options='';
        foreach (BrandStylePresets::PRESETS as $id=>$preset) {
            $options.='<option value="'.Layout::escape($id).'">'.Layout::escape($preset['name']).'</option>';
        }
        $scope=(string)($workspace['library_scope']??'');
        return '<details><summary>Brand style recipes</summary>'
            .'<form method="post" action="/admin/design?live=1" class="live-editor-library-form">'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'.$scope
            .'<input type="hidden" name="design_action" value="brand_style_apply" data-live-replace-style-drafts>'
            .'<input type="hidden" name="colors_revision" value="'.$colors.'"><input type="hidden" name="styles_revision" value="'.$styles.'">'
            .'<label>Recipe<select name="brand_style_id" required><option value="">Choose a recipe</option>'.$options.'</select></label>'
            .'<label><input type="checkbox" name="confirm_brand_style" value="1" required> Replace both saved private style drafts.</label>'
            .'<button type="submit">Apply recipe to private drafts</button></form></details>';
    }

    private static function globalStyleForms(array $workspace,string $csrf):string
    {
        $html='<p>Linked styles only. The canvas previews saved private global drafts. Save palette and typography separately, then explicitly publish the saved revision. These forms return to the homepage editor; save any page or region changes first.</p>';
        foreach (['colors','styles'] as $kind) {
            $record=$workspace['global_'.$kind]??null;
            if (!is_array($record)||!is_int($record['revision']??null)||$record['revision']<1) {
                $html.='<a class="live-editor-workspace-link" href="/admin/design?global_'.$kind.'=1">Manage global '.$kind.' in Studio</a>';
                continue;
            }
            $values=$kind==='colors'?GlobalColors::validate($record['styles']??null):GlobalTextStyles::validate($record['styles']??null);
            $published=$record['published_revision']??null;
            $title=$kind==='colors'?'Global palette':'Global typography';
            $start='<form class="live-editor-global-style-form" method="post" action="/admin/design?live=1">'
                .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'
                .'<input type="hidden" name="'.$kind.'_revision" value="'.$record['revision'].'">';
            $html.='<fieldset class="live-editor-global-style-group"><legend>'.$title.'</legend>'
                .'<p>Draft r'.$record['revision'].' · Published '.(is_int($published)?'r'.$published:'defaults').'</p>'
                .$start.'<input type="hidden" name="design_action" value="global_'.$kind.'_save">';
            foreach ($values as $key=>$value) {
                if ($kind==='colors') {
                    $html.='<label>'.ucfirst($key).'<input type="color" name="colors['.$key.']" value="'.Layout::escape($value).'" required></label>';
                    continue;
                }
                $html.='<fieldset><legend>'.ucfirst($key).'</legend>';
                foreach (['font'=>VisualLayout::FONTS,'weight'=>VisualLayout::WEIGHTS] as $field=>$options) {
                    $html.='<label>'.ucfirst($field).'<select name="styles['.$key.']['.$field.']">';
                    foreach ($options as $option) $html.='<option value="'.$option.'"'.($value[$field]===$option?' selected':'').'>'.ucfirst($option).'</option>';
                    $html.='</select></label>';
                }
                $html.='<label>Color (inherit or #RRGGBB)<input name="styles['.$key.'][color]" value="'.Layout::escape($value['color']).'" maxlength="7" required></label>'
                    .'<label>Line height × 0.1<input type="number" name="styles['.$key.'][line_height]" value="'.$value['line_height'].'" min="10" max="22" step="1" required></label></fieldset>';
            }
            $html.='<button type="submit">Save private '.$kind.'</button></form>'.$start
                .'<input type="hidden" name="design_action" value="global_'.$kind.'_publish">'
                .'<label class="live-editor-global-confirm"><input type="checkbox" name="confirm_'.$kind.'" value="1" required> Apply saved revision to all linked published layouts.</label>'
                .'<button type="submit">Publish global '.$kind.'</button></form></fieldset>';
        }
        return $html;
    }

    /** @param array<string,mixed> $workspace */
    private static function themeForm(array $workspace,string $csrf):string
    {
        $state=$workspace['theme_editor']??null;$slug=$workspace['current_slug']??null;
        if (!is_array($state)||!is_string($slug)||preg_match('/^[a-z][a-z0-9-]{1,79}$/D',$slug)!==1) return '';
        $theme=$state['theme_id']??null;$page=$state['page_id']??null;$revision=$state['revision']??null;
        if (!is_string($theme)||preg_match('/^[a-z][a-z0-9-]{1,63}$/D',$theme)!==1
            ||!is_string($page)||!in_array($page,ThemePublicPresentation::studioPageIds(),true)
            ||!is_int($revision)||$revision<0||!is_array($state['customization']??null)
            ||!is_array($state['assignments']??null)||!is_array($state['defaults']??null)
            ||!is_array($state['package_assets']??null)) return '';
        $designAssets=[];
        foreach (array_slice(is_array($workspace['assets']??null)?$workspace['assets']:[],0,200) as $asset) {
            if (!is_array($asset)) continue;
            $id=(int)($asset['id']??0);$mime=(string)($asset['mime']??'');
            if ($id<1||!in_array($mime,['image/png','image/webp','image/jpeg'],true)) continue;
            $designAssets[]=['id'=>$id,'mime'=>$mime,'public_ok'=>(int)($asset['public_ok']??0)===1];
        }
        $state['design_assets']=$designAssets;
        $nextBefore=$workspace['assets_next_before']??null;
        $state['design_assets_next_before']=is_int($nextBefore)&&$nextBefore>0?$nextBefore:null;
        $stateJson=json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $customizationJson=json_encode($state['customization'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        return '<form id="live-editor-theme-save" method="post" action="/admin/design/theme-slots" hidden>'
            .'<input type="hidden" name="csrf" value="'.Layout::escape($csrf).'">'
            .'<input type="hidden" name="theme_id" value="'.Layout::escape($theme).'">'
            .'<input type="hidden" name="canvas_page" value="'.Layout::escape($page).'">'
            .'<input type="hidden" name="live_return" value="'.Layout::escape($slug).'">'
            .'<input type="hidden" name="theme_slot_action" value="live-save">'
            .'<input type="hidden" name="revision" value="'.$revision.'">'
            .'<textarea name="customization_json" data-live-theme-customization>'.Layout::escape($customizationJson).'</textarea>'
            .'<textarea data-live-theme-state>'.Layout::escape($stateJson).'</textarea></form>';
    }

    /** @param array<string,mixed> $layout */
    private static function sections(array $layout):string
    {
        if($layout['rows']===[])return '<p class="live-editor-workspace-empty">No private layout sections yet.</p>';
        $html='<ol class="live-editor-section-list">';
        foreach($layout['rows'] as $rowIndex=>$row){
            $html.='<li><button type="button" data-live-select-row="'.$rowIndex.'"><span>Section '.($rowIndex+1).'</span><small>'
                .count($row['columns']).' column'.(count($row['columns'])===1?'':'s').'</small></button></li>';
        }
        return $html.'</ol>';
    }

    /** @param array<string,mixed> $layout */
    private static function layers(array $layout): string
    {
        if ($layout['rows']===[]) {
            return '<p class="live-editor-empty">This draft has no sections. Open Components or Sections to add one.</p>';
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
