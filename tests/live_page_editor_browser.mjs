import {copyFileSync,mkdtempSync,rmSync,writeFileSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath,pathToFileURL} from 'node:url';

const directory=mkdtempSync(join(tmpdir(),'adult-core-live-editor-'));
try{
    copyFileSync(fileURLToPath(new URL('../public/assets/live-page-editor.js',import.meta.url)),join(directory,'editor.js'));
    copyFileSync(fileURLToPath(new URL('../public/assets/visual-widgets.js',import.meta.url)),join(directory,'widgets.js'));
    copyFileSync(fileURLToPath(new URL('../public/assets/style.css',import.meta.url)),join(directory,'style.css'));
    const layout={version:1,rows:[{columns:[{width:6,elements:[{type:'text',text:'Live heading',size:40,align:'left',font:'serif',color:'gold',weight:'bold',tablet_size:32,phone_size:24,typography:{line_height:140,letter_spacing:-1,style:'italic',transform:'none',decoration:'none'}}]},{width:6,elements:[]}],gap:16,padding:16,background:'ink',tablet_gap:12,phone_gap:8,effects:{entrance:'fade',duration:400,delay:100,shadow:'soft',hover:'none'}}]};
    const componentTypes=['text','image','button','gallery','divider','spacer','tabs','carousel','member_links','benefits','accordion','callout','container'];
    const starterData=JSON.stringify(layout).replace('Live heading','Starter heading').replaceAll('"','&quot;');
    const tabs=['pages','components','sections','layers','images','themes','templates','styles'];
    const tabMarkup=tabs.map(name=>`<button type="button" data-live-workspace-tab="${name}">${name}</button>`).join('');
    const panels=tabs.map(name=>name==='components'
        ?`<section data-live-workspace-panel="components" hidden>${componentTypes.map(type=>`<button type="button" draggable="true" data-live-component="${type}">${type}</button>`).join('')}</section>`
        :name==='sections'?`<section data-live-workspace-panel="sections" hidden><button type="button" data-live-add-columns="2">two columns</button><div data-live-section-list></div></section>`
        :name==='layers'?`<section data-live-workspace-panel="layers"><nav data-live-layer-tree></nav></section>`
        :name==='templates'?'<section data-live-workspace-panel="templates" hidden>'
            +'<form id="rename-template" class="live-editor-library-form"><select><option value="1">First</option><option value="2" data-live-library-original="Café &amp; ivory">Second</option></select><input type="hidden" data-live-library-expected-name></form>'
            +'<form id="export-template" class="live-editor-library-form"><input type="hidden" data-live-template-export></form>'
            +'<form id="import-template" class="live-editor-library-form"><input type="file" data-live-template-file><input type="hidden" data-live-template-json data-max-bytes="131072"><output data-live-template-file-status></output><button type="submit" disabled>Import</button></form>'
            +'<form id="import-bundle" class="live-editor-library-form"><input type="hidden" data-live-replace-style-drafts><input type="file" data-live-template-file><input type="hidden" data-live-template-json data-bundle data-max-bytes="1048576"><output data-live-template-file-status></output><button type="submit" disabled>Import site design</button></form>'
            +'<details data-live-page-starters><select data-live-starter-select><option value="">Choose</option><option value="start" data-live-starter-layout="'+starterData+'">Starter</option></select><input type="checkbox" data-live-starter-confirm><button type="button" data-live-starter-apply disabled>Load starter layout</button></details></section>'
        :name==='styles'?'<section data-live-workspace-panel="styles" hidden><form id="brand-style" class="live-editor-library-form"><input type="hidden" data-live-replace-style-drafts></form><button type="button" data-live-theme-save disabled>Save artwork</button></section>'
        :name==='images'?`<section data-live-workspace-panel="images" data-live-media-pagination data-live-media-next-before="42" hidden><input type="search" data-live-asset-search><select data-live-asset-format><option value="">All formats</option><option value="image/png">PNG</option><option value="image/jpeg">JPEG</option></select><select data-live-asset-picker><option value="">Choose an image</option><option value="42" data-live-asset-mime="image/png" data-live-asset-public="no">Image #42 · png · Private</option><option value="43" data-live-asset-mime="image/jpeg" data-live-asset-public="yes">Image #43 · jpeg · Public-safe</option></select><p data-live-asset-results></p><img data-live-asset-preview hidden><div data-live-media-page-controls hidden><button type="button" data-live-media-newer disabled>Newer</button><button type="button" data-live-media-older disabled>Older</button><p data-live-media-page-status></p></div></section>`
        :`<section data-live-workspace-panel="${name}" hidden></section>`).join('');
    writeFileSync(join(directory,'index.html'),`<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none';script-src 'self';style-src 'self';img-src 'self'"><link rel="stylesheet" href="style.css"></head><body class="live-page-editor-active"><div class="site-frame"><main class="frontend-edit-main"><section class="structured-layout site-container live-editable-layout" data-live-layout-canvas></section></main></div>
<div data-live-page-editor><header class="live-editor-toolbar"><button type="button" data-live-mobile-panel="layers">Layers</button><button type="button" data-live-mobile-panel="inspector">Properties</button><button type="button" data-live-device="desktop">Desktop</button><button type="button" data-live-device="phone">Mobile</button><button type="button" data-live-undo>Undo</button><button type="button" data-live-redo>Redo</button><button type="button" data-live-preview>Preview</button></header>
<aside class="live-editor-layers">${tabMarkup}${panels}</aside><aside class="live-editor-inspector"><span data-live-selection-label></span><div data-live-empty></div><div data-live-structure-fields hidden></div><div data-live-fields hidden>
<label>Text<textarea data-live-field="text"></textarea></label><label>Label<input data-live-field="label"></label><label>Target<select data-live-field="target"><option value="/join">Join</option></select></label><label>Alt<input data-live-field="alt"></label><label>Align<select data-live-field="align"><option>left</option><option>center</option><option>right</option></select></label><label>Size<input data-live-field="size"></label><label>Width<input data-live-field="width"></label></div></aside>
<form id="live-editor-save"><textarea data-live-layout-json>${JSON.stringify(layout)}</textarea></form><form id="live-editor-publish"></form><output data-live-status></output></div><output id="result">NOT RUN</output><script src="widgets.js"></script><script src="editor.js"></script><script src="assertions.js"></script></body></html>`);
    writeFileSync(join(directory,'assertions.js'),`(async()=>{const q=s=>document.querySelector(s),qa=s=>[...document.querySelectorAll(s)],check=(value,message)=>{if(!value)throw Error(message);};const doc=()=>JSON.parse(q('[data-live-layout-json]').value);const clickText=(scope,text)=>{const item=[...scope.querySelectorAll('button')].find(button=>button.textContent===text);if(!item)throw Error('Missing button '+text);item.click();};try{
check(q('[data-live-layout-canvas] [data-live-row="0"]'),'actual canvas rendered');
const initialLibraryLayout=q('[data-live-layout-json]').value;
const starterSelect=q('[data-live-starter-select]'),starterConfirm=q('[data-live-starter-confirm]'),starterApply=q('[data-live-starter-apply]');
starterSelect.value='start';starterSelect.dispatchEvent(new Event('change'));
check(starterApply.disabled,'starter replacement requires acknowledgement');
starterConfirm.click();starterApply.click();
check(starterApply.disabled&&q('[data-live-layout-canvas]').textContent.includes('Starter heading'),'confirmed starter updates the canvas and clears confirmation');
q('[data-live-undo]').click();
check(q('[data-live-layout-json]').value===initialLibraryLayout,'starter replacement participates in the existing layout history');
const renameTemplate=q('#rename-template'),templateFile=q('[data-live-template-file]'),templateJson=q('[data-live-template-json]');
const importTemplate=q('#import-template'),importButton=importTemplate.querySelector('button'),templateFileStatus=q('[data-live-template-file-status]');
const submit=form=>form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
renameTemplate.querySelector('select').value='2';
check(submit(renameTemplate)&&q('[data-live-library-expected-name]').value==='Café & ivory','rename submits the selected exact original name');
check(!submit(importTemplate),'empty import cannot submit');
const chooseTemplateFile=file=>{const files=new DataTransfer();files.items.add(file);templateFile.files=files.files;templateFile.dispatchEvent(new Event('change'));};
chooseTemplateFile(new File([new Uint8Array(131073)],'too-large.json'));
check(importButton.disabled&&templateJson.value===''&&templateFileStatus.textContent.includes('size limit'),'oversized file cannot submit');
chooseTemplateFile(new File([initialLibraryLayout],'layout.json',{type:'application/json'}));
for(let i=0;i<40&&importButton.disabled;i++)await new Promise(resolve=>setTimeout(resolve,25));
check(!importButton.disabled&&templateJson.value===initialLibraryLayout&&q('[data-live-layout-json]').value===initialLibraryLayout,'bounded file import waits for server acceptance without changing the layout');
const bundleForm=q('#import-bundle'),bundleFile=bundleForm.querySelector('[type="file"]'),bundleButton=bundleForm.querySelector('button');
const chooseBundle=async raw=>{
    const files=new DataTransfer();files.items.add(new File([raw],'bundle.json'));bundleFile.files=files.files;
    // Virtual time may advance before a real Blob read completes in headless Chromium.
    // Installed browser acceptance exercises the native Blob read as well as the server.
    bundleFile.files[0].arrayBuffer=async()=>new TextEncoder().encode(raw).buffer;
    bundleFile.dispatchEvent(new Event('change'));
    await Promise.resolve();
};
const bundleStatus=bundleForm.querySelector('output');
await chooseBundle(initialLibraryLayout);
check(bundleButton.disabled&&bundleStatus.textContent.includes('valid'),'site bundle input rejects page template JSON');
const bundleJson=JSON.stringify({version:1,layouts:[],colors:{},text_styles:{}});
await chooseBundle(bundleJson);
check(!bundleButton.disabled&&bundleForm.querySelector('[data-live-template-json]').value===bundleJson&&submit(bundleForm),'site bundle passes raw JSON to the server validation form');
const recipeForm=q('#brand-style'),artworkSave=q('[data-live-theme-save]');
check(submit(recipeForm),'saved layout and artwork allow recipe submission');
artworkSave.disabled=false;
check(!submit(recipeForm)&&!submit(bundleForm),'unsaved artwork blocks replacement of private style drafts');
artworkSave.disabled=true;
check(q('[data-live-row="0"].vl-tablet_gap-12.vl-phone_gap-8.vl-entrance-fade.vl-shadow-soft')&&q('.structured-text.vl-family-serif.vl-color-gold.vl-weight-bold.vl-tablet_size-32.vl-phone_size-24.vl-tracking-n1'),'existing responsive and typography presentation survives client projection');
check(qa('[data-live-layer-tree] [data-live-node]').length===0&&q('[data-live-layer-tree]').textContent.includes('Live heading'),'layer tree mirrors rendered text');
q('[data-live-workspace-tab="components"]').click();q('[data-live-component="button"]').click();
check(submit(q('#export-template'))&&!submit(importTemplate)&&!submit(bundleForm)&&!submit(recipeForm),'unsaved changes allow export and block library mutations');
check(doc().rows[0].columns[0].elements[1].type==='button','component click adds to real selected/default column');
check(qa('[data-live-layout-canvas] [data-live-node]').length===2,'component addition re-renders actual canvas');
q('[data-live-workspace-tab="sections"]').click();q('[data-live-add-columns="2"]').click();
check(doc().rows.length===2&&doc().rows[1].columns.length===2,'section creation');
q('[data-live-column="1:0"]').click();clickText(q('[data-live-structure-fields]'),'Split');
check(doc().rows[1].columns.length===3&&doc().rows[1].columns.reduce((sum,column)=>sum+column.width,0)===12,'column split preserves grid total');
q('[data-live-node="0:0:0"]').click();clickText(q('[data-live-structure-fields]'),'Duplicate');
check(doc().rows[0].columns[0].elements.length===3&&qa('[data-live-layer-tree] button').some(button=>button.textContent.includes('Live heading')),'duplicate updates model and layers');
q('[data-live-undo]').click();check(doc().rows[0].columns[0].elements.length===2,'structural undo');
const input=q('[data-live-field="label"]');q('[data-live-node="0:0:1"]').click();input.focus();input.value='Join the club';input.dispatchEvent(new Event('input',{bubbles:true}));
check(doc().rows[0].columns[0].elements[1].label==='Join the club'&&q('[data-live-node="0:0:1"]').textContent.includes('Join the club'),'inspector updates actual canvas');
q('[data-live-node="0:0:0"] .structured-text').focus();
check(q('[data-live-selection-label]').textContent.startsWith('Text · 0:0:0'),'direct text focus selects the rendered widget in the properties panel');
check(q('[data-live-layer-tree] button[aria-pressed="true"]')?.textContent.includes('Live heading'),'canvas selection highlights the corresponding structural layer');
window.dispatchEvent(new CustomEvent('adultcore-live-theme-select'));
check(!q('[data-live-layer-tree] button[aria-pressed="true"]')&&!q('[data-live-layout-canvas] .live-editor-selected'),'switching to theme selection clears the structural selection and canvas outline');
q('[data-live-workspace-tab="layers"]').click();
const layerButton=qa('[data-live-layer-tree] button').find(button=>button.textContent.includes('Live heading'));
layerButton.click();check(q('[data-live-node="0:0:0"]').classList.contains('live-editor-selected')&&q('[data-live-layer-tree] button[aria-pressed="true"]')?.textContent.includes('Live heading'),'structural layer selection highlights the matching rendered canvas node');
const beforeLayers=q('[data-live-layout-json]').value;
const layerKey=key=>qa('[data-live-layer-key]').find(button=>button.dataset.liveLayerKey===key);
check(layerKey('widget:0:0:0:previous').disabled&&!layerKey('widget:0:0:0:following').disabled,'direct layer actions respect sibling boundaries');
layerKey('widget:0:0:0:following').click();
check(doc().rows[0].columns[0].elements[1].text==='Live heading'&&q('[data-live-node="0:0:1"]').classList.contains('live-editor-selected'),'direct layer reordering updates the document and canvas selection');
check(document.activeElement===layerKey('widget:0:0:1'),'focus falls back to the moved layer when its action is disabled');
layerKey('widget:0:0:1').dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowUp',altKey:true,bubbles:true,cancelable:true}));
check(q('[data-live-layout-json]').value===beforeLayers&&document.activeElement===layerKey('widget:0:0:0'),'Alt+Arrow reorders the focused layer and preserves focus');
q('[data-live-undo]').click();
check(doc().rows[0].columns[0].elements[1].text==='Live heading','layer movement participates in existing undo');
q('[data-live-redo]').click();check(q('[data-live-layout-json]').value===beforeLayers,'redo restores layer order');
const rowToggle=layerKey('row:0:toggle');
rowToggle.click();
check(layerKey('row:0:toggle').getAttribute('aria-expanded')==='false'&&getComputedStyle(layerKey('column:0:0').closest('ol')).display==='none','collapse hides descendants without deleting the layout');
check(q('[data-live-layout-json]').value===beforeLayers,'collapse is private workspace state only');
q('[data-live-node="0:0:0"]').click();
check(layerKey('row:0:toggle').getAttribute('aria-expanded')==='true'&&layerKey('widget:0:0:0').getAttribute('aria-pressed')==='true','canvas selection reveals collapsed ancestors');
layerKey('column:0:0').click();
layerKey('column:0:0:following').click();
check(doc().rows[0].columns[1].elements[0].text==='Live heading'&&q('[data-live-column="0:1"]').classList.contains('live-editor-selected'),'column order changes without changing grid widths');
layerKey('column:0:1').dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowLeft',altKey:true,bubbles:true,cancelable:true}));
check(q('[data-live-layout-json]').value===beforeLayers,'keyboard column reorder restores the original layout');
layerKey('row:0').click();layerKey('row:0:following').click();
check(doc().rows[1].columns[0].elements[0].text==='Live heading','section layer can be reordered directly');
layerKey('row:1').dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowUp',altKey:true,bubbles:true,cancelable:true}));
check(q('[data-live-layout-json]').value===beforeLayers,'section keyboard reorder restores the original layout');
layerKey('widget:0:0:0').click();

const transfer=new DataTransfer();q('[data-live-component="callout"]').dispatchEvent(new DragEvent('dragstart',{bubbles:true,cancelable:true,dataTransfer:transfer}));q('[data-live-column="1:1"]').dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer:transfer}));
check(doc().rows[1].columns[1].elements[0].type==='callout','palette drag drop');
const beforeTransfer=q('[data-live-layout-json]').value;
q('[data-live-column="1:0"]').click();
q('[data-live-component="container"]').click();
check(doc().rows[1].columns[0].elements[0].type==='container'&&q('[data-live-container-drop="1:0:0"]'),'empty container has a real drop target');
const transferDrag=(source,destination)=>{
    const dataTransfer=new DataTransfer();
    source.dispatchEvent(new DragEvent('dragstart',{bubbles:true,cancelable:true,dataTransfer}));
    destination.dispatchEvent(new DragEvent('dragover',{bubbles:true,cancelable:true,dataTransfer}));
    destination.dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer}));
};
transferDrag(q('[data-live-node="1:1:0"]'),q('[data-live-container-drop="1:0:0"]'));
check(doc().rows[1].columns[1].elements.length===0&&doc().rows[1].columns[0].elements[0].elements[0].type==='callout'
    &&q('[data-live-node="1:0:0/0"]').classList.contains('live-editor-selected'),'cross-container drag moves actual widget and keeps selection');
const inContainer=q('[data-live-layout-json]').value;
transferDrag(q('[data-live-component="container"]'),q('[data-live-container-drop="1:0:0"]'));
check(q('[data-live-layout-json]').value===inContainer,'container drop rejects nested containers without falling through to column');
transferDrag(q('[data-live-node="1:0:0/0"]'),q('[data-live-column="1:1"]'));
check(doc().rows[1].columns[0].elements[0].elements.length===0&&doc().rows[1].columns[1].elements[0].type==='callout'
    &&q('[data-live-node="1:1:0"]').classList.contains('live-editor-selected'),'nested drag moves only the leaf, not its containing widget');
q('[data-live-undo]').click();check(q('[data-live-layout-json]').value===inContainer,'undo restores cross-container move');
q('[data-live-node="1:0:0/0"]').click();
const destinationPicker=q('[data-live-transfer-destination]');
const target=[...destinationPicker.options].find(option=>option.textContent==='Section 2 · Column 2');
check(!!target,'keyboard and touch transfer offers valid column destination');
destinationPicker.value=target.value;destinationPicker.dispatchEvent(new Event('change',{bubbles:true}));q('[data-live-transfer-submit]').click();
check(doc().rows[1].columns[1].elements[0].type==='callout'&&q('[data-live-node="1:1:0"]').classList.contains('live-editor-selected'),'destination picker uses same private transfer operation');
q('[data-live-node="1:0:0"]').click();
check(![...q('[data-live-transfer-destination]').options].some(option=>option.textContent.includes('Container')),'container transfer never offers a nested container');
q('[data-live-undo]').click();q('[data-live-undo]').click();q('[data-live-undo]').click();
check(q('[data-live-layout-json]').value===beforeTransfer,'transfer and temporary container creation undo restores original document');
const beforeAppearance=q('[data-live-layout-json]').value;
const styleChange=(key,value)=>{
    const control=qa('[data-live-appearance]').find(node=>node.dataset.liveAppearance===key);
    if(!control)throw Error('Missing appearance control '+key);
    control.value=String(value);control.dispatchEvent(new Event('change',{bubbles:true}));
};
q('[data-live-node="0:0:0"]').click();
styleChange('font','mono');styleChange('weight','medium');styleChange('typography.line_height',16);
styleChange('typography.transform','uppercase');styleChange('phone_size',30);
check(doc().rows[0].columns[0].elements[0].typography.line_height===16
    &&q('[data-live-node="0:0:0"] .structured-text').classList.contains('vl-leading-16')
    &&q('[data-live-node="0:0:0"] .structured-text').classList.contains('vl-family-mono')
    &&q('[data-live-node="0:0:0"] .structured-text').classList.contains('vl-phone_size-30'),'typography controls update canonical document and actual preview');
const validAppearance=q('[data-live-layout-json]').value;
styleChange('phone_size',200);
check(q('[data-live-layout-json]').value===validAppearance,'invalid appearance input cannot mutate the draft');
styleChange('effects.entrance','rise');styleChange('effects.duration',600);
check(doc().rows[0].columns[0].elements[0].effects.duration===600&&q('[data-live-node="0:0:0"] .structured-widget-effect').classList.contains('vl-entrance-rise'),'visual effects update existing renderer classes');
const showPhone=q('[data-live-visibility="phone"]');showPhone.checked=false;showPhone.dispatchEvent(new Event('change',{bubbles:true}));
check(doc().rows[0].columns[0].elements[0].hidden_on.includes('phone')&&q('[data-live-node="0:0:0"]').classList.contains('vl-hide-phone'),'visibility is stored in existing device field');
for(let i=0;i<8;i++)q('[data-live-undo]').click();
check(q('[data-live-layout-json]').value===beforeAppearance,'appearance and device visibility participate in undo');
q('[data-live-node="0:0:0"]').click();
styleChange('global_color','accent');styleChange('global_text_style','heading');
const linkedText=q('[data-live-node="0:0:0"] .structured-text');
check(linkedText.classList.contains('vl-global-color-accent')&&linkedText.classList.contains('vl-global-text-heading'),'text links to canonical site-wide roles');
styleChange('global_color','none');styleChange('global_text_style','none');
check(!('global_color' in doc().rows[0].columns[0].elements[0])&&!('global_text_style' in doc().rows[0].columns[0].elements[0]),'unlink removes only role fields');
q('[data-live-row="0"]').click();styleChange('global_background','surface');
check(q('[data-live-row="0"]').classList.contains('vl-global-bg-surface'),'row links to global background role');
for(let i=0;i<5;i++)q('[data-live-undo]').click();
check(q('[data-live-layout-json]').value===beforeAppearance,'global role assignments participate in private layout undo');


q('[data-live-workspace-tab="images"]').click();
const assetSearch=q('[data-live-asset-search]'),assetFormat=q('[data-live-asset-format]'),assetPicker=q('[data-live-asset-picker]'),assetPreview=q('[data-live-asset-preview]');
const beforeMedia=q('[data-live-layout-json]').value;
check(assetPicker.value===''&&assetPreview.hidden,'media library does not auto-select or fetch a private image');
assetSearch.value='42 private';assetSearch.dispatchEvent(new Event('input',{bubbles:true}));
check(assetPicker.options.length===2&&assetPicker.options[1].value==='42'&&q('[data-live-asset-results]').textContent.includes('1 of 2'),'search restricts existing image choices');
assetPicker.value='42';assetPicker.dispatchEvent(new Event('change',{bubbles:true}));
check(!assetPreview.hidden&&assetPreview.getAttribute('src')==='/admin/design/asset/42','preview uses existing private asset route');
assetSearch.value='';assetSearch.dispatchEvent(new Event('input',{bubbles:true}));
assetFormat.value='image/jpeg';assetFormat.dispatchEvent(new Event('change',{bubbles:true}));
check(assetPicker.value==='42'&&q('[data-live-asset-results]').textContent.includes('current selection retained')&&[...assetPicker.options].some(option=>option.value==='43'),'format filtering retains explicit selection');
assetPicker.value='43';assetPicker.dispatchEvent(new Event('change',{bubbles:true}));
check(assetPicker.options.length===2&&assetPreview.getAttribute('src')==='/admin/design/asset/43','selecting a different matching image updates preview');
check(q('[data-live-layout-json]').value===beforeMedia,'search and preview do not change private layout');
assetSearch.value='no such image';assetSearch.dispatchEvent(new Event('input',{bubbles:true}));
check(assetPicker.value==='43'&&q('[data-live-asset-results]').textContent.includes('0 of 2'),'no results do not silently replace selected image');
assetPicker.value='';assetPicker.dispatchEvent(new Event('change',{bubbles:true}));
check(assetPreview.hidden&&!assetPreview.hasAttribute('src')&&assetPicker.options.length===1,'clearing filtered selection clears preview');
assetSearch.value='';assetSearch.dispatchEvent(new Event('input',{bubbles:true}));assetPicker.value='43';assetPicker.dispatchEvent(new Event('change',{bubbles:true}));
q('[data-live-column="1:1"]').click();q('[data-live-component="image"]').click();
check(doc().rows[1].columns[1].elements.some(item=>item.type==='image'&&item.asset_id===43),'filtered media selection integrates with existing layout image insertion');
const imageIndex=doc().rows[1].columns[1].elements.findIndex(item=>item.type==='image');
const imagePath='1:1:'+imageIndex;
q('[data-live-node="'+imagePath+'"]').click();
const beforeImageStyle=q('[data-live-layout-json]').value;
styleChange('rotation',-20);styleChange('radius',16);styleChange('phone_width',65);
const imageNode=q('[data-live-node="'+imagePath+'"] .structured-image');
check(imageNode.classList.contains('vl-rotation-n20')&&imageNode.classList.contains('vl-radius-p16')
    &&imageNode.classList.contains('vl-phone_width-65'),'image appearance uses bounded renderer classes');
for(let i=0;i<3;i++)q('[data-live-undo]').click();
check(q('[data-live-layout-json]').value===beforeImageStyle,'image appearance undo preserves the assigned image');

const beforePaging=q('[data-live-layout-json]').value;
assetFormat.value='';assetFormat.dispatchEvent(new Event('change',{bubbles:true}));
const settlePage=async()=>{
    for(let i=0;i<100;i++){
        if(!q('[data-live-media-page-status]').textContent.includes('Loading image page'))return;
        await new Promise(resolve=>setTimeout(resolve,20));
    }
    throw Error('Image page did not settle');
};
const realFetch=window.fetch,requests=[];
let rejectPage=false;
const fixtureAsset=(id,mime='image/png')=>({id,mime,byte_size:1024,public_ok:false});
window.fetch=async url=>{
    requests.push(url);
    if(rejectPage)return new Response('{}',{status:503,headers:{'Content-Type':'application/json'}});
    const assets=url.endsWith('before=42')?[fixtureAsset(41),fixtureAsset(40)]:[fixtureAsset(43,'image/jpeg'),fixtureAsset(42)];
    return new Response(JSON.stringify({assets,next_before:null}),{status:200,headers:{'Content-Type':'application/json'}});
};
const older=q('[data-live-media-older]'),newer=q('[data-live-media-newer]');
check(!older.disabled&&newer.disabled,'initial cursor enables only older images');
older.click();await settlePage();
check(requests[0]==='/admin/design/assets?before=42'&&assetPicker.value==='43'&&[...assetPicker.options].some(option=>option.value==='41')&&older.disabled&&!newer.disabled,'older page replaces inventory and retains selected image');
assetFormat.value='image/jpeg';assetFormat.dispatchEvent(new Event('change',{bubbles:true}));
check(assetPicker.value==='43'&&![...assetPicker.options].some(option=>option.value==='41'),'current-page format filter preserves pinned selection');
assetFormat.value='';assetFormat.dispatchEvent(new Event('change',{bubbles:true}));
check(assetPreview.getAttribute('src')==='/admin/design/asset/43'&&q('[data-live-layout-json]').value===beforePaging,'pagination preserves preview and private layout');
assetPicker.value='41';assetPicker.dispatchEvent(new Event('change',{bubbles:true}));
rejectPage=true;newer.click();await settlePage();
check(assetPicker.value==='41'&&!newer.disabled&&q('[data-live-media-page-status]').textContent.includes('Could not load'),'failed page load preserves selection and allows retry');
rejectPage=false;newer.click();await settlePage();
check(requests.at(-1)==='/admin/design/assets'&&assetPicker.value==='41'&&[...assetPicker.options].some(option=>option.value==='43')&&newer.disabled,'newer page retains older selection and restores latest inventory');
check(q('[data-live-layout-json]').value===beforePaging,'page navigation never changes draft');
window.fetch=realFetch;
q('#live-editor-save').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));check(q('[data-live-layout-json]').value.includes('Join the club'),'save form receives current private document');
q('#result').textContent='LIVE_EDITOR_BROWSER_PASS';}catch(error){q('#result').textContent='LIVE_EDITOR_BROWSER_FAIL: '+error.message;}})();`);
    const binary=process.env.CHROMIUM_BIN||(process.platform==='win32'?'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe':'chromium');
    for(const [device,size] of [['desktop','1440,1000'],['mobile','390,844']]){
        const run=spawnSync(binary,['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--allow-file-access-from-files','--dump-dom','--window-size='+size,'--virtual-time-budget=12000','--user-data-dir='+join(directory,'profile-'+device),pathToFileURL(join(directory,'index.html')).href],{encoding:'utf8',timeout:60000,maxBuffer:8*1024*1024});
        if(run.error||run.status!==0||!run.stdout?.includes('<output id="result">LIVE_EDITOR_BROWSER_PASS</output>')){
            console.error(run.error||run.stderr||'Browser failed at '+device);
            console.error(run.stdout?.match(/<output id="result">.*?<\/output>/)?.[0]||'Browser result missing');
            process.exitCode=1;break;
        }
    }
    if(!process.exitCode)console.log('Live page editor desktop/mobile Chromium interaction smoke passed.');
}finally{rmSync(directory,{recursive:true,force:true});}
