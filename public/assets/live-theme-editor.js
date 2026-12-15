(() => {
  'use strict';

  const editor = document.querySelector('[data-live-page-editor]');
  const form = document.getElementById('live-editor-theme-save');
  const stateField = form?.querySelector('[data-live-theme-state]');
  const customizationField = form?.querySelector('[data-live-theme-customization]');
  const inspector = editor?.querySelector('[data-live-theme-inspector]');
  const layerTree = editor?.querySelector('[data-live-theme-layer-tree]');
  const saveButton = editor?.querySelector('[data-live-theme-save]');
  const undoButton = editor?.querySelector('[data-live-theme-undo]');
  const redoButton = editor?.querySelector('[data-live-theme-redo]');
  const cutoutToggle = editor?.querySelector('[data-live-theme-cutouts]');
  const status = editor?.querySelector('[data-live-status]');
  if (!editor || !form || !stateField || !customizationField || !inspector || !layerTree) return;

  let state;
  try { state = JSON.parse(stateField.value); } catch (_) { return; }
  if (!state || !Array.isArray(state.assignments) || !Array.isArray(state.defaults) || !Array.isArray(state.package_assets)
    || !Array.isArray(state.design_assets) || !state.customization?.slots) return;
  const safeAssetId = value => Number.isSafeInteger(value) && value > 0;
  const validAsset = asset => asset && safeAssetId(asset.id)
    && ['image/png', 'image/webp', 'image/jpeg'].includes(asset.mime)
    && typeof asset.public_ok === 'boolean';
  state.design_assets = state.design_assets.filter(validAsset).slice(0, 50);
  let firstAssets = [...state.design_assets];
  let firstNext = safeAssetId(state.design_assets_next_before) ? state.design_assets_next_before : null;
  let themeMediaBefore = null, themeMediaNext = firstNext;
  const themeMediaPrevious = [];
  let themeMediaGeneration = 0;
  let customization = JSON.parse(JSON.stringify(state.customization));
  let savedSnapshot = JSON.stringify(customization);
  let selected = null, device = 'desktop', dirty = false, withoutCutouts = false;
  const undo = [], redo = [];
  let fallbackOrder = 0;
  const nextHistoryOrder = () => {
    const detail = { order: 0 };
    window.dispatchEvent(new CustomEvent('adultcore-live-history-order', { detail }));
    return detail.order || ++fallbackOrder;
  };
  const nodes = [...document.querySelectorAll('[data-theme-role][data-canvas-slot-index]')];
  if (!nodes.length) return;

  const clone = value => JSON.parse(JSON.stringify(value));
  const snapshot = () => JSON.stringify(customization);
  const announce = message => { if (status) status.textContent = message; };
  const label = role => role.replaceAll('_', ' ').replace(/\b\w/g, value => value.toUpperCase());
  const clamp = (value, minimum, maximum) => Math.max(minimum, Math.min(maximum, Math.round(value)));
  const keyFor = ref => `${ref.role}:${ref.index}`;
  const refFor = node => ({
    role: node.dataset.themeRole || '', index: Number(node.dataset.canvasSlotIndex),
    type: node.classList.contains('theme-public-creator_cutout') ? 'creator_cutout' : 'background', node,
  });
  const references = nodes.map(refFor).filter(ref => ref.role && Number.isInteger(ref.index) && ref.index >= 0);
  const baseFor = ref => state.assignments.find(item => item.role === ref.role && item.slot_index === ref.index) || null;
  const signedDefaultFor = ref => state.defaults.find(item => item.role === ref.role && item.slot_index === ref.index) || null;
  const rawFor = ref => customization.slots?.[ref.role]?.[ref.index] || null;
  const packageForKey = key => state.package_assets.find(item => item.key === key) || null;
  const packageForPath = path => state.package_assets.find(item => item.path === path) || null;

  function sourceFromBase(base) {
    if (base?.source?.kind === 'design') return { kind: 'design', asset_id: base.source.asset_id };
    if (base?.source?.kind === 'package') {
      const item = packageForKey(base.source.logical_key);
      if (item) return { kind: 'package', asset: item.path };
    }
    return null;
  }
  function isDemo(ref) {
    const base = signedDefaultFor(ref);
    return base?.source?.kind === 'package' && String(base.source.logical_key || '').startsWith('demo-')
      && (!rawFor(ref) || rawFor(ref).source?.kind === 'none');
  }
  function ensureAssignment(ref, allowDemo = false) {
    const current = rawFor(ref);
    if (current?.source?.kind && current.source.kind !== 'none') return current;
    if (isDemo(ref) && !allowDemo) return null;
    const base = signedDefaultFor(ref) || baseFor(ref), source = sourceFromBase(base);
    if (!base || !source) return null;
    if (!customization.slots[ref.role]) customization.slots[ref.role] = [];
    while (customization.slots[ref.role].length <= ref.index) customization.slots[ref.role].push({ source: { kind: 'none' } });
    customization.slots[ref.role][ref.index] = {
      source, responsive: clone(base.responsive), effects: clone(base.effects),
    };
    return customization.slots[ref.role][ref.index];
  }
  function effective(ref) {
    const current = rawFor(ref);
    return current?.source?.kind && current.source.kind !== 'none' ? current : signedDefaultFor(ref);
  }
  function sourceUrl(ref, assignment) {
    const source = assignment?.source;
    if (source?.kind === 'design' && Number.isInteger(source.asset_id)) return `/admin/design/asset/${source.asset_id}`;
    if (source?.kind === 'package') {
      const item = source.logical_key ? packageForKey(source.logical_key) : packageForPath(source.asset);
      if (item) return `/admin/design/theme-slots/package-asset/${encodeURIComponent(item.key)}?theme=${encodeURIComponent(state.theme_id)}`;
    }
    return ref.node.getAttribute('src') || '';
  }
  function updateHistory() {
    if (undoButton) undoButton.disabled = undo.length === 0;
    if (redoButton) redoButton.disabled = redo.length === 0;
    window.dispatchEvent(new CustomEvent('adultcore-live-theme-history-updated', {
      detail: { undo: undo.at(-1)?.order ?? 0, redo: redo.at(-1)?.order ?? 0 }
    }));
  }
  function sync(message) {
    customizationField.value = snapshot(); dirty = customizationField.value !== savedSnapshot;
    if (saveButton) saveButton.disabled = !dirty;
    announce(dirty ? (message || 'Theme imagery change is private and unsaved.') : 'Theme imagery draft matches its saved revision.');
  }
  function remember(before) {
    undo.push({ snapshot: before, order: nextHistoryOrder() });
    if (undo.length > 60) undo.shift();
    redo.length = 0;
    window.dispatchEvent(new CustomEvent('adultcore-live-clear-layout-redo'));
    updateHistory();
  }
  function change(callback, message) {
    activeDrag?.(true);
    const before = snapshot(); const result = callback();
    if (result === false || snapshot() === before) return false;
    remember(before); sync(message); applyAll(); renderLayers(); renderInspector(); return true;
  }

  function applyEffects(node, effects) {
    node.style.opacity = String((effects?.opacity ?? 100) / 100);
    node.style.filter = `brightness(${effects?.brightness ?? 100}%) contrast(${effects?.contrast ?? 100}%)`;
    [...node.classList].filter(name => /^theme-effect-(shadow|glow|outline|soft-fade)-/.test(name))
      .forEach(name => node.classList.remove(name));
    for (const key of ['shadow', 'glow', 'outline', 'soft_fade']) {
      node.classList.add(`theme-effect-${key.replace('_', '-')}-${effects?.[key] || 'none'}`);
    }
  }
  function applyOne(ref) {
    const assignment = effective(ref); if (!assignment) { ref.node.hidden = true; return; }
    const transform = assignment.responsive?.[device] || assignment.responsive?.desktop;
    if (!transform) return;
    const url = sourceUrl(ref, assignment); if (url) ref.node.src = url;
    ref.node.style.left = `${transform.x}%`; ref.node.style.top = `${transform.y}%`;
    ref.node.style.transform = `translate(-50%,-50%) scale(${transform.scale / 100})`;
    ref.node.style.zIndex = String(transform.layer);
    ref.node.style.objectPosition = `${transform.alignment === 'start' ? 'left' : (transform.alignment === 'end' ? 'right' : 'center')} center`;
    ref.node.hidden = !transform.visible || (withoutCutouts && ref.type === 'creator_cutout');
    applyEffects(ref.node, assignment.effects);
    ref.node.classList.toggle('live-theme-selected', selected && keyFor(selected) === keyFor(ref));
  }
  function applyAll() { references.forEach(applyOne); positionHandles(); }

  function action(text, callback, disabled = false) {
    const button = document.createElement('button'); button.type = 'button'; button.textContent = text;
    button.disabled = disabled; button.addEventListener('click', callback); return button;
  }
  function control(labelText, type, value, callback, options = null) {
    const wrapper = document.createElement('label'); wrapper.textContent = labelText;
    const input = document.createElement(type === 'select' ? 'select' : 'input');
    if (type === 'select') options.forEach(([value, text]) => { const option = new Option(text, value); input.add(option); });
    else input.type = type;
    input.value = String(value ?? ''); input.addEventListener('change', () => callback(input.type === 'checkbox' ? input.checked : input.value));
    wrapper.append(input); return wrapper;
  }
  function numberControl(labelText, value, minimum, maximum, callback) {
    const wrapper = control(labelText, 'number', value, input => callback(clamp(Number(input), minimum, maximum)));
    const input = wrapper.querySelector('input'); input.min = String(minimum); input.max = String(maximum); input.step = '1'; return wrapper;
  }

  function selectTheme(ref, focus = false) {
    activeDrag?.(true);
    selected = ref; window.dispatchEvent(new CustomEvent('adultcore-live-theme-select'));
    editor.querySelector('[data-live-empty]').hidden = true;
    editor.querySelector('[data-live-fields]').hidden = true;
    editor.querySelector('[data-live-structure-fields]').hidden = true;
    inspector.hidden = false;
    editor.querySelector('[data-live-selection-label]').textContent = `${label(ref.role)} · ${ref.index + 1}`;
    applyAll(); renderLayers(); renderInspector();
    if (focus) ref.node.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function changeLayerOrder(ref, delta, tree, focusKind = 'select') {
    const layer = effective(ref)?.responsive?.[device]?.layer;
    if (![-1, 1].includes(delta) || !Number.isInteger(layer) || isDemo(ref)
      || rawFor(ref)?.editor?.locked || layer + delta < -100 || layer + delta > 100) return false;
    if (!change(() => {
      const item = ensureAssignment(ref);
      if (!item) return false;
      item.responsive[device].layer = layer + delta;
    }, 'Theme layer order changed for ' + device + ' in the private draft.')) return false;
    const replacement = [...tree.querySelectorAll('[data-live-theme-layer-key]')].find(node =>
      node.dataset.liveThemeLayerKey === keyFor(ref) && node.dataset.liveThemeLayerAction === focusKind && !node.disabled);
    const fallback = [...tree.querySelectorAll('[data-live-theme-layer-key]')].find(node =>
      node.dataset.liveThemeLayerKey === keyFor(ref) && node.dataset.liveThemeLayerAction === 'select');
    (replacement || fallback)?.focus({preventScroll:true});
    return true;
  }

  function renderLayers() {
    const trees = [layerTree, editor.querySelector('[data-live-theme-unified-layer-tree]')].filter(Boolean);
    const sorted = [...references].sort((a, b) => {
      const left = effective(a)?.responsive?.[device]?.layer ?? 0, right = effective(b)?.responsive?.[device]?.layer ?? 0;
      return right - left;
    });
    for (const tree of trees) {
      tree.replaceChildren(); const list = document.createElement('ol');
      sorted.forEach(ref => {
        const item = document.createElement('li'), button = action('', () => selectTheme(ref, true));
        const thumb = document.createElement('img'); thumb.src = ref.node.currentSrc || ref.node.src; thumb.alt = '';
        const copy = document.createElement('span'); copy.textContent = label(ref.role);
        const detail = document.createElement('small'); const current = effective(ref)?.responsive?.[device];
        detail.textContent = `${ref.type === 'creator_cutout' ? 'Creator cutout' : 'Background'} · layer ${current?.layer ?? 0}${current?.visible === false ? ' · hidden' : ''}${rawFor(ref)?.editor?.locked === true ? ' · locked' : ''}`;
        const active = !!selected && keyFor(selected) === keyFor(ref);
        button.append(thumb, copy, detail); button.classList.toggle('is-selected', active);
        button.setAttribute('aria-pressed', String(active));
        button.dataset.liveThemeLayerKey = keyFor(ref);
        button.dataset.liveThemeLayerAction = 'select';
        button.addEventListener('keydown', event => {
          if (!active || !event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
            || !['ArrowUp','ArrowDown'].includes(event.key)) return;
          event.preventDefault(); event.stopPropagation();
          changeLayerOrder(ref, event.key === 'ArrowUp' ? 1 : -1, tree);
        });
        item.append(button);
        if (active) {
          const actions = document.createElement('div'); actions.className = 'live-editor-layer-actions';
          const unavailable = isDemo(ref) || rawFor(ref)?.editor?.locked === true || !Number.isInteger(current?.layer);
          for (const [delta, kind, text] of [[1,'forward','Bring forward'],[-1,'backward','Send backward']]) {
            const order = action(text, () => changeLayerOrder(ref, delta, tree, kind),
              unavailable || current.layer + delta < -100 || current.layer + delta > 100);
            order.dataset.liveThemeLayerKey = keyFor(ref); order.dataset.liveThemeLayerAction = kind;
            order.setAttribute('aria-label', text + ' ' + label(ref.role) + ' on ' + device);
            actions.append(order);
          }
          item.append(actions);
        }
        list.append(item);
      });
      tree.append(list);
    }
  }

  function renderInspector() {
    themeMediaGeneration++;
    inspector.replaceChildren(); if (!selected) { inspector.hidden = true; return; }
    const ref = selected, base = signedDefaultFor(ref) || baseFor(ref), current = effective(ref) || base, raw = rawFor(ref);
    if (!base || !current) return;
    const heading = document.createElement('div'); heading.className = 'live-theme-inspector-heading';
    const title = document.createElement('h3'); title.textContent = label(ref.role);
    const description = document.createElement('p'); description.textContent = ref.type === 'creator_cutout'
      ? 'Creator image layer. Replacing it preserves the independent environment and current transforms.'
      : 'Environment artwork layer. Creator cutouts and decorative overlays remain independent.';
    heading.append(title, description); inspector.append(heading);
    const previewOnly = isDemo(ref), locked = raw?.editor?.locked === true;
    if (previewOnly) {
      const notice = document.createElement('p'); notice.className = 'live-theme-notice';
      notice.textContent = 'Preview-only demo. Choose an uploaded replacement before moving or styling this layer.'; inspector.append(notice);
    }
    if (locked) {
      const notice = document.createElement('p'); notice.className = 'live-theme-notice'; notice.textContent = 'This layer is locked against accidental edits.';
      inspector.append(notice, action('Unlock layer', () => change(() => { raw.editor.locked = false; }, 'Theme layer unlocked in the private draft.')));
    }
    const sourceGroup = document.createElement('fieldset'); const sourceLegend = document.createElement('legend'); sourceLegend.textContent = 'Image source'; sourceGroup.append(sourceLegend);
    const packageOptions = state.package_assets.filter(item => item.type === ref.type
      && (item.key === ref.role || item.key === `demo-${ref.role}` || item.key.startsWith(`${ref.role}-`) || item.key.startsWith(`demo-${ref.role}-`)));
    if (packageOptions.length) {
      const currentPackage = current.source?.kind === 'package'
        ? (current.source.logical_key ? packageForKey(current.source.logical_key)?.path : current.source.asset) : '';
      const select = control('Signed theme artwork', 'select', currentPackage || '', value => {
        if (rawFor(ref)?.editor?.locked || !value) return;
        const item = packageOptions.find(candidate => candidate.path === value); if (!item) return;
        change(() => { const assignment = ensureAssignment(ref, true); if (!assignment) return false; assignment.source = { kind: 'package', asset: item.path }; }, 'Signed theme artwork selected in the private draft.');
      }, [['', 'Choose signed artwork'], ...packageOptions.map(item => [item.path, `${item.demo ? 'Preview demo · ' : ''}${item.key}`])]);
      select.querySelector('select').disabled = locked;
      sourceGroup.append(select);
    }
    const eligibleAssets = () => state.design_assets.filter(asset => validAsset(asset)
      && (ref.type === 'background' || ['image/png', 'image/webp'].includes(asset.mime)));
    const assetLabel = asset => `Image #${asset.id} · ${asset.mime.replace('image/', '')}${asset.public_ok ? ' · public-safe' : ' · private'}`;
    const currentAsset = current.source?.kind === 'design' ? String(current.source.asset_id) : '';
    const searchLabel = document.createElement('label'); searchLabel.textContent = 'Search uploaded theme images';
    const search = document.createElement('input'); search.type = 'search'; search.maxLength = 100;
    search.placeholder = 'Image ID, format, or status'; search.dataset.liveThemeAssetSearch = ''; searchLabel.append(search);
    const result = document.createElement('p'); result.dataset.liveThemeAssetResults = ''; result.setAttribute('role', 'status');
    const designSelect = control(ref.type === 'creator_cutout' ? 'Uploaded transparent image' : 'Uploaded Design Image', 'select', currentAsset, value => {
      if (rawFor(ref)?.editor?.locked) return;
      const asset = eligibleAssets().find(item => item.id === Number(value)); if (!asset) return;
      change(() => { const assignment = ensureAssignment(ref, true); if (!assignment) return false; assignment.source = { kind: 'design', asset_id: asset.id }; }, 'Uploaded image selected in the private theme draft.');
    }, []);
    const picker = designSelect.querySelector('select'); picker.disabled = locked;
    const refreshAssets = () => {
      const terms = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
      const available = eligibleAssets();
      const matches = available.filter(asset => terms.every(term => assetLabel(asset).toLowerCase().includes(term)));
      const retained = available.find(asset => String(asset.id) === currentAsset && !matches.includes(asset));
      const outsidePage = currentAsset && safeAssetId(Number(currentAsset)) && !available.some(asset => String(asset.id) === currentAsset);
      picker.replaceChildren(new Option('Choose an uploaded image', ''));
      if (retained) picker.add(new Option(assetLabel(retained) + ' · current source (outside filter)', String(retained.id)));
      if (outsidePage) {
        const option = new Option('Image #' + currentAsset + ' · current source (outside page)', currentAsset);
        option.disabled = true; picker.add(option);
      }
      for (const asset of matches) picker.add(new Option(assetLabel(asset), String(asset.id)));
      picker.value = retained || outsidePage || matches.some(asset => String(asset.id) === currentAsset) ? currentAsset : '';
      result.textContent = matches.length + ' of ' + available.length + ' eligible images on this page'
        + (retained || outsidePage ? ' · current source retained.' : '.');
    };
    search.addEventListener('input', refreshAssets); refreshAssets();
    sourceGroup.append(searchLabel, result);
    if (typeof fetch === 'function') {
      const pageStatus = document.createElement('p'); pageStatus.dataset.liveThemeMediaStatus = ''; pageStatus.setAttribute('role', 'status');
      let loading = false;
      const generation = themeMediaGeneration;
      const active = () => generation === themeMediaGeneration && selected === ref && picker.isConnected;
      const updateControls = message => {
        newer.disabled = loading || locked || themeMediaPrevious.length === 0;
        older.disabled = loading || locked || !safeAssetId(themeMediaNext);
        pageStatus.textContent = message || ('Page ' + (themeMediaPrevious.length + 1) + ' · Search applies to this page.');
      };
      const loadPage = async direction => {
        if (!active() || loading || rawFor(ref)?.editor?.locked) return;
        const goingOlder = direction === 'older';
        if (goingOlder ? !safeAssetId(themeMediaNext) : themeMediaPrevious.length === 0) return;
        const target = goingOlder ? themeMediaNext : themeMediaPrevious.at(-1);
        loading = true; updateControls('Loading theme image page…');
        let message = '';
        try {
          const response = await fetch('/admin/design/assets' + (target === null ? '' : '?before=' + target), {
            credentials: 'same-origin', redirect: 'error', headers: { Accept: 'application/json' }
          });
          if (!response.ok || !response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Image page rejected');
          const page = await response.json();
          if (!Array.isArray(page.assets) || page.assets.length > 50
            || page.assets.some(asset => !validAsset(asset) || !Number.isSafeInteger(asset.byte_size)
              || asset.byte_size < 32 || asset.byte_size > 5242880)) throw new Error('Invalid image metadata');
          const ids = page.assets.map(asset => asset.id);
          if (ids.some((id, index) => (target !== null && id >= target) || (index > 0 && id >= ids[index - 1]))
            || (page.next_before !== null && (!safeAssetId(page.next_before) || ids.length !== 50 || page.next_before !== ids.at(-1)))) throw new Error('Invalid image cursor');
          if (!active()) return;
          if (goingOlder && !ids.length) {
            themeMediaNext = null; message = 'No older images remain.'; return;
          }
          if (goingOlder) themeMediaPrevious.push(themeMediaBefore);
          else themeMediaPrevious.pop();
          themeMediaBefore = target; themeMediaNext = page.next_before;
          state.design_assets = page.assets;
          if (target === null) { firstAssets = [...page.assets]; firstNext = page.next_before; }
          refreshAssets();
        } catch (_) {
          message = 'Could not load theme images. Current artwork and drafts are unchanged.';
        } finally {
          loading = false;
          if (active()) updateControls(message);
        }
      };
      const newer = action('Newer theme images', () => loadPage('newer'));
      const older = action('Older theme images', () => loadPage('older'));
      newer.dataset.liveThemeMediaNewer = ''; older.dataset.liveThemeMediaOlder = '';
      sourceGroup.append(newer, older, pageStatus); updateControls();
    }
    if (ref.type === 'creator_cutout') {
      const note = document.createElement('p'); note.className = 'live-theme-notice';
      note.textContent = 'PNG and WebP candidates only. Transparency and exact image bytes are rechecked when saving the private draft.';
      sourceGroup.append(note);
    }
    sourceGroup.append(designSelect, action('Restore signed theme default', () => change(() => {
      if (!customization.slots[ref.role]) return false;
      customization.slots[ref.role][ref.index] = { source: { kind: 'none' } }; return true;
    }, 'Theme default restored; other artwork layers were preserved.'), locked));
    const uploadLink = document.createElement('a'); uploadLink.href = '/admin/design#design-image-upload'; uploadLink.textContent = 'Upload another Design Image'; sourceGroup.append(uploadLink); inspector.append(sourceGroup);

    const assignment = raw?.source?.kind && raw.source.kind !== 'none' ? raw : null;
    const disabled = locked || previewOnly;
    const transform = assignment?.responsive?.[device] || current.responsive[device];
    const placement = document.createElement('fieldset'); const placementLegend = document.createElement('legend'); placementLegend.textContent = `${device[0].toUpperCase() + device.slice(1)} placement`; placement.append(placementLegend);
    const setTransform = (key, value) => change(() => { const item = ensureAssignment(ref); if (!item) return false; item.responsive[device][key] = value; }, `${label(ref.role)} ${device} placement is private and unsaved.`);
    const controls = [
      numberControl('Horizontal position (%)', transform.x, -100, 200, value => setTransform('x', value)),
      numberControl('Vertical position (%)', transform.y, -100, 200, value => setTransform('y', value)),
      numberControl('Scale (%)', transform.scale, 10, 300, value => setTransform('scale', value)),
      numberControl('Layer order', transform.layer, -100, 100, value => setTransform('layer', value)),
      control('Alignment', 'select', transform.alignment, value => setTransform('alignment', value), [['start', 'Start'], ['center', 'Center'], ['end', 'End']]),
      control('Visible on this device', 'checkbox', transform.visible, value => setTransform('visible', value)),
    ];
    controls.at(-1).querySelector('input').checked = transform.visible;
    controls.forEach(item => { item.querySelector('input,select').disabled = disabled; placement.append(item); });
    placement.append(action(transform.visible ? 'Hide on this device' : 'Show on this device', () => setTransform('visible', !transform.visible), disabled)); inspector.append(placement);

    const effects = assignment?.effects || current.effects;
    const appearance = document.createElement('fieldset'); const effectsLegend = document.createElement('legend'); effectsLegend.textContent = 'Appearance'; appearance.append(effectsLegend);
    const setEffect = (key, value) => change(() => { const item = ensureAssignment(ref); if (!item) return false; item.effects[key] = value; }, `${label(ref.role)} appearance is private and unsaved.`);
    const effectControls = [
      numberControl('Opacity (%)', effects.opacity, 0, 100, value => setEffect('opacity', value)),
      numberControl('Brightness (%)', effects.brightness, 0, 200, value => setEffect('brightness', value)),
      numberControl('Contrast (%)', effects.contrast, 0, 200, value => setEffect('contrast', value)),
      control('Shadow', 'select', effects.shadow, value => setEffect('shadow', value), [['none', 'None'], ['soft', 'Soft'], ['strong', 'Strong']]),
      control('Glow', 'select', effects.glow, value => setEffect('glow', value), [['none', 'None'], ['soft', 'Soft'], ['strong', 'Strong']]),
      control('Outline', 'select', effects.outline, value => setEffect('outline', value), [['none', 'None'], ['light', 'Light'], ['dark', 'Dark'], ['accent', 'Accent']]),
      control('Soft edge', 'select', effects.soft_fade, value => setEffect('soft_fade', value), [['none', 'None'], ['soft', 'Soft'], ['strong', 'Strong']]),
    ];
    effectControls.forEach(item => { item.querySelector('input,select').disabled = disabled; appearance.append(item); }); inspector.append(appearance);
    const footer = document.createElement('div'); footer.className = 'live-theme-inspector-actions';
    footer.append(action('Bring forward', () => setTransform('layer', clamp(transform.layer + 1, -100, 100)), disabled),
      action('Send backward', () => setTransform('layer', clamp(transform.layer - 1, -100, 100)), disabled),
      action('Save theme imagery draft', () => form.requestSubmit(), !dirty)); inspector.append(footer);
  }

  const moveHandle = action('✥', () => {}), resizeHandle = action('↘', () => {});
  moveHandle.className = 'live-theme-handle live-theme-move-handle'; moveHandle.setAttribute('aria-label', 'Move selected theme layer');
  resizeHandle.className = 'live-theme-handle live-theme-resize-handle'; resizeHandle.setAttribute('aria-label', 'Resize selected theme layer');
  moveHandle.title = 'Drag to align at quarter-stage anchors; hold Alt for precise movement. Arrow keys move by 1%, Shift by 10%.';
  document.body.append(moveHandle, resizeHandle);
  function positionHandles() {
    const hide = () => { moveHandle.hidden = true; resizeHandle.hidden = true; };
    const body = document.body;
    if (!selected || selected.node.hidden || isDemo(selected) || rawFor(selected)?.editor?.locked
      || body.classList.contains('live-editor-previewing')
      || body.classList.contains('live-editor-mobile-layers')
      || body.classList.contains('live-editor-mobile-inspector')) { hide(); return; }
    const rect = selected.node.getBoundingClientRect();
    if (!rect.width || !rect.height) { hide(); return; }

    // Only place handles within the visible artwork and outside the fixed editor chrome.
    // The layout viewport excludes the browser's vertical scrollbar.
    let left = 0, right = document.documentElement.clientWidth;
    let top = 0, bottom = document.documentElement.clientHeight;
    const toolbarRect = editor.querySelector('.live-editor-toolbar')?.getBoundingClientRect();
    if (toolbarRect?.height) top = Math.max(top, toolbarRect.bottom);
    const leftPanel = editor.querySelector('.live-editor-layers')?.getBoundingClientRect();
    if (leftPanel?.width && leftPanel.right > 0) left = Math.max(left, leftPanel.right);
    const rightPanel = editor.querySelector('.live-editor-inspector')?.getBoundingClientRect();
    if (rightPanel?.width && rightPanel.left < right) right = Math.min(right, rightPanel.left);
    const stage = selected.node.closest('.theme-v2-section-art,.theme-public-scene')?.getBoundingClientRect();
    if (stage?.width && stage.height) {
      left = Math.max(left, stage.left); right = Math.min(right, stage.right);
      top = Math.max(top, stage.top); bottom = Math.min(bottom, stage.bottom);
    }
    left = Math.max(left, rect.left); right = Math.min(right, rect.right);
    top = Math.max(top, rect.top); bottom = Math.min(bottom, rect.bottom);
    const inset = 24;
    if (right - left < inset * 2 || bottom - top < inset * 2) { hide(); return; }
    const place = (handle, x, y) => {
      handle.style.left = `${clamp(x, Math.ceil(left + inset), Math.floor(right - inset))}px`;
      handle.style.top = `${clamp(y, Math.ceil(top + inset), Math.floor(bottom - inset))}px`;
      handle.hidden = false;
    };
    place(moveHandle, rect.left + rect.width / 2, top + inset);
    // Avoid overlapping the move control when only a narrow strip is visible.
    if (bottom - top < inset * 4) resizeHandle.hidden = true;
    else place(resizeHandle, right - inset, bottom - inset);
  }
  // Match the standalone Studio's quarter-stage alignment vocabulary.
  const alignmentAnchors = [0, 25, 50, 75, 100];
  let activeDrag = null, alignmentGuides = [];
  function clearAlignmentGuides() {
    alignmentGuides.forEach(node => node.remove()); alignmentGuides = [];
  }
  function snapPosition(value, bypass) {
    const bounded = clamp(value, -100, 200);
    const anchor = !bypass ? alignmentAnchors.find(candidate => Math.abs(candidate - bounded) <= 2) : undefined;
    return { value: anchor ?? bounded, snapped: anchor !== undefined };
  }
  function showAlignmentGuides(stage, x, y, scale = null) {
    clearAlignmentGuides();
    for (const [axis, result] of [['x', x], ['y', y]]) {
      if (!result?.snapped) continue;
      const guide = document.createElement('span');
      guide.className = 'live-theme-alignment-guide is-' + axis;
      guide.setAttribute('aria-hidden', 'true');
      guide.style[axis === 'x' ? 'left' : 'top'] = result.value + '%';
      stage.append(guide); alignmentGuides.push(guide);
    }
    const feedback = document.createElement('span');
    feedback.className = 'live-theme-alignment-feedback'; feedback.setAttribute('aria-hidden', 'true');
    feedback.textContent = scale === null ? 'X ' + x.value + '% · Y ' + y.value + '%' : 'Scale ' + scale + '%';
    stage.append(feedback); alignmentGuides.push(feedback);
  }
  function bindHandle(handle, mode) {
    handle.addEventListener('pointerdown', event => {
      if (activeDrag || event.button !== 0 || !selected || isDemo(selected) || rawFor(selected)?.editor?.locked) return;
      const ref = selected, breakpoint = device;
      const stage = ref.node.closest('.theme-v2-section-art,.theme-public-scene,.site-main');
      const bounds = stage?.getBoundingClientRect(), transform = effective(ref)?.responsive?.[breakpoint];
      if (!bounds?.width || !bounds?.height || !transform) return;
      const before = snapshot(), start = { x: event.clientX, y: event.clientY, transform: clone(transform),
        width: Math.max(80, ref.node.getBoundingClientRect().width) };
      const pointerId = event.pointerId;
      event.preventDefault();
      try { handle.setPointerCapture(pointerId); } catch (_) { /* document listeners still own the gesture */ }
      const move = pointer => {
        if (pointer.pointerId !== pointerId) return;
        if (selected !== ref || device !== breakpoint || rawFor(ref)?.editor?.locked) { finish(true); return; }
        const dx = pointer.clientX - start.x, dy = pointer.clientY - start.y;
        if (!dx && !dy && snapshot() === before) return;
        let x, y, scale;
        if (mode === 'move') {
          x = snapPosition(start.transform.x + dx / bounds.width * 100, pointer.altKey);
          y = snapPosition(start.transform.y + dy / bounds.height * 100, pointer.altKey);
        } else scale = clamp(start.transform.scale + dx / start.width * 100, 10, 300);
        const changed = mode === 'move' ? x.value !== start.transform.x || y.value !== start.transform.y : scale !== start.transform.scale;
        if (!changed) {
          if (snapshot() !== before) { customization = JSON.parse(before); customizationField.value = before; applyAll(); }
        } else {
          const assignment = ensureAssignment(ref); if (!assignment) { finish(true); return; }
          const current = assignment.responsive[breakpoint];
          if (mode === 'move') { current.x = x.value; current.y = y.value; }
          else current.scale = scale;
          customizationField.value = snapshot(); applyAll();
        }
        showAlignmentGuides(stage, x, y, mode === 'resize' ? scale : null);
      };
      const end = pointer => { if (pointer.pointerId === pointerId) finish(pointer.type !== 'pointerup'); };
      const escape = key => { if (key.key === 'Escape') { key.preventDefault(); finish(true); } };
      function finish(cancelled) {
        if (activeDrag !== finish) return;
        activeDrag = null;
        document.removeEventListener('pointermove', move); document.removeEventListener('pointerup', end);
        document.removeEventListener('pointercancel', end); document.removeEventListener('keydown', escape);
        handle.removeEventListener('lostpointercapture', end);
        clearAlignmentGuides();
        if (handle.hasPointerCapture(pointerId)) handle.releasePointerCapture(pointerId);
        if (cancelled) {
          customization = JSON.parse(before); customizationField.value = before;
          applyAll(); renderLayers(); renderInspector(); return;
        }
        if (snapshot() !== before) { remember(before); sync(label(ref.role) + ' ' + (mode === 'move' ? 'position' : 'scale') + ' is private and unsaved.'); renderLayers(); renderInspector(); }
      }
      activeDrag = finish;
      document.addEventListener('pointermove', move); document.addEventListener('pointerup', end);
      document.addEventListener('pointercancel', end); document.addEventListener('keydown', escape);
      handle.addEventListener('lostpointercapture', end);
    });
    handle.addEventListener('keydown', event => {
      if (!selected || isDemo(selected) || rawFor(selected)?.editor?.locked
        || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) return;
      event.preventDefault(); const step = event.shiftKey ? 10 : 1;
      if (mode === 'resize') change(() => { const item = ensureAssignment(selected); if (!item) return false; item.responsive[device].scale = clamp(item.responsive[device].scale + (['ArrowRight', 'ArrowUp'].includes(event.key) ? step : -step), 10, 300); }, 'Theme layer scale is private and unsaved.');
      else change(() => { const item = ensureAssignment(selected); if (!item) return false; const axis = ['ArrowLeft', 'ArrowRight'].includes(event.key) ? 'x' : 'y'; item.responsive[device][axis] = clamp(item.responsive[device][axis] + (['ArrowRight', 'ArrowDown'].includes(event.key) ? step : -step), -100, 200); }, 'Theme layer position is private and unsaved.');
    });
  }
  bindHandle(moveHandle, 'move'); bindHandle(resizeHandle, 'resize');

  references.forEach(ref => {
    ref.node.closest('.theme-v2-section-art,.theme-public-scene')?.removeAttribute('aria-hidden');
    ref.node.removeAttribute('aria-hidden'); ref.node.tabIndex = 0; ref.node.setAttribute('aria-label', `${label(ref.role)} theme layer ${ref.index + 1}`);
    ref.node.addEventListener('click', event => { event.preventDefault(); event.stopPropagation(); selectTheme(ref); });
    ref.node.addEventListener('keydown', event => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); selectTheme(ref); } });
  });
  undoButton?.addEventListener('click', () => {
    activeDrag?.(true);
    if (!undo.length) return;
    redo.push({ snapshot: snapshot(), order: nextHistoryOrder() });
    customization = JSON.parse(undo.pop().snapshot); sync('Undid the last private theme change.'); updateHistory(); applyAll(); renderLayers(); renderInspector();
  });
  redoButton?.addEventListener('click', () => {
    activeDrag?.(true);
    if (!redo.length) return;
    undo.push({ snapshot: snapshot(), order: nextHistoryOrder() });
    customization = JSON.parse(redo.pop().snapshot); sync('Redid the private theme change.'); updateHistory(); applyAll(); renderLayers(); renderInspector();
  });
  window.addEventListener('adultcore-live-clear-theme-redo', () => { redo.length = 0; updateHistory(); });
  cutoutToggle?.addEventListener('click', () => {
    withoutCutouts = !withoutCutouts; cutoutToggle.textContent = withoutCutouts ? 'Show creator cutouts' : 'Preview without creator cutouts'; applyAll(); announce(withoutCutouts ? 'Creator cutouts are hidden in this private preview.' : 'Creator cutouts are visible in this private preview.');
  });
  editor.querySelectorAll('[data-live-device]').forEach(button => button.addEventListener('click', () => {
    activeDrag?.(true);
    device = button.dataset.liveDevice === 'phone' ? 'mobile' : button.dataset.liveDevice;
    applyAll(); renderLayers(); renderInspector();
  }));
  window.addEventListener('adultcore-live-layout-select', () => {
    activeDrag?.(true);
    selected = null; references.forEach(ref => ref.node.classList.remove('live-theme-selected')); inspector.hidden = true; positionHandles(); renderLayers();
  });
  // A successful upload is inventory only. It never selects, assigns or publishes a theme source.
  window.addEventListener('adultcore-live-design-image-uploaded', event => {
    const asset = event.detail;
    if (!asset || !Number.isSafeInteger(asset.id) || asset.id < 1
      || !['image/png', 'image/webp', 'image/jpeg'].includes(asset.mime)
      || typeof asset.public_ok !== 'boolean') return;
    firstAssets = firstAssets.filter(item => item.id !== asset.id);
    firstAssets.unshift({ id: asset.id, mime: asset.mime, public_ok: asset.public_ok });
    if (firstAssets.length > 50) {
      firstAssets.length = 50; firstNext = firstAssets.at(-1).id;
    }
    // Return to the newest inventory after an upload; do not change the assigned source.
    state.design_assets = [...firstAssets]; themeMediaBefore = null; themeMediaNext = firstNext;
    themeMediaPrevious.length = 0; themeMediaGeneration++;
    if (selected) renderInspector();
  });
  window.addEventListener('scroll', positionHandles, true); window.addEventListener('resize', positionHandles);
  if (typeof MutationObserver !== 'undefined') {
    new MutationObserver(positionHandles).observe(document.body, { attributes: true, attributeFilter: ['class', 'data-live-device'] });
  }
  if (typeof ResizeObserver !== 'undefined') {
    const observer = new ResizeObserver(positionHandles);
    for (const node of editor.querySelectorAll('.live-editor-toolbar,.live-editor-layers,.live-editor-inspector')) observer.observe(node);
    const frame = document.querySelector('.site-frame'); if (frame) observer.observe(frame);
  }
  editor.addEventListener('transitionend', positionHandles);
  form.addEventListener('submit', () => { activeDrag?.(true); customizationField.value = snapshot(); savedSnapshot = customizationField.value; dirty = false; if (saveButton) saveButton.disabled = true; });
  window.addEventListener('beforeunload', event => { if (!dirty) return; event.preventDefault(); event.returnValue = ''; });
  if (new URLSearchParams(location.search).get('result') === 'theme-saved') announce('Private theme imagery draft saved. The anonymous website is unchanged.');
  renderLayers(); applyAll(); updateHistory();
})();
