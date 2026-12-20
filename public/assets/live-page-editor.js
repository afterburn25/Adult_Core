(() => {
  'use strict';

  const editor = document.querySelector('[data-live-page-editor]');
  const jsonField = editor?.querySelector('[data-live-layout-json]');
  if (!editor || !jsonField) return;
  let documentState;
  try { documentState = JSON.parse(jsonField.value); } catch (_) { return; }
  if (documentState?.version !== 1 || !Array.isArray(documentState.rows)) return;

  let canvas = document.querySelector('[data-live-layout-canvas]');
  if (!canvas) {
    canvas = document.createElement('section');
    canvas.className = 'structured-layout site-container live-editable-layout live-editor-empty-canvas';
    canvas.dataset.liveLayoutCanvas = '';
    canvas.setAttribute('aria-label', 'Private page layout draft');
    document.querySelector('.frontend-edit-main')?.append(canvas);
  }

  const status = editor.querySelector('[data-live-status]');
  const undoButton = editor.querySelector('[data-live-undo]');
  const redoButton = editor.querySelector('[data-live-redo]');
  const fields = editor.querySelector('[data-live-fields]');
  const structureFields = editor.querySelector('[data-live-structure-fields]');
  const empty = editor.querySelector('[data-live-empty]');
  const selectionLabel = editor.querySelector('[data-live-selection-label]');
  const layerTree = editor.querySelector('[data-live-layer-tree]');
  const sectionList = editor.querySelector('[data-live-section-list]');
  const assetPicker = editor.querySelector('[data-live-asset-picker]');
  const toolbar = editor.querySelector('.live-editor-toolbar');
  const mobileEditor = window.matchMedia('(max-width: 760px)');
  const encoder = new TextEncoder();
  const undo = [], redo = [];
  let historyContext = 'layout', historyOrder = 0;
  const chronologicalHistory = editor.querySelector('[data-live-chronological-history]');
  const themeOrders = { undo: 0, redo: 0 };
  const nextHistoryOrder = () => ++historyOrder;
  window.addEventListener('adultcore-live-history-order', event => {
    if (event.detail && typeof event.detail === 'object') event.detail.order = nextHistoryOrder();
  });
  let selected = null, dirty = false, drag = null, directSnapshot = null;

  const clone = value => JSON.parse(JSON.stringify(value));
  const snapshot = () => JSON.stringify(documentState);
  const draftForm = document.getElementById('live-editor-save');
  const revisionField = draftForm?.querySelector('[name="layout_revision"]');
  const autoToggle = editor.querySelector('[data-live-autosave]');
  const autoNotice = editor.querySelector('[data-live-autosave-notice]');
  const recoveryShow = editor.querySelector('[data-live-recovery-show]');
  const recoveryPanel = editor.querySelector('[data-live-recovery-panel]');
  const recoveryJson = editor.querySelector('[data-live-recovery-json]');
  const recoveryDownload = editor.querySelector('[data-live-recovery-download]');
  let savedSnapshot = snapshot(), autosaveTimer = null, autosaving = false, autoStopped = false, submitting = false, externalFormsStale = false;
  const showAutoNotice = message => { if (autoNotice) { autoNotice.hidden = false; autoNotice.textContent = message; } };
  function scheduleAutosave() {
    clearTimeout(autosaveTimer);
    if (!autoToggle?.checked || !revisionField || autosaving || autoStopped || submitting || snapshot() === savedSnapshot) return;
    autosaveTimer = setTimeout(runAutosave, 1500);
  }
  function setAutosaveBusy(busy) {
    autosaving = busy;
    const saveButton = editor.querySelector('.live-editor-save');
    if (saveButton) saveButton.disabled = busy || autoStopped;
  }
  async function runAutosave() {
    if (!autoToggle?.checked || !revisionField || autosaving || autoStopped || submitting || snapshot() === savedSnapshot) return;
    const captured = snapshot(), expected = Number(revisionField.value);
    if (!Number.isSafeInteger(expected) || expected < 0 || expected >= 4294967295 || encoder.encode(captured).length > 131072) {
      stopAutosave('Autosave stopped: invalid revision or layout size. Copy your work before reloading.'); return;
    }
    const payload = new FormData(draftForm);
    payload.set('layout_autosave', '1'); payload.set('layout_json', captured);
    setAutosaveBusy(true); showAutoNotice('Saving private layout…');
    try {
      const response = await fetch(draftForm.getAttribute('action'), {method:'POST',body:payload,credentials:'same-origin',redirect:'error',cache:'no-store'});
      if (response.status === 409) {
        stopAutosave('Another session saved a newer revision. Your unsaved work remains here. Copy it before reloading.'); return;
      }
      if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw Error('Save refused');
      const result = await response.json();
      if (result.saved !== true || result.revision !== expected + 1) throw Error('Invalid revision response');
      revisionField.value = String(result.revision); editor.dataset.liveRevision = String(result.revision);
      savedSnapshot = captured; dirty = snapshot() !== savedSnapshot;
      externalFormsStale = true;
      editor.querySelectorAll('form').forEach(form => {
        if (form === draftForm || !form.querySelector('[name="layout_revision"]')) return;
        form.querySelectorAll('button[type="submit"],input[type="submit"]').forEach(button => {button.disabled = true;});
      });
      const publish = editor.querySelector('.live-editor-publish');
      if (publish) publish.disabled = true;
      showAutoNotice('Private layout autosaved at revision '+result.revision+'. Reload or use Save draft to refresh publication and library controls.');
    } catch (_) {
      stopAutosave('Autosave could not confirm a save. Your work remains here. Copy it before reloading to check the saved revision.');
    } finally {
      setAutosaveBusy(false); scheduleAutosave();
    }
  }
  function stopAutosave(message) {
    clearTimeout(autosaveTimer); autoStopped = true;
    if (autoToggle) {autoToggle.checked = false; autoToggle.disabled = true;}
    if (recoveryShow) recoveryShow.hidden = false;
    if (recoveryJson) recoveryJson.value = snapshot();
    if (editor.querySelector('.live-editor-save')) editor.querySelector('.live-editor-save').disabled = true;
    showAutoNotice(message); announce(message);
  }
  autoToggle?.addEventListener('change', () => { if (!autoToggle.checked) clearTimeout(autosaveTimer); else scheduleAutosave(); });
  recoveryShow?.addEventListener('click', () => {
    if (recoveryPanel && recoveryJson) { recoveryPanel.hidden = false; recoveryJson.value = snapshot(); recoveryJson.focus(); recoveryJson.select(); }
  });
  recoveryDownload?.addEventListener('click', () => {
    if (!autoStopped || !recoveryJson || !recoveryPanel || recoveryPanel.hidden) return;
    const captured = snapshot();
    // Export only the current layout, never session tokens, form fields or account data.
    recoveryJson.value = captured;
    if (encoder.encode(captured).length > 131072) {
      announce('Recovery copy exceeds the layout size limit. Copy the text manually.'); return;
    }
    let url = null, link = null;
    try {
      url = URL.createObjectURL(new Blob([captured], {type:'application/json'}));
      link = document.createElement('a');
      link.href = url; link.download = 'adult-core-private-layout-recovery.json';
      document.body.append(link); link.click();
      announce('Recovery download requested. Keep the file private; nothing has been saved or published to the site.');
    } catch (_) {
      announce('Download unavailable. Select and copy the recovery JSON instead.');
    } finally {
      link?.remove();
      if (url) setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
  });
  const announce = message => { if (status) status.textContent = message; };
  const boundedText = (value, limit) => {
    let result = '';
    for (const character of value) {
      if (encoder.encode(result + character).length > limit) break;
      result += character;
    }
    return result;
  };
  const elementCount = () => {
    const count = elements => elements.reduce((total, item) => total + 1 + (item.type === 'container' ? count(item.elements) : 0), 0);
    return documentState.rows.reduce((total, row) => total + row.columns.reduce((sum, column) => sum + count(column.elements), 0), 0);
  };
  const selectedAsset = () => {
    const id = Number(assetPicker?.value);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
  };

  function setupAssetLibrary() {
    const search = editor.querySelector('[data-live-asset-search]');
    const format = editor.querySelector('[data-live-asset-format]');
    const results = editor.querySelector('[data-live-asset-results]');
    const preview = editor.querySelector('[data-live-asset-preview]');
    if (!assetPicker || !search || !format || !results || !preview) return;
    const placeholder = [...assetPicker.options].find(option => option.value === '');
    let inventory = [...assetPicker.options].filter(option =>
      /^[1-9][0-9]*$/.test(option.value) && Number.isSafeInteger(Number(option.value))
    ).map(option => option.cloneNode(true));
    let pinned = null;
    const pagination = editor.querySelector('[data-live-media-pagination]');
    const pageControls = pagination?.querySelector('[data-live-media-page-controls]');
    const newer = pagination?.querySelector('[data-live-media-newer]');
    const older = pagination?.querySelector('[data-live-media-older]');
    const pageStatus = pagination?.querySelector('[data-live-media-page-status]');
    const safeId = value => Number.isSafeInteger(value) && value > 0;
    let nextBefore = Number(pagination?.dataset.liveMediaNextBefore) || null;
    let currentBefore = null, loadingPage = false, uploading = false;
    const previousPages = [];
    const knownOption = value => inventory.find(option => option.value === value)
      || (pinned?.value === value ? pinned : null);
    const assetOption = asset => {
      if (!asset || !safeId(asset.id) || !['image/png', 'image/webp', 'image/jpeg'].includes(asset.mime)
        || !Number.isSafeInteger(asset.byte_size) || asset.byte_size < 32 || asset.byte_size > 5 * 1024 * 1024
        || typeof asset.public_ok !== 'boolean') throw new Error('Invalid asset metadata');
      const value = String(asset.id);
      const option = new Option('Image #' + value + ' · ' + asset.mime.slice(6) + ' · '
        + (asset.byte_size / 1024).toFixed(1) + ' KiB · ' + (asset.public_ok ? 'Public-safe' : 'Private'), value);
      option.dataset.liveAssetMime = asset.mime;
      option.dataset.liveAssetPublic = asset.public_ok ? 'yes' : 'no';
      return option;
    };
    const updatePageControls = message => {
      if (!pageControls || !newer || !older || !pageStatus) return;
      pageControls.hidden = false;
      newer.disabled = loadingPage || uploading || previousPages.length === 0;
      older.disabled = loadingPage || uploading || !safeId(nextBefore);
      pageStatus.textContent = message || ('Page ' + (previousPages.length + 1) + ' · Search applies to this page.');
    };
    const usageCheck = editor.querySelector('[data-live-asset-usage-check]');
    const usageStatus = editor.querySelector('[data-live-asset-usage-status]');
    const usageLabels = {hero:'Homepage cutout',layout_drafts:'Layout drafts',layout_publications:'Published layout snapshots',
      layout_history:'Layout history',templates:'Page templates',sections:'Saved sections',theme_drafts:'Theme drafts',
      theme_publications:'Published theme snapshots',theme_history:'Theme history',
      catalog_drafts:'Catalog drafts',catalog_publications:'Published catalogs',
      teaser_drafts:'Teaser drafts',teaser_publications:'Published teasers'};
    let usageGeneration = 0, usageSelection = null;
    const resetUsage = id => {
      if (id === usageSelection) return;
      usageSelection = id; usageGeneration++;
      if (usageCheck) usageCheck.disabled = !id;
      if (usageStatus) usageStatus.textContent = id
        ? 'Check saved references for Image #' + id + '. Unsaved changes and other sessions are not included.'
        : 'Select an image to check retained references. This check cannot authorize deletion.';
    };
    usageCheck?.addEventListener('click', async () => {
      const id = selectedAsset();
      if (!id || !usageStatus || !knownOption(String(id))) return;
      const generation = ++usageGeneration;
      usageCheck.disabled = true; usageStatus.textContent = 'Checking saved image usage…';
      try {
        const response = await fetch('/admin/design/assets?usage=' + id, {credentials:'same-origin',redirect:'error',cache:'no-store'});
        if (!response.ok || !response.headers.get('Content-Type')?.includes('application/json')) throw Error('Usage unavailable');
        const report = await response.json();
        const keys = Object.keys(usageLabels);
        if (report.asset_id !== id || typeof report.complete !== 'boolean' || !report.counts
          || Object.keys(report.counts).length !== keys.length
          || !keys.every(key => Number.isSafeInteger(report.counts[key]) && report.counts[key] >= 0)) throw Error('Invalid usage report');
        if (generation !== usageGeneration || selectedAsset() !== id) return;
        const used = keys.filter(key => report.counts[key] > 0).map(key => usageLabels[key] + ': ' + report.counts[key]);
        usageStatus.textContent = (report.complete ? '' : 'Partial scan — some references could not be checked. ')
          + (used.length ? used.join(' · ') : 'No saved references found in scanned records.')
          + ' This is advisory, not deletion clearance.';
      } catch (_) {
        if (generation === usageGeneration) usageStatus.textContent = 'Usage could not be checked. Do not assume this image is unused.';
      } finally {
        if (generation === usageGeneration) usageCheck.disabled = !selectedAsset();
      }
    });
    const updatePreview = () => {
      const id = selectedAsset();
      resetUsage(id && knownOption(String(id)) ? id : null);
      if (!id || !knownOption(String(id))) {
        preview.hidden = true;
        preview.removeAttribute('src');
        return;
      }
      preview.src = '/admin/design/asset/' + id;
      preview.hidden = false;
    };
    const refresh = (preferred = assetPicker.value) => {
      const chosen = typeof preferred === 'string' ? preferred : assetPicker.value;
      pinned = knownOption(chosen)?.cloneNode(true) || null;
      const terms = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
      const matches = inventory.filter(option =>
        (!format.value || option.dataset.liveAssetMime === format.value)
        && terms.every(term => option.textContent.toLowerCase().includes(term))
      );
      const retained = pinned && !matches.some(option => option.value === pinned.value) ? pinned : null;
      assetPicker.replaceChildren(placeholder ? placeholder.cloneNode(true) : new Option('Choose an uploaded design image', ''));
      if (retained) {
        const option = retained.cloneNode(true);
        option.textContent += ' · selected (outside filter)';
        assetPicker.append(option);
      }
      for (const option of matches) assetPicker.append(option.cloneNode(true));
      assetPicker.value = knownOption(chosen) ? chosen : '';
      results.textContent = matches.length + ' of ' + inventory.length + ' available images'
        + (retained ? ' · current selection retained.' : '.');
      updatePreview();
    };
    search.addEventListener('input', refresh);
    format.addEventListener('change', refresh);
    assetPicker.addEventListener('change', refresh);
    refresh();
    if (pagination && pageControls && newer && older && pageStatus && typeof fetch === 'function') {
      const loadPage = async direction => {
        if (loadingPage || uploading) return;
        const goingOlder = direction === 'older';
        if (goingOlder ? !safeId(nextBefore) : previousPages.length === 0) return;
        const target = goingOlder ? nextBefore : previousPages.at(-1);
        loadingPage = true;
        updatePageControls('Loading image page…');
        try {
          const response = await fetch('/admin/design/assets' + (target === null ? '' : '?before=' + target), {
            credentials: 'same-origin', redirect: 'error', headers: { Accept: 'application/json' }
          });
          if (!response.ok || !response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Image page rejected');
          const page = await response.json();
          if (!Array.isArray(page.assets) || page.assets.length > 50) throw new Error('Invalid page');
          const options = page.assets.map(assetOption);
          const ids = options.map(option => Number(option.value));
          if (ids.some((id, index) => (target !== null && id >= target) || (index > 0 && id >= ids[index - 1]))
            || (page.next_before !== null && (!safeId(page.next_before) || ids.length !== 50 || page.next_before !== ids.at(-1)))) {
            throw new Error('Invalid image cursor');
          }
          if (goingOlder && !options.length) {
            nextBefore = null;
            updatePageControls('No older images remain.');
            return;
          }
          const chosen = assetPicker.value;
          pinned = knownOption(chosen)?.cloneNode(true) || null;
          if (goingOlder) previousPages.push(currentBefore);
          else previousPages.pop();
          currentBefore = target;
          nextBefore = page.next_before;
          inventory = options;
          refresh(chosen);
          updatePageControls();
        } catch (_) {
          updatePageControls('Could not load image page. Your selection and drafts are unchanged.');
        } finally {
          loadingPage = false;
          newer.disabled = uploading || previousPages.length === 0;
          older.disabled = uploading || !safeId(nextBefore);
        }
      };
      newer.addEventListener('click', () => loadPage('newer'));
      older.addEventListener('click', () => loadPage('older'));
      updatePageControls();
    }

    const upload = editor.querySelector('[data-live-image-upload]');
    const uploadStatus = upload?.querySelector('[data-live-upload-status]');
    const uploadFile = upload?.querySelector('input[name="design_image"]');
    const uploadButton = upload?.querySelector('button[type="submit"]');
    if (!upload || !uploadStatus || !uploadFile || !uploadButton || typeof fetch !== 'function') return;
    upload.hidden = false;
    upload.addEventListener('submit', async event => {
      event.preventDefault();
      if (uploading || loadingPage) return;
      const file = uploadFile.files?.[0];
      if (!file || file.size < 1 || file.size > 5 * 1024 * 1024) {
        uploadStatus.textContent = 'Choose one image no larger than 5 MB.';
        return;
      }
      const data = new FormData(upload);
      uploading = true;
      uploadButton.disabled = true;
      updatePageControls();
      uploadStatus.textContent = 'Uploading image…';
      try {
        const response = await fetch('/admin/design/upload?live=1', {
          method: 'POST', body: data, credentials: 'same-origin', redirect: 'error',
          headers: { Accept: 'application/json' }
        });
        if (response.status !== 201 || !response.headers.get('Content-Type')?.includes('application/json')) {
          throw new Error('Upload rejected');
        }
        const { asset } = await response.json();
        const option = assetOption(asset);
        const value = option.value;
        if (currentBefore === null) {
          const existing = inventory.findIndex(item => item.value === value);
          if (existing >= 0) inventory.splice(existing, 1);
          inventory.unshift(option);
          if (inventory.length > 50) {
            inventory.length = 50;
            nextBefore = Number(inventory.at(-1).value);
          }
        }
        pinned = option;
        search.value = '';
        format.value = '';
        refresh(value);
        upload.reset();
        window.dispatchEvent(new CustomEvent('adultcore-live-design-image-uploaded', { detail: asset }));
        uploadStatus.textContent = 'Image uploaded and selected. Your page and theme drafts are unchanged.';
      } catch (_) {
        uploadStatus.textContent = 'Upload could not be confirmed. Check the image or reload the editor before retrying.';
      } finally {
        uploading = false;
        uploadButton.disabled = false;
        updatePageControls();
      }
    });
  }

  function el(tag, text = null, className = '') {
    const node = document.createElement(tag);
    if (text !== null) node.textContent = text;
    if (className) node.className = className;
    return node;
  }
  function button(text, action, label = '') {
    const node = el('button', text);
    node.type = 'button';
    if (label) node.setAttribute('aria-label', label);
    node.addEventListener('click', action);
    return node;
  }
  function themeHistoryButton(direction) {
    return editor.querySelector(direction === 'undo' ? '[data-live-theme-undo]' : '[data-live-theme-redo]');
  }
  function historyTarget(direction) {
    if (!chronologicalHistory?.checked) return historyContext;
    const stack = direction === 'undo' ? undo : redo;
    const theme = themeHistoryButton(direction);
    const themeOrder = theme && !theme.disabled ? themeOrders[direction] : 0;
    return themeOrder > (stack.at(-1)?.order ?? 0) ? 'theme' : 'layout';
  }
  function updateHistory() {
    for (const [direction, control, stack] of [['undo', undoButton, undo], ['redo', redoButton, redo]]) {
      const context = historyTarget(direction), theme = context === 'theme';
      const target = theme ? themeHistoryButton(direction) : null;
      const label = (direction === 'undo' ? 'Undo' : 'Redo') + (theme ? ' artwork' : ' layout');
      control.textContent = label;
      control.setAttribute('aria-label', label);
      control.dataset.liveHistoryContext = context;
      control.disabled = theme ? !target || target.disabled : stack.length === 0;
    }
  }
  chronologicalHistory?.addEventListener('change', updateHistory);
  function setHistoryContext(context) {
    historyContext = context; updateHistory();
  }
  function remember(value = snapshot()) {
    historyContext = 'layout';
    undo.push({ snapshot: value, order: nextHistoryOrder() });
    if (undo.length > 80) undo.shift();
    redo.length = 0;
    window.dispatchEvent(new CustomEvent('adultcore-live-clear-theme-redo'));
    updateHistory();
  }
  function sync(message = 'Unsaved private changes.') {
    dirty = snapshot() !== savedSnapshot;
    jsonField.value = snapshot();
    if (autoStopped && recoveryJson) recoveryJson.value = jsonField.value;
    announce(message); scheduleAutosave();
  }
  function change(callback, message = 'Layout change is private and unsaved.') {
    const before = snapshot();
    const result = callback();
    if (result === false || snapshot() === before) return false;
    remember(before);
    sync(message);
    render();
    return true;
  }
  function move(items, index, delta) {
    const next = index + delta;
    if (!items[index] || next < 0 || next >= items.length) return false;
    [items[index], items[next]] = [items[next], items[index]];
    return true;
  }

  function setMobilePanel(panel = null) {
    document.body.classList.remove('live-editor-mobile-layers', 'live-editor-mobile-inspector');
    if (panel) document.body.classList.add(`live-editor-mobile-${panel}`);
    editor.querySelectorAll('[data-live-mobile-panel]').forEach(item => item.setAttribute(
      'aria-pressed', String(item.dataset.liveMobilePanel === panel),
    ));
  }
  function syncToolbarHeight() {
    if (!toolbar || !mobileEditor.matches) {
      document.body.style.removeProperty('--live-toolbar'); return;
    }
    document.body.style.setProperty('--live-toolbar', `${Math.ceil(toolbar.getBoundingClientRect().height)}px`);
  }
  function activateWorkspace(panel) {
    let matched = false;
    editor.querySelectorAll('[data-live-workspace-panel]').forEach(section => {
      const active = section.dataset.liveWorkspacePanel === panel;
      section.hidden = !active; matched = matched || active;
    });
    if (!matched) return;
    editor.querySelectorAll('[data-live-workspace-tab]').forEach(item => {
      const active = item.dataset.liveWorkspaceTab === panel;
      item.classList.toggle('is-active', active);
      item.setAttribute('aria-selected', String(active));
    });
  }

  function parseWidgetPath(path) {
    const [rowPart, columnPart, widgetPart = ''] = String(path).split(':');
    const row = Number(rowPart), column = Number(columnPart);
    const widgets = widgetPart.split('/').filter(value => value !== '').map(Number);
    if (!Number.isInteger(row) || !Number.isInteger(column) || widgets.some(value => !Number.isInteger(value))) return null;
    return { row, column, widgets };
  }
  function widgetLocation(path) {
    const parsed = parseWidgetPath(path);
    if (!parsed) return null;
    let owner = documentState.rows[parsed.row]?.columns?.[parsed.column];
    if (!owner) return null;
    let item = null;
    for (let depth = 0; depth < parsed.widgets.length; depth++) {
      const index = parsed.widgets[depth];
      item = owner.elements?.[index];
      if (!item) return null;
      if (depth < parsed.widgets.length - 1) {
        if (item.type !== 'container') return null;
        owner = item;
      }
    }
    return { ...parsed, owner, item, index: parsed.widgets.at(-1) };
  }
  function selectedColumn() {
    if (!selected) return null;
    if (selected.kind === 'column') return documentState.rows[selected.row]?.columns?.[selected.column] || null;
    if (selected.kind === 'widget') {
      const location = widgetLocation(selected.path);
      return location?.item?.type === 'container' ? location.item : location?.owner || null;
    }
    if (selected.kind === 'row') return documentState.rows[selected.row]?.columns?.[0] || null;
    return null;
  }
  function widgetPathFor(item) {
    for (let row = 0; row < documentState.rows.length; row++) {
      const columns = documentState.rows[row].columns;
      for (let column = 0; column < columns.length; column++) {
        const elements = columns[column].elements;
        for (let index = 0; index < elements.length; index++) {
          if (elements[index] === item) return pathFor(row, column, [index]);
          if (elements[index].type === 'container') {
            const child = elements[index].elements.indexOf(item);
            if (child >= 0) return pathFor(row, column, [index, child]);
          }
        }
      }
    }
    return null;
  }
  function canTransfer(source, item, destination) {
    return !!item && Array.isArray(source?.elements) && source.elements.includes(item)
      && Array.isArray(destination?.elements) && item !== destination
      && (destination.type !== 'container' || item.type !== 'container')
      && (source === destination || destination.elements.length < (destination.type === 'container' ? 12 : 20));
  }
  function transferWidget(source, item, destination) {
    if (!canTransfer(source, item, destination)) return false;
    const index = source.elements.indexOf(item);
    if (source === destination && index === source.elements.length - 1) return false;
    source.elements.splice(index, 1);
    destination.elements.push(item);
    const path = widgetPathFor(item);
    if (path === null) {
      destination.elements.pop(); source.elements.splice(index, 0, item);
      return false;
    }
    selected = { kind: 'widget', path };
    return true;
  }
  function widgetDestinations(source, item) {
    const destinations = [];
    documentState.rows.forEach((row, r) => row.columns.forEach((column, c) => {
      const prefix = 'Section ' + (r + 1) + ' · Column ' + (c + 1);
      if (column !== source && canTransfer(source, item, column)) destinations.push({ owner: column, label: prefix });
      column.elements.forEach((container, i) => {
        if (container.type === 'container' && container !== source && canTransfer(source, item, container)) {
          destinations.push({ owner: container, label: prefix + ' · Container ' + (i + 1) });
        }
      });
    }));
    return destinations;
  }
  function transferControl(location) {
    const destinations = widgetDestinations(location.owner, location.item);
    const panel = el('div', null, 'live-editor-transfer-control');
    const label = el('label', 'Move component to');
    const picker = el('select');
    picker.dataset.liveTransferDestination = '';
    picker.append(new Option('Choose destination', ''));
    destinations.forEach((destination, i) => picker.append(new Option(destination.label, String(i))));
    const submit = button('Move to destination', () => {
      if (picker.value === '') return;
      const destination = destinations[Number(picker.value)];
      if (!destination) return;
      change(() => transferWidget(location.owner, location.item, destination.owner), 'Component moved in the private draft.');
    });
    submit.dataset.liveTransferSubmit = ''; submit.disabled = true;
    picker.disabled = destinations.length === 0;
    picker.addEventListener('change', () => { submit.disabled = picker.value === ''; });
    label.append(picker); panel.append(label, submit);
    return panel;
  }
  function selectionExists() {
    if (!selected) return false;
    if (selected.kind === 'row') return !!documentState.rows[selected.row];
    if (selected.kind === 'column') return !!documentState.rows[selected.row]?.columns?.[selected.column];
    return !!widgetLocation(selected.path)?.item;
  }

  const labels = {
    text: 'Text', image: 'Image', button: 'Button', gallery: 'Gallery', divider: 'Divider', spacer: 'Spacer',
    tabs: 'Tabs', carousel: 'Carousel', member_links: 'Member links', benefits: 'Benefits', accordion: 'Accordion',
    callout: 'Callout', container: 'Container',
  };
  function widgetLabel(item) {
    const value = item.type === 'text' ? item.text : item.type === 'button' ? item.label
      : item.type === 'callout' || item.type === 'benefits' || item.type === 'member_links' ? item.title : labels[item.type];
    const normalized = String(value || labels[item.type] || 'Component').replace(/\s+/g, ' ').trim();
    return normalized.length > 34 ? `${normalized.slice(0, 33)}…` : normalized;
  }
  function pathFor(row, column, indexes) { return `${row}:${column}:${indexes.join('/')}`; }

  function defaultElement(type) {
    const asset = selectedAsset();
    if (type === 'text') return { type, text: 'Edit this text', size: 24, align: 'left' };
    if (type === 'spacer') return { type, height: 24 };
    if (type === 'divider') return { type, width: 100, weight: 1, color: 'inherit' };
    if (type === 'button') return { type, label: 'Get access', target: '/join', variant: 'solid', align: 'center' };
    if (type === 'tabs') return { type, items: [{ title: 'First tab', body: 'Add your content here.' }], variant: 'outlined' };
    if (type === 'member_links') return { type, title: 'Member access', body: 'Manage your membership or sign in.', actions: ['join', 'login', 'account', 'library'], background: 'ink', align: 'center' };
    if (type === 'benefits') return { type, title: 'Membership information', items: ['Describe an included benefit'], variant: 'check' };
    if (type === 'accordion') return { type, items: [{ title: 'Frequently asked question', body: 'Add your answer here.', open: false }], variant: 'outlined' };
    if (type === 'callout') return { type, title: 'Important information', body: 'Add a note for your visitors.', background: 'plum', align: 'left' };
    if (type === 'container') return { type, elements: [], direction: 'stack', gap: 12, padding: 16, background: 'none' };
    if (['image', 'gallery', 'carousel'].includes(type) && asset === null) {
      announce('Choose an uploaded image in Images before adding this component.'); return null;
    }
    if (type === 'image') return { type, asset_id: asset, width: 100, alt: '' };
    if (type === 'gallery') return { type, items: [{ asset_id: asset, alt: '' }], columns: 2, gap: 12 };
    if (type === 'carousel') return { type, items: [{ asset_id: asset, alt: '' }], height: 320, fit: 'contain' };
    return null;
  }
  function addComponent(type, owner = selectedColumn(), index = null) {
    if (!owner) {
      if (!documentState.rows.length) documentState.rows.push({ columns: [{ width: 12, elements: [] }], gap: 16, padding: 16 });
      owner = documentState.rows[0].columns[0];
    }
    if (!Array.isArray(owner.elements) || owner.elements.length >= (owner.type === 'container' ? 12 : 20) || elementCount() >= 200) {
      announce('This destination has reached its component limit.'); return false;
    }
    if (owner.type === 'container' && type === 'container') { announce('Containers cannot be nested.'); return false; }
    const item = defaultElement(type);
    if (!item) return false;
    const at = index === null ? owner.elements.length : Math.max(0, Math.min(owner.elements.length, index));
    owner.elements.splice(at, 0, item);
    return true;
  }

  function applyVisibility(node, item) {
    for (const device of item.hidden_on || []) node.classList.add(`vl-hide-${device}`);
  }
  function applyResponsive(node, item, suffix) {
    for (const device of ['tablet', 'phone']) {
      const key = `${device}_${suffix}`;
      if (Number.isInteger(item[key])) node.classList.add(`vl-${key}-${item[key]}`);
    }
  }
  function applyEffects(node, item) {
    if (!item.effects) return;
    const effect = item.effects;
    node.classList.add(`vl-entrance-${effect.entrance}`, `vl-duration-${effect.duration}`, `vl-delay-${effect.delay}`,
      `vl-shadow-${effect.shadow}`, `vl-hover-${effect.hover}`);
  }
  function signedClass(prefix, value) { return `${prefix}${value < 0 ? `n${Math.abs(value)}` : `p${value}`}`; }
  function applyTextAppearance(node, item) {
    node.classList.add(`vl-family-${item.font || 'inherit'}`, `vl-color-${item.color || 'inherit'}`, `vl-weight-${item.weight || 'normal'}`);
    if (item.color_hex) node.classList.add(`vl-custom-text-${item.color_hex.slice(1)}`);
    if (item.global_text_style) node.classList.add(`vl-global-text-${item.global_text_style}`);
    if (item.global_color) node.classList.add(`vl-global-color-${item.global_color}`);
    applyResponsive(node, item, 'size');
    if (item.typography) {
      const typography = item.typography;
      node.classList.add(`vl-leading-${typography.line_height}`, signedClass('vl-tracking-', typography.letter_spacing),
        `vl-font-style-${typography.style}`, `vl-text-transform-${typography.transform}`, `vl-decoration-${typography.decoration}`);
    }
  }
  function applyImageAppearance(node, item) {
    applyResponsive(node, item, 'width');
    for (const key of ['rotation', 'offset_x', 'offset_y', 'layer', 'radius']) {
      if (Number.isInteger(item[key])) node.classList.add(signedClass(`vl-${key}-`, item[key]));
    }
  }
  function renderElement(item, path) {
    const wrapper = el('div', null, 'live-editable-node');
    wrapper.dataset.liveNode = path; wrapper.dataset.liveType = item.type; wrapper.tabIndex = 0;
    applyVisibility(wrapper, item);
    let content = wrapper;
    if (item.effects) {
      content = el('div', null, 'structured-widget-effect');
      applyEffects(content, item);
      wrapper.append(content);
    }
    if (item.type === 'text') {
      const tag = ['h2', 'h3', 'h4'].includes(item.heading) ? item.heading : 'div';
      const node = el(tag, item.text, `structured-text vl-align-${item.align} vl-font-${item.size}`);
      applyTextAppearance(node, item);
      node.setAttribute('contenteditable', 'plaintext-only'); node.setAttribute('spellcheck', 'true');
      node.setAttribute('aria-label', 'Edit text directly');
      node.addEventListener('focus', () => { directSnapshot = snapshot(); select({ kind: 'widget', path }); });
      node.addEventListener('input', () => {
        const location = widgetLocation(path); if (!location) return;
        const value = boundedText(node.textContent || '', 4000);
        if (node.textContent !== value) node.textContent = value;
        if (location.item.text === value) return;
        if (directSnapshot !== null) { remember(directSnapshot); directSnapshot = null; }
        location.item.text = value; sync('Direct text edit is private and unsaved.'); renderPanels();
      });
      content.append(node);
    } else if (item.type === 'image') {
      const node = el('img', null, `structured-image vl-width-${item.width} vl-image-${item.align || 'center'}`);
      node.src = `/admin/design/asset/${item.asset_id}`; node.alt = item.alt; node.loading = 'lazy'; node.decoding = 'async';
      applyImageAppearance(node, item);
      content.append(node);
    } else if (item.type === 'button') {
      const align = el('div', null, `vl-align-${item.align}`);
      const node = el('a', item.label, `structured-button vl-button-${item.variant}`); node.href = item.target;
      align.append(node); content.append(align);
    } else if (item.type === 'gallery') {
      const gallery = el('div', null, `structured-gallery vl-gallery-${item.columns} vl-gap-${item.gap}`);
      item.items.forEach(image => { const node = el('img'); node.src = `/admin/design/asset/${image.asset_id}`; node.alt = image.alt; node.loading = 'lazy'; node.decoding = 'async'; gallery.append(node); });
      content.append(gallery);
    } else if (item.type === 'tabs') {
      const tabs = el('div', null, `structured-tabs vl-tabs-${item.variant}`); tabs.dataset.visualTabs = '1';
      item.items.forEach(entry => { const panel = el('section'); panel.dataset.tabPanel = '1'; const title = el('h3', entry.title); title.dataset.tabTitle = '1'; panel.append(title, el('div', entry.body, 'structured-widget-body')); tabs.append(panel); });
      content.append(tabs);
    } else if (item.type === 'carousel') {
      const carousel = el('div', null, `structured-carousel vl-carousel-height-${item.height} vl-carousel-${item.fit}`); carousel.dataset.visualCarousel = '1';
      const track = el('div', null, 'structured-carousel-track'); track.tabIndex = 0; track.setAttribute('aria-label', 'Image carousel, scroll to browse');
      item.items.forEach(image => { const slide = el('div', null, 'structured-carousel-slide'); const node = el('img'); node.src = `/admin/design/asset/${image.asset_id}`; node.alt = image.alt; node.loading = 'lazy'; node.decoding = 'async'; slide.append(node); track.append(slide); });
      carousel.append(track); content.append(carousel);
    } else if (item.type === 'member_links') {
      const panel = el('section', null, `structured-member-links vl-bg-${item.background} vl-align-${item.align}`);
      const actions = el('div', null, 'structured-member-actions');
      const names = { join: 'Get access', login: 'Sign in', account: 'My account', library: 'My library', recover: 'Recover account' };
      const targets = { join: '/join', login: '/members/login', account: '/members', library: '/members/library', recover: '/members/recover' };
      actions.setAttribute('role', 'navigation'); actions.setAttribute('aria-label', 'Membership links');
      item.actions.forEach(action => { const link = el('a', names[action], 'structured-button vl-button-outline'); link.href = targets[action]; actions.append(link); });
      panel.append(el('h3', item.title), el('div', item.body, 'structured-widget-body'), actions); content.append(panel);
    } else if (item.type === 'benefits') {
      const panel = el('section', null, `structured-benefits vl-benefits-${item.variant}`), list = el('ul');
      item.items.forEach(value => list.append(el('li', value))); panel.append(el('h3', item.title), list); content.append(panel);
    } else if (item.type === 'accordion') {
      const group = el('div', null, `structured-accordion vl-accordion-${item.variant}`);
      item.items.forEach(entry => { const details = el('details'); details.open = entry.open; details.append(el('summary', entry.title), el('div', entry.body, 'structured-widget-body')); group.append(details); });
      content.append(group);
    } else if (item.type === 'callout') {
      const panel = el('aside', null, `structured-callout vl-bg-${item.background} vl-align-${item.align}`);
      panel.append(el('strong', item.title), el('div', item.body, 'structured-widget-body')); content.append(panel);
    } else if (item.type === 'divider') {
      content.append(el('hr', null, `structured-divider vl-width-${item.width} vl-rule-${item.weight} vl-color-${item.color}`));
    } else if (item.type === 'spacer') {
      const spacer = el('div', null, `structured-spacer vl-height-${item.height}`); spacer.setAttribute('aria-hidden', 'true'); content.append(spacer);
    } else if (item.type === 'container') {
      const free = item.direction === 'free';
      const group = el('div', null, `structured-container vl-container-${item.direction} vl-gap-${item.gap} vl-pad-${item.padding} vl-bg-${item.background}${free ? ` vl-canvas-height-${item.canvas_height || 360}` : ''}`);
      item.elements.forEach((child, index) => {
        const holder = el('div', null, 'structured-container-item');
        if (free) {
          const placement = child.placement || { x: 0, y: Math.min(90, index * 10), width: 50, layer: 0 };
          holder.classList.add(`vl-canvas-x-${placement.x}`, `vl-canvas-y-${placement.y}`, `vl-canvas-width-${placement.width}`, `vl-canvas-layer-${placement.layer}`);
        }
        applyVisibility(holder, child); holder.append(renderElement(child, `${path}/${index}`)); group.append(holder);
      });
      group.dataset.liveContainerDrop = path;
      if (!item.elements.length) {
        const drop = el('div', 'Drop a component into this container', 'live-editor-container-drop');
        drop.setAttribute('aria-hidden', 'true'); group.append(drop);
      }
      bindColumnDrop(group, item);
      content.append(group);
    }
    wrapper.addEventListener('click', event => {
      if (event.target.closest('a')) event.preventDefault();
      select({ kind: 'widget', path }); event.stopPropagation();
    });
    wrapper.addEventListener('keydown', event => {
      if ((event.key === 'Enter' || event.key === ' ') && event.target === wrapper) { event.preventDefault(); select({ kind: 'widget', path }); }
    });
    wrapper.draggable = true;
    wrapper.addEventListener('dragstart', event => {
      // Nested leaf drag events must not bubble into the enclosing container's drag handler.
      event.stopPropagation();
      if (event.target.closest('[contenteditable]:not([contenteditable="false"])')) { event.preventDefault(); return; }
      const location = widgetLocation(path); if (!location?.item || !event.dataTransfer) return;
      drag = { kind: 'widget', source: location.owner, item: location.item };
      event.dataTransfer.effectAllowed = 'move'; event.dataTransfer.setData('text/plain', 'live-widget');
    });
    wrapper.addEventListener('dragend', event => { event.stopPropagation(); drag = null; clearDropTargets(); });
    return wrapper;
  }

  function clearDropTargets() { canvas.querySelectorAll('.live-editor-drop-target').forEach(node => node.classList.remove('live-editor-drop-target')); }
  function bindColumnDrop(node, column) {
    const allowed = current => current?.kind === 'component'
      ? column.elements.length < (column.type === 'container' ? 12 : 20)
        && (column.type !== 'container' || current.type !== 'container') && elementCount() < 200
      : current?.kind === 'widget' && canTransfer(current.source, current.item, column);
    node.addEventListener('dragover', event => {
      if (!drag) return;
      event.stopPropagation(); clearDropTargets();
      if (!allowed(drag)) return;
      event.preventDefault(); node.classList.add('live-editor-drop-target');
      if (event.dataTransfer) event.dataTransfer.dropEffect = drag.kind === 'component' ? 'copy' : 'move';
    });
    node.addEventListener('dragleave', event => {
      if (!node.contains(event.relatedTarget)) node.classList.remove('live-editor-drop-target');
    });
    node.addEventListener('drop', event => {
      if (!drag) return;
      event.preventDefault(); event.stopPropagation(); const current = drag; drag = null;
      clearDropTargets();
      if (!allowed(current)) { announce('This component cannot be moved into that destination.'); return; }
      if (current.kind === 'component') change(() => addComponent(current.type, column));
      else if (current.kind === 'widget') change(() => transferWidget(current.source, current.item, column),
        'Component moved in the private draft.');
    });
  }
  function renderCanvas() {
    canvas.replaceChildren();
    canvas.classList.toggle('live-editor-empty-canvas', documentState.rows.length === 0);
    if (!documentState.rows.length) {
      const placeholder = el('div', null, 'live-editor-empty-layout');
      placeholder.append(el('strong', 'Build this page in the live editor'), el('span', 'Open Components or Sections to add the first section.'));
      canvas.append(placeholder); return;
    }
    documentState.rows.forEach((row, rowIndex) => {
      const rowNode = el('div', null, `structured-row vl-gap-${row.gap} vl-bg-${row.background || 'none'} vl-pad-${row.padding || 0}`);
      rowNode.dataset.liveRow = String(rowIndex); rowNode.tabIndex = 0;
      applyVisibility(rowNode, row);
      if (row.background_hex) rowNode.classList.add(`vl-custom-bg-${row.background_hex.slice(1)}`);
      if (row.global_background) rowNode.classList.add(`vl-global-bg-${row.global_background}`);
      if (row.background_gradient) rowNode.classList.add(`vl-gradient-${row.background_gradient.from.slice(1)}-${row.background_gradient.to.slice(1)}-${row.background_gradient.angle}`);
      if (row.vertical_align) rowNode.classList.add(`vl-vertical-${row.vertical_align}`);
      if (row.phone_order) rowNode.classList.add(`vl-phone-order-${row.phone_order}`);
      applyResponsive(rowNode, row, 'gap'); applyResponsive(rowNode, row, 'padding'); applyEffects(rowNode, row);
      if (row.background_asset_id) {
        const position = row.background_position || { x: 50, y: 50 };
        const background = el('img', null, `structured-row-background vl-fit-${row.background_fit || 'cover'} vl-opacity-${row.background_opacity ?? 100} vl-bg-x-${position.x} vl-bg-y-${position.y}`);
        background.src = `/admin/design/asset/${row.background_asset_id}`; background.alt = ''; background.loading = 'lazy'; background.decoding = 'async'; background.setAttribute('aria-hidden', 'true'); rowNode.append(background);
      }
      if (row.background_overlay) { const overlay = el('span', null, `structured-row-overlay vl-overlay-${row.background_overlay.color.slice(1)} vl-overlay-opacity-${row.background_overlay.opacity}`); overlay.setAttribute('aria-hidden', 'true'); rowNode.append(overlay); }
      row.columns.forEach((column, columnIndex) => {
        const columnNode = el('div', null, `structured-column vl-col-${column.width}`);
        columnNode.dataset.liveColumn = `${rowIndex}:${columnIndex}`; columnNode.tabIndex = 0; applyVisibility(columnNode, column);
        column.elements.forEach((item, itemIndex) => columnNode.append(renderElement(item, pathFor(rowIndex, columnIndex, [itemIndex]))));
        const drop = el('div', 'Drop a component here', 'live-editor-column-drop'); drop.setAttribute('aria-hidden', 'true'); columnNode.append(drop);
        bindColumnDrop(columnNode, column);
        columnNode.addEventListener('click', event => { if (event.target === columnNode || event.target === drop) { select({ kind: 'column', row: rowIndex, column: columnIndex }); event.stopPropagation(); } });
        rowNode.append(columnNode);
      });
      rowNode.addEventListener('click', event => { if (event.target === rowNode) select({ kind: 'row', row: rowIndex }); });
      canvas.append(rowNode);
    });
    window.AdultCoreVisualWidgets?.enhance(canvas);
  }

  function fieldControl(label, type, value, onChange, options = null) {
    const wrap = el('label', label);
    const input = type === 'select' ? el('select') : el('input');
    if (type === 'select') options.forEach(option => { const item = el('option', option); item.value = option; input.append(item); });
    else input.type = type;
    if (type === 'range') { input.min = '1'; input.max = '11'; }
    input.value = String(value ?? '');
    input.addEventListener('change', () => onChange(input.value));
    wrap.append(input); return wrap;
  }
  function actionBar(actions) {
    const bar = el('div', null, 'live-editor-structure-actions');
    actions.forEach(([label, action, disabled = false]) => { const node = button(label, action); node.disabled = disabled; bar.append(node); });
    return bar;
  }
  // Use only fields and ranges already accepted by VisualLayout. No CSS or HTML input.
  function appearanceGroup(title) {
    const group = el('fieldset', null, 'live-editor-appearance');
    group.append(el('legend', title));
    return group;
  }
  function appearanceChoice(group, label, key, value, choices, write) {
    const control = fieldControl(label, 'select', value, next => {
      if (!choices.includes(next)) return;
      change(() => write(next), 'Appearance change is private and unsaved.');
    }, choices);
    control.querySelector('select').dataset.liveAppearance = key;
    group.append(control);
  }
  function appearanceNumber(group, label, key, value, min, max, step, write) {
    const control = fieldControl(label, 'number', value, next => {
      const number = Number(next);
      if (next.trim() === '' || !Number.isFinite(number) || !Number.isInteger(number)
        || number < min || number > max || (number - min) % step !== 0) {
        renderInspector(); announce('Choose a whole number within the displayed limits.'); return;
      }
      change(() => write(number), 'Appearance change is private and unsaved.');
    });
    const input = control.querySelector('input');
    input.min = String(min); input.max = String(max); input.step = String(step);
    input.dataset.liveAppearance = key;
    group.append(control);
  }
  function responsiveOverride(group, item, key, label, fallback, min, max) {
    for (const [device, name] of [['tablet', 'Tablet'], ['phone', 'Phone']]) {
      const field = device + '_' + key;
      const inherited = !Object.hasOwn(item, field);
      appearanceNumber(group, name + ' ' + label + (inherited ? ' (inherited)' : ' (override)'),
        field, inherited ? fallback : item[field], min, max, 1, value => { item[field] = value; });
      const reset = button('Reset ' + name.toLowerCase() + ' ' + label, () => change(() => {
        delete item[field];
      }, 'Responsive override removed; desktop value inherited.'));
      reset.dataset.liveResetOverride = field;
      reset.disabled = inherited;
      group.append(reset);
    }
  }
  function rowResponsiveControls(row) {
    const group = appearanceGroup('Responsive section layout');
    responsiveOverride(group, row, 'gap', 'column gap (px)', row.gap, 0, 64);
    responsiveOverride(group, row, 'padding', 'section padding (px)', row.padding ?? 0, 0, 64);
    appearanceChoice(group, 'Phone column order', 'phone_order', row.phone_order ?? 'normal',
      ['normal', 'reverse'], value => { row.phone_order = value; });
    appearanceChoice(group, 'Vertical alignment', 'vertical_align', row.vertical_align ?? 'stretch',
      ['stretch', 'start', 'center', 'end'], value => { row.vertical_align = value; });
    return group;
  }
  function visibilityControls(item) {
    const group = appearanceGroup('Device visibility');
    for (const device of ['desktop', 'tablet', 'phone']) {
      const label = el('label', null, 'live-editor-visibility-option');
      const input = el('input'); input.type = 'checkbox';
      input.dataset.liveVisibility = device;
      input.checked = !(item.hidden_on || []).includes(device);
      input.addEventListener('change', () => change(() => {
        const hidden = new Set(item.hidden_on || []);
        if (input.checked) hidden.delete(device); else hidden.add(device);
        item.hidden_on = ['desktop', 'tablet', 'phone'].filter(value => hidden.has(value));
        if (!item.hidden_on.length) delete item.hidden_on;
      }, 'Device visibility change is private and unsaved.'));
      label.append(input, document.createTextNode('Show on ' + device));
      group.append(label);
    }
    return group;
  }
  function effectsControls(item) {
    const group = appearanceGroup('Visual effects');
    const defaults = { entrance: 'none', duration: 400, delay: 0, shadow: 'none', hover: 'none' };
    const current = { ...defaults, ...item.effects };
    const write = (key, value) => { item.effects = { ...current, [key]: value }; };
    for (const [label, key, choices] of [
      ['Entrance', 'entrance', ['none', 'fade', 'rise', 'zoom']],
      ['Shadow', 'shadow', ['none', 'soft', 'deep', 'glow']],
      ['Hover effect', 'hover', ['none', 'lift', 'grow']],
    ]) appearanceChoice(group, label, 'effects.' + key, current[key], choices, value => write(key, value));
    appearanceNumber(group, 'Duration (ms)', 'effects.duration', current.duration, 200, 800, 200, value => write('duration', value));
    appearanceNumber(group, 'Delay (ms)', 'effects.delay', current.delay, 0, 300, 100, value => write('delay', value));
    group.append(actionBar([['Reset effects', () => change(() => { delete item.effects; }), !item.effects]]));
    return group;
  }
  function widgetAppearance(item) {
    const group = appearanceGroup('Component appearance');
    const choice = (label, key, fallback, choices) => appearanceChoice(group, label, key, item[key] ?? fallback, choices, value => { item[key] = value; });
    const number = (label, key, fallback, min, max, step = 1) => appearanceNumber(group, label, key, item[key] ?? fallback, min, max, step, value => { item[key] = value; });
    if (item.type === 'text') {
      choice('Font family', 'font', 'inherit', ['inherit', 'sans', 'serif', 'mono']);
      choice('Text weight', 'weight', 'normal', ['normal', 'medium', 'bold']);
      choice('Heading', 'heading', 'body', ['body', 'h2', 'h3', 'h4']);
      choice('Palette color', 'color', 'inherit', ['inherit', 'white', 'ink', 'gold', 'rose', 'violet', 'muted']);
      appearanceChoice(group, 'Linked global color', 'global_color', item.global_color || 'none',
        ['none', 'primary', 'secondary', 'surface', 'text', 'accent'], value => {
          if (value === 'none') delete item.global_color; else item.global_color = value;
        });
      appearanceChoice(group, 'Linked global typography', 'global_text_style', item.global_text_style || 'none',
        ['none', 'body', 'heading', 'caption'], value => {
          if (value === 'none') delete item.global_text_style; else item.global_text_style = value;
        });
      responsiveOverride(group, item, 'size', 'text size (px)', item.size, 12, 96);
      const typography = { line_height: 14, letter_spacing: 0, style: 'normal', transform: 'none', decoration: 'none', ...item.typography };
      const write = (key, value) => { item.typography = { ...typography, [key]: value }; };
      appearanceNumber(group, 'Line height (tenths)', 'typography.line_height', typography.line_height, 10, 22, 1, value => write('line_height', value));
      appearanceNumber(group, 'Letter spacing', 'typography.letter_spacing', typography.letter_spacing, -2, 8, 1, value => write('letter_spacing', value));
      for (const [label, key, choices] of [
        ['Font style', 'style', ['normal', 'italic']],
        ['Text case', 'transform', ['none', 'uppercase', 'lowercase', 'capitalize']],
        ['Decoration', 'decoration', ['none', 'underline', 'line-through']],
      ]) appearanceChoice(group, label, 'typography.' + key, typography[key], choices, value => write(key, value));
      group.append(actionBar([['Reset typography', () => change(() => { delete item.typography; }), !item.typography],
        ['Use desktop size on all devices', () => change(() => { delete item.tablet_size; delete item.phone_size; }), item.tablet_size === undefined && item.phone_size === undefined]]));
    } else if (item.type === 'image') {
      responsiveOverride(group, item, 'width', 'image width (%)', item.width, 10, 100);
      number('Rotation (degrees)', 'rotation', 0, -180, 180);
      number('Horizontal offset (px)', 'offset_x', 0, -48, 48);
      number('Vertical offset (px)', 'offset_y', 0, -48, 48);
      number('Image layer', 'layer', 0, 0, 5);
      number('Corner radius (px)', 'radius', 0, 0, 48);
      group.append(actionBar([['Reset image appearance', () => change(() => {
        for (const key of ['tablet_width', 'phone_width', 'rotation', 'offset_x', 'offset_y', 'layer', 'radius']) delete item[key];
      })]]));
    } else if (item.type === 'button') {
      choice('Button style', 'variant', 'solid', ['solid', 'outline']);
    } else if (item.type === 'container') {
      choice('Container direction', 'direction', 'stack', ['stack', 'row', 'free']);
      choice('Background', 'background', 'none', ['none', 'ink', 'slate', 'plum', 'burgundy', 'ivory']);
      number('Gap (px)', 'gap', 12, 0, 64);
      number('Padding (px)', 'padding', 16, 0, 64);
      if (item.direction === 'free') number('Canvas height (px)', 'canvas_height', 360, 160, 800, 20);
    } else if (item.type === 'gallery') {
      number('Gallery columns', 'columns', 2, 1, 4);
      number('Gallery gap (px)', 'gap', 12, 0, 32);
    } else if (item.type === 'divider') {
      number('Divider width (%)', 'width', 100, 10, 100);
      number('Divider weight (px)', 'weight', 1, 1, 8);
      choice('Divider color', 'color', 'inherit', ['inherit', 'white', 'ink', 'gold', 'rose', 'violet', 'muted']);
    } else if (item.type === 'spacer') {
      number('Spacer height (px)', 'height', 24, 4, 160);
    }
    return group.children.length > 1 ? group : null;
  }
  function renderInspector() {
    fields.hidden = true; structureFields.hidden = true; empty.hidden = false;
    if (!selectionExists()) { selected = null; selectionLabel.textContent = 'No component selected'; empty.textContent = 'Click a section, column, or component on the page.'; return; }
    empty.hidden = true; structureFields.hidden = false; structureFields.replaceChildren();
    if (selected.kind === 'row') {
      const row = documentState.rows[selected.row]; selectionLabel.textContent = `Section ${selected.row + 1}`;
      structureFields.append(actionBar([
        ['Move up', () => change(() => { if (!move(documentState.rows, selected.row, -1)) return false; selected.row--; return true; }), selected.row === 0],
        ['Move down', () => change(() => { if (!move(documentState.rows, selected.row, 1)) return false; selected.row++; return true; }), selected.row === documentState.rows.length - 1],
        ['Duplicate', () => change(() => { if (documentState.rows.length >= 30) return false; documentState.rows.splice(selected.row + 1, 0, clone(row)); selected.row++; })],
        ['Delete', () => change(() => { documentState.rows.splice(selected.row, 1); selected = null; })],
      ]));
      structureFields.append(
        fieldControl('Column gap', 'number', row.gap, value => change(() => { row.gap = Math.max(0, Math.min(64, Number(value))); })),
        fieldControl('Section padding', 'number', row.padding || 0, value => change(() => { row.padding = Math.max(0, Math.min(64, Number(value))); })),
        fieldControl('Background', 'select', row.background || 'none', value => change(() => { row.background = value; }), ['none', 'ink', 'slate', 'plum', 'burgundy', 'ivory']),
        actionBar([['Use selected image as background', () => change(() => { const asset = selectedAsset(); if (!asset) { announce('Choose an image in Images first.'); return false; } row.background_asset_id = asset; })], ['Remove background image', () => change(() => { if (!row.background_asset_id) return false; delete row.background_asset_id; })]]),
      );
      const globalBackground=appearanceGroup('Linked global background');
      appearanceChoice(globalBackground, 'Palette role', 'global_background', row.global_background || 'none',
        ['none', 'primary', 'secondary', 'surface', 'text', 'accent'], value => {
          if (value === 'none') delete row.global_background; else row.global_background = value;
        });
      structureFields.append(globalBackground, rowResponsiveControls(row), visibilityControls(row), effectsControls(row));
    } else if (selected.kind === 'column') {
      const row = documentState.rows[selected.row], column = row.columns[selected.column];
      selectionLabel.textContent = `Section ${selected.row + 1} · Column ${selected.column + 1}`;
      structureFields.append(actionBar([
        ['Move left', () => change(() => { if (!move(row.columns, selected.column, -1)) return false; selected.column--; return true; }), selected.column === 0],
        ['Move right', () => change(() => { if (!move(row.columns, selected.column, 1)) return false; selected.column++; return true; }), selected.column === row.columns.length - 1],
        ['Split', () => change(() => { if (row.columns.length >= 6 || column.width < 2) return false; const width = Math.floor(column.width / 2); column.width -= width; row.columns.splice(selected.column + 1, 0, { width, elements: [] }); })],
        ['Merge', () => change(() => { if (row.columns.length === 1) return false; const targetIndex = selected.column === 0 ? 1 : selected.column - 1, target = row.columns[targetIndex]; if (target.elements.length + column.elements.length > 20) return false; target.width += column.width; target.elements.push(...column.elements); const mergedIndex = selected.column === 0 ? 0 : selected.column - 1; row.columns.splice(selected.column, 1); selected = { kind: 'column', row: selected.row, column: mergedIndex }; })],
      ]));
      structureFields.append(visibilityControls(column));
      if (selected.column < row.columns.length - 1) {
        const next = row.columns[selected.column + 1], total = column.width + next.width;
        structureFields.append(fieldControl('Column width (balanced to next column)', 'range', column.width, value => change(() => { const width = Math.max(1, Math.min(total - 1, Number(value))); next.width += column.width - width; column.width = width; })));
      }
    } else {
      const location = widgetLocation(selected.path), item = location.item;
      selectionLabel.textContent = `${labels[item.type] || item.type} · ${selected.path}`;
      structureFields.append(actionBar([
        ['Move up', () => change(() => { if (!move(location.owner.elements, location.index, -1)) return false; const parsed = parseWidgetPath(selected.path); parsed.widgets[parsed.widgets.length - 1]--; selected.path = pathFor(parsed.row, parsed.column, parsed.widgets); return true; }), location.index === 0],
        ['Move down', () => change(() => { if (!move(location.owner.elements, location.index, 1)) return false; const parsed = parseWidgetPath(selected.path); parsed.widgets[parsed.widgets.length - 1]++; selected.path = pathFor(parsed.row, parsed.column, parsed.widgets); return true; }), location.index === location.owner.elements.length - 1],
        ['Duplicate', () => change(() => { if (location.owner.elements.length >= 20 || elementCount() >= 200) return false; location.owner.elements.splice(location.index + 1, 0, clone(item)); })],
        ['Delete', () => change(() => { location.owner.elements.splice(location.index, 1); selected = null; })],
      ]));
      structureFields.append(transferControl(location));
      const appearance = widgetAppearance(item);
      if (appearance) structureFields.append(appearance);
      structureFields.append(visibilityControls(item), effectsControls(item));
      fields.hidden = false;
      setField('text', item.text, item.type === 'text'); setField('label', item.label, item.type === 'button');
      setField('target', item.target, item.type === 'button'); setField('alt', item.alt, item.type === 'image');
      setField('align', item.align ?? (item.type === 'image' ? 'center' : 'left'), ['text', 'button', 'image'].includes(item.type));
      setField('size', item.size, item.type === 'text'); setField('width', item.width, item.type === 'image');
      if (item.type === 'image') structureFields.append(actionBar([['Replace with selected image', () => change(() => { const asset = selectedAsset(); if (!asset) { announce('Choose an image in Images first.'); return false; } item.asset_id = asset; })]]));
    }
  }
  function setField(name, value, visible) {
    const control = fields.querySelector(`[data-live-field="${name}"]`); if (!control) return;
    control.closest('label').hidden = !visible;
    if (visible) {
      if (control.tagName === 'SELECT' && value && ![...control.options].some(option => option.value === String(value))) { const option = new Option(String(value), String(value)); option.dataset.liveTemporary = '1'; control.add(option); }
      control.value = value ?? '';
    }
  }
  function select(next, focus = false, fromLayers = false) {
    selected = next; setHistoryContext('layout'); revealSelectedLayer(); renderPanels();
    window.dispatchEvent(new CustomEvent('adultcore-live-layout-select'));
    document.querySelectorAll('.live-editor-selected').forEach(node => node.classList.remove('live-editor-selected'));
    const selector = selected?.kind === 'row' ? `[data-live-row="${selected.row}"]`
      : selected?.kind === 'column' ? `[data-live-column="${selected.row}:${selected.column}"]`
        : selected?.kind === 'widget' ? `[data-live-node="${CSS.escape(selected.path)}"]` : null;
    const node = selector ? canvas.querySelector(selector) : null;
    node?.classList.add('live-editor-selected');
    if (focus) node?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    if (mobileEditor.matches) {
      if (fromLayers) setMobilePanel('layers');
      else setMobilePanel(selected?.kind === 'widget' ? 'inspector' : null);
    }
  }

  function renderSections() {
    sectionList.replaceChildren();
    if (!documentState.rows.length) { sectionList.append(el('p', 'No private layout sections yet.', 'live-editor-workspace-empty')); return; }
    const list = el('ol', null, 'live-editor-section-list');
    documentState.rows.forEach((row, index) => {
      const item = el('li'), choose = button('', () => select({ kind: 'row', row: index }, true));
      choose.append(el('span', `Section ${index + 1}`), el('small', `${row.columns.length} column${row.columns.length === 1 ? '' : 's'}`)); item.append(choose); list.append(item);
    });
    sectionList.append(list);
  }
  const collapsedLayers = new WeakSet();
  function layerKey(next) {
    return next.kind === 'widget' ? 'widget:' + next.path
      : next.kind === 'column' ? 'column:' + next.row + ':' + next.column : 'row:' + next.row;
  }
  function layerPosition(next) {
    if (next.kind === 'row') return { items: documentState.rows, index: next.row };
    if (next.kind === 'column') return { items: documentState.rows[next.row]?.columns, index: next.column };
    const location = widgetLocation(next.path);
    return location?.item ? { items: location.owner.elements, index: location.index } : null;
  }
  function focusLayer(next, suffix = '') {
    const key = layerKey(next);
    const nodes = [...layerTree.querySelectorAll('[data-live-layer-key]')];
    const target = nodes.find(node => node.dataset.liveLayerKey === key + suffix && !node.disabled)
      || nodes.find(node => node.dataset.liveLayerKey === key);
    target?.focus({ preventScroll: true });
  }
  function reorderLayer(next, delta, suffix = '') {
    const position = layerPosition(next);
    if (!position?.items || !position.items[position.index] || ![-1, 1].includes(delta)
      || position.index + delta < 0 || position.index + delta >= position.items.length) return false;
    const moved = { ...next };
    if (next.kind === 'row') moved.row += delta;
    else if (next.kind === 'column') moved.column += delta;
    else {
      const parsed = parseWidgetPath(next.path);
      parsed.widgets[parsed.widgets.length - 1] += delta;
      moved.path = pathFor(parsed.row, parsed.column, parsed.widgets);
    }
    const changed = change(() => {
      if (!move(position.items, position.index, delta)) return false;
      selected = moved;
      return true;
    }, 'Layer reordered in the private draft.');
    if (changed) {
      if (mobileEditor.matches) setMobilePanel('layers');
      focusLayer(moved, suffix);
    }
    return changed;
  }
  function layerEntry(entry, choose, next, model, branch) {
    const key = layerKey(next);
    const active = !!selected && layerKey(selected) === key;
    choose.dataset.liveLayerKey = key;
    choose.setAttribute('aria-pressed', String(active));
    choose.addEventListener('keydown', event => {
      if (!event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
      const previous = next.kind === 'column' ? 'ArrowLeft' : 'ArrowUp';
      const following = next.kind === 'column' ? 'ArrowRight' : 'ArrowDown';
      if (event.key !== previous && event.key !== following) return;
      event.preventDefault(); event.stopPropagation();
      reorderLayer(next, event.key === previous ? -1 : 1);
    });
    const line = el('div', null, 'live-editor-layer-line');
    if (branch) {
      const collapsed = collapsedLayers.has(model);
      const toggle = button(collapsed ? '+' : '−', () => {
        if (collapsedLayers.has(model)) collapsedLayers.delete(model); else collapsedLayers.add(model);
        renderLayers(); focusLayer(next, ':toggle');
      }, (collapsed ? 'Expand ' : 'Collapse ') + choose.textContent);
      toggle.dataset.liveLayerKey = key + ':toggle';
      toggle.className = 'live-editor-layer-toggle';
      toggle.setAttribute('aria-expanded', String(!collapsed));
      branch.hidden = collapsed;
      line.append(toggle);
    }
    line.append(choose); entry.append(line);
    if (active) {
      const position = layerPosition(next);
      const actions = el('div', null, 'live-editor-layer-actions');
      const sideways = next.kind === 'column';
      const previous = button(sideways ? '←' : '↑', () => reorderLayer(next, -1, ':previous'), sideways ? 'Move selected column left' : 'Move selected layer up');
      const following = button(sideways ? '→' : '↓', () => reorderLayer(next, 1, ':following'), sideways ? 'Move selected column right' : 'Move selected layer down');
      previous.dataset.liveLayerKey = key + ':previous'; following.dataset.liveLayerKey = key + ':following';
      previous.disabled = !position?.items || position.index === 0;
      following.disabled = !position?.items || position.index === position.items.length - 1;
      actions.append(previous, following); entry.append(actions);
    }
    if (branch) entry.append(branch);
  }
  function revealSelectedLayer() {
    if (!selected) return;
    const location = selected.kind === 'widget' ? widgetLocation(selected.path) : selected;
    if (!location) return;
    const row = documentState.rows[location.row];
    if (selected.kind !== 'row' && row) collapsedLayers.delete(row);
    const column = row?.columns?.[location.column];
    if (selected.kind === 'widget' && column) {
      collapsedLayers.delete(column);
      if (location.widgets.length > 1 && location.owner) collapsedLayers.delete(location.owner);
    }
  }
  function renderLayers() {
    layerTree.replaceChildren();
    if (!documentState.rows.length) { layerTree.append(el('p', 'This draft has no sections. Open Components or Sections to add one.', 'live-editor-empty')); return; }
    const root = el('ol');
    const addWidgets = (list, owner, row, column, indexes = []) => owner.elements.forEach((item, index) => {
      const current = [...indexes, index], entry = el('li');
      const path = pathFor(row, column, current);
      const next = { kind: 'widget', path };
      const choose = button('', () => { select(next, true, true); focusLayer(next); });
      choose.append(el('span', widgetLabel(item)), el('small', item.type));
      let branch = null;
      if (item.type === 'container' && item.elements.length) { branch = el('ol'); addWidgets(branch, item, row, column, current); }
      layerEntry(entry, choose, next, item, branch);
      list.append(entry);
    });
    documentState.rows.forEach((row, rowIndex) => {
      const rowEntry = el('li'), nextRow = { kind: 'row', row: rowIndex };
      const rowButton = button('', () => { select(nextRow, true, true); focusLayer(nextRow); });
      rowButton.append(el('span', `Section ${rowIndex + 1}`), el('small', `${row.columns.length} columns`));
      const columns = el('ol');
      row.columns.forEach((column, columnIndex) => {
        const columnEntry = el('li'), nextColumn = { kind: 'column', row: rowIndex, column: columnIndex };
        const columnButton = button('', () => { select(nextColumn, true, true); focusLayer(nextColumn); });
        columnButton.append(el('span', `Column ${columnIndex + 1}`), el('small', `${column.width}/12`));
        let widgets = null;
        if (column.elements.length) { widgets = el('ol'); addWidgets(widgets, column, rowIndex, columnIndex); }
        layerEntry(columnEntry, columnButton, nextColumn, column, widgets);
        columns.append(columnEntry);
      });
      layerEntry(rowEntry, rowButton, nextRow, row, columns); root.append(rowEntry);
    });
    layerTree.append(root);
  }
  function renderPanels() { renderSections(); renderLayers(); renderInspector(); }
  function render() { if (selected && !selectionExists()) selected = null; renderCanvas(); renderPanels(); if (selected) select(selected); }

  editor.querySelectorAll('[data-live-workspace-tab]').forEach(item => item.addEventListener('click', () => activateWorkspace(item.dataset.liveWorkspaceTab)));
  editor.querySelectorAll('[data-live-add-columns]').forEach(item => item.addEventListener('click', () => change(() => {
    const count = Number(item.dataset.liveAddColumns); if (![1, 2, 3].includes(count) || documentState.rows.length >= 30) return false;
    documentState.rows.push({ columns: Array.from({ length: count }, (_, index) => ({ width: Math.floor(12 / count) + (index < 12 % count ? 1 : 0), elements: [] })), gap: 16, padding: 16 });
    selected = { kind: 'row', row: documentState.rows.length - 1 }; return true;
  })));
  const starterPanel = editor.querySelector('[data-live-page-starters]');
  if (starterPanel) {
    const select = starterPanel.querySelector('[data-live-starter-select]');
    const confirm = starterPanel.querySelector('[data-live-starter-confirm]');
    const apply = starterPanel.querySelector('[data-live-starter-apply]');
    const syncStarter = () => { apply.disabled = !select.value || !confirm.checked; };
    select.addEventListener('change', () => { confirm.checked = false; syncStarter(); });
    confirm.addEventListener('change', syncStarter);
    apply.addEventListener('click', () => {
      if (!select.value || !confirm.checked) return;
      if (autosaving || submitting) {
        announce('Wait for the current save before loading a starter layout.');
        return;
      }
      const option = select.selectedOptions[0];
      let starter;
      try { starter = JSON.parse(option.dataset.liveStarterLayout); }
      catch (_) { announce('The starter layout is unavailable.'); return; }
      if (starter?.version !== 1 || !Array.isArray(starter.rows) || !starter.rows.length) {
        announce('The starter layout is unavailable.');
        return;
      }
      confirm.checked = false;
      syncStarter();
      change(() => { documentState = starter; selected = null; }, 'Loaded '+option.textContent+' in the private canvas.');
    });
    syncStarter();
  }
  editor.querySelectorAll('[data-live-insert-section]').forEach(button => button.addEventListener('click', () => {
    let row;
    try { row = JSON.parse(button.dataset.liveInsertSection); } catch (_) { announce('Saved section is unavailable.'); return; }
    if (!row || !Array.isArray(row.columns) || row.columns.length < 1
      || row.columns.some(column => !Array.isArray(column.elements))) return;
    const count = row.columns.reduce((sum, column) => sum + column.elements.reduce((n, item) =>
      n + 1 + (item.type === 'container' ? item.elements.length : 0), 0), 0);
    const next = { ...documentState, rows: [...documentState.rows, row] };
    if (documentState.rows.length >= 30 || elementCount() + count > 200
      || encoder.encode(JSON.stringify(next)).length > 131072) {
      announce('This section exceeds the remaining layout capacity.'); return;
    }
    change(() => {
      documentState.rows.push(clone(row));
      selected = { kind: 'row', row: documentState.rows.length - 1 };
    }, 'Reusable section inserted as an independent private copy.');
  }));
  editor.querySelectorAll('.live-editor-page-details-form').forEach(form => form.addEventListener('submit', event => {
    const themeSave = editor.querySelector('[data-live-theme-save]');
    if (autosaving || autoStopped || externalFormsStale || submitting || snapshot() !== savedSnapshot || (themeSave && !themeSave.disabled)) {
      event.preventDefault(); announce('Save or reload private layout and artwork changes before managing pages.');
    }
  }));
  editor.querySelectorAll('.live-editor-history-form').forEach(form => form.addEventListener('submit', event => {
    if (autosaving || autoStopped || externalFormsStale || snapshot() !== savedSnapshot) {
      event.preventDefault();
      announce('Save or reload the private layout before restoring a saved revision.');
    }
  }));
  const importForm = editor.querySelector('.live-editor-recovery-import-form');
  const importFile = importForm?.querySelector('[data-live-recovery-file]');
  const importJson = importForm?.querySelector('[data-live-recovery-import-json]');
  const importStatus = importForm?.querySelector('[data-live-recovery-import-status]');
  const importConfirmation = importForm?.querySelector('[name="confirm_recovery_import"]');
  const importMessage = message => { if (importStatus) importStatus.textContent = message; };
  let importGeneration = 0, importReading = false;
  importJson?.addEventListener('input', () => {
    ++importGeneration; importReading = false;
    if (importConfirmation) importConfirmation.checked = false;
  });
  importFile?.addEventListener('change', async () => {
    const generation = ++importGeneration, file = importFile.files?.[0];
    if (!importJson) return;
    importJson.value = ''; importReading = false;
    if (importConfirmation) importConfirmation.checked = false;
    if (!file) { importMessage('No recovery file selected.'); return; }
    if (file.size < 1 || file.size > 131072) {
      importMessage('Choose a nonempty recovery JSON file no larger than 128 KiB.'); return;
    }
    importReading = true;
    try {
      const raw = await file.text();
      if (generation !== importGeneration) return;
      if (encoder.encode(raw).length > 131072) throw Error('File too large');
      importJson.value = raw;
      importMessage('File loaded locally. Review the current draft before confirming replacement.');
    } catch (_) {
      if (generation === importGeneration) importMessage('Unable to read this recovery file.');
    } finally {
      if (generation === importGeneration) importReading = false;
    }
  });
  importForm?.addEventListener('submit', event => {
    if (importReading || autosaving || autoStopped || externalFormsStale || submitting || snapshot() !== savedSnapshot) {
      event.preventDefault(); importMessage('Finish saving or reload the current private layout before importing.'); return;
    }
    if (!importConfirmation?.checked || !importJson || encoder.encode(importJson.value).length > 131072) {
      event.preventDefault(); importMessage('Confirm replacement and provide recovery JSON no larger than 128 KiB.'); return;
    }
    try {
      const candidate = JSON.parse(importJson.value);
      if (!candidate || candidate.version !== 1 || !Array.isArray(candidate.rows)) throw Error('Invalid layout');
    } catch (_) {
      event.preventDefault(); importMessage('Choose a valid layout recovery JSON file.'); return;
    }
    // Never put imported bytes in documentState or render them on the client.
    // The existing scoped draft endpoint validates every field before saving.
    clearTimeout(autosaveTimer); submitting = true;
  });
  editor.querySelectorAll('.live-editor-library-form').forEach(form => form.addEventListener('submit', event => {
    if (form.querySelector('[data-live-template-export]')) return;
    if (autosaving || autoStopped || externalFormsStale || snapshot() !== savedSnapshot) {
      event.preventDefault();
      announce('Save the private layout before submitting library changes.');
    }
    const expectedName = form.querySelector('[data-live-library-expected-name]');
    if (expectedName) expectedName.value = form.querySelector('select')?.selectedOptions[0]?.dataset.liveLibraryOriginal ?? '';
    const templateJson = form.querySelector('[data-live-template-json]');
    if (templateJson && !templateJson.value) event.preventDefault();
    if (form.querySelector('[data-live-replace-style-drafts]')) {
      const themeSave = editor.querySelector('[data-live-theme-save]');
      if (submitting || (themeSave && !themeSave.disabled)) {
        event.preventDefault();
        announce('Save or reload private layout and artwork changes before replacing the style drafts.');
      }
    }
  }));
  editor.querySelectorAll('[data-live-template-file]').forEach(fileInput => {
    const form = fileInput.form;
    const json = form.querySelector('[data-live-template-json]');
    const status = form.querySelector('[data-live-template-file-status]');
    const submit = form.querySelector('button[type="submit"]');
    const isBundle = json.hasAttribute('data-bundle');
    const label = isBundle ? 'Site design bundle' : 'Template';
    let fileGeneration = 0;
    fileInput.addEventListener('change', async () => {
      const generation = ++fileGeneration;
      const file = fileInput.files[0];
      submit.disabled = true;
      json.value = '';
      status.textContent = '';
      if (!file) return;
      if (file.size > Number(json.dataset.maxBytes)) {
        status.textContent = label + ' file exceeds the size limit.';
        return;
      }
      try {
        const raw = new TextDecoder('utf-8', {fatal:true}).decode(await file.arrayBuffer());
        const document = JSON.parse(raw);
        if (!document || document.version !== 1 || !Array.isArray(isBundle ? document.layouts : document.rows)) {
          throw Error('Invalid portable design file');
        }
        if (generation !== fileGeneration) return;
        json.value = raw;
        submit.disabled = false;
        status.textContent = label + ' file ready to import.';
      } catch (_) {
        if (generation === fileGeneration) status.textContent = 'Choose a valid ' + label.toLowerCase() + ' JSON file.';
      }
    });
  });
  const componentSearch = editor.querySelector('[data-live-component-search]');
  const componentClear = editor.querySelector('[data-live-component-clear]');
  const componentResults = editor.querySelector('[data-live-component-results]');
  const componentButtons = [...editor.querySelectorAll('[data-live-component]')];
  function filterComponents() {
    const query = (componentSearch?.value ?? '').slice(0, 80).trim().toLowerCase();
    const terms = query.split(/\s+/).filter(Boolean);
    let count = 0;
    for (const item of componentButtons) {
      const haystack = [item.dataset.liveComponent.replaceAll('_', ' '), item.querySelector('strong')?.textContent,
        item.dataset.liveComponentKeywords].join(' ').toLowerCase();
      const matches = terms.every(term => haystack.includes(term));
      item.hidden = !matches;
      if (matches) count++;
    }
    if (componentClear) componentClear.disabled = !componentSearch?.value;
    if (componentResults) componentResults.textContent = count
      ? count + (count === 1 ? ' component available.' : ' components available.')
      : 'No matching components. Try another term or clear search.';
  }
  componentSearch?.addEventListener('input', filterComponents);
  componentSearch?.addEventListener('search', filterComponents);
  componentClear?.addEventListener('click', () => {
    if (!componentSearch) return;
    componentSearch.value = ''; filterComponents(); componentSearch.focus();
  });
  filterComponents();
  componentButtons.forEach(item => {
    item.addEventListener('click', () => { if (!item.hidden) change(() => addComponent(item.dataset.liveComponent)); });
    item.addEventListener('dragstart', event => { if (item.hidden) { event.preventDefault(); return; } drag = { kind: 'component', type: item.dataset.liveComponent }; event.dataTransfer.effectAllowed = 'copy'; event.dataTransfer.setData('text/plain', 'live-component'); });
    item.addEventListener('dragend', () => { drag = null; clearDropTargets(); });
  });
  fields.querySelectorAll('[data-live-field]').forEach(control => {
    control.addEventListener('focus', () => { directSnapshot = snapshot(); });
    control.addEventListener('input', () => {
      if (selected?.kind !== 'widget') return;
      const item = widgetLocation(selected.path)?.item, key = control.dataset.liveField; if (!item) return;
      const limits = { text: 4000, label: 120, target: 500, alt: 240 };
      const value = ['width', 'size'].includes(key) ? Number(control.value) : boundedText(control.value, limits[key] || 500);
      if (item[key] === value) return;
      if (directSnapshot !== null) { remember(directSnapshot); directSnapshot = null; }
      item[key] = value; sync('Inspector change is private and unsaved.'); renderCanvas(); select(selected);
    });
  });
  undoButton.addEventListener('click', () => {
    if (historyTarget('undo') === 'theme') { const target = themeHistoryButton('undo'); if (target && !target.disabled) target.click(); return; }
    if (!undo.length) return;
    redo.push({ snapshot: snapshot(), order: nextHistoryOrder() });
    documentState = JSON.parse(undo.pop().snapshot); selected = null; sync('Undid the last private layout change.'); updateHistory(); render();
  });
  redoButton.addEventListener('click', () => {
    if (historyTarget('redo') === 'theme') { const target = themeHistoryButton('redo'); if (target && !target.disabled) target.click(); return; }
    if (!redo.length) return;
    undo.push({ snapshot: snapshot(), order: nextHistoryOrder() });
    documentState = JSON.parse(redo.pop().snapshot); selected = null; sync('Redid the private layout change.'); updateHistory(); render();
  });
  editor.querySelectorAll('[data-live-device]').forEach(item => item.addEventListener('click', () => {
    const device = item.dataset.liveDevice; document.body.dataset.liveDevice = device;
    editor.querySelectorAll('[data-live-device]').forEach(option => option.setAttribute('aria-pressed', String(option === item)));
    announce(`${device[0].toUpperCase() + device.slice(1)} page preview.`);
  }));
  editor.querySelector('[data-live-preview]')?.addEventListener('click', event => {
    const active = document.body.classList.toggle('live-editor-previewing'); event.currentTarget.setAttribute('aria-pressed', String(active)); event.currentTarget.textContent = active ? 'Return to editing' : 'Preview';
  });
  editor.querySelectorAll('[data-live-collapse]').forEach(item => item.addEventListener('click', () => {
    if (mobileEditor.matches) { setMobilePanel(null); return; }
    document.body.classList.toggle(`live-editor-hide-${item.dataset.liveCollapse}`);
  }));
  editor.querySelectorAll('[data-live-mobile-panel]').forEach(item => item.addEventListener('click', () => {
    const panel = item.dataset.liveMobilePanel; setMobilePanel(document.body.classList.contains(`live-editor-mobile-${panel}`) ? null : panel);
  }));
  window.addEventListener('keydown', event => {
    if (event.key === 'Escape' && mobileEditor.matches) setMobilePanel(null);
    if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.isComposing && !event.target.closest('input,textarea,select,[contenteditable=true]')) {
      const key = event.key.toLowerCase(), action = key === 'z' ? (event.shiftKey ? redoButton : undoButton) : key === 'y' ? redoButton : null;
      if (action && !action.disabled) { event.preventDefault(); action.click(); }
    }
  });
  window.addEventListener('resize', syncToolbarHeight);
  window.addEventListener('adultcore-live-theme-history-updated', event => {
    themeOrders.undo = Number.isSafeInteger(event.detail?.undo) ? event.detail.undo : 0;
    themeOrders.redo = Number.isSafeInteger(event.detail?.redo) ? event.detail.redo : 0;
    updateHistory();
  });
  window.addEventListener('adultcore-live-clear-layout-redo', () => { redo.length = 0; updateHistory(); });
  window.addEventListener('adultcore-live-theme-select', () => {
    setHistoryContext('theme');
    selected = null;
    canvas.querySelectorAll('.live-editor-selected').forEach(node => node.classList.remove('live-editor-selected'));
    renderPanels();
    if (mobileEditor.matches) setMobilePanel('inspector');
  });
  if (typeof ResizeObserver !== 'undefined' && toolbar) new ResizeObserver(syncToolbarHeight).observe(toolbar);
  if (typeof mobileEditor.addEventListener === 'function') mobileEditor.addEventListener('change', () => { setMobilePanel(null); syncToolbarHeight(); });
  draftForm?.addEventListener('submit', event => {
    if (autosaving || autoStopped) {event.preventDefault(); announce('Resolve the outstanding autosave before saving.'); return;}
    clearTimeout(autosaveTimer); submitting = true; jsonField.value = snapshot(); dirty = false;
  });
  document.getElementById('live-editor-publish')?.addEventListener('submit', event => { if (!dirty && !autosaving && !autoStopped && !externalFormsStale) return; event.preventDefault(); announce('Save and reload the private draft before publishing it.'); });
  window.addEventListener('beforeunload', event => { if (!dirty && !autosaving && !autoStopped) return; event.preventDefault(); event.returnValue = ''; });

  const result = new URLSearchParams(location.search).get('result');
  if (result === 'layout-saved') announce('Private draft saved. The live website is unchanged.');
  if (result === 'layout-published') announce('Saved layout published to the live website.');
  if (result === 'layout-restored') {
    const history = editor.querySelector('[data-live-layout-history]');
    if (history) history.open = true;
    announce('Earlier layout restored as a new private draft. Public content is unchanged.');
  }
  setupAssetLibrary();
  if (result === 'template-updated' || result === 'section-updated' || result === 'bundle-imported') {
    activateWorkspace(result === 'section-updated' ? 'sections' : 'templates');
    announce(result === 'bundle-imported'
      ? 'Site design imported to private templates and style drafts.'
      : 'Private library action completed. Public content remains unchanged.');
    if (mobileEditor.matches) setMobilePanel('layers');
  } else if (editor.querySelector('[data-live-seo-workspace]')) {
    activateWorkspace('pages'); announce('Private page SEO draft. Save and explicitly publish metadata independently.');
    if (mobileEditor.matches) setMobilePanel('layers');
  } else if (editor.querySelector('[data-live-navigation-workspace]')) {
    activateWorkspace('styles'); announce('Private navigation preview. Save the menu to refresh the actual header; publish separately.');
    if (mobileEditor.matches) setMobilePanel('layers');
  } else if (['colors-updated', 'styles-updated', 'brand-style-applied'].includes(result)) {
    activateWorkspace('styles'); announce('Global style action completed. The editor previews saved private style drafts.');
  } else activateWorkspace('layers');
  syncToolbarHeight(); updateHistory(); render();
})();
