(() => {
  'use strict';

  const editor = document.querySelector('[data-live-page-editor]');
  const canvas = document.querySelector('[data-live-layout-canvas]');
  const jsonField = editor?.querySelector('[data-live-layout-json]');
  if (!editor || !jsonField) return;

  let documentState;
  try { documentState = JSON.parse(jsonField.value); } catch (_) { return; }
  let selected = null;
  let dirty = false;
  const undo = [];
  const redo = [];
  const status = editor.querySelector('[data-live-status]');
  const undoButton = editor.querySelector('[data-live-undo]');
  const redoButton = editor.querySelector('[data-live-redo]');
  const fields = editor.querySelector('[data-live-fields]');
  const empty = editor.querySelector('[data-live-empty]');
  const label = editor.querySelector('[data-live-selection-label]');
  const toolbar = editor.querySelector('.live-editor-toolbar');
  const mobileEditor = window.matchMedia('(max-width: 760px)');

  const snapshot = () => JSON.stringify(documentState);
  const updateHistory = () => {
    undoButton.disabled = undo.length === 0;
    redoButton.disabled = redo.length === 0;
  };
  const announce = message => { if (status) status.textContent = message; };
  const remember = () => {
    const value = snapshot();
    if (undo[undo.length - 1] !== value) undo.push(value);
    if (undo.length > 80) undo.shift();
    redo.length = 0;
    updateHistory();
  };
  const changed = message => {
    dirty = true;
    jsonField.value = snapshot();
    announce(message || 'Unsaved private changes.');
  };
  const elementAt = path => {
    const [row, column, element] = path.split(':').map(Number);
    return documentState.rows?.[row]?.columns?.[column]?.elements?.[element] || null;
  };
  const nodeAt = path => canvas?.querySelector(`[data-live-node="${path}"]`) || null;
  const encoder = new TextEncoder();
  const boundedText = (value, limit) => {
    let result = '';
    for (const character of value) {
      if (encoder.encode(result + character).length > limit) break;
      result += character;
    }
    return result;
  };

  function setMobilePanel(panel = null) {
    document.body.classList.remove('live-editor-mobile-layers', 'live-editor-mobile-inspector');
    if (panel) document.body.classList.add(`live-editor-mobile-${panel}`);
    editor.querySelectorAll('[data-live-mobile-panel]').forEach(item => item.setAttribute(
      'aria-pressed', String(item.dataset.liveMobilePanel === panel),
    ));
  }

  function syncToolbarHeight() {
    if (!toolbar || !mobileEditor.matches) {
      document.body.style.removeProperty('--live-toolbar');
      return;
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
    editor.querySelectorAll('[data-live-workspace-tab]').forEach(button => {
      const active = button.dataset.liveWorkspaceTab === panel;
      button.classList.toggle('is-active', active);
      button.setAttribute('aria-selected', String(active));
    });
  }

  function clearSelection() {
    document.querySelectorAll('.live-editor-selected').forEach(node => node.classList.remove('live-editor-selected'));
  }

  function setField(name, value, visible) {
    const control = fields?.querySelector(`[data-live-field="${name}"]`);
    if (!control) return;
    control.closest('label').hidden = !visible;
    if (visible) {
      if (control.tagName === 'SELECT' && value && ![...control.options].some(option => option.value === String(value))) {
        const option = new Option(String(value), String(value));
        option.dataset.liveTemporary = '1'; control.add(option);
      }
      control.value = value ?? '';
    }
  }

  function select(path, focus = false) {
    const element = elementAt(path);
    const node = nodeAt(path);
    if (!element || !node) return;
    selected = path;
    clearSelection();
    node.classList.add('live-editor-selected');
    fields.hidden = false;
    empty.hidden = true;
    label.textContent = `${element.type} · ${path}`;
    setField('text', element.text, element.type === 'text');
    setField('label', element.label, element.type === 'button');
    setField('target', element.target, element.type === 'button');
    setField('alt', element.alt, element.type === 'image');
    setField('align', element.align, ['text', 'button', 'image'].includes(element.type));
    setField('size', element.size, element.type === 'text');
    setField('width', String(element.width ?? ''), element.type === 'image');
    if (focus) node.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function replaceClass(node, prefix, value) {
    [...node.classList].filter(name => name.startsWith(prefix)).forEach(name => node.classList.remove(name));
    if (value !== undefined && value !== null && value !== '') node.classList.add(prefix + value);
  }

  function project(path) {
    const element = elementAt(path);
    const node = nodeAt(path);
    if (!element || !node) return;
    if (element.type === 'text') {
      const target = node.querySelector('.structured-text');
      if (target) {
        target.textContent = element.text;
        replaceClass(target, 'vl-align-', element.align);
        replaceClass(target, 'vl-font-', element.size);
      }
    } else if (element.type === 'button') {
      const target = node.querySelector('.structured-button');
      if (target) target.textContent = element.label;
      const align = node.querySelector('[class*="vl-align-"]');
      if (align) replaceClass(align, 'vl-align-', element.align);
    } else if (element.type === 'image') {
      const target = node.querySelector('.structured-image');
      if (target) {
        target.alt = element.alt;
        replaceClass(target, 'vl-width-', element.width);
        replaceClass(target, 'vl-image-', element.align);
      }
    }
  }

  canvas?.querySelectorAll('[data-live-node]').forEach(node => {
    const path = node.dataset.liveNode;
    const type = node.dataset.liveType;
    const direct = type === 'text' ? node.querySelector('.structured-text')
      : type === 'button' ? node.querySelector('.structured-button') : null;
    if (direct) {
      direct.setAttribute('contenteditable', 'plaintext-only');
      direct.setAttribute('spellcheck', 'true');
      direct.setAttribute('aria-label', `Edit ${type} directly`);
      direct.addEventListener('focus', () => { remember(); select(path); });
      direct.addEventListener('input', () => {
        const element = elementAt(path);
        if (!element) return;
        if (type === 'text') element.text = boundedText(direct.textContent, 4000);
        else element.label = boundedText(direct.textContent, 120);
        select(path);
        changed('Direct edit is private and unsaved.');
      });
    }
    node.addEventListener('click', event => {
      if (event.target.closest('a')) event.preventDefault();
      select(path);
      event.stopPropagation();
    });
    node.addEventListener('keydown', event => {
      if ((event.key === 'Enter' || event.key === ' ') && event.target === node) {
        event.preventDefault(); select(path);
      }
    });
  });

  editor.querySelectorAll('[data-live-select]').forEach(button => button.addEventListener('click', () => {
    select(button.dataset.liveSelect, true);
    if (mobileEditor.matches) setMobilePanel('inspector');
  }));
  editor.querySelectorAll('[data-live-select-row]').forEach(button => button.addEventListener('click', () => {
    clearSelection();
    const node = canvas?.querySelector(`[data-live-row="${button.dataset.liveSelectRow}"]`);
    node?.classList.add('live-editor-selected'); node?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    label.textContent = `Section ${Number(button.dataset.liveSelectRow) + 1}`;
    fields.hidden = true; empty.hidden = false; empty.textContent = 'Use the structural builder for section layout and background controls.';
    if (mobileEditor.matches) setMobilePanel(null);
  }));
  editor.querySelectorAll('[data-live-select-column]').forEach(button => button.addEventListener('click', () => {
    clearSelection();
    const node = canvas?.querySelector(`[data-live-column="${button.dataset.liveSelectColumn}"]`);
    node?.classList.add('live-editor-selected'); node?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    label.textContent = `Column ${button.dataset.liveSelectColumn}`;
    fields.hidden = true; empty.hidden = false; empty.textContent = 'Use the structural builder to resize or reorder columns.';
    if (mobileEditor.matches) setMobilePanel(null);
  }));

  editor.querySelectorAll('[data-live-workspace-tab]').forEach(button => button.addEventListener('click', () => {
    activateWorkspace(button.dataset.liveWorkspaceTab);
  }));

  fields?.querySelectorAll('[data-live-field]').forEach(control => {
    control.addEventListener('focus', remember);
    control.addEventListener('input', () => {
      if (!selected) return;
      const element = elementAt(selected);
      const key = control.dataset.liveField;
      if (!element) return;
      const byteLimits = { text: 4000, label: 120, target: 500, alt: 240 };
      element[key] = (key === 'width' || key === 'size') ? Number(control.value)
        : boundedText(control.value, byteLimits[key] || 500);
      if (typeof element[key] === 'string' && control.value !== element[key]) control.value = element[key];
      project(selected);
      changed('Inspector change is private and unsaved.');
    });
  });

  undoButton?.addEventListener('click', () => {
    if (!undo.length) return;
    redo.push(snapshot());
    documentState = JSON.parse(undo.pop());
    if (selected) { project(selected); select(selected); }
    changed('Undid the last private change.'); updateHistory();
  });
  redoButton?.addEventListener('click', () => {
    if (!redo.length) return;
    undo.push(snapshot());
    documentState = JSON.parse(redo.pop());
    if (selected) { project(selected); select(selected); }
    changed('Redid the private change.'); updateHistory();
  });

  editor.querySelectorAll('[data-live-device]').forEach(button => button.addEventListener('click', () => {
    const device = button.dataset.liveDevice;
    document.body.dataset.liveDevice = device;
    editor.querySelectorAll('[data-live-device]').forEach(item => item.setAttribute('aria-pressed', String(item === button)));
    announce(`${device[0].toUpperCase() + device.slice(1)} page preview.`);
  }));
  editor.querySelector('[data-live-preview]')?.addEventListener('click', event => {
    const active = document.body.classList.toggle('live-editor-previewing');
    event.currentTarget.setAttribute('aria-pressed', String(active));
    event.currentTarget.textContent = active ? 'Return to editing' : 'Preview';
  });
  editor.querySelectorAll('[data-live-collapse]').forEach(button => button.addEventListener('click', () => {
    if (mobileEditor.matches) { setMobilePanel(null); return; }
    document.body.classList.toggle(`live-editor-hide-${button.dataset.liveCollapse}`);
  }));
  editor.querySelectorAll('[data-live-mobile-panel]').forEach(button => button.addEventListener('click', () => {
    const panel = button.dataset.liveMobilePanel;
    setMobilePanel(document.body.classList.contains(`live-editor-mobile-${panel}`) ? null : panel);
  }));
  window.addEventListener('keydown', event => {
    if (event.key === 'Escape' && mobileEditor.matches) setMobilePanel(null);
  });
  window.addEventListener('resize', syncToolbarHeight);
  if (typeof ResizeObserver !== 'undefined' && toolbar) new ResizeObserver(syncToolbarHeight).observe(toolbar);
  if (typeof mobileEditor.addEventListener === 'function') mobileEditor.addEventListener('change', () => {
    setMobilePanel(null); syncToolbarHeight();
  });

  document.getElementById('live-editor-save')?.addEventListener('submit', () => {
    jsonField.value = snapshot(); dirty = false;
  });
  document.getElementById('live-editor-publish')?.addEventListener('submit', event => {
    if (!dirty) return;
    event.preventDefault();
    announce('Save the private draft before publishing it.');
  });
  window.addEventListener('beforeunload', event => {
    if (!dirty) return;
    event.preventDefault(); event.returnValue = '';
  });

  const result = new URLSearchParams(location.search).get('result');
  if (result === 'layout-saved') announce('Private draft saved. The live website is unchanged.');
  if (result === 'layout-published') announce('Saved layout published to the live website.');
  activateWorkspace('layers');
  syncToolbarHeight();
  updateHistory();
})();
