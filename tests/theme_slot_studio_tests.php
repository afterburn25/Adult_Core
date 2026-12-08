<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

$root=dirname(__DIR__);$checks=0;
$check=static function(bool $condition,string $message)use(&$checks):void {
    ++$checks;if (!$condition) throw new RuntimeException('FAIL: '.$message);
};
$controller=(string)file_get_contents($root.'/src/Http/ThemeSlotStudioController.php');
$admin=(string)file_get_contents($root.'/src/Http/AdminController.php');
$design=(string)file_get_contents($root.'/src/Http/DesignController.php');
$script=(string)file_get_contents($root.'/public/assets/theme-slot-editor.js');
$canvasScript=(string)file_get_contents($root.'/public/assets/theme-slot-canvas.js');
$shellScript=(string)file_get_contents($root.'/public/assets/theme-shell-preview.js');
$wizardScript=(string)file_get_contents($root.'/public/assets/theme-creator-wizard.js');
$batch=(string)file_get_contents($root.'/src/Theme/ThemeCreatorBatch.php');
$customization=(string)file_get_contents($root.'/src/Theme/ThemeCustomization.php');
$style=(string)file_get_contents($root.'/public/assets/style.css');
$build=(string)file_get_contents($root.'/scripts/build-release.php');
$releaseTest=(string)file_get_contents($root.'/tests/release_distribution_tests.php');
$upgradeTest=(string)file_get_contents($root.'/tests/upgrade_distribution_tests.php');

$check(str_contains($admin,"str_starts_with(\$path, '/admin/design/theme-slots')")
    && strpos($admin,"str_starts_with(\$path, '/admin/design/theme-slots')")<strpos($admin,"\$path === '/admin/design'"),
    'theme-slot routes are dispatched before the generic Design Studio route');
$check(str_contains($controller,"RolePolicy::allows(\$admin['role'],'site.settings.manage')")
    &&str_contains($controller,"AdminSession::csrfValid(\$_POST['csrf']??null)"),
    'private editor requires the core role and CSRF boundaries');
$check(str_contains($controller,"header('Cache-Control: private, no-store, max-age=0')")
    &&str_contains($controller,"header('X-Robots-Tag: noindex, nofollow')")
    &&str_contains($controller,"frame-ancestors 'none'"),'private editor responses are non-cacheable and framed by strict CSP');
$check(str_contains($controller,'ThemeCustomizationSchema::installed($pdo)')
    &&str_contains($controller,'previewableThemeGeneration'),'editor requires installed m40 and a freshly verified installed blueprint');
$check(str_contains($controller,"['background'=>'Background and environment artwork','creator_cutout'=>'Replaceable creator images']"),
    'background and creator-cutout controls are distinct groups');
$check(str_contains($controller,'theme-studio-topbar')&&str_contains($controller,'theme-studio-left')
    &&str_contains($controller,'theme-slot-main')&&str_contains($controller,'theme-studio-properties'),
    'installed slot editor renders top bar plus structure, canvas and contextual property regions');
$check(str_contains($controller,'data-studio-device="desktop"')
    &&str_contains($controller,'data-studio-device="tablet"')
    &&str_contains($controller,'data-studio-device="mobile"'),
    'top bar exposes desktop tablet and mobile private-canvas modes');
$check(str_contains($controller,'data-studio-preview')
    &&str_contains($script,"root.classList.toggle('is-preview-mode')")
    &&str_contains($script,'Private full-page preview is open. Page content remains read-only and unpublished.'),
    'top bar provides an explicit private full-page preview without implying publication');
$check(str_contains($controller,"'/admin/design/theme-slots/canvas'")
    &&str_contains($controller,"'/admin/design/theme-slots/canvas.css'")
    &&str_contains($controller,'ThemePublicPresentation::composeStudio(')
    &&str_contains($controller,'PRIVATE THEME CANVAS — PAGE CONTENT IS READ-ONLY')
    &&str_contains($controller,"frame-ancestors 'self'")
    &&!str_contains($controller,'srcdoc'),
    'same-origin authenticated canvas reuses canonical composition without srcdoc or package markup');
$check(str_contains($controller,"'home'=>'Home'")&&str_contains($controller,"'legal_safety'=>'Legal / safety'")
    &&str_contains($controller,"'signin'=>'Sign in / member access'")&&str_contains($controller,"'global_footer'=>'Global footer'")
    &&str_contains($controller,'self::publicCanvasPage(')&&str_contains($controller,'self::studioCanvasPage(')
    &&str_contains($controller,'ThemePublicPresentation::studioPageIds()'),
    'current-page selector adds two core shell previews without widening the public theme-page vocabulary');
$check(str_contains($controller,"if (\$pageId==='signin')")
    &&str_contains($controller,"ThemePublicComposition::credentialIdentity(\$themeId)")
    &&str_contains($controller,'no account data and cannot submit credentials')
    &&str_contains($controller,'disabled autocomplete="off"')
    &&str_contains($controller,"sandbox=\"allow-same-origin\"")
    &&!str_contains($controller,'sandbox="allow-same-origin allow-forms"'),
    'sign-in canvas is an inert core-owned sample with no credentials or form authority');
$check(str_contains($controller,"if (\$pageId==='global_footer')")
    &&str_contains($controller,"GlobalVisualLayouts(\$pdo))->load('footer')")
    &&str_contains($controller,'VisualLayoutPublication::imageIds')
    &&str_contains($controller,'Layout::themeStudioFooterPreview'),
    'global footer canvas reuses the existing private shared-footer draft and exact referenced asset IDs');
$check(str_contains($controller,'private static function publicCanvasPage')
    &&str_contains($controller,'private static function studioCanvasPage')
    &&str_contains($controller,"private const SHELL_PAGES=['signin','global_footer']")
    &&str_contains($controller,'$pageId=self::publicCanvasPage($_POST')
    &&str_contains($controller,"form-action 'none'; frame-ancestors 'self'"),
    'shell previews cannot enter theme-slot mutations and use no-form same-origin framing');
$check(str_contains($shellScript,"['desktop', 'tablet', 'mobile'].includes(requested)")
    &&str_contains($shellScript,"root.classList.toggle('is-preview-mode')")
    &&!str_contains($shellScript,'innerHTML')&&!str_contains($shellScript,'postMessage'),
    'shell enhancement is limited to closed responsive presentation controls');
$check(str_contains($controller,'data-component-slot-list')&&str_contains($controller,'Read-only signed v2 component')
    &&str_contains($controller,"'/admin/public-teasers'")&&str_contains($controller,"'/admin/public-catalogs'")
    &&str_contains($controller,"'/admin/tiers'")
    &&str_contains($controller,"'/admin/design?navigation=1'"),
    'layer tree distinguishes read-only core components, editable declared slots and owning editor links');
$check(str_contains($controller,'in_array($pageId,PublicCatalogs::SECTIONS,true)&&PublicCatalogSchema::installed($pdo)')
    &&str_contains($controller,"\$pageId==='updates'&&PublicTeaserSchema::installed(\$pdo)")
    &&str_contains($controller,"->state((int)\$admin['id'],\$pageId)")
    &&str_contains($controller,'->editorFragment(')
    &&str_contains($controller,"['kind'=>'theme-studio','theme_id'=>\$selected['id']]")
    &&str_contains($controller,"in_array(\$catalogResult,['draft','published','unpublished'],true)")
    &&str_contains($controller,"in_array(\$teaserResult,['draft','published','unpublished'],true)"),
    'authenticated Studio selects PublicCatalog authority for Galleries Videos and PublicTeasers for Updates');
$check(str_contains($controller,"data-core-editor-node=\"'.self::e(\$editorKind).'\"")
    &&str_contains($controller,"data-select-core-editor=\"'.self::e(\$editorKind).'\"")
    &&str_contains($controller,"data-core-editor-panel=\"'.self::e((string)\$coreEditorKind).'\"")
    &&str_contains($controller,"['owner-content','gallery-collections','video-collections']")
    &&str_contains($controller,"['owner-content','update-journal']")
    &&str_contains($controller,'in_array($component,$contextualComponents,true)')
    &&str_contains($controller,"in_array(\$editorKind,['public-teasers','public-catalogs'],true)"),
    'closed allowlisted core component nodes select only the matching catalog or teaser inspector');
$check(str_contains($controller,'Open full Public teaser editor')===false
    &&!str_contains($controller,'iframe src="/admin/public-teasers')
    &&!str_contains($controller,'iframe src="/admin/public-catalogs')
    &&str_contains($controller,'<aside class="panel theme-studio-properties"'),
    'Studio never frames the owning admin route or relaxes the inspector into package-controlled markup');
$check(str_contains($script,'function showCoreEditor(button, focus)')
    &&str_contains($script,"['public-teasers', 'public-catalogs'].includes(kind)")
    &&str_contains($script,"kind !== root.getAttribute('data-core-editor-kind')")
    &&str_contains($script,"kind !== coreEditorPanel.getAttribute('data-core-editor-panel')")
    &&str_contains($script,"section !== root.getAttribute('data-core-editor-section')")
    &&str_contains($script,"section !== coreEditorPanel.getAttribute('data-core-editor-section')")
    &&str_contains($script,'function showLayerInspector()')
    &&str_contains($script,"['public-teasers', 'public-catalogs'].includes(initialCoreEditor)"),
    'client inspector switching requires an exact core kind and section match and restores the returned selection');
$check(!str_contains($script,"querySelector('[data-core-editor-panel=\"public-teasers\"] form')")
    &&!str_contains($script,'fetch(')
    &&str_contains($script,'Theme-slot values are unchanged.'),
    'core catalog and teaser forms remain server-owned submissions and inspector selection does not mutate the theme-slot draft');
$check(str_contains($controller,'>Pages</a>')&&str_contains($controller,'>Sections</a>')
    &&str_contains($controller,'>Layers</button>')&&str_contains($controller,'>Images</button>')
    &&str_contains($controller,'>Themes</a>')&&str_contains($controller,'>Templates</a>'),
    'structure sidebar exposes the six requested builder destinations');
$check(str_contains($controller,'data-inspector-action="replace"')
    &&str_contains($controller,'data-inspector-action="duplicate"')
    &&str_contains($controller,'data-inspector-action="visibility"')
    &&str_contains($controller,'data-inspector-action="delete"')
    &&str_contains($controller,'data-inspector-action="forward"')
    &&str_contains($controller,'data-inspector-action="backward"'),
    'contextual creator inspector exposes replace duplicate visibility delete and layer-order actions');
$check(str_contains($controller,'ThemeCreatorOnboarding::progress')
    &&str_contains($controller,"(\$_GET['onboarding']??null)==='creator-images'")
    &&str_contains($controller,"(\$_GET['preview_cutouts']??null)==='without'")
    &&str_contains($controller,'Publication remains a separate confirmed action and never happens automatically.'),
    'guided multi-slot replacement is blueprint-derived with explicit private preview and publication separation');
$check(str_contains($admin,'/admin/design/theme-slots/creator-wizard?theme=')
    &&str_contains($controller,"'/admin/design/theme-slots/creator-wizard'")
    &&str_contains($controller,'FIVE-STEP PRIVATE WORKFLOW')
    &&str_contains($controller,'Draft revision ')
    &&str_contains($controller,'mutatePreviewableThemeCustomization(')
    &&str_contains($controller,'saveWithMutex('),
    'marketplace enters the five-step optimistic wizard and only final confirmation saves under exact package and theme locks');
$check(str_contains($batch,'ThemePublicPresentation::creatorRoles()')
    &&str_contains($batch,'ThemePackageBlueprint::assetCatalog($blueprint,true)')
    &&str_contains($batch,"str_starts_with(\$key,'demo-'.\$role.'-')")
    &&str_contains($batch,"Creator image is not part of this private upload batch."),
    'batch domain is limited to renderer roles and strips preview demos while refusing foreign asset IDs');
$check(str_contains($controller,"name=\"creator_cutouts[]\"")
    &&str_contains($controller,'ThemeCreatorBatch::MAX_UPLOADS')
    &&str_contains($controller,"ThemeImagePolicy::inspect(\$bytes,'creator_cutout'")
    &&str_contains($controller,"DesignImages(\$this->root,\$pdo)"),
    'multi-upload retains existing private metadata, alpha and storage controls');
$check(str_contains($controller,"'upload'")&&str_contains($controller,"'assign'")
    &&str_contains($controller,"'adjust'")&&str_contains($controller,"'review'")
    &&str_contains($controller,"'save'")&&str_contains($controller,'confirm_private_save'),
    'all five wizard transitions are explicit CSRF-protected server actions with final save confirmation');
$check(str_contains($wizardScript,'data-wizard-adjustment')
    &&str_contains($wizardScript,'data-wizard-static-preview')
    &&!str_contains($wizardScript,'innerHTML'),
    'responsive wizard enhancement uses inert DOM controls and leaves server forms authoritative');
$onboarding=(string)file_get_contents($root.'/src/Theme/ThemeCreatorOnboarding.php');
$presentation=(string)file_get_contents($root.'/src/Theme/ThemePublicPresentation.php');
$check(str_contains($onboarding,'ThemePublicPresentation::creatorRoles()')
    &&str_contains($presentation,'public static function creatorRoles()'),
    'creator onboarding reuses the merged bounded public-renderer role contract');
$check(str_contains($controller,'data-demo-preview')
    &&str_contains($controller,'theme-demo-preview-notice')
    &&str_contains($controller,'$hasTransientDemo')
    &&str_contains($controller,'$demoPreview=$kind===\'none\'?$demoFallback:\'\'')
    &&str_contains($controller,'$demoFallback!==\'\'?\' data-demo-preview=')
    &&str_contains($controller,'foreach ($slots as $role=>$slot)')
    &&str_contains($controller,'$customization[\'slots\'][$role]??[]')
    &&str_contains($controller,"['source']['kind']??'none'")
    &&str_contains($controller,'Preview-only demo; no creator image is assigned to the private draft.')
    &&str_contains($script,"card.getAttribute('data-demo-preview')")
    &&str_contains($script,"card.getAttribute('data-default-preview') || ''")
    &&str_contains($script,'function refreshDemoNotice()')
    &&str_contains($script,"querySelectorAll('[data-slot-type=\"creator_cutout\"][data-demo-preview]')"),
    'with-cutouts preview renders signed demo assets transiently without assigning the private draft');
$check(str_contains($controller,'defaultControlCount($slot)')
    &&str_contains($controller,'Signed theme default at this stable list position')
    &&str_contains($controller,"while (count(\$slot)>\$minimum")
    &&str_contains($controller,'array_keys($items)!==$expectedKeys')
    &&str_contains($customization,"A bounded none")
    &&str_contains($presentation,'$positions=max(count($defaultKeys),count($publishedAssignments))'),
    'signed list defaults retain stable materialized controls and per-index fallback semantics');
$check(str_contains($controller,"foreach (ThemeCustomization::BREAKPOINTS as \$breakpoint)")
    &&str_contains($controller,"['start','center','end']")
    &&str_contains($controller,"['0','1']"),'all responsive transforms, alignment and visibility are server-owned fields');
$check(str_contains($controller,"['shadow'=>['none','soft','strong']")
    &&str_contains($controller,"'outline'=>['none','light','dark','accent']")
    &&str_contains($controller,"'soft_fade'=>['none','soft','strong']"),'effects use closed enumerations');
$check(str_contains($controller,"'opacity'=>self::postedInt")
    &&str_contains($controller,"ThemeCustomization::decode(['schema'=>ThemeCustomization::SCHEMA"),
    'numeric controls pass through canonical domain validation and bounds');
$check(str_contains($controller,"if (\$kind==='none') {\$slot[]=['source'=>['kind'=>'none']];continue;}")
    &&!str_contains($controller,'unlink('),'removal canonicalizes to no assignment and cannot delete bytes');
$check(str_contains($controller,"['source'=>\$source,'responsive'=>\$responsive,'effects'=>[")
    &&str_contains($controller,"\$assignment=\$customization['slots'][\$role][\$position]??\$this->defaultAssignment"),
    'replacement changes source identity while preserving existing transforms and effects');
$check(str_contains($controller,"in_array(\$inspected['mime'],['image/png','image/webp'],true)")
    &&str_contains($controller,"ThemeImagePolicy::inspect(\$bytes,'creator_cutout'")
    &&str_contains($controller,'DesignImages::inspect')&&str_contains($controller,'DesignImages($this->root,$pdo))->upload'),
    'creator uploads retain metadata, private-storage and actual-alpha validation boundaries');
$check(str_contains($controller,"'public_use_confirm'")
    &&str_contains($controller,"Confirm every local image is non-explicit, rights-cleared and marked public-safe."),
    'public-safe ownership confirmation is explicit at upload and publication');
$check(str_contains($controller,'$repository->saveWithMutex(')&&str_contains($controller,'$repository->restoreWithMutex(')
    &&str_contains($controller,'$repository->publishWithMutex(')&&str_contains($controller,'$repository->unpublishWithMutex('),
    'optimistic save, history restore and publication controls use the guarded m40 repository API');
$check(str_contains($controller,"if (\$action==='live-save')")
    &&str_contains($controller,'ThemeCustomization::decode($json,$themeId,$blueprint)')
    &&str_contains($controller,'$this->assertCutoutAssignments($lockedPdo,$customization,$blueprint)')
    &&str_contains($controller,'ThemePublicPresentation::normalizePageId($slug)!==$pageId')
    &&str_contains($controller,"?edit=1&result=theme-saved"),
    'front-end theme saves retain canonical decode, cutout-byte verification, optimistic mutex persistence and a closed same-page return');
$check(str_contains($controller,'ThemeAssetController::serve($asset,$method,true)')
    &&str_contains($controller,'/admin/design/theme-slots/package-asset/'),
    'package previews are fixed-key private responses rather than arbitrary paths');
$check(str_contains($controller,'ThemePackageBlueprint::assetCatalog($blueprint,true)')
    &&str_contains($controller,"\$key==='demo-'.\$role")
    &&str_contains($controller,"str_starts_with(\$key,'demo-'.\$role.'-')"),
    'preview-only demo cutout logical keys remain selectable in their declared slot');
$check(str_contains($design,'/admin/design/theme-slots'),'Design Studio exposes the professional-theme slot workspace');
$check(str_contains($script,"cloneNode(true)")&&str_contains($script,'replaceChildren')&&!str_contains($script,'innerHTML'),
    'undo and redo retain inert DOM state without HTML string injection');
$check(str_contains($script,'copyLiveState(saved, clone);')
    &&strpos($script,'copyLiveState(saved, clone);')<strpos($script,'groups.replaceChildren.apply'),
    'undo and redo restore live input and select values before replacing the canonical form controls');
$check(str_contains($script,"undo.length > 30")&&str_contains($script,"data-slot-undo")&&str_contains($script,"data-slot-redo"),
    'client undo/redo is bounded and wired to explicit controls');
$check(str_contains($script,"hide-creator-cutouts")&&str_contains($script,"aria-pressed"),
    'preview-without-cutouts is visible and accessibility-state aware');
$check(str_contains($script,"groups.addEventListener('pointerdown'")
    &&str_contains($script,'data-slot-move')&&str_contains($script,'data-slot-resize')
    &&str_contains($controller,'data-preview-breakpoint'),
    'creator cutouts have per-breakpoint pointer positioning and resize controls');
$check(str_contains($script,'data-inspector-field')&&str_contains($script,'canonicalField')
    &&str_contains($script,'data-studio-device')&&str_contains($script,'data-select-card'),
    'three-pane enhancement binds the selected layer inspector and responsive canvas to canonical form fields');
$check(str_contains($controller,'data-background-inspector')
    &&str_contains($controller,'data-inspector-source-kind')
    &&str_contains($controller,'data-inspector-package-asset')
    &&str_contains($controller,'data-inspector-design-asset')
    &&str_contains($controller,'Creator cutouts and decorative overlays are unchanged.'),
    'selected background layers expose a distinct contextual source editor without conflating cutouts or overlays');
$check(str_contains($script,'function syncBackgroundInspector')
    &&str_contains($script,'function useBackgroundSource')
    &&str_contains($script,"data-background-source-action")
    &&str_contains($script,'The signed theme default remains visible and no bytes were deleted.')
    &&str_contains($script,'Creator cutouts and overlays were preserved.'),
    'contextual background changes reuse canonical controls and communicate non-deletion and layer isolation');
$backgroundSourceFunction=strpos($script,'function useBackgroundSource');
$backgroundSourceSnapshot=$backgroundSourceFunction===false?false:strpos($script,'var before = snapshot();',$backgroundSourceFunction);
$backgroundPackageMutation=$backgroundSourceFunction===false?false:strpos($script,'target.value = chosen;',$backgroundSourceFunction);
$backgroundKindMutation=$backgroundSourceFunction===false?false:strpos($script,'source.value = kind;',$backgroundSourceFunction);
$check($backgroundSourceSnapshot!==false&&$backgroundPackageMutation!==false&&$backgroundKindMutation!==false
    &&$backgroundSourceSnapshot<$backgroundPackageMutation&&$backgroundSourceSnapshot<$backgroundKindMutation,
    'contextual background history snapshots the complete canonical source before same-kind artwork mutation');
$check(str_contains($controller,'/admin/design#design-image-upload')
    &&str_contains((string)file_get_contents($root.'/src/Http/DesignController.php'),'id="design-image-upload"'),
    'background editor links to the existing private Design Studio upload rather than creating a second upload authority');
$check(str_contains($script,'adult-core-theme-studio-state')
    &&str_contains($script,'adult-core-theme-canvas-select')
    &&str_contains($script,'adult-core-theme-canvas-geometry')
    &&str_contains($script,'event.origin !== window.location.origin')
    &&str_contains($canvasScript,'event.origin !== window.location.origin')
    &&str_contains($canvasScript,'event.source !== window.parent'),
    'same-origin bridge synchronizes canvas selection and bounded geometry with canonical controls');
$check(!str_contains($canvasScript,'innerHTML')&&!str_contains($canvasScript,'eval(')
    &&str_contains($canvasScript,"['desktop', 'tablet', 'mobile']")
    &&str_contains($canvasScript,"['background', 'creator_cutout']")
    &&str_contains($canvasScript,"window.parent.postMessage({ type: 'adult-core-theme-canvas-geometry'"),
    'canvas enhancement uses closed devices and layer kinds without executable string injection');
$check(str_contains($script,"var assigned = sourceKind !== 'none'")
    &&str_contains($script,"action !== 'replace' && !assigned")
    &&str_contains($script,"card.querySelector('[data-source-kind]').value === 'none' || isLocked(card)")
    &&str_contains($canvasScript,'if (!slot.assigned)')
    &&str_contains($canvasScript,"layer.classList.add('is-canvas-preview-only')")
    &&str_contains($canvasScript,"if (!slot || !slot.assigned || slot.locked || slot.kind !== 'creator_cutout')"),
    'theme-default backgrounds survive bridge state while demo cutouts remain visibly preview-only and non-editable');
$check(substr_count($script,"[data-slot-assignment][data-slot-type=\"creator_cutout\"]")===2
    &&!str_contains($script,"groups.querySelector('[data-slot-type=\"creator_cutout\"]')"),
    'initial selection targets a creator assignment card rather than its containing slot group');
$check(str_contains($script,'function appendAssignment(role)')
    &&!str_contains($script,'add.click();')
    &&str_contains($script,"record(before, 'Duplicated as a new private list assignment."),
    'eligible list duplication is recorded as one atomic undo/redo action');
$check(str_contains($controller,'data-inspector-label')&&str_contains($controller,'data-editor-locked')
    &&str_contains($script,"card.getAttribute('data-slot-cardinality') !== 'list'")
    &&str_contains($script,"action === 'lock'")&&str_contains($script,'isLocked(card)'),
    'private labels, editing locks and signed-cardinality duplicate eligibility are wired to canonical controls');
$check(str_contains($script,"layerPanel.addEventListener('dragstart'")
    &&str_contains($script,"layerPanel.addEventListener('drop'")
    &&str_contains($script,"other device layer orders were preserved")
    &&str_contains($script,"shown' : 'hidden'"),
    'layer panel drag reorder mutates only the active responsive layer and reports per-device visibility');
$check(str_contains($canvasScript,'[0, 25, 33, 50, 67, 75, 100]')
    &&str_contains($canvasScript,'!pointer.altKey')
    &&str_contains($canvasScript,'theme-canvas-alignment-guide')
    &&str_contains($canvasScript,'theme-canvas-spacing-feedback')
    &&str_contains($script,"['x:0', 'x:25', 'x:33', 'x:50'"),
    'canvas movement uses closed alignment anchors, visible spacing feedback and an Alt bypass');
$check(str_contains($style,'.theme-studio-canvas-page .theme-public-layer[data-canvas-slot-index]{pointer-events:auto}'),
    'authenticated canvas artwork remains directly selectable inside inert public presentation layers');
$check(str_contains($script,"Image source changed; transforms and effects were preserved.")
    &&str_contains($script,"Image bytes and background slots were not deleted."),
    'replacement/removal behavior is communicated in the editor');
$check(str_contains($script,"CSS.escape(role)")&&str_contains($script,"cards.length >= 8"),
    'list slot cloning is selector-safe and honors domain cardinality');
$check(str_contains($script,"card.id = 'slot-' + role.replace(/_/g, '-') + '-' + index"),
    'dynamic list assignments retain unique stable onboarding anchors');
$check(str_contains($style,'.theme-slot-workspace')&&str_contains($style,'.theme-studio-topbar')
    &&str_contains($style,'.theme-studio-left')&&str_contains($style,'.theme-studio-properties')
    &&str_contains($style,'.theme-studio-background-editor')
    &&str_contains($style,'@media(max-width:650px)')
    &&str_contains($style,':focus-visible'),'slot editor has responsive and keyboard-visible styling');
$check(str_contains($style,'.admin-site .theme-slot-workspace>.panel:is(')
    &&str_contains($style,'.theme-studio-properties){margin:0}'),
    'workspace panels suppress inherited adjacent-panel margins so the grid gap remains authoritative');
$check(str_contains($build,"'src/Http/ThemeSlotStudioController.php'")&&str_contains($build,"'public/assets/theme-slot-editor.js'")
    &&str_contains($build,"'public/assets/theme-slot-canvas.js'")&&str_contains($build,"'public/assets/theme-shell-preview.js'"),
    'full release runtime inventory asserts controller and editor script');
$check(str_contains($build,"'src/Theme/ThemeCreatorOnboarding.php'")
    &&str_contains($build,"'src/Theme/ThemeCreatorBatch.php'")
    &&str_contains($build,"'public/assets/theme-creator-wizard.js'")
    &&str_contains($releaseTest,"'src/Theme/ThemeCreatorOnboarding.php'")
    &&str_contains($releaseTest,"'src/Theme/ThemeCreatorBatch.php'")
    &&str_contains($releaseTest,"'public/assets/theme-creator-wizard.js'")
    &&str_contains($upgradeTest,"'src/Theme/ThemeCreatorOnboarding.php'"),
    'full and upgrade distributions require the creator onboarding and batch wizard runtime');
$check(str_contains($releaseTest,"'src/Http/ThemeSlotStudioController.php'")&&str_contains($releaseTest,"'public/assets/theme-slot-editor.js'")
    &&str_contains($releaseTest,"'public/assets/theme-slot-canvas.js'")&&str_contains($releaseTest,"'public/assets/theme-shell-preview.js'"),
    'full distribution test asserts slot-editor runtime');
$check(str_contains($upgradeTest,"'src/Http/ThemeSlotStudioController.php'")&&str_contains($upgradeTest,"'public/assets/theme-slot-editor.js'")
    &&str_contains($upgradeTest,"'public/assets/theme-slot-canvas.js'")&&str_contains($upgradeTest,"'public/assets/theme-shell-preview.js'"),
    'upgrade distribution test asserts slot-editor runtime');

fwrite(STDOUT,"Theme slot studio tests passed ({$checks} checks).\n");
