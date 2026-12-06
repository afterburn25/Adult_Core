(function () {
    'use strict';

    if (!document.body.classList.contains('theme-studio-canvas-page') || window.parent === window) return;

    var device = 'desktop';
    var current = new Map();
    var selected = '';
    var handles = [];
    var guides = [];
    var fallbacks = new WeakMap();
    var cutoutsVisible = true;

    function key(role, index) { return role + ':' + index; }
    function clamp(value, minimum, maximum) { return Math.max(minimum, Math.min(maximum, Math.round(value))); }
    function label(role) { return role.replace(/_/g, ' ').replace(/\b\w/g, function (letter) { return letter.toUpperCase(); }); }

    function layers(role, index) {
        return Array.from(document.querySelectorAll('[data-theme-role="' + CSS.escape(role) + '"][data-canvas-slot-index="' + index + '"]'));
    }

    function transform(layer, slot) {
        var responsive = slot.responsive && slot.responsive[device];
        if (!responsive) return;
        var fallback = fallbacks.get(layer);
        if (!slot.assigned) {
            if (fallback) {
                layer.className = fallback.className;
                if (fallback.style === null) layer.removeAttribute('style');
                else layer.setAttribute('style', fallback.style);
                layer.src = fallback.src;
                layer.hidden = fallback.hidden;
            }
            var previewOnly = slot.previewOnly === true && slot.kind === 'creator_cutout' && !!slot.source;
            if (previewOnly) {
                layer.src = slot.source;layer.hidden = !slot.cutouts;
                layer.classList.add('is-canvas-preview-only');
                layer.alt = label(slot.role) + ' preview-only demo';
                layer.setAttribute('aria-label', label(slot.role) + ' preview-only demo; assign an image before editing');
            } else if (slot.kind === 'creator_cutout') layer.hidden = true;
            layer.tabIndex = -1;layer.setAttribute('aria-disabled', 'true');layer.removeAttribute('role');
            return;
        }
        var cutoutVisible = slot.kind !== 'creator_cutout' || slot.cutouts;
        layer.hidden = !slot.source || !responsive.visible || !cutoutVisible;
        if (slot.source) layer.src = slot.source;
        layer.style.left = clamp(Number(responsive.x), -100, 200) + '%';
        layer.style.top = clamp(Number(responsive.y), -100, 200) + '%';
        layer.style.transform = 'translate(-50%, -50%) scale(' + (clamp(Number(responsive.scale), 10, 300) / 100) + ')';
        layer.style.zIndex = String(clamp(Number(responsive.layer), -100, 100));
        layer.style.objectPosition = responsive.alignment === 'start' ? 'left center'
            : (responsive.alignment === 'end' ? 'right center' : 'center center');
        var effects = slot.effects || {};
        layer.style.opacity = String(clamp(Number(effects.opacity), 0, 100) / 100);
        layer.style.filter = 'brightness(' + clamp(Number(effects.brightness), 0, 200) + '%) contrast('
            + clamp(Number(effects.contrast), 0, 200) + '%)';
        ['shadow', 'glow', 'outline', 'soft-fade'].forEach(function (effect) {
            Array.from(layer.classList).forEach(function (name) {
                if (name.indexOf('theme-effect-' + effect + '-') === 0) layer.classList.remove(name);
            });
            var field = effect === 'soft-fade' ? 'soft_fade' : effect;
            var allowed = effect === 'outline' ? ['none', 'light', 'dark', 'accent'] : ['none', 'soft', 'strong'];
            var value = allowed.includes(effects[field]) ? effects[field] : 'none';
            layer.classList.add('theme-effect-' + effect + '-' + value);
        });
        layer.classList.toggle('is-canvas-selected', slot.id === selected);
        layer.classList.remove('is-canvas-preview-only');
        layer.tabIndex = 0;layer.setAttribute('role', 'button');layer.removeAttribute('aria-disabled');
        layer.setAttribute('aria-label', 'Edit ' + label(slot.role) + ' image layer');
    }

    function clearHandles() {
        handles.forEach(function (handle) { handle.remove(); });
        handles = [];
    }

    function clearGuides() { guides.forEach(function (guide) { guide.remove(); });guides = []; }
    function showGuides(stage, snapped, next) {
        clearGuides();
        snapped.forEach(function (entry) {
            var guide = document.createElement('span');guide.className = 'theme-canvas-alignment-guide is-' + entry.axis;
            guide.setAttribute('aria-hidden', 'true');guide.style[entry.axis === 'x' ? 'left' : 'top'] = entry.value + '%';
            stage.appendChild(guide);guides.push(guide);
        });
        var badge = document.createElement('span');badge.className = 'theme-canvas-spacing-feedback';
        badge.setAttribute('aria-hidden', 'true');badge.textContent = 'X ' + next.x + '% · Y ' + next.y + '%';
        stage.appendChild(badge);guides.push(badge);
    }

    function placeHandles() {
        clearHandles();
        var slot = Array.from(current.values()).find(function (item) { return item.id === selected; });
        if (!slot || !slot.assigned || slot.locked || slot.kind !== 'creator_cutout') return;
        var layer = layers(slot.role, slot.index).find(function (item) { return !item.hidden; });
        if (!layer) return;
        var stage = layer.closest('.theme-v2-section-art,.theme-public-scene,.site-main');
        if (!stage) return;
        if (getComputedStyle(stage).position === 'static') stage.style.position = 'relative';
        var stageRect = stage.getBoundingClientRect();
        var layerRect = layer.getBoundingClientRect();
        [['move', 'Move selected creator image'], ['resize', 'Resize selected creator image']].forEach(function (definition) {
            var handle = document.createElement('button');
            handle.type = 'button';handle.className = 'theme-canvas-' + definition[0] + '-handle';
            handle.setAttribute('data-theme-canvas-handle', definition[0]);handle.setAttribute('aria-label', definition[1]);
            handle.textContent = definition[0] === 'move' ? '\u2194' : '\u2922';
            handle.style.left = Math.round((definition[0] === 'move' ? layerRect.left : layerRect.right) - stageRect.left) + 'px';
            handle.style.top = Math.round((definition[0] === 'move' ? layerRect.top : layerRect.bottom) - stageRect.top) + 'px';
            stage.appendChild(handle);handles.push(handle);
        });
    }

    function apply() {
        var visited = new Set();
        current.forEach(function (slot) {
            layers(slot.role, slot.index).forEach(function (layer) { visited.add(layer);transform(layer, slot); });
        });
        document.querySelectorAll('[data-theme-role][data-canvas-slot-index]').forEach(function (layer) {
            if (visited.has(layer)) return;
            var creator = layer.classList.contains('theme-public-creator_cutout');
            transform(layer, { assigned: false, previewOnly: creator, kind: creator ? 'creator_cutout' : 'background',
                source: creator ? layer.src : '', cutouts: cutoutsVisible });
        });
        window.requestAnimationFrame(placeHandles);
    }

    document.querySelectorAll('.theme-public-scene,.theme-v2-section-art').forEach(function (container) {
        container.removeAttribute('aria-hidden');
    });
    document.querySelectorAll('[data-theme-role]').forEach(function (layer) {
        var role = layer.getAttribute('data-theme-role');
        var index = Number(layer.getAttribute('data-canvas-slot-index'));
        fallbacks.set(layer, { src: layer.src, hidden: layer.hidden, className: layer.className,
            style: layer.getAttribute('style') });
        layer.removeAttribute('aria-hidden');layer.alt = label(role) + ' editable theme layer';
        layer.tabIndex = 0;layer.setAttribute('role', 'button');
        layer.setAttribute('aria-label', 'Edit ' + label(role) + ' image layer');
        function select(event) {
            if (event.type === 'keydown' && !['Enter', ' '].includes(event.key)) return;
            var slot = current.get(key(role, index));
            if (!slot || !slot.assigned) return;
            if (event.type === 'keydown') event.preventDefault();
            window.parent.postMessage({ type: 'adult-core-theme-canvas-select', role: role, index: index }, window.location.origin);
        }
        layer.addEventListener('click', select);layer.addEventListener('keydown', select);
    });

    document.addEventListener('click', function (event) {
        var link = event.target instanceof Element ? event.target.closest('a,form button') : null;
        if (link && !link.hasAttribute('data-theme-canvas-handle')) event.preventDefault();
    });

    window.addEventListener('message', function (event) {
        if (event.origin !== window.location.origin || event.source !== window.parent
            || !event.data || event.data.type !== 'adult-core-theme-studio-state'
            || !['desktop', 'tablet', 'mobile'].includes(event.data.device)
            || !Array.isArray(event.data.slots)) return;
        device = event.data.device;selected = typeof event.data.selected === 'string' ? event.data.selected : '';
        cutoutsVisible = event.data.cutouts === true;
        current.clear();
        event.data.slots.forEach(function (slot) {
            if (!slot || typeof slot !== 'object' || !/^[a-z][a-z0-9_]{1,63}$/.test(String(slot.role || ''))
                || !Number.isInteger(slot.index) || slot.index < 0 || slot.index > 7
                || !['background', 'creator_cutout'].includes(slot.kind)
                || typeof slot.assigned !== 'boolean' || typeof slot.previewOnly !== 'boolean'
                || typeof slot.locked !== 'boolean') return;
            slot.cutouts = event.data.cutouts === true;
            current.set(key(slot.role, slot.index), slot);
        });
        apply();
    });

    document.addEventListener('pointerdown', function (event) {
        var handle = event.target instanceof Element ? event.target.closest('[data-theme-canvas-handle]') : null;
        if (!handle || event.button !== 0) return;
        var slot = Array.from(current.values()).find(function (item) { return item.id === selected; });
        if (!slot || !slot.assigned || slot.locked || slot.kind !== 'creator_cutout' || !slot.responsive || !slot.responsive[device]) return;
        var layer = layers(slot.role, slot.index).find(function (item) { return !item.hidden; });
        var stage = layer && layer.closest('.theme-v2-section-art,.theme-public-scene,.site-main');
        if (!layer || !stage) return;
        event.preventDefault();
        var bounds = stage.getBoundingClientRect();var startX = event.clientX;var startY = event.clientY;
        var base = Object.assign({}, slot.responsive[device]);var mode = handle.getAttribute('data-theme-canvas-handle');
        var pointerId = event.pointerId;
        try { handle.setPointerCapture(pointerId); } catch (error) { /* document listeners keep the drag active */ }
        function move(pointer) {
            if (pointer.pointerId !== pointerId) return;
            var next = Object.assign({}, base);
            if (mode === 'resize') next.scale = clamp(Number(base.scale) + ((pointer.clientX - startX) / bounds.width) * 200, 10, 300);
            else {
                next.x = clamp(Number(base.x) + ((pointer.clientX - startX) / bounds.width) * 100, -100, 200);
                next.y = clamp(Number(base.y) + ((pointer.clientY - startY) / bounds.height) * 100, -100, 200);
                var snapped = [];
                if (!pointer.altKey) [0, 25, 33, 50, 67, 75, 100].forEach(function (anchor) {
                    if (Math.abs(next.x - anchor) <= 3 && !snapped.some(function (entry) { return entry.axis === 'x'; })) {
                        next.x = anchor;snapped.push({ axis: 'x', value: anchor });
                    }
                    if (Math.abs(next.y - anchor) <= 3 && !snapped.some(function (entry) { return entry.axis === 'y'; })) {
                        next.y = anchor;snapped.push({ axis: 'y', value: anchor });
                    }
                });
                next.snapped = snapped;showGuides(stage, snapped, next);
            }
            slot.responsive[device] = next;apply();
        }
        function finish(pointer) {
            if (pointer.pointerId !== pointerId) return;
            move(pointer);document.removeEventListener('pointermove', move);document.removeEventListener('pointerup', finish);
            document.removeEventListener('pointercancel', finish);
            var next = slot.responsive[device];
            clearGuides();
            window.parent.postMessage({ type: 'adult-core-theme-canvas-geometry', role: slot.role, index: slot.index,
                device: device, mode: mode, x: next.x, y: next.y, scale: next.scale,
                snapped: Array.isArray(next.snapped) ? next.snapped.map(function (entry) { return entry.axis + ':' + entry.value; }) : [] }, window.location.origin);
        }
        document.addEventListener('pointermove', move);document.addEventListener('pointerup', finish);
        document.addEventListener('pointercancel', finish);
    });

    window.addEventListener('resize', placeHandles);
    window.parent.postMessage({ type: 'adult-core-theme-canvas-ready' }, window.location.origin);
}());
