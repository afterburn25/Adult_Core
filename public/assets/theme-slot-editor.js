(function () {
    'use strict';

    var root = document.querySelector('[data-theme-slot-editor]');
    if (!root) return;

    var groups = root.querySelector('[data-slot-groups]');
    var form = root.querySelector('#theme-slot-form');
    var layerPanel = root.querySelector('[data-layer-panel]');
    var status = root.querySelector('[data-slot-status]');
    var undoButton = root.querySelector('[data-slot-undo]');
    var redoButton = root.querySelector('[data-slot-redo]');
    var toggleButton = root.querySelector('[data-toggle-cutouts]');
    var uploadForm = root.querySelector('[data-cutout-upload]');
    var previewButton = root.querySelector('[data-studio-preview]');
    var inventory = root.querySelector('[data-slot-inventory]');
    var inspectorTitle = root.querySelector('[data-inspector-title]');
    var inspectorHelp = root.querySelector('[data-inspector-help]');
    var inspectorControls = root.querySelector('[data-inspector-controls]');
    var inspectorEffects = root.querySelector('[data-inspector-effects]');
    var inspectorFields = Array.from(root.querySelectorAll('[data-inspector-field]'));
    var inspectorLabel = root.querySelector('[data-inspector-label]');
    var backgroundInspector = root.querySelector('[data-background-inspector]');
    var backgroundPreview = root.querySelector('[data-background-inspector-preview]');
    var backgroundStatus = root.querySelector('[data-background-source-status]');
    var backgroundSourceKind = root.querySelector('[data-inspector-source-kind]');
    var backgroundPackageAsset = root.querySelector('[data-inspector-package-asset]');
    var backgroundDesignAsset = root.querySelector('[data-inspector-design-asset]');
    var creatorReplacement = root.querySelector('[data-creator-replacement]');
    var layerInspector = root.querySelector('[data-layer-inspector]');
    var coreEditorPanel = root.querySelector('[data-core-editor-panel]');
    var deviceButtons = Array.from(root.querySelectorAll('[data-studio-device]'));
    var canvasFrame = root.querySelector('[data-theme-page-canvas]');
    var canvasViewport = root.querySelector('[data-theme-page-canvas-viewport]');
    var canvasScale = root.querySelector('[data-theme-page-canvas-scale]');
    var studioBreakpoint = 'desktop';
    var selectedId = '';
    var undo = [];
    var redo = [];
    var timer = 0;

    function copyLiveState(source, clone) {
        var sourceControls = source.querySelectorAll('input, select, textarea');
        var cloneControls = clone.querySelectorAll('input, select, textarea');
        sourceControls.forEach(function (control, index) {
            var copy = cloneControls[index];
            if (!copy) return;
            copy.value = control.value;
            if (control instanceof HTMLInputElement) copy.checked = control.checked;
        });
        var sourceDetails = source.querySelectorAll('details');
        var cloneDetails = clone.querySelectorAll('details');
        sourceDetails.forEach(function (detail, index) {
            if (cloneDetails[index]) cloneDetails[index].open = detail.open;
        });
    }

    function snapshot() {
        var clone = groups.cloneNode(true);
        copyLiveState(groups, clone);
        return clone;
    }

    var lastSnapshot = snapshot();

    function restore(saved) {
        var clone = saved.cloneNode(true);
        copyLiveState(saved, clone);
        groups.replaceChildren.apply(groups, Array.from(clone.childNodes));
        refreshAll();
        lastSnapshot = snapshot();
    }

    function buttons() {
        undoButton.disabled = undo.length === 0;
        redoButton.disabled = redo.length === 0;
    }

    function announce(message) {
        status.textContent = message;
    }

    function canvasSlotState(card) {
        var sourceKind = card.querySelector('[data-source-kind]').value;
        var source = selectedPreview(card);
        var assigned = sourceKind !== 'none';
        var previewOnly = !assigned && card.getAttribute('data-slot-type') === 'creator_cutout' && source !== '';
        var responsive = {};
        ['desktop', 'tablet', 'mobile'].forEach(function (breakpoint) {
            function value(field) {
                var input = card.querySelector('[name$="[' + breakpoint + '_' + field + ']"]');
                return input ? input.value : '';
            }
            responsive[breakpoint] = {
                x: Number(value('x')), y: Number(value('y')), scale: Number(value('scale')),
                layer: Number(value('layer')), alignment: value('alignment'), visible: value('visible') === '1'
            };
        });
        function effect(name) {
            var input = card.querySelector('[name$="[' + name + ']"]');
            return input ? input.value : '';
        }
        return {
            id: card.id, role: card.getAttribute('data-slot-role'), index: Number(card.getAttribute('data-slot-index')),
            kind: card.getAttribute('data-slot-type'), source: assigned || previewOnly ? source : '',
            assigned: assigned, previewOnly: previewOnly, locked: isLocked(card), responsive: responsive,
            effects: { opacity: Number(effect('opacity')), brightness: Number(effect('brightness')),
                contrast: Number(effect('contrast')), shadow: effect('shadow'), glow: effect('glow'),
                outline: effect('outline'), soft_fade: effect('soft_fade') }
        };
    }

    function sendCanvasState() {
        if (!canvasFrame || !canvasFrame.contentWindow) return;
        var slots = Array.from(groups.querySelectorAll('[data-slot-assignment]')).map(canvasSlotState);
        canvasFrame.contentWindow.postMessage({
            type: 'adult-core-theme-studio-state', device: studioBreakpoint,
            cutouts: !root.classList.contains('hide-creator-cutouts'), selected: selectedId, slots: slots
        }, window.location.origin);
    }

    function fitCanvas() {
        if (!canvasFrame || !canvasViewport || !canvasScale) return;
        var widths = { desktop: 1280, tablet: 820, mobile: 390 };
        var width = widths[studioBreakpoint] || 1280;
        canvasFrame.width = String(width);
        var available = Math.max(1, canvasViewport.clientWidth - 24);
        var scale = Math.min(1, available / width);
        canvasScale.style.width = width + 'px';
        canvasScale.style.height = Math.round(Number(canvasFrame.height) * scale) + 'px';
        canvasFrame.style.transform = 'scale(' + scale + ')';
        canvasFrame.style.transformOrigin = 'top left';
    }

    function record(before, message) {
        undo.push(before);
        if (undo.length > 30) undo.shift();
        redo = [];
        lastSnapshot = snapshot();
        buttons();
        announce(message || 'Unsaved private theme-slot changes.');
    }

    function selectedPreview(card) {
        var kind = card.querySelector('[data-source-kind]').value;
        var selector = kind === 'package' ? '[data-package-asset]' : '[data-design-asset]';
        var source = card.querySelector(selector);
        if (kind === 'none') return card.getAttribute('data-demo-preview')
            || card.getAttribute('data-default-preview') || '';
        if (!source) return '';
        var option = source.options[source.selectedIndex];
        return option ? option.getAttribute('data-preview-src') || '' : '';
    }

    function previewBreakpoint(card) {
        var select = card.querySelector('[data-preview-breakpoint]');
        return select ? select.value : studioBreakpoint;
    }

    function transformField(card, field) {
        var suffix = '[' + previewBreakpoint(card) + '_' + field + ']';
        return card.querySelector('[name$="' + suffix + '"]');
    }

    function canonicalField(card, field) {
        if (['x', 'y', 'scale', 'layer', 'alignment', 'visible'].includes(field)) {
            return transformField(card, field);
        }
        return card.querySelector('[name$="[' + field + ']"]');
    }

    function selectedCard() {
        return selectedId ? groups.querySelector('#' + CSS.escape(selectedId)) : null;
    }

    function editorLabelField(card) { return card.querySelector('[data-editor-label]'); }
    function editorLockField(card) { return card.querySelector('[data-editor-locked]'); }
    function isLocked(card) { var field = editorLockField(card);return !!field && field.value === '1'; }
    function displayLabel(card) {
        var field = editorLabelField(card);var value = field ? field.value.trim() : '';
        return value || card.getAttribute('data-default-label') || 'Theme layer';
    }
    function refreshEditorPresentation(card) {
        var label = displayLabel(card);var locked = isLocked(card);var heading = card.querySelector('h4');
        if (heading) heading.textContent = label;
        card.classList.toggle('is-editor-locked', locked);
        card.setAttribute('aria-label', 'Edit ' + label + (locked ? ' (locked)' : ''));
        card.querySelectorAll('[data-remove-assignment],[data-use-source]').forEach(function (button) { button.disabled = locked; });
        card.querySelectorAll('input,select').forEach(function (field) {
            if (!field.matches('[data-editor-locked]')) field.setAttribute('aria-disabled', locked ? 'true' : 'false');
        });
    }

    function mirrorOptions(source, target) {
        var value = source ? source.value : '';
        target.replaceChildren();
        if (!source) return;
        Array.from(source.options).forEach(function (option) {
            var copy = document.createElement('option');
            copy.value = option.value;copy.textContent = option.textContent;
            copy.disabled = option.disabled;copy.selected = option.value === value;
            target.appendChild(copy);
        });
        target.value = value;
    }

    function syncBackgroundInspector(card, locked) {
        var background = !!card && card.getAttribute('data-slot-type') === 'background';
        if (backgroundInspector) backgroundInspector.hidden = !background;
        if (creatorReplacement) creatorReplacement.hidden = background;
        if (inspectorEffects) inspectorEffects.hidden = background;
        if (!background || !backgroundInspector) return;
        var sourceKind = card.querySelector('[data-source-kind]');
        var packageAsset = card.querySelector('[data-package-asset]');
        var designAsset = card.querySelector('[data-design-asset]');
        mirrorOptions(packageAsset, backgroundPackageAsset);
        mirrorOptions(designAsset, backgroundDesignAsset);
        backgroundSourceKind.value = sourceKind.value;
        backgroundSourceKind.disabled = locked;
        backgroundPackageAsset.disabled = locked || backgroundPackageAsset.options.length < 2;
        backgroundDesignAsset.disabled = locked || backgroundDesignAsset.options.length < 2;
        var source = selectedPreview(card);
        backgroundPreview.replaceChildren();
        if (source) {
            var image = document.createElement('img');image.src = source;image.alt = 'Selected background artwork preview';
            backgroundPreview.appendChild(image);
        } else {
            var empty = document.createElement('span');empty.textContent = 'No background artwork is available';
            backgroundPreview.appendChild(empty);
        }
        backgroundStatus.textContent = sourceKind.value === 'none'
            ? 'Signed theme default — no private override is assigned.'
            : (sourceKind.value === 'package'
                ? 'Private draft override using verified signed package artwork.'
                : 'Private draft override using a Design Studio image. Public use still requires the existing approval and publication checks.');
        backgroundInspector.querySelectorAll('[data-background-source-action]').forEach(function (button) {
            var kind = button.getAttribute('data-background-source-action');
            button.disabled = locked || (kind === 'package' && backgroundPackageAsset.options.length < 2)
                || (kind === 'design' && backgroundDesignAsset.options.length < 2);
            button.setAttribute('aria-pressed', sourceKind.value === kind ? 'true' : 'false');
        });
    }

    function syncInspector() {
        var card = selectedCard();
        var enabled = !!card;
        var assigned = enabled && card.querySelector('[data-source-kind]').value !== 'none';
        var locked = enabled && isLocked(card);
        inspectorControls.disabled = !assigned || locked;
        inspectorEffects.disabled = !assigned || locked || card.getAttribute('data-slot-type') !== 'creator_cutout';
        if (inspectorLabel) { inspectorLabel.disabled = !assigned || locked;inspectorLabel.value = enabled ? (editorLabelField(card).value || '') : ''; }
        root.querySelectorAll('[data-inspector-action]').forEach(function (button) {
            var action = button.getAttribute('data-inspector-action');
            button.disabled = !enabled || (action !== 'replace' && !assigned) || (locked && action !== 'lock')
                || (action === 'duplicate' && card && card.getAttribute('data-slot-cardinality') !== 'list');
            if (action === 'replace' && card) button.textContent = card.getAttribute('data-slot-type') === 'creator_cutout'
                ? 'Replace image' : 'Choose artwork';
            if (action === 'lock') {
                button.textContent = locked ? 'Unlock editing' : 'Lock editing';
                button.setAttribute('aria-pressed', locked ? 'true' : 'false');
            }
        });
        if (!card) {
            inspectorTitle.textContent = 'Choose a layer';
            syncBackgroundInspector(null, false);
            if (creatorReplacement) creatorReplacement.hidden = false;
            if (inspectorEffects) inspectorEffects.hidden = false;
            return;
        }
        inspectorTitle.textContent = card.querySelector('h4').textContent;
        inspectorHelp.textContent = card.getAttribute('data-slot-type') === 'creator_cutout'
            ? (assigned
                ? 'Creator Cutout: a replaceable transparent image layered above the signed environment. Device settings are independent.'
                : 'Preview-only demo: assign signed package artwork or upload a replacement before positioning or styling this layer.')
            : 'Theme Background: signed environment artwork. It stays intact when creator images are removed or replaced.';
        syncBackgroundInspector(card, locked);
        inspectorFields.forEach(function (field) {
            var source = canonicalField(card, field.getAttribute('data-inspector-field'));
            if (source) field.value = source.value;
        });
        var visibility = canonicalField(card, 'visible');
        var visibilityAction = root.querySelector('[data-inspector-action="visibility"]');
        if (visibilityAction && visibility) visibilityAction.textContent = visibility.value === '1' ? 'Hide' : 'Show';
        var role = card.getAttribute('data-slot-role');
        var index = card.getAttribute('data-slot-index');
        if (uploadForm && card.getAttribute('data-slot-type') === 'creator_cutout') {
            var roleField = uploadForm.querySelector('[data-upload-role]');
            var indexField = uploadForm.querySelector('[name="slot_index"]');
            if (roleField.querySelector('option[value="' + CSS.escape(role) + '"]')) roleField.value = role;
            indexField.value = index;
            refreshUpload();
        }
    }

    function selectCard(card, focus) {
        if (!card) return;
        showLayerInspector();
        selectedId = card.id;
        groups.querySelectorAll('[data-slot-assignment]').forEach(function (candidate) {
            candidate.classList.toggle('is-selected', candidate === card);
            candidate.setAttribute('aria-current', candidate === card ? 'true' : 'false');
        });
        root.querySelectorAll('[data-select-card]').forEach(function (button) {
            button.classList.toggle('is-current', button.getAttribute('data-select-card') === selectedId);
        });
        var breakpointSelect = card.querySelector('[data-preview-breakpoint]');
        if (breakpointSelect) breakpointSelect.value = studioBreakpoint;
        applyCreatorPreview(card);
        syncInspector();
        sendCanvasState();
        if (focus) card.focus({ preventScroll: true });
    }

    function showLayerInspector() {
        if (layerInspector) layerInspector.hidden = false;
        if (coreEditorPanel) coreEditorPanel.hidden = true;
        root.querySelectorAll('[data-select-core-editor]').forEach(function (button) {
            button.classList.remove('is-current');
            button.setAttribute('aria-pressed', 'false');
        });
    }

    function showCoreEditor(button, focus) {
        if (!button || !coreEditorPanel) return;
        var kind = button.getAttribute('data-select-core-editor');
        var section = button.getAttribute('data-core-editor-section');
        if (!['public-teasers', 'public-catalogs'].includes(kind)
            || kind !== root.getAttribute('data-core-editor-kind')
            || kind !== coreEditorPanel.getAttribute('data-core-editor-panel')
            || section !== root.getAttribute('data-core-editor-section')
            || section !== coreEditorPanel.getAttribute('data-core-editor-section')) return;
        if (layerInspector) layerInspector.hidden = true;
        coreEditorPanel.hidden = false;
        groups.querySelectorAll('[data-slot-assignment]').forEach(function (card) {
            card.classList.remove('is-selected');card.setAttribute('aria-current', 'false');
        });
        root.querySelectorAll('[data-select-card]').forEach(function (candidate) {
            candidate.classList.remove('is-current');
        });
        root.querySelectorAll('[data-select-core-editor]').forEach(function (candidate) {
            var current = candidate.getAttribute('data-select-core-editor') === kind
                && candidate.getAttribute('data-core-editor-section') === section;
            candidate.classList.toggle('is-current', current);
            candidate.setAttribute('aria-pressed', current ? 'true' : 'false');
        });
        if (focus) coreEditorPanel.querySelector('select, input:not([type="hidden"]), button, a')?.focus({ preventScroll: true });
        announce('Editing the separate private ' + section + (kind === 'public-catalogs' ? ' catalog' : ' teaser')
            + ' draft. Theme-slot values are unchanged.');
    }

    function applyCreatorPreview(card) {
        var image = card.querySelector('[data-slot-preview-image]');
        if (!image) return;
        var x = Number(transformField(card, 'x').value);
        var y = Number(transformField(card, 'y').value);
        var scale = Number(transformField(card, 'scale').value);
        var visible = transformField(card, 'visible').value === '1';
        image.style.left = Math.max(0, Math.min(100, 50 + x / 2)) + '%';
        image.style.top = Math.max(0, Math.min(100, 50 + y / 2)) + '%';
        image.style.transform = 'translate(-50%, -50%) scale(' + Math.max(0.1, scale / 100) + ')';
        image.style.opacity = visible ? String(Number(card.querySelector('[name$="[opacity]"]').value) / 100) : '0';
        image.style.filter = 'brightness(' + card.querySelector('[name$="[brightness]"]').value + '%) contrast('
            + card.querySelector('[name$="[contrast]"]').value + '%)';
    }

    function addDragControls(card, preview) {
        if (card.getAttribute('data-slot-type') !== 'creator_cutout'
            || card.querySelector('[data-source-kind]').value === 'none' || isLocked(card)) return;
        var move = document.createElement('button');
        move.type = 'button';
        move.className = 'theme-slot-drag-handle';
        move.setAttribute('data-slot-move', '');
        move.setAttribute('aria-label', 'Drag creator image position');
        move.textContent = '\u2194';
        var resize = document.createElement('button');
        resize.type = 'button';
        resize.className = 'theme-slot-resize-handle';
        resize.setAttribute('data-slot-resize', '');
        resize.setAttribute('aria-label', 'Drag to resize creator image');
        resize.textContent = '\u2922';
        preview.append(move, resize);
    }

    function refreshCard(card) {
        var preview = card.querySelector('[data-assignment-preview]');
        var source = selectedPreview(card);
        preview.replaceChildren();
        if (!source) {
            var empty = document.createElement('span');
            empty.textContent = 'No override assigned';
            preview.appendChild(empty);
        } else {
            var image = document.createElement('img');
            image.src = source;
            var unassigned = card.querySelector('[data-source-kind]').value === 'none';
            var previewOnly = unassigned && card.hasAttribute('data-demo-preview');
            image.alt = previewOnly ? 'Preview-only demo creator image'
                : (unassigned ? 'Signed theme default preview' : 'Private slot preview');
            preview.classList.toggle('is-preview-only', previewOnly);
            if (card.getAttribute('data-slot-type') === 'creator_cutout') image.setAttribute('data-slot-preview-image', '');
            preview.appendChild(image);
            addDragControls(card, preview);
        }
        if (!source) preview.classList.remove('is-preview-only');
        card.classList.toggle('is-unassigned', card.querySelector('[data-source-kind]').value === 'none');
        applyCreatorPreview(card);
        refreshDemoNotice();
        sendCanvasState();
    }

    function refreshLayers() {
        layerPanel.querySelectorAll('[data-generated-slot-layer]').forEach(function (item) { item.remove(); });
        if (inventory) inventory.replaceChildren();
        groups.querySelectorAll('[data-slot-assignment]').forEach(function (card) {
            refreshEditorPresentation(card);
            var kind = card.querySelector('[data-source-kind]').value;
            var item = document.createElement('li');
            var label = card.querySelector('h4').textContent;
            var layers = [];
            ['desktop', 'tablet', 'mobile'].forEach(function (breakpoint) {
                var field = card.querySelector('[name$="[' + breakpoint + '_layer]"]');
                var visibility = card.querySelector('[name$="[' + breakpoint + '_visible]"]');
                layers.push(breakpoint.charAt(0).toUpperCase() + ': ' + (visibility && visibility.value === '1' ? 'shown' : 'hidden')
                    + ' @ ' + (field ? field.value : '?'));
            });
            var button = document.createElement('button');
            button.type = 'button';
            button.setAttribute('data-select-card', card.id);
            var strong = document.createElement('strong');
            strong.textContent = label;
            var detail = document.createElement('span');
            detail.textContent = (card.getAttribute('data-slot-type') === 'creator_cutout' ? 'Creator image' : 'Background')
                + ' · ' + (kind === 'none' ? 'not assigned' : kind) + ' · ' + layers.join(' · ');
            button.append(strong, detail);
            item.setAttribute('data-generated-slot-layer', '');
            item.setAttribute('data-layer-card', card.id);
            item.setAttribute('data-layer-order', (canonicalField(card, 'layer') || { value: '0' }).value);
            item.draggable = kind !== 'none' && !isLocked(card);
            if (isLocked(card)) item.setAttribute('data-layer-locked', '');
            item.appendChild(button);
            layerPanel.querySelectorAll('[data-layer-role="' + CSS.escape(card.getAttribute('data-slot-role')) + '"]').forEach(function (target) {
                target.appendChild(item.cloneNode(true));
            });
            if (inventory) {
                var slot = document.createElement('button');
                slot.type = 'button';
                slot.setAttribute('data-select-card', card.id);
                var slotLabel = document.createElement('strong');
                slotLabel.textContent = label;
                var slotDetail = document.createElement('span');
                slotDetail.textContent = (card.getAttribute('data-slot-type') === 'creator_cutout' ? 'Replaceable cutout' : 'Environment artwork')
                    + ' · ' + (kind === 'none' ? 'empty' : kind);
                slot.append(slotLabel, slotDetail);
                inventory.appendChild(slot);
            }
        });
        layerPanel.querySelectorAll('[data-layer-role]').forEach(function (list) {
            Array.from(list.querySelectorAll(':scope > [data-generated-slot-layer]'))
                .sort(function (left, right) { return Number(right.getAttribute('data-layer-order')) - Number(left.getAttribute('data-layer-order')); })
                .forEach(function (item) { list.appendChild(item); });
        });
        if (!selectedCard()) {
            var preferred = groups.querySelector('[data-slot-assignment][data-slot-type="creator_cutout"]')
                || groups.querySelector('[data-slot-assignment]');
            if (preferred) selectedId = preferred.id;
        }
        root.querySelectorAll('[data-select-card]').forEach(function (button) {
            button.classList.toggle('is-current', button.getAttribute('data-select-card') === selectedId);
        });
        sendCanvasState();
    }

    function refreshUpload() {
        if (!uploadForm) return;
        var role = uploadForm.querySelector('[data-upload-role]');
        var position = uploadForm.querySelector('[name="slot_index"]');
        var option = role.options[role.selectedIndex];
        var single = option && option.getAttribute('data-cardinality') === 'single';
        position.max = single ? '0' : '7';
        if (single) position.value = '0';
        position.readOnly = single;
    }

    function refreshDemoNotice() {
        var notice = root.querySelector('[data-demo-preview-notice]');
        if (!notice) return;
        var transient = !root.classList.contains('hide-creator-cutouts')
            && Array.from(groups.querySelectorAll('[data-slot-type="creator_cutout"][data-demo-preview]'))
                .some(function (card) { return card.querySelector('[data-source-kind]').value === 'none'; });
        notice.hidden = !transient;
    }

    function refreshAll() {
        groups.querySelectorAll('[data-slot-assignment]').forEach(refreshCard);
        refreshLayers();
        refreshUpload();
        refreshDemoNotice();
        selectCard(selectedCard() || groups.querySelector('[data-slot-assignment][data-slot-type="creator_cutout"]')
            || groups.querySelector('[data-slot-assignment]'));
    }

    function renumberCard(card, role, index) {
        card.setAttribute('data-slot-index', String(index));
        card.id = 'slot-' + role.replace(/_/g, '-') + '-' + index;
        card.querySelectorAll('[name]').forEach(function (field) {
            field.name = field.name.replace(/slots\[[^\]]+\]\[\d+\]/, 'slots[' + role + '][' + index + ']');
        });
        card.querySelectorAll('[id]').forEach(function (field) {
            var old = field.id;
            field.id = old.replace(/-\d+(-|$)/, '-' + index + '$1');
            card.querySelectorAll('label[for="' + old + '"]').forEach(function (label) { label.htmlFor = field.id; });
        });
        card.setAttribute('data-default-label', role.replace(/_/g, ' ').replace(/\b\w/g, function (letter) { return letter.toUpperCase(); }) + ' #' + (index + 1));
        refreshEditorPresentation(card);
    }

    function appendAssignment(role) {
        var cards = groups.querySelectorAll('[data-slot-role="' + CSS.escape(role) + '"]');
        if (cards.length >= 8) {
            announce('This list slot already has eight assignment positions.');
            return null;
        }
        var template = cards[cards.length - 1];
        if (!template) return null;
        var copy = template.cloneNode(true);
        copy.classList.add('is-new');
        copy.removeAttribute('data-default-preview');
        copy.removeAttribute('data-demo-preview');
        copy.querySelector('[data-source-kind]').value = 'none';
        renumberCard(copy, role, cards.length);
        var add = groups.querySelector('[data-add-slot="' + CSS.escape(role) + '"]');
        if (!add) return null;
        add.before(copy);
        refreshCard(copy);
        return copy;
    }

    root.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof Element)) return;
        var coreSelector = target.closest('[data-select-core-editor]');
        if (coreSelector) {
            showCoreEditor(coreSelector, true);
            return;
        }
        var selector = target.closest('[data-select-card]');
        if (selector) {
            var selected = groups.querySelector('#' + CSS.escape(selector.getAttribute('data-select-card')));
            if (selected) {
                selectCard(selected, true);
                selected.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return;
        }
        var card = target.closest('[data-slot-assignment]');
        if (card) selectCard(card, false);
    });

    groups.addEventListener('keydown', function (event) {
        if (!['Enter', ' '].includes(event.key) || event.target !== event.target.closest('[data-slot-assignment]')) return;
        event.preventDefault();
        selectCard(event.target.closest('[data-slot-assignment]'), false);
    });

    root.querySelectorAll('[data-studio-panel]').forEach(function (button) {
        button.addEventListener('click', function () {
            var panel = button.getAttribute('data-studio-panel');
            root.querySelectorAll('[data-studio-panel]').forEach(function (candidate) {
                var current = candidate === button;
                candidate.classList.toggle('is-current', current);
                candidate.setAttribute('aria-pressed', current ? 'true' : 'false');
            });
            root.querySelectorAll('[data-studio-panel-content]').forEach(function (content) {
                content.hidden = content.getAttribute('data-studio-panel-content') !== panel;
            });
        });
    });

    deviceButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            studioBreakpoint = button.getAttribute('data-studio-device');
            deviceButtons.forEach(function (candidate) {
                var current = candidate === button;
                candidate.classList.toggle('is-current', current);
                candidate.setAttribute('aria-pressed', current ? 'true' : 'false');
            });
            groups.querySelectorAll('[data-preview-breakpoint]').forEach(function (select) {
                select.value = studioBreakpoint;
                var card = select.closest('[data-slot-assignment]');
                if (card) applyCreatorPreview(card);
            });
            root.setAttribute('data-canvas-device', studioBreakpoint);
            syncInspector();
            fitCanvas();
            sendCanvasState();
            announce('Canvas preview switched to ' + studioBreakpoint + '.');
        });
    });

    inspectorFields.forEach(function (field) {
        function update() {
            var card = selectedCard();
            if (!card) return;
            var canonical = canonicalField(card, field.getAttribute('data-inspector-field'));
            if (!canonical) return;
            var before = lastSnapshot;
            canonical.value = field.value;
            canonical.dispatchEvent(new Event('change', { bubbles: true }));
            refreshCard(card);
            refreshLayers();
            selectCard(card);
            if (snapshot().isEqualNode(before)) return;
        }
        field.addEventListener('change', update);
    });

    function useBackgroundSource(kind, value) {
        var card = selectedCard();
        if (!card || card.getAttribute('data-slot-type') !== 'background' || isLocked(card)) return false;
        var source = card.querySelector('[data-source-kind]');
        var target = kind === 'package' ? card.querySelector('[data-package-asset]')
            : (kind === 'design' ? card.querySelector('[data-design-asset]') : null);
        var chosen = '';
        if (target) {
            chosen = value || target.value;
            if (!chosen && target.options.length > 1) chosen = target.options[1].value;
            if (!chosen || !Array.from(target.options).some(function (option) { return option.value === chosen; })) {
                announce(kind === 'package' ? 'Choose declared signed artwork first.' : 'Upload and choose a Design Studio image first.');
                return false;
            }
        }
        var before = snapshot();
        if (target) target.value = chosen;
        source.value = kind;
        refreshCard(card);refreshLayers();selectCard(card, false);
        record(before, kind === 'none'
            ? 'Background override removed. The signed theme default remains visible and no bytes were deleted.'
            : 'Background artwork source changed. Creator cutouts and overlays were preserved.');
        return true;
    }

    if (backgroundSourceKind) backgroundSourceKind.addEventListener('change', function () {
        useBackgroundSource(backgroundSourceKind.value,
            backgroundSourceKind.value === 'package' ? backgroundPackageAsset.value
                : (backgroundSourceKind.value === 'design' ? backgroundDesignAsset.value : ''));
    });
    if (backgroundPackageAsset) backgroundPackageAsset.addEventListener('change', function () {
        if (backgroundPackageAsset.value) useBackgroundSource('package', backgroundPackageAsset.value);
    });
    if (backgroundDesignAsset) backgroundDesignAsset.addEventListener('change', function () {
        if (backgroundDesignAsset.value) useBackgroundSource('design', backgroundDesignAsset.value);
    });
    root.querySelectorAll('[data-background-source-action]').forEach(function (button) {
        button.addEventListener('click', function () {
            var kind = button.getAttribute('data-background-source-action');
            useBackgroundSource(kind, kind === 'package' ? backgroundPackageAsset.value
                : (kind === 'design' ? backgroundDesignAsset.value : ''));
        });
    });

    root.querySelectorAll('[data-inspector-action]').forEach(function (button) {
        button.addEventListener('click', function () {
            var card = selectedCard();
            if (!card) return;
            var action = button.getAttribute('data-inspector-action');
            if (action === 'replace') {
                if (card.getAttribute('data-slot-type') === 'background') {
                    if (backgroundInspector) backgroundInspector.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    if (backgroundSourceKind) backgroundSourceKind.focus();
                    announce('Choose signed package artwork or an uploaded design image for this background slot.');
                    return;
                }
                var replace = root.querySelector('#theme-studio-replace');
                if (replace) replace.scrollIntoView({ behavior: 'smooth', block: 'start' });
                var upload = uploadForm && uploadForm.querySelector('input[type="file"]');
                if (upload) upload.focus();
                announce('Choose a transparent PNG or WebP. The current placement and effects will be retained.');
                return;
            }
            var before = snapshot();
            if (action === 'lock') {
                var lock = editorLockField(card);lock.value = lock.value === '1' ? '0' : '1';
            } else if (isLocked(card)) {
                announce('Unlock this layer before changing it.');return;
            } else if (action === 'delete') {
                card.querySelector('[data-source-kind]').value = 'none';
            } else if (action === 'visibility') {
                var visibility = canonicalField(card, 'visible');
                visibility.value = visibility.value === '1' ? '0' : '1';
            } else if (action === 'forward' || action === 'backward') {
                var layer = canonicalField(card, 'layer');
                layer.value = String(Math.max(-100, Math.min(100, Number(layer.value) + (action === 'forward' ? 1 : -1))));
            } else if (action === 'duplicate') {
                var copy = appendAssignment(card.getAttribute('data-slot-role'));
                if (!copy) return;
                copyLiveState(card, copy);
                editorLabelField(copy).value = '';
                editorLockField(copy).value = '0';
                refreshEditorPresentation(copy);
                refreshCard(copy);
                refreshLayers();
                selectCard(copy, true);
                record(before, 'Duplicated as a new private list assignment. Save the draft to retain it.');
                return;
            }
            refreshCard(card);
            refreshLayers();
            selectCard(card);
            record(before, action === 'delete'
                ? 'Assignment removed. Image bytes and independent backgrounds were not deleted.'
                : (action === 'lock' ? (isLocked(card) ? 'Layer editing locked.' : 'Layer editing unlocked.')
                    : 'Selected layer ' + action + ' updated for ' + studioBreakpoint + '.'));
        });
    });

    if (inspectorLabel) inspectorLabel.addEventListener('change', function () {
        var card = selectedCard();if (!card || isLocked(card)) return;
        var before = snapshot();editorLabelField(card).value = inspectorLabel.value;refreshEditorPresentation(card);
        refreshLayers();selectCard(card);record(before, 'Private layer display name updated.');
    });

    var draggedLayerCard = '';
    layerPanel.addEventListener('dragstart', function (event) {
        var item = event.target instanceof Element ? event.target.closest('[data-layer-card]') : null;
        if (!item || !item.draggable) { event.preventDefault();return; }
        draggedLayerCard = item.getAttribute('data-layer-card') || '';
        item.classList.add('is-layer-dragging');
        if (event.dataTransfer) { event.dataTransfer.effectAllowed = 'move';event.dataTransfer.setData('text/plain', draggedLayerCard); }
    });
    layerPanel.addEventListener('dragover', function (event) {
        var item = event.target instanceof Element ? event.target.closest('[data-layer-card]') : null;
        if (!item || !draggedLayerCard || item.getAttribute('data-layer-card') === draggedLayerCard) return;
        event.preventDefault();if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
        layerPanel.querySelectorAll('.is-layer-drop-target').forEach(function (candidate) { candidate.classList.remove('is-layer-drop-target'); });
        item.classList.add('is-layer-drop-target');
    });
    layerPanel.addEventListener('drop', function (event) {
        var item = event.target instanceof Element ? event.target.closest('[data-layer-card]') : null;
        var source = draggedLayerCard ? groups.querySelector('#' + CSS.escape(draggedLayerCard)) : null;
        var target = item ? groups.querySelector('#' + CSS.escape(item.getAttribute('data-layer-card') || '')) : null;
        if (!source || !target || source === target || isLocked(source)) return;
        event.preventDefault();var before = snapshot();var sourceLayer = canonicalField(source, 'layer');var targetLayer = canonicalField(target, 'layer');
        if (!sourceLayer || !targetLayer) return;
        if (isLocked(target)) { announce('Unlock the destination layer before reordering.');return; }
        var sourceOrder = sourceLayer.value;sourceLayer.value = targetLayer.value;targetLayer.value = sourceOrder;
        draggedLayerCard = '';refreshCard(source);refreshCard(target);refreshLayers();selectCard(source);
        record(before, 'Layers reordered for ' + studioBreakpoint + '; other device layer orders were preserved.');
    });
    layerPanel.addEventListener('dragend', function () {
        draggedLayerCard = '';
        layerPanel.querySelectorAll('.is-layer-dragging,.is-layer-drop-target').forEach(function (item) {
            item.classList.remove('is-layer-dragging', 'is-layer-drop-target');
        });
    });

    groups.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof Element)) return;
        var card = target.closest('[data-slot-assignment]');
        var use = target.closest('[data-use-source]');
        if (card && use) {
            if (isLocked(card)) { announce('Unlock this layer before changing it.');return; }
            var before = snapshot();
            var kind = use.getAttribute('data-use-source');
            var select = card.querySelector(kind === 'package' ? '[data-package-asset]' : '[data-design-asset]');
            if (!select || select.options.length < 2) {
                announce(kind === 'package' ? 'No signed package artwork is available for this slot.' : 'Upload an image before choosing this source.');
                return;
            }
            if (!select.value) select.selectedIndex = 1;
            card.querySelector('[data-source-kind]').value = kind;
            refreshCard(card);
            refreshLayers();
            record(before, 'Image source changed; transforms and effects were preserved.');
            return;
        }
        if (card && target.closest('[data-remove-assignment]')) {
            if (isLocked(card)) { announce('Unlock this layer before removing its assignment.');return; }
            var removal = snapshot();
            card.querySelector('[data-source-kind]').value = 'none';
            refreshCard(card);
            refreshLayers();
            record(removal, 'Assignment removed. Image bytes and background slots were not deleted.');
            return;
        }
        var add = target.closest('[data-add-slot]');
        if (add) {
            var role = add.getAttribute('data-add-slot');
            var addition = snapshot();
            var copy = appendAssignment(role);
            if (!copy) return;
            refreshLayers();
            record(addition, 'Another private assignment position was added.');
        }
    });

    groups.addEventListener('change', function (event) {
        window.clearTimeout(timer);
        var target = event.target;
        if (!(target instanceof Element)) return;
        var card = target.closest('[data-slot-assignment]');
        if (target.matches('[data-preview-breakpoint]')) {
            if (card) applyCreatorPreview(card);
            announce('Creator drag preview switched to ' + target.value + '.');
            return;
        }
        if (card && isLocked(card) && !target.matches('[data-editor-locked]')) {
            restore(lastSnapshot);announce('Unlock this layer before changing it.');return;
        }
        var before = lastSnapshot;
        if (card) refreshCard(card);
        refreshLayers();
        record(before);
    });

    groups.addEventListener('input', function (event) {
        window.clearTimeout(timer);
        var card = event.target instanceof Element ? event.target.closest('[data-slot-assignment]') : null;
        if (card && isLocked(card) && !event.target.matches('[data-editor-locked]')) {
            restore(lastSnapshot);announce('Unlock this layer before changing it.');return;
        }
        timer = window.setTimeout(function () {
            var before = lastSnapshot;
            refreshLayers();
            var card = document.activeElement && document.activeElement.closest
                ? document.activeElement.closest('[data-slot-assignment]') : null;
            if (card) applyCreatorPreview(card);
            record(before);
        }, 250);
    });

    groups.addEventListener('pointerdown', function (event) {
        var handle = event.target instanceof Element ? event.target.closest('[data-slot-move],[data-slot-resize]') : null;
        if (!handle || event.button !== 0) return;
        var card = handle.closest('[data-slot-assignment]');
        if (card.querySelector('[data-source-kind]').value === 'none' || isLocked(card)) return;
        var stage = card.querySelector('[data-slot-drag-stage]');
        var xField = transformField(card, 'x');
        var yField = transformField(card, 'y');
        var scaleField = transformField(card, 'scale');
        if (!stage || !xField || !yField || !scaleField) return;
        event.preventDefault();
        window.clearTimeout(timer);
        var before = snapshot();
        var bounds = stage.getBoundingClientRect();
        var startX = event.clientX;
        var startY = event.clientY;
        var originalX = Number(xField.value);
        var originalY = Number(yField.value);
        var originalScale = Number(scaleField.value);
        var resizing = handle.hasAttribute('data-slot-resize');
        var pointerId = event.pointerId;
        try { handle.setPointerCapture(pointerId); } catch (captureError) { /* document listeners still preserve the drag */ }
        function clamp(value, min, max) { return Math.max(min, Math.min(max, Math.round(value))); }
        function move(pointer) {
            if (pointer.pointerId !== pointerId) return;
            if (resizing) {
                scaleField.value = String(clamp(originalScale + ((pointer.clientX - startX) / bounds.width) * 200, 10, 300));
            } else {
                xField.value = String(clamp(originalX + ((pointer.clientX - startX) / bounds.width) * 200, -100, 200));
                yField.value = String(clamp(originalY + ((pointer.clientY - startY) / bounds.height) * 200, -100, 200));
            }
            applyCreatorPreview(card);
            refreshLayers();
        }
        function finish(pointer) {
            if (pointer.pointerId !== pointerId) return;
            move(pointer);
            document.removeEventListener('pointermove', move);
            document.removeEventListener('pointerup', finish);
            document.removeEventListener('pointercancel', finish);
            try {
                if (handle.hasPointerCapture(pointerId)) handle.releasePointerCapture(pointerId);
            } catch (captureError) { /* the pointer may already have been released */ }
            record(before, resizing ? 'Creator image scale changed by drag.' : 'Creator image position changed by drag.');
        }
        document.addEventListener('pointermove', move);
        document.addEventListener('pointerup', finish);
        document.addEventListener('pointercancel', finish);
    });

    undoButton.addEventListener('click', function () {
        if (!undo.length) return;
        redo.push(snapshot());
        restore(undo.pop());
        buttons();
        announce('Undid the last unsaved slot change.');
    });

    redoButton.addEventListener('click', function () {
        if (!redo.length) return;
        undo.push(snapshot());
        restore(redo.pop());
        buttons();
        announce('Redid the unsaved slot change.');
    });

    var initiallyHidden = root.classList.contains('hide-creator-cutouts');
    toggleButton.setAttribute('aria-pressed', initiallyHidden ? 'true' : 'false');
    toggleButton.textContent = initiallyHidden ? 'Show creator cutouts' : 'Preview without creator cutouts';
    toggleButton.addEventListener('click', function () {
        var hidden = root.classList.toggle('hide-creator-cutouts');
        toggleButton.setAttribute('aria-pressed', hidden ? 'true' : 'false');
        toggleButton.textContent = hidden ? 'Show creator cutouts' : 'Preview without creator cutouts';
        refreshDemoNotice();
        sendCanvasState();
        announce(hidden ? 'Creator cutouts are hidden in this private editor preview.' : 'Creator cutouts are visible in this private editor preview.');
    });

    previewButton.addEventListener('click', function () {
        var previewing = root.classList.toggle('is-preview-mode');
        previewButton.setAttribute('aria-pressed', previewing ? 'true' : 'false');
        previewButton.textContent = previewing ? 'Return to edit' : 'Preview page';
        window.requestAnimationFrame(fitCanvas);
        announce(previewing
            ? 'Private full-page preview is open. Page content remains read-only and unpublished.'
            : 'Returned to the private slot editor.');
    });

    var pagePicker = root.querySelector('[data-studio-page-picker]');
    if (pagePicker) pagePicker.addEventListener('change', function () { pagePicker.form.submit(); });

    if (canvasFrame) {
        canvasFrame.addEventListener('load', function () { fitCanvas(); sendCanvasState(); });
        window.addEventListener('resize', fitCanvas);
        window.addEventListener('message', function (event) {
            if (event.origin !== window.location.origin || event.source !== canvasFrame.contentWindow
                || !event.data || typeof event.data !== 'object') return;
            var message = event.data;
            if (!/^[a-z][a-z0-9_]{1,63}$/.test(String(message.role || ''))
                || !Number.isInteger(message.index) || message.index < 0 || message.index > 7) return;
            var card = groups.querySelector('[data-slot-role="' + CSS.escape(message.role) + '"][data-slot-index="' + message.index + '"]');
            if (!card) return;
            if (message.type === 'adult-core-theme-canvas-select') {
                selectCard(card, false);
                announce('Selected ' + card.querySelector('h4').textContent + ' from the page canvas.');
                return;
            }
            if (message.type !== 'adult-core-theme-canvas-geometry'
                || !['desktop', 'tablet', 'mobile'].includes(message.device)) return;
            if (isLocked(card)) { announce('Unlock this layer before changing it on the canvas.');sendCanvasState();return; }
            var before = snapshot();
            var preview = card.querySelector('[data-preview-breakpoint]');
            if (preview) preview.value = message.device;
            var changed = false;
            [['x', message.x, -100, 200], ['y', message.y, -100, 200], ['scale', message.scale, 10, 300]].forEach(function (entry) {
                if (entry[1] === null || entry[1] === undefined) return;
                var value = Number(entry[1]);
                if (!Number.isFinite(value)) return;
                value = Math.max(entry[2], Math.min(entry[3], Math.round(value)));
                var field = transformField(card, entry[0]);
                if (field && field.value !== String(value)) { field.value = String(value); changed = true; }
            });
            if (!changed) return;
            refreshCard(card);refreshLayers();selectCard(card, false);
            var snapped = Array.isArray(message.snapped) ? message.snapped.filter(function (value) {
                return ['x:0', 'x:25', 'x:33', 'x:50', 'x:67', 'x:75', 'x:100',
                    'y:0', 'y:25', 'y:33', 'y:50', 'y:67', 'y:75', 'y:100'].includes(value);
            }) : [];
            record(before, message.mode === 'resize'
                ? 'Creator image scale changed on the page canvas.'
                : 'Creator image position changed on the page canvas.' + (snapped.length ? ' Snapped to ' + snapped.join(' and ') + '.' : ''));
        });
    }

    if (uploadForm) uploadForm.addEventListener('change', refreshUpload);
    form.addEventListener('submit', function () { window.clearTimeout(timer); });
    root.classList.add('is-studio-enhanced');
    root.setAttribute('data-canvas-device', studioBreakpoint);
    refreshAll();
    var initialCoreEditor = root.getAttribute('data-initial-core-editor');
    if (['public-teasers', 'public-catalogs'].includes(initialCoreEditor)) {
        showCoreEditor(root.querySelector('[data-select-core-editor="' + initialCoreEditor + '"]'), false);
    }
    fitCanvas();
    sendCanvasState();
    buttons();
}());
