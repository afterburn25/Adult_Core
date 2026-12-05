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
        if (kind === 'none') return card.getAttribute('data-demo-preview') || '';
        if (!source) return '';
        var option = source.options[source.selectedIndex];
        return option ? option.getAttribute('data-preview-src') || '' : '';
    }

    function previewBreakpoint(card) {
        var select = card.querySelector('[data-preview-breakpoint]');
        return select ? select.value : 'desktop';
    }

    function transformField(card, field) {
        var suffix = '[' + previewBreakpoint(card) + '_' + field + ']';
        return card.querySelector('[name$="' + suffix + '"]');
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
        if (card.getAttribute('data-slot-type') !== 'creator_cutout') return;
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
            image.alt = 'Private slot preview';
            if (card.getAttribute('data-slot-type') === 'creator_cutout') image.setAttribute('data-slot-preview-image', '');
            preview.appendChild(image);
            addDragControls(card, preview);
        }
        card.classList.toggle('is-unassigned', card.querySelector('[data-source-kind]').value === 'none');
        applyCreatorPreview(card);
    }

    function refreshLayers() {
        layerPanel.replaceChildren();
        groups.querySelectorAll('[data-slot-assignment]').forEach(function (card) {
            var kind = card.querySelector('[data-source-kind]').value;
            if (kind === 'none') return;
            var item = document.createElement('li');
            var label = card.querySelector('h4').textContent;
            var layers = [];
            ['desktop', 'tablet', 'mobile'].forEach(function (breakpoint) {
                var field = card.querySelector('[name$="[' + breakpoint + '_layer]"]');
                layers.push(breakpoint.charAt(0).toUpperCase() + ': ' + (field ? field.value : '?'));
            });
            var strong = document.createElement('strong');
            strong.textContent = label;
            var detail = document.createElement('span');
            detail.textContent = ' ' + kind + ' · ' + layers.join(' · ');
            item.append(strong, detail);
            layerPanel.appendChild(item);
        });
        if (!layerPanel.childElementCount) {
            var empty = document.createElement('li');
            empty.textContent = 'No slot overrides assigned.';
            layerPanel.appendChild(empty);
        }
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

    function refreshAll() {
        groups.querySelectorAll('[data-slot-assignment]').forEach(refreshCard);
        refreshLayers();
        refreshUpload();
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
        var heading = card.querySelector('h4');
        if (heading && / #\d+$/.test(heading.textContent)) heading.textContent = heading.textContent.replace(/ #\d+$/, ' #' + (index + 1));
    }

    groups.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof Element)) return;
        var card = target.closest('[data-slot-assignment]');
        var use = target.closest('[data-use-source]');
        if (card && use) {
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
            var cards = groups.querySelectorAll('[data-slot-role="' + CSS.escape(role) + '"]');
            if (cards.length >= 8) { announce('This list slot already has eight assignment positions.'); return; }
            var addition = snapshot();
            var template = cards[cards.length - 1];
            var copy = template.cloneNode(true);
            copy.classList.add('is-new');
            copy.querySelector('[data-source-kind]').value = 'none';
            renumberCard(copy, role, cards.length);
            add.before(copy);
            refreshCard(copy);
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
        var before = lastSnapshot;
        if (card) refreshCard(card);
        refreshLayers();
        record(before);
    });

    groups.addEventListener('input', function () {
        window.clearTimeout(timer);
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
        announce(hidden ? 'Creator cutouts are hidden in this private editor preview.' : 'Creator cutouts are visible in this private editor preview.');
    });

    if (uploadForm) uploadForm.addEventListener('change', refreshUpload);
    form.addEventListener('submit', function () { window.clearTimeout(timer); });
    refreshAll();
    buttons();
}());
