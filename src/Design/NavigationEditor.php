<?php
declare(strict_types=1);

namespace AdultCore\Design;

use PDO;
use AdultCore\UI\Layout;

/** Shared authenticated navigation form projection. Mutations stay in DesignController. */
final class NavigationEditor
{
    public static function render(PDO $pdo,string $csrf,bool $live=false): string
    {
        if (!VisualNavigation::installed($pdo)) return '<p>Apply the navigation migration in <a href="/admin/setup">Site setup</a>.</p>';
        if (!GlobalNavigationSchema::installed($pdo)) return '<section class="panel"><h2>Global Navigation Builder</h2>'
            .'<p>Back up the database and apply the additive global navigation builder migration in <a href="/admin/setup">Site setup</a>.</p></section>';
        $nav=new VisualNavigation($pdo);
        $draft=$nav->load();
        $preview=$nav->preview();
        $settings=$draft['settings'];
        $csrf=self::e($csrf);
        $action=$live?'/admin/design?live=1':'/admin/design';
        $html='<section class="panel"><p class="eyebrow">'.($live?'LIVE NAVIGATION':'DESIGN STUDIO').'</p><h2>Global Navigation Builder</h2><p>Add, remove, rename and reorder internal pages, or add a validated public HTTPS link. '
            .'Guest and member destinations remain fixed server routes; this workspace can change only their labels and visibility. Saving does not change the live menu.</p>'
            .'<p><a href="'.($live?'/?edit=1':'/admin/design').'">'.($live?'Return to homepage editor':'Return to Design Studio').'</a></p>'
            .'<p>'.($draft['published_revision']===null?'Default page menu active.':'Custom menu revision '.$draft['published_revision'].' active.').'</p>'
            .'<form method="post" action="'.$action.'" data-visual-navigation>'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="design_action" value="navigation_save">'
            .'<input type="hidden" name="navigation_revision" value="'.$draft['revision'].'">'
            .'<input type="hidden" name="navigation_json" value="'.self::e(json_encode($draft['items'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)).'">'
            .'<label>Choose a page <select data-nav-page><option value="">Select page</option>';
        foreach ($nav->candidates() as $page) {
            $id=(int)$page['id'];
            if ($id>9007199254740991) continue;
            $html.='<option value="'.$id.'">'.self::e((string)$page['title']).'</option>';
        }
        $html.='</select></label><button type="button" class="button-secondary" data-nav-add>Add internal link</button>'
            .'<fieldset class="navigation-settings-group"><legend>Validated external link</legend><p class="form-help">Public HTTPS only. Credentials, fragments, IP addresses, localhost and nonstandard ports are refused.</p>'
            .'<div class="navigation-settings-grid"><label class="navigation-setting-control" for="nav-external-label"><span>Link label</span><input id="nav-external-label" data-nav-external-label maxlength="80"></label>'
            .'<label class="navigation-setting-control" for="nav-external-url"><span>HTTPS URL</span><input id="nav-external-url" data-nav-external-url type="url" maxlength="500" placeholder="https://example.com/path"></label></div>'
            .'<button type="button" class="button-secondary" data-nav-add-external>Add external link</button></fieldset>'
            .self::navigationSettingsFields($settings)
            .'<div data-nav-items></div><p role="status" data-nav-status></p>'
            .'<section class="navigation-builder-preview" data-nav-preview aria-label="Private navigation preview"><h3>Private responsive preview</h3>'
            .self::navigationPreviewHtml($preview).'</section>'
            .'<button type="submit" class="install-button" data-nav-save disabled>Save private menu</button></form>'
            .'<script defer src="/assets/visual-navigation.js"></script></section>';
        $html.='<section class="panel"><h2>Navigation publication</h2><p>Publishes the last saved menu. Hidden or unpublished pages and their dropdown children are omitted automatically.</p>'
            .'<form class="navigation-publication-form" method="post" action="'.$action.'"><input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="design_action" value="navigation_publish"><input type="hidden" name="navigation_revision" value="'.$draft['revision'].'">'
            .'<label class="navigation-publication-confirm"><input type="checkbox" name="confirm_navigation" value="1" required><span>Publish the saved menu across public pages (an empty menu shows Home only).</span></label>'
            .'<button type="submit" class="install-button">Publish saved menu</button></form>';
        if ($draft['published_revision']!==null) {
            $html.='<form class="navigation-publication-form" method="post" action="'.$action.'"><input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="design_action" value="navigation_reset"><input type="hidden" name="navigation_revision" value="'.$draft['published_revision'].'">'
                .'<label class="navigation-publication-confirm"><input type="checkbox" name="confirm_navigation" value="1" required><span>Restore default page menu without deleting custom draft.</span></label>'
                .'<button type="submit" class="button-secondary">Restore default navigation</button></form>';
        }
        $history=$nav->history();
        if ($history!==[]) {
            $html.='<h3>Private draft history</h3><p>Restoring creates a new draft revision and never changes the published snapshot.</p><ul class="navigation-history">';
            foreach ($history as $entry) {
                $source=(int)$entry['revision'];
                if ($source>=$draft['revision']) continue;
                $html.='<li><span>Revision '.$source.' · '.self::e((string)$entry['saved_at']).'</span><form method="post" action="'.$action.'">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="design_action" value="navigation_restore">'
                    .'<input type="hidden" name="navigation_revision" value="'.$draft['revision'].'"><input type="hidden" name="source_revision" value="'.$source.'">'
                    .'<button type="submit" class="button-secondary">Restore as new draft</button></form></li>';
            }
            $html.='</ul>';
        }
        return $html.'</section>';
    }

    /** @param array<string,mixed> $settings */
    private static function navigationSettingsFields(array $settings):string
    {
        $option=static function(string $value,string $selected,string $label):string {
            return '<option value="'.$value.'"'.($value===$selected?' selected':'').'>'.$label.'</option>';
        };
        return '<fieldset class="navigation-settings-group" data-nav-settings><legend>Server-owned actions</legend><div class="navigation-action-grid">'
            .'<section class="navigation-action-card"><label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[signin][visible]" value="1"'.($settings['signin']['visible']?' checked':'').'><span>Show sign-in action</span></label>'
            .'<label class="navigation-setting-control"><span>Sign-in label</span><input name="navigation_settings[signin][label]" maxlength="40" value="'.self::e($settings['signin']['label']).'" required></label>'
            .'<p class="form-help">Always routes to <code>/members/login</code>. The destination is not editable.</p></section>'
            .'<section class="navigation-action-card"><label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[membership][visible]" value="1"'.($settings['membership']['visible']?' checked':'').'><span>Show membership action</span></label>'
            .'<label class="navigation-setting-control"><span>Membership label</span><input name="navigation_settings[membership][label]" maxlength="40" value="'.self::e($settings['membership']['label']).'" required></label>'
            .'<p class="form-help">Always routes to <code>/join</code>. Billing and entitlement decisions remain server-owned.</p></section></div></fieldset>'
            .'<fieldset class="navigation-settings-group" data-nav-settings><legend>Authenticated member action</legend><div class="navigation-action-grid">'
            .'<section class="navigation-action-card"><label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[member][visible]" value="1"'.($settings['member']['visible']?' checked':'').'><span>Show member-account action after verified sign-in</span></label>'
            .'<label class="navigation-setting-control"><span>Member label</span><input name="navigation_settings[member][label]" maxlength="40" value="'.self::e($settings['member']['label']).'" required></label>'
            .'<p class="form-help">Always routes to <code>/members</code>. The public controller revalidates the existing member session; themes cannot choose authentication or entitlement state.</p></section></div></fieldset>'
            .'<fieldset class="navigation-settings-group" data-nav-settings><legend>Responsive presentation</legend><div class="navigation-settings-grid">'
            .'<label class="navigation-setting-control"><span>Desktop layout</span><select name="navigation_settings[desktop][layout]">'
            .$option('balanced',$settings['desktop']['layout'],'Balanced').$option('left',$settings['desktop']['layout'],'Left aligned').$option('centered',$settings['desktop']['layout'],'Centered').'</select></label>'
            .'<label class="navigation-setting-control"><span>Desktop density</span><select name="navigation_settings[desktop][density]">'
            .$option('comfortable',$settings['desktop']['density'],'Comfortable').$option('compact',$settings['desktop']['density'],'Compact').'</select></label>'
            .'<label class="navigation-setting-control"><span>Mobile links</span><select name="navigation_settings[mobile][layout]">'
            .$option('scroll',$settings['mobile']['layout'],'Horizontal scroll').$option('wrap',$settings['mobile']['layout'],'Wrapped rows').'</select></label>'
            .'<label class="navigation-setting-control"><span>Mobile actions</span><select name="navigation_settings[mobile][actions]">'
            .$option('inline',$settings['mobile']['actions'],'Inline').$option('stacked',$settings['mobile']['actions'],'Stacked full width').'</select></label>'
            .'<label class="navigation-setting-control"><span>Header position</span><select name="navigation_settings[position]">'
            .$option('standard',$settings['position'],'Standard document flow').$option('overlay',$settings['position'],'Overlay first section').'</select></label>'
            .'<label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[sticky]" value="1"'.($settings['sticky']?' checked':'').'><span>Sticky public header</span></label>'
            .'<label class="navigation-setting-check"><input type="checkbox" name="navigation_settings[transparent]" value="1"'.($settings['transparent']?' checked':'').'><span>Transparent header over the first section</span></label></div>'
            .'<p class="form-help">These closed presets select core CSS only. They cannot accept package CSS, markup, scripts or arbitrary style values.</p></fieldset>';
    }

    /** @param array{items:array,settings:array<string,mixed>} $preview */
    private static function navigationPreviewHtml(array $preview):string
    {
        $settings=$preview['settings'];
        $classes='nav-preview-links nav-desktop-'.$settings['desktop']['layout'].' nav-density-'.$settings['desktop']['density']
            .' nav-mobile-'.$settings['mobile']['layout'].' nav-mobile-actions-'.$settings['mobile']['actions']
            .' nav-position-'.$settings['position']
            .($settings['sticky']?' is-sticky':'').($settings['transparent']?' is-transparent':'');
        $html='<div class="'.self::e($classes).'"><span>Home</span>';
        foreach ($preview['items'] as $item) {
            $external=isset($item['external_url']);
            $html.='<span'.($external?' data-external-preview':'').'>'.self::e((string)($item['title']??'Page')).($external?' ↗':'').'</span>';
        }
        $html.='</div><div class="nav-preview-actions">';
        if ($settings['signin']['visible']) $html.='<span data-nav-guest>'.self::e($settings['signin']['label']).'</span>';
        if ($settings['membership']['visible']) $html.='<strong data-nav-guest>'.self::e($settings['membership']['label']).'</strong>';
        if ($settings['member']['visible']) $html.='<span data-nav-member-preview>'.self::e($settings['member']['label']).' (signed-in preview)</span>';
        return $html.'</div><p class="form-help">Preview links are intentionally inactive. Published internal links are rechecked against current page publication and menu visibility.</p>';
    }

    private static function e(string $value): string
    {
        return Layout::escape($value);
    }
}
