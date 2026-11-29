import {mkdtempSync,writeFileSync,copyFileSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const directory=mkdtempSync(join(tmpdir(),'visual-layout-browser-'));
try {
    copyFileSync(fileURLToPath(new URL('../public/assets/visual-widgets.js',import.meta.url)),join(directory,'widgets.js'));
    copyFileSync(fileURLToPath(new URL('../public/assets/visual-layout-editor.js',import.meta.url)),join(directory,'editor.js'));
    copyFileSync(fileURLToPath(new URL('../public/assets/style.css',import.meta.url)),join(directory,'style.css'));
    copyFileSync(fileURLToPath(new URL('../public/assets/visual-navigation.js',import.meta.url)),join(directory,'navigation.js'));
    writeFileSync(join(directory,'index.html'),`<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none';script-src 'self';style-src 'self';img-src 'self'"><link rel="stylesheet" href="style.css"></head><body>
<section data-visual-layout-editor><form>
<input type="hidden" name="layout_revision" value="1"><input type="hidden" name="layout_json" data-layout-json value='{"version":1,"rows":[]}'>
<select data-layout-assets><option value="42">Image 42</option><option value="43">Image 43</option></select>
<select data-section-choice><option value="1" data-section-row='{"columns":[{"width":12,"elements":[{"type":"text","text":"Reusable","size":24,"align":"left"}]}],"gap":16}'>Reusable</option></select>
<button type="button" data-section-insert>Insert section</button>
<button type="button" data-add-columns="2">Add two</button>
<button type="button" data-action="undo">Undo</button><button type="button" data-action="redo">Redo</button>
<button type="button" data-preview-size="desktop">Desktop</button><button type="button" data-preview-size="phone">Phone</button><button type="button" data-preview-toggle>Preview</button>
<button type="button" data-workspace-toggle>Expand</button><button type="button" draggable="true" data-palette-type="divider">Divider</button>
<div data-layout-canvas></div><p data-layout-status></p><input type="checkbox" data-layout-autosave><p data-autosave-notice hidden>Reload controls</p><button type="submit" data-layout-save>Save</button>
</form></section><form data-visual-navigation><input type="hidden" name="navigation_json" value="[]"><select data-nav-page><option value="42">First</option><option value="99">Second</option></select><button type="button" data-nav-add>Add</button><div data-nav-items></div><p data-nav-status></p><button type="submit" data-nav-save>Save menu</button></form><form><input name="layout_revision" value="1"><button id="publish" type="submit">Publish</button></form><nav class="site-nav" aria-label="Test menu"><div class="site-nav-group"><a href="/p/parent">Parent</a><details class="site-nav-dropdown"><summary aria-label="More pages under Parent">▾</summary><div class="site-nav-children"><a href="/p/child">Child</a></div></details></div></nav><output id="result">NOT RUN</output><script src="widgets.js"></script><script src="editor.js"></script><script src="navigation.js"></script><script src="assertions.js"></script></body></html>`);
    writeFileSync(join(directory,'assertions.js'),`
(async () => {
    const q=s=>document.querySelector(s);
    const click=s=>q(s).click();
    const layout=()=>JSON.parse(q('[data-layout-json]').value);
    const check=(condition,message)=>{if(!condition)throw Error(message);};
    const result=q('#result');
    try{
        click('[data-add-columns]');
        check(layout().rows[0].columns.length===2,'add columns');
        const firstAdd=Array.from(q('.visual-column').querySelectorAll('button')).find(b=>b.textContent==='+ Text');
        firstAdd.click();
        const editable=q('.visual-text');
        editable.focus();editable.textContent='Changed text';editable.dispatchEvent(new Event('input',{bubbles:true}));
        check(layout().rows[0].columns[0].elements[0].text==='Changed text','inline text persistence');
        click('[data-action="undo"]');
        check(layout().rows[0].columns[0].elements[0].text==='Edit this text','undo text');
        click('[data-action="redo"]');
        check(layout().rows[0].columns[0].elements[0].text==='Changed text','redo text');
        const destination=q('[aria-label="Move element to another column"]');
        destination.value='0:1';destination.dispatchEvent(new Event('change',{bubbles:true}));
        check(layout().rows[0].columns[1].elements[0].text==='Changed text','move element');
        click('[data-section-insert]');
        check(layout().rows[1].columns[0].elements[0].text==='Reusable','insert reusable section');
        const dataTransfer=new DataTransfer();
        q('[data-palette-type]').dispatchEvent(new DragEvent('dragstart',{bubbles:true,dataTransfer}));
        q('.visual-column').dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer}));
        check(layout().rows[0].columns[0].elements[0].type==='divider','palette insertion');
        const addWidget=label=>Array.from(q('.visual-column').querySelectorAll('button')).find(b=>b.textContent==='+ '+label).click();
        addWidget('Button');
        check(layout().rows[0].columns[0].elements[1].target==='/join','button widget');
        addWidget('Gallery');
        check(layout().rows[0].columns[0].elements[2].items[0].asset_id===42,'gallery widget');
        Array.from(q('.visual-column').querySelectorAll('button')).find(b=>b.textContent==='Add selected image').click();
        check(layout().rows[0].columns[0].elements[2].items.length===2,'gallery image insertion');
        const colorInput=label=>Array.from(document.querySelectorAll('label')).find(e=>e.firstChild?.textContent===label)?.querySelector('input[type="color"]');
        const bgColor=colorInput('Custom background');
        check(!!bgColor,'background color picker');
        bgColor.value='#643546';bgColor.dispatchEvent(new Event('change',{bubbles:true}));
        check(layout().rows[0].background_hex==='#643546','custom background saved in model');
        Array.from(q('.visual-row').querySelectorAll('button')).find(b=>b.textContent==='Use selected image as background').click();
        check(layout().rows[0].background_asset_id===42,'background image assigned');
        const textColor=colorInput('Custom text color');
        check(!!textColor,'text color picker');
        textColor.value='#ffcc99';textColor.dispatchEvent(new Event('change',{bubbles:true}));
        check(layout().rows[0].columns[1].elements[0].color_hex==='#ffcc99','custom text color saved');
        addWidget('Image');
        const rangeSet=(label,value)=>{
            const input=Array.from(document.querySelectorAll('label')).find(e=>e.firstChild?.textContent===label)?.querySelector('input[type="range"]');
            check(!!input,'range control '+label);
            input.value=String(value);input.dispatchEvent(new Event('change',{bubbles:true}));
        };
        rangeSet('Rotation',-35);
        rangeSet('Horizontal offset',-12);
        rangeSet('Vertical offset',24);
        rangeSet('Layer',3);
        rangeSet('Corner radius',16);
        rangeSet('Tablet image width (%)',75);
        rangeSet('Phone image width (%)',90);
        rangeSet('Phone text size',18);
        const image=layout().rows[0].columns[0].elements[3];
        check(image.rotation===-35&&image.offset_x===-12&&image.offset_y===24&&image.layer===3&&image.radius===16&&image.tablet_width===75&&image.phone_width===90,'image placement model');
        check(layout().rows[0].columns[1].elements[0].phone_size===18,'responsive text model');
        // Synthetic pointer events exercise the bounded model update; native
        // pointer capture itself requires a physical pointer on an active page.
        const position=Array.from(q('.visual-column').querySelectorAll('button')).find(b=>b.textContent==='↔ Drag image position');
        position.setPointerCapture=()=>{};
        const pointer=(type,x,y)=>position.dispatchEvent(new PointerEvent(type,{bubbles:true,pointerId:7,button:0,clientX:x,clientY:y}));
        pointer('pointerdown',20,20);pointer('pointermove',100,30);pointer('pointerup',100,30);
        const moved=layout().rows[0].columns[0].elements[3];
        check(moved.offset_x===48&&moved.offset_y===34,'pointer placement clamps image offsets');

        click('[data-preview-size="phone"]');click('[data-preview-toggle]');
        check(q('[data-layout-canvas]').dataset.viewport==='phone'&&q('.visual-clean-preview')!==null,'phone clean preview');
        check(q('.visual-preview-text').textContent==='Changed text','preview reflects saved model');
        check(q('.structured-button').tagName==='SPAN','preview navigation inactive');
        check(q('.structured-gallery').querySelectorAll('img').length===2,'gallery preview renders image collection');
        check(q('.structured-row-background').getAttribute('src')==='/admin/design/asset/42','background preview uses private image route');
        check(getComputedStyle(q('.visual-preview-text')).fontSize==='18px','phone preview font size CSS');
        const imagePreview=q('.visual-clean-preview .visual-image');
        check(imagePreview.classList.contains('vl-phone_width-90')&&getComputedStyle(imagePreview).getPropertyValue('--vl-rotation').trim()==='-35deg','responsive image transform CSS');
        click('[data-preview-toggle]');
        const rowHandle=Array.from(q('.visual-row').querySelectorAll('button')).find(b=>b.textContent==='↕ Move row');
        const rowTransfer=new DataTransfer();
        rowHandle.dispatchEvent(new DragEvent('dragstart',{bubbles:true,dataTransfer:rowTransfer}));
        document.querySelectorAll('.visual-row')[1].querySelector('.visual-toolbar').dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer:rowTransfer}));
        check(layout().rows[0].columns[0].elements[0].text==='Reusable','whole row drag reorders layout');
        click('[data-workspace-toggle]');
        check(q('.visual-workspace-expanded')!==null,'expand editor');
        document.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}));
        check(q('.visual-workspace-expanded')===null,'escape expanded mode');
        addWidget('Container');
        const group=()=>layout().rows[0].columns[0].elements[1];
        check(group().type==='container'&&group().elements.length===0,'create nested container');
        const nestedAdd=label=>Array.from(q('.visual-nested-container').querySelectorAll('button')).find(b=>b.textContent==='+ '+label).click();
        nestedAdd('Image');nestedAdd('Text');
        check(group().elements[0].asset_id===42&&group().elements[1].type==='text','add nested widgets');
        check(!Array.from(q('.visual-nested-container').querySelectorAll('button')).some(b=>b.textContent==='+ Container'),'further nesting unavailable');
        const groupDirection=Array.from(q('.visual-column').querySelectorAll('label')).find(e=>e.firstChild?.textContent==='Container direction').querySelector('select');
        groupDirection.value='row';groupDirection.dispatchEvent(new Event('change',{bubbles:true}));
        check(group().direction==='row','nested container direction');
        const nestedText=q('.visual-nested-container .visual-text');
        nestedText.focus();nestedText.textContent='Nested editable text';nestedText.dispatchEvent(new Event('input',{bubbles:true}));
        check(group().elements[1].text==='Nested editable text','nested inline text edits');
        const rootText=q('.visual-column > .visual-element');
        const toGroup=rootText.querySelector('[aria-label="Move element to another column"]');
        toGroup.value='0:0:1';toGroup.dispatchEvent(new Event('change',{bubbles:true}));
        check(layout().rows[0].columns[0].elements[0].elements[2].text==='Reusable','move existing widget into container');
        const nestedHandle=q('.visual-nested-container .visual-element button[draggable=true]');
        const nestedTransfer=new DataTransfer();
        nestedHandle.dispatchEvent(new DragEvent('dragstart',{bubbles:true,dataTransfer:nestedTransfer}));
        q('.visual-column').dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer:nestedTransfer}));
        check(layout().rows[0].columns[0].elements[1].type==='image','drag nested widget out to column');
        click('[data-preview-toggle]');
        check(q('.structured-container').textContent.includes('Nested editable text')&&getComputedStyle(q('.structured-container')).flexDirection==='column','nested phone preview');
        click('[data-preview-toggle]');

        const rowControls=q('.visual-row > .visual-toolbar');
        const gapInput=Array.from(rowControls.querySelectorAll('label')).find(e=>e.firstChild?.textContent==='Phone row gap').querySelector('input');
        gapInput.value='8';gapInput.dispatchEvent(new Event('change',{bubbles:true}));
        const padInput=Array.from(q('.visual-row > .visual-toolbar').querySelectorAll('label')).find(e=>e.firstChild?.textContent==='Phone row padding').querySelector('input');
        padInput.value='4';padInput.dispatchEvent(new Event('change',{bubbles:true}));
        const nestedPhone=Array.from(q('.visual-nested-container .visual-element .visual-device-options').querySelectorAll('label')).find(e=>e.firstChild?.textContent==='Show on phone').querySelector('input');
        nestedPhone.click();
        check(layout().rows[0].columns[0].elements[0].elements[0].hidden_on[0]==='phone','nested visibility model');
        check(q('.visual-nested-container .visual-text').textContent==='Nested editable text','hidden widget remains editable');
        click('[data-preview-toggle]');
        check(!q('.structured-container').textContent.includes('Nested editable text'),'phone preview hides selected widget');
        check(q('.visual-preview-row').style.gap==='8px'&&q('.visual-preview-row').style.padding==='4px','phone spacing overrides');
        click('[data-preview-size="desktop"]');
        check(q('.structured-container').textContent.includes('Nested editable text'),'desktop preview retains phone-hidden widget');
        click('[data-preview-toggle]');

        const freeDirection=Array.from(q('.visual-column').querySelectorAll('label')).find(e=>e.firstChild?.textContent==='Container direction').querySelector('select');
        freeDirection.value='free';freeDirection.dispatchEvent(new Event('change',{bubbles:true}));
        const freeGroup=()=>layout().rows[0].columns[0].elements[0];
        check(freeGroup().direction==='free'&&q('.visual-free-stage')!==null,'free canvas editor available');
        const freeHeight=Array.from(q('.visual-column').querySelectorAll('label')).find(e=>e.firstChild?.textContent==='Canvas height (px)').querySelector('select');
        freeHeight.value='420';freeHeight.dispatchEvent(new Event('change',{bubbles:true}));
        check(freeGroup().canvas_height===420,'free canvas height');
        function canvasPointer(selector,dx,dy){
            const stage=q('.visual-free-stage'),handle=q(selector),bounds=stage.getBoundingClientRect();
            handle.setPointerCapture=()=>{};
            const fire=(type,x,y)=>handle.dispatchEvent(new PointerEvent(type,{bubbles:true,cancelable:true,pointerId:8,button:0,clientX:x,clientY:y}));
            fire('pointerdown',0,0);fire('pointermove',bounds.width*dx,bounds.height*dy);fire('pointerup',bounds.width*dx,bounds.height*dy);
        }
        canvasPointer('.visual-free-move',0.2,0.3);
        check(freeGroup().elements[0].placement.x===20&&freeGroup().elements[0].placement.y===30,'free canvas pointer positioning');
        canvasPointer('.visual-free-resize',0.1,0);
        check(freeGroup().elements[0].placement.width===60,'free canvas pointer resizing');
        click('[data-preview-toggle]');
        check(q('.vl-container-free').style.height==='420px'&&q('.vl-container-free > .structured-container-item').style.left==='20%','desktop free canvas preview');
        click('[data-preview-size="phone"]');
        check(getComputedStyle(q('.vl-container-free')).flexDirection==='column'&&getComputedStyle(q('.vl-container-free > .structured-container-item')).position==='static','free canvas phone fallback');
        click('[data-preview-toggle]');
        check(!q('[data-layout-save]').disabled,'valid layout can be saved');

        click('[data-preview-size="desktop"]');
        click('[data-inline-preview]');
        const inline=q('.visual-preview-text[contenteditable]');
        check(inline!==null&&inline.getAttribute('contenteditable')==='plaintext-only','direct canvas text editable');
        inline.focus();inline.textContent='Canvas text edit';inline.dispatchEvent(new Event('input',{bubbles:true}));
        check(JSON.stringify(layout()).includes('Canvas text edit'),'direct canvas text updates model');
        click('[data-action="undo"]');
        check(!JSON.stringify(layout()).includes('Canvas text edit'),'canvas text undo');
        click('[data-action="redo"]');
        check(JSON.stringify(layout()).includes('Canvas text edit'),'canvas text redo');
        const firstCanvasImage=()=>layout().rows[0].columns[0].elements[1];
        click('.visual-inline-image-frame img');
        check(!q('.visual-inline-image-inspector').hidden&&q('[data-canvas-image-resize]')!==null,'select image in rendered canvas');
        rangeSet('Canvas image width (%)',50);
        check(firstCanvasImage().width===50,'canvas width control');
        const imagePointer=(selector,dx,dy)=>{
            const handle=q(selector);handle.setPointerCapture=()=>{};
            const frame=handle.closest('.visual-inline-image-frame');
            const fire=(type,x,y)=>handle.dispatchEvent(new PointerEvent(type,{bubbles:true,cancelable:true,pointerId:9,button:0,clientX:x,clientY:y}));
            fire('pointerdown',0,0);fire('pointermove',dx(frame),dy);fire('pointerup',dx(frame),dy);
        };
        imagePointer('[data-canvas-image-resize]',frame=>frame.clientWidth*0.2,0);
        check(firstCanvasImage().width===70,'direct image width drag');
        imagePointer('[data-canvas-image-move]',()=>15,20);
        check(firstCanvasImage().offset_x===15&&firstCanvasImage().offset_y===20,'direct image move');
        rangeSet('Canvas image rotation',45);
        check(firstCanvasImage().rotation===45,'direct image rotation');
        click('[data-preview-size="phone"]');
        rangeSet('Canvas image width (%)',60);
        check(firstCanvasImage().width===70&&firstCanvasImage().phone_width===60,'direct phone width override preserves desktop width');
        q('[data-layout-assets]').value='43';
        Array.from(q('.visual-inline-image-inspector').querySelectorAll('button')).find(b=>b.textContent==='Replace with selected library image').click();
        check(firstCanvasImage().asset_id===43&&q('.visual-inline-image-selected img').getAttribute('src')==='/admin/design/asset/43','replace image using private library');
        click('[data-action="undo"]');
        check(firstCanvasImage().asset_id===42&&q('.visual-inline-image-inspector').hidden,'undo replacement clears stale selection');
        click('[data-preview-size="desktop"]');
        const canvasRow=()=>q('.visual-preview-row');
        const rootColumn=()=>canvasRow().querySelector('.visual-preview-column');
        const rootWidget=index=>rootColumn().querySelectorAll(':scope > .visual-canvas-editable-widget')[index];
        const rootZone=index=>rootColumn().querySelector(':scope > [data-canvas-drop-index="'+index+'"]');
        const canvasDrag=(handle,zone)=>{
            const transfer=new DataTransfer();
            handle.dispatchEvent(new DragEvent('dragstart',{bubbles:true,dataTransfer:transfer}));
            zone.dispatchEvent(new DragEvent('dragover',{bubbles:true,cancelable:true,dataTransfer:transfer}));
            zone.dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer:transfer}));
        };
        canvasDrag(rootWidget(1).querySelector('[data-canvas-widget-drag]'),rootZone(0));
        check(layout().rows[0].columns[0].elements[0].type==='image','direct canvas reorder by drag');
        click('[data-action="undo"]');
        check(layout().rows[0].columns[0].elements[0].type==='container','undo direct reorder');
        const destinationControl=rootWidget(1).querySelector('select[aria-label="Move canvas image to"]');
        destinationControl.value='0:0:0';
        destinationControl.dispatchEvent(new Event('change',{bubbles:true}));
        check(layout().rows[0].columns[0].elements.length===1&&freeGroup().elements.some(e=>e.type==='image'),'direct canvas move into nested container');
        click('[data-action="undo"]');
        const childGroup=rootWidget(0).querySelector('.vl-container-free');
        const containerHandle=rootWidget(0).querySelector(':scope > .visual-canvas-widget-tools [data-canvas-widget-drag]');
        const beforeInvalid=JSON.stringify(layout());
        canvasDrag(containerHandle,childGroup);
        check(JSON.stringify(layout())===beforeInvalid,'direct canvas refuses self-nesting');
        canvasDrag(q('[data-palette-type="divider"]'),rootZone(2));
        check(layout().rows[0].columns[0].elements[2].type==='divider','insert palette widget directly on canvas');
        click('[data-action="undo"]');
        check(layout().rows[0].columns[0].elements.length===2,'undo palette insertion');

        click('[data-inline-preview]');
        click('[data-preview-toggle]');
        check(q('.visual-preview-text[contenteditable]')===null,'clean preview remains read-only');
        check(q('.visual-inline-image-frame')===null&&q('.visual-inline-image-inspector').hidden,'clean preview contains no image controls');
        check(q('.visual-canvas-widget-tools')===null&&q('.visual-canvas-drop-zone')===null,'clean preview contains no structural editing controls');
        click('[data-preview-toggle]');
        const addRootWidget=label=>Array.from(q('.visual-column').querySelectorAll(':scope > .visual-toolbar > button')).find(b=>b.textContent==='+ '+label).click();
        addRootWidget('Accordion');
        const accordion=()=>layout().rows[0].columns[0].elements[2];
        check(accordion().type==='accordion'&&accordion().items.length===1,'create accordion widget');
        Array.from(q('.visual-column').querySelectorAll('button')).find(b=>b.textContent==='Add accordion item').click();
        check(accordion().items.length===2,'add accordion item');
        const titleField=Array.from(q('.visual-accordion-entry').querySelectorAll('label')).find(e=>e.firstChild?.textContent==='Question').querySelector('input');
        titleField.value='Example question';titleField.dispatchEvent(new Event('change',{bubbles:true}));
        const answerField=q('.visual-accordion-entry textarea');
        answerField.value='Answer <literal>';answerField.dispatchEvent(new Event('change',{bubbles:true}));
        q('.visual-accordion-entry input[type=checkbox]').click();
        check(accordion().items[0].title==='Example question'&&accordion().items[0].body==='Answer <literal>'&&accordion().items[0].open,'edit accordion content and open state');
        addRootWidget('Callout');
        const callout=()=>layout().rows[0].columns[0].elements[3];
        check(callout().type==='callout','create callout widget');
        const calloutBody=Array.from(q('.visual-column').querySelectorAll('label')).find(e=>e.firstChild?.textContent==='Callout body').querySelector('textarea');
        calloutBody.value='Helpful notice';calloutBody.dispatchEvent(new Event('change',{bubbles:true}));
        click('[data-preview-toggle]');
        const disclosure=q('.structured-accordion details');
        check(disclosure.open&&disclosure.querySelector('summary').textContent==='Example question'&&disclosure.textContent.includes('Answer <literal>'),'native accordion preview');
        disclosure.querySelector('summary').click();
        check(!disclosure.open&&accordion().items[0].open,'preview disclosure does not mutate saved state');
        check(q('.structured-callout').textContent.includes('Helpful notice'),'callout preview');
        click('[data-preview-toggle]');
        addRootWidget('Tabs');
        const tabs=()=>layout().rows[0].columns[0].elements[4];
        check(tabs().type==='tabs','create tabs');
        Array.from(q('.visual-column').querySelectorAll('button')).find(b=>b.textContent==='Add tab').click();
        check(tabs().items.length===2,'add tab');
        addRootWidget('Carousel');
        const slides=()=>layout().rows[0].columns[0].elements[5];
        check(slides().type==='carousel','create carousel');
        Array.from(q('.visual-column').querySelectorAll('button')).find(b=>b.textContent==='Add carousel image').click();
        check(slides().items.length===2,'add carousel slide');
        click('[data-preview-toggle]');
        const tabButtons=q('.structured-tab-list').querySelectorAll('[role=tab]');
        check(tabButtons.length===2&&tabButtons[0].getAttribute('aria-selected')==='true','tabs enhanced');
        tabButtons[0].dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true,cancelable:true}));
        check(tabButtons[1].getAttribute('aria-selected')==='true'&&q('.structured-tabs [role=tabpanel]').hidden,'keyboard tabs switch panels');
        check(q('.structured-carousel-track').children.length===2&&q('.structured-carousel-controls').children.length===2,'carousel navigation controls');
        check(q('.structured-carousel-track img').getAttribute('src')==='/admin/design/asset/'+slides().items[0].asset_id,'carousel uses private image route');
        click('[data-preview-toggle]');
        const revisionForm=q('#publish').closest('form');
        check(!revisionForm.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true})),'unsaved edits guard revision-bound publication');
        let requests=0;
        window.fetch=async (_url,options)=>{
            requests++;
            check(options.body.get('layout_autosave')==='1','autosave flag');
            check(options.credentials==='same-origin','same-origin credentials');
            if(requests===1){
                check(options.body.get('layout_revision')==='1','first expected revision');
                return new Response(JSON.stringify({saved:true,revision:2}),{status:200,headers:{'Content-Type':'application/json'}});
            }
            check(options.body.get('layout_revision')==='2','updated expected revision');
            return new Response('Conflict',{status:422});
        };
        click('[data-layout-autosave]');
        await new Promise(resolve=>setTimeout(resolve,1700));
        check(requests===1&&q('[name="layout_revision"]').value==='2','autosave updates revision');
        check(q('#publish').disabled&&!q('[data-autosave-notice]').hidden,'stale publication controls disabled');
        check(!revisionForm.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true})),'stale forms cannot submit after autosave');
        click('[data-add-columns]');
        await new Promise(resolve=>setTimeout(resolve,1700));
        check(requests===2&&!q('[data-layout-autosave]').checked,'failed autosave stops retries');
        check(layout().rows.length===3,'failed save retains local edits');
        const navSelect=q('[data-nav-page]');
        const navItems=()=>JSON.parse(q('[name="navigation_json"]').value);
        click('[data-nav-add]');navSelect.value='99';click('[data-nav-add]');click('[data-nav-add]');
        check(navItems().length===2,'navigation duplicate refused');
        const customLabel=q('[data-nav-items] input');customLabel.value='Custom first';
        customLabel.dispatchEvent(new Event('input',{bubbles:true}));
        check(navItems()[0].label==='Custom first','custom label updates private model');
        click('[aria-label="Move Second up"]');
        check(navItems()[0].page_id===99,'keyboard navigation reordering');
        const handle=q('[data-nav-items] button[draggable=true]');
        const navTransfer=new DataTransfer();
        handle.dispatchEvent(new DragEvent('dragstart',{bubbles:true,dataTransfer:navTransfer}));
        document.querySelectorAll('.visual-nav-item')[1].dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer:navTransfer}));
        check(navItems()[0].page_id===42,'navigation drag reordering');
        const parentSelect=q('[aria-label="Dropdown parent for Second"]');
        parentSelect.value='42';parentSelect.dispatchEvent(new Event('change',{bubbles:true}));
        check(navItems()[1].parent_id===42&&q('.visual-nav-child')!==null,'dropdown parent assignment');
        check(q('[aria-label="Dropdown parent for First"]').disabled,'parent cannot become its own descendant');
        Array.from(q('.visual-nav-item').querySelectorAll('button')).find(b=>b.textContent==='Remove').click();
        check(navItems().length===1&&navItems()[0].page_id===99&&!('parent_id' in navItems()[0]),'removing parent promotes children');

        const dropdown=q('.site-nav-dropdown');
        check(!dropdown.open,'public dropdown initially closed');
        dropdown.querySelector('summary').click();
        check(dropdown.open&&getComputedStyle(dropdown.querySelector('.site-nav-children')).display!=='none','native dropdown opens on activation');
        dropdown.querySelector('summary').click();
        check(!dropdown.open,'native dropdown closes on second activation');
        result.textContent='VISUAL_BROWSER_PASS';
    }catch(error){result.textContent='VISUAL_BROWSER_FAIL: '+error.message;}
})();`);
    const binary=process.env.CHROMIUM_BIN||'chromium';
    const run=spawnSync(binary,['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--allow-file-access-from-files','--dump-dom','--virtual-time-budget=6000','--user-data-dir='+join(directory,'profile'),'file://'+join(directory,'index.html')],{encoding:'utf8',timeout:30000,maxBuffer:4*1024*1024});
    if(run.error||run.status!==0||!run.stdout?.includes('<output id="result">VISUAL_BROWSER_PASS</output>')){
        console.error(run.error||run.stderr||'Chromium failed');
        console.error(run.stdout?.match(/<output id="result">.*?<\/output>/)?.[0]||'Browser result missing');
        process.exitCode=1;
    }else console.log('Visual layout Chromium interaction smoke passed.');
}finally{rmSync(directory,{recursive:true,force:true});}
