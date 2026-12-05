(() => {
    'use strict';
    const root=document.querySelector('[data-visual-layout-editor]');
    if (!root) return;
    const field=root.querySelector('[data-layout-json]');
    const canvas=root.querySelector('[data-layout-canvas]');
    const status=root.querySelector('[data-layout-status]');
    const assets=root.querySelector('[data-layout-assets]');
    const save=root.querySelector('[data-layout-save]');
    if (!field || !canvas || !status || !assets || !save) return;
    let doc;
    try { doc=JSON.parse(field.value); } catch { status.textContent='Invalid saved layout. Reload before editing.'; return; }
    if (doc.version!==1 || !Array.isArray(doc.rows)) return;
    const undo=[], redo=[];
    let drag=null, preview=false, inlinePreview=false, expanded=false;
    let viewport='desktop', selectedCanvasImage=null, selectedPageNode=null, copiedWidget=null, canvasZoom=100;
    let gridStep=0,smartSnap=false,showRulers=false,selectedLayerWidget=null;
    const pointerLocked=new WeakSet();
    let pageLayerButtons=new WeakMap();
    const imageInspector=document.createElement('div');
    imageInspector.className='visual-inline-image-inspector';imageInspector.hidden=true;
    canvas.before(imageInspector);
    const palette=root.querySelector('[data-layout-palette]');
    const componentPanel=el('aside',null,'visual-editor-components');
    componentPanel.id='visual-component-panel';
    componentPanel.setAttribute('aria-label','Component library');
    const componentHeading=el('div',null,'visual-editor-panel-heading');
    componentHeading.append(el('strong','Components'),el('small','Drag a widget into the live canvas or use a column add button.'));
    componentPanel.append(componentHeading);
    if(palette)componentPanel.append(palette);
    const pageLayers=el('aside',null,'visual-page-layers');
    pageLayers.id='visual-layers-panel';
    pageLayers.setAttribute('aria-label','Layers and properties');
    const canvasHost=el('div',null,'visual-editor-canvas-host');
    const editorWorkspace=el('div',null,'visual-editor-workspace');
    imageInspector.after(editorWorkspace);
    editorWorkspace.append(componentPanel,canvasHost,pageLayers);canvasHost.append(canvas);
    let savedSnapshot=JSON.stringify(doc);
    let submitting=false, autosaving=false, autosaveTimer=null, externalFormsStale=false;
    const draftForm=root.querySelector('form');
    const autoToggle=root.querySelector('[data-layout-autosave]');
    const autoNotice=root.querySelector('[data-autosave-notice]');
    const revisionField=draftForm?.querySelector('[name="layout_revision"]');
    const previewToggle=root.querySelector('[data-preview-toggle]');
    const panelToggles=Array.from(root.querySelectorAll('[data-studio-panel-toggle]'));
    const panelOpen={components:true,layers:true};
    function updatePanelVisibility(){
        const editing=!preview||inlinePreview;
        componentPanel.hidden=!editing||!panelOpen.components;
        pageLayers.hidden=!editing||!panelOpen.layers;
        editorWorkspace.classList.toggle('visual-components-hidden',componentPanel.hidden);
        editorWorkspace.classList.toggle('visual-layers-hidden',pageLayers.hidden);
        panelToggles.forEach(toggle=>{
            const name=toggle.dataset.studioPanelToggle;
            if(!Object.hasOwn(panelOpen,name))return;
            const expanded=editing&&panelOpen[name];
            toggle.disabled=!editing;
            toggle.setAttribute('aria-expanded',String(expanded));
            toggle.textContent=(panelOpen[name]?'Hide ':'Show ')+(name==='components'?'components':'layers & properties');
        });
    }
    panelToggles.forEach(toggle=>toggle.addEventListener('click',()=>{
        const name=toggle.dataset.studioPanelToggle;
        if(!Object.hasOwn(panelOpen,name)||toggle.disabled)return;
        panelOpen[name]=!panelOpen[name];
        updatePanelVisibility();
        say((panelOpen[name]?'Opened ':'Collapsed ')+(name==='components'?'the component library.':'layers and properties.'));
    }));
    const clone=value=>JSON.parse(JSON.stringify(value));
    const say=message=>{status.textContent=message;};
    function sync() {
        field.value=JSON.stringify(doc);
        save.disabled=autosaving||new TextEncoder().encode(field.value).length>131072;
        root.querySelectorAll('[data-add-columns],[data-layout-template],[data-section-insert],[data-section-position],[data-starter-layout]').forEach(b=>{b.disabled=preview;});
        const position=root.querySelector('[data-section-position]');
        if(position){
            const previous=position.value;
            position.replaceChildren(new Option('End of layout','end'));
            for(let i=0;i<doc.rows.length;i++)position.add(new Option('Before row '+(i+1),String(i)));
            position.value=Array.from(position.options).some(o=>o.value===previous)?previous:'end';
        }
        root.querySelectorAll('[data-palette-type]').forEach(b=>{b.disabled=preview&&!inlinePreview;b.draggable=!preview||inlinePreview;});
        root.querySelector('[data-action="undo"]').disabled=!undo.length;
        root.querySelector('[data-action="redo"]').disabled=!redo.length;
    }
    function scheduleAutosave(){
        clearTimeout(autosaveTimer);
        if(!autoToggle?.checked||!revisionField||autosaving||submitting||field.value===savedSnapshot||save.disabled)return;
        autosaveTimer=setTimeout(runAutosave,1500);
    }
    async function runAutosave(){
        if(!autoToggle?.checked||!revisionField||autosaving||submitting||field.value===savedSnapshot||save.disabled)return;
        const snapshot=field.value;
        const expected=Number(revisionField.value);
        if(!Number.isSafeInteger(expected)||expected<0||expected>=4294967295){autoToggle.checked=false;say('Invalid revision. Reload before saving.');return;}
        const payload=new FormData(draftForm);
        payload.set('layout_autosave','1');
        payload.set('layout_json',snapshot);
        autosaving=true;sync();say('Saving private draft…');
        try{
            const response=await fetch(draftForm.action,{method:'POST',body:payload,credentials:'same-origin',redirect:'error',cache:'no-store'});
            if(!response.ok||!response.headers.get('content-type')?.includes('application/json'))throw Error('Save rejected');
            const result=await response.json();
            if(result.saved!==true||result.revision!==expected+1)throw Error('Invalid save response');
            revisionField.value=String(result.revision);
            savedSnapshot=snapshot;
            if(autoNotice)autoNotice.hidden=false;
            externalFormsStale=true;
            // External forms describe the previous server-rendered revision and
            // its row indices. Never silently rebind them to a newer draft.
            document.querySelectorAll('form').forEach(form=>{
                if(form===draftForm||!form.querySelector('[name="layout_revision"]'))return;
                form.querySelectorAll('button[type="submit"],input[type="submit"]').forEach(button=>{button.disabled=true;});
            });
            say('Private draft saved automatically. Reload to refresh publication and history.');
        }catch{
            autoToggle.checked=false;
            say('Autosave stopped. Your edits remain here; check the session or revision before saving.');
        }finally{
            autosaving=false;sync();scheduleAutosave();
        }
    }
    autoToggle?.addEventListener('change',()=>{
        if(!autoToggle.checked)clearTimeout(autosaveTimer);
        else scheduleAutosave();
    });
    function change(fn) {
        const old=clone(doc);
        if (fn()===false) return;
        undo.push(old); if(undo.length>40) undo.shift();
        redo.length=0; sync(); render(); say('Draft changed. Save to keep changes.');scheduleAutosave();
    }
    function el(tag,text,cls) {
        const node=document.createElement(tag);
        if(text!==null) node.textContent=text;
        if(cls) node.className=cls;
        return node;
    }
    function button(text,fn) {
        const b=el('button',text,'button-secondary'); b.type='button';
        b.addEventListener('click',fn); return b;
    }
    function move(items,i,delta) {
        const j=i+delta;
        if(j<0||j>=items.length) return false;
        [items[i],items[j]]=[items[j],items[i]];
    }
    function choiceControl(label,options,value,callback) {
        const wrap=el('label',label,'visual-range');
        const select=el('select',null);
        for(const option of options){
            const node=el('option',option[0].toUpperCase()+option.slice(1));
            node.value=option;node.selected=option===value;select.append(node);
        }
        select.addEventListener('change',()=>change(()=>callback(select.value)));
        wrap.append(select);return wrap;
    }
    function colorControl(label,value,callback,clear){
        const wrap=el('label',label,'visual-range');
        const input=el('input',null);input.type='color';input.value=value;
        input.addEventListener('change',()=>change(()=>callback(input.value)));
        wrap.append(input,button('Reset',()=>change(clear)));
        return wrap;
    }
    function responsiveControls(label,key,item,min,max,fallback){
        const wrap=el('div',null,'visual-toolbar');
        for(const device of ['tablet','phone']){
            const field=device+'_'+key;
            wrap.append(control(device[0].toUpperCase()+device.slice(1)+' '+label,min,max,item[field]??fallback,v=>{item[field]=v;}),
                button('Reset '+device,()=>change(()=>{delete item[field];})));
        }
        return wrap;
    }
    const defaultEffects={entrance:'none',duration:400,delay:0,shadow:'none',hover:'none'};
    const expandedEffects=new WeakSet();
    function effectControls(item,label){
        const panel=el('details',null,'visual-effect-controls');
        panel.open=expandedEffects.has(item);
        panel.addEventListener('toggle',()=>{
            if(panel.open)expandedEffects.add(item);
            else expandedEffects.delete(item);
        });
        panel.addEventListener('change',()=>{
            if(panel.open)expandedEffects.add(item);
        },true);
        panel.append(el('summary',label+' effects'));
        const current={...defaultEffects,...item.effects};
        const set=(key,value)=>{item.effects={...defaultEffects,...item.effects,[key]:value};};
        panel.append(choiceControl('Entrance animation',['none','fade','rise','zoom'],current.entrance,v=>set('entrance',v)),
            choiceControl('Animation duration (ms)',['200','400','600','800'],String(current.duration),v=>set('duration',Number(v))),
            choiceControl('Animation delay (ms)',['0','100','200','300'],String(current.delay),v=>set('delay',Number(v))),
            choiceControl('Shadow',['none','soft','deep','glow'],current.shadow,v=>set('shadow',v)),
            choiceControl('Hover effect',['none','lift','grow'],current.hover,v=>set('hover',v)),
            button('Reset effects',()=>change(()=>{delete item.effects;})));
        return panel;
    }
    function applyEffects(node,item){
        if(!item.effects||inlinePreview)return;
        for(const [key,value] of Object.entries(item.effects))node.classList.add('vl-'+key+'-'+value);
    }
    function visibleOn(item,device){return !(item.hidden_on??[]).includes(device);}
    function visibilityControl(item,label){
        const group=el('fieldset',null,'visual-device-options');
        group.append(el('legend',label+' visibility'));
        for(const device of ['desktop','tablet','phone']){
            const wrap=el('label','Show on '+device);
            const input=el('input',null);input.type='checkbox';input.checked=visibleOn(item,device);
            input.addEventListener('change',()=>change(()=>{
                const hidden=new Set(item.hidden_on??[]);
                if(input.checked)hidden.delete(device);else hidden.add(device);
                if(hidden.size)item.hidden_on=[...hidden];else delete item.hidden_on;
            }));
            wrap.append(input);group.append(wrap);
        }
        return group;
    }
    function pageNodeLabel(item,index){
        if(item.type==='text'){
            const text=item.text.replace(/\s+/g,' ').trim();
            return 'Text'+(text?' — '+text.slice(0,34)+(text.length>34?'…':''):'');
        }
        const labels={image:'Image',button:'Button',gallery:'Gallery',carousel:'Carousel',tabs:'Tabs',accordion:'Accordion',callout:'Callout',divider:'Divider',spacer:'Spacer',container:'Container',member_links:'Member links',benefits:'Benefits'};
        return labels[item.type]??('Widget '+(index+1));
    }
    function locatePageNode(target){
        for(let ri=0;ri<doc.rows.length;ri++){
            const row=doc.rows[ri];
            if(row===target)return {kind:'row',label:'Row '+(ri+1),items:doc.rows,index:ri};
            for(let ci=0;ci<row.columns.length;ci++){
                const column=row.columns[ci];
                if(column===target)return {kind:'column',label:'Row '+(ri+1)+' · Column '+(ci+1),items:row.columns,index:ci};
                const findWidget=(owner,prefix)=>{
                    for(let wi=0;wi<owner.elements.length;wi++){
                        const item=owner.elements[wi],label=prefix+' · '+pageNodeLabel(item,wi);
                        if(item===target)return {kind:'widget',label,items:owner.elements,index:wi,owner};
                        if(item.type==='container'){
                            const nested=findWidget(item,label);
                            if(nested)return nested;
                        }
                    }
                    return null;
                };
                const found=findWidget(column,'Row '+(ri+1)+' · Column '+(ci+1));
                if(found)return found;
            }
        }
        return null;
    }
    function markPageNode(node,item){
        if(item!==selectedPageNode)return;
        node.classList.add('visual-page-layer-selected');
        node.dataset.pageLayerSelected='true';node.tabIndex=-1;
    }
    function renderPageLayers(){
        // Rebuild the transient item-to-control lookup with the navigator so
        // long-lived draft objects never retain buttons detached by a render.
        pageLayerButtons=new WeakMap();
        pageLayers.replaceChildren();
        updatePanelVisibility();
        if(pageLayers.hidden)return;
        const heading=el('div',null,'visual-page-layers-heading');
        heading.append(el('strong','Layers & properties'),el('small','Select any row, column or widget to inspect it in context.'));
        pageLayers.append(heading);
        const tree=el('ol',null,'visual-page-layer-tree');tree.setAttribute('role','tree');
        const addNode=(list,item,label,kind,children)=>{
            const entry=el('li',null,'visual-page-layer-entry');entry.setAttribute('role','none');
            const choose=button(label,()=>{
                selectedPageNode=item;render();
                requestAnimationFrame(()=>canvas.querySelector('[data-page-layer-selected="true"]')?.scrollIntoView({block:'center',inline:'nearest'}));
            });
            choose.classList.add('visual-page-layer-button');choose.dataset.pageLayerKind=kind;
            choose.setAttribute('role','treeitem');choose.setAttribute('aria-selected',String(selectedPageNode===item));
            pageLayerButtons.set(item,choose);
            entry.append(choose);
            if(children){const branch=el('ol',null);branch.setAttribute('role','group');children(branch);entry.append(branch);}
            list.append(entry);
        };
        const addWidgets=(list,owner)=>owner.elements.forEach((item,index)=>addNode(list,item,pageNodeLabel(item,index),'widget',item.type==='container'?branch=>addWidgets(branch,item):null));
        doc.rows.forEach((row,ri)=>addNode(tree,row,'Row '+(ri+1),'row',rowList=>{
            row.columns.forEach((column,ci)=>addNode(rowList,column,'Column '+(ci+1),'column',columnList=>addWidgets(columnList,column)));
        }));
        if(!doc.rows.length)tree.append(el('li','No layers yet. Add a row or load a starter layout.','muted'));
        pageLayers.append(tree);
        let location=selectedPageNode?locatePageNode(selectedPageNode):null;
        if(selectedPageNode&&!location)selectedPageNode=null;
        if(!location){
            pageLayers.append(el('p','Choose a layer to open its contextual controls.','muted'));
            return;
        }
        const inspector=el('section',null,'visual-page-inspector');inspector.dataset.pageInspector='1';
        inspector.append(el('strong',location.label+' properties'));
        const kindLabel=location.kind[0].toUpperCase()+location.kind.slice(1);
        inspector.append(visibilityControl(selectedPageNode,kindLabel));
        const actions=el('div',null,'visual-toolbar');
        const focus=button('Focus on canvas',()=>{
            canvas.querySelector('[data-page-layer-selected="true"]')?.scrollIntoView({behavior:'smooth',block:'center',inline:'nearest'});
        });focus.dataset.pageLayerAction='focus';actions.append(focus);
        if(location.index>0){
            const up=button(location.kind==='column'?'Move left':'Move up',()=>change(()=>move(location.items,location.index,-1)));
            up.dataset.pageLayerAction='up';actions.append(up);
        }
        if(location.index<location.items.length-1){
            const down=button(location.kind==='column'?'Move right':'Move down',()=>change(()=>move(location.items,location.index,1)));
            down.dataset.pageLayerAction='down';actions.append(down);
        }
        if(location.kind==='row'){
            const duplicate=button('Duplicate row',()=>change(()=>duplicateRow(location.index)));
            duplicate.dataset.pageLayerAction='duplicate';actions.append(duplicate);
        }else if(location.kind==='widget'){
            const duplicate=button('Duplicate widget',()=>change(()=>duplicateElement(location.owner,location.index)));
            duplicate.dataset.pageLayerAction='duplicate';actions.append(duplicate);
        }
        if(location.kind!=='column'){
            const remove=button('Delete '+location.kind,()=>change(()=>{location.items.splice(location.index,1);selectedPageNode=null;}));
            remove.dataset.pageLayerAction='delete';actions.append(remove);
        }
        const clear=button('Clear selection',()=>{selectedPageNode=null;render();});clear.dataset.pageLayerAction='clear';actions.append(clear);
        inspector.append(actions,el('small','Layer edits change only the private browser draft until it is saved and explicitly published.'));
        pageLayers.append(inspector);
    }
    function deviceValue(item,key,fallback){
        if(viewport==='phone')return item['phone_'+key]??item['tablet_'+key]??fallback;
        if(viewport==='tablet')return item['tablet_'+key]??fallback;
        return fallback;
    }
    function bindEditableText(node,item,label='Edit text'){
        node.contentEditable='plaintext-only';node.setAttribute('role','textbox');
        node.setAttribute('aria-label',label);node.setAttribute('aria-multiline','true');
        let textSnapshot=null;
        node.addEventListener('focus',()=>{textSnapshot=clone(doc);});
        node.addEventListener('input',()=>{
            const value=node.innerText;
            if(new TextEncoder().encode(value).length>4000||/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/.test(value)){
                node.textContent=item.text;say('Invalid or oversized text.');return;
            }
            if(value===item.text)return;
            if(textSnapshot){undo.push(textSnapshot);if(undo.length>40)undo.shift();textSnapshot=null;redo.length=0;}
            item.text=value;
            const layerButton=pageLayerButtons.get(item);
            if(layerButton)layerButton.textContent=pageNodeLabel(item,0);
            sync();say('Draft changed. Save to keep changes.');scheduleAutosave();
        });
    }
    function imageAppearance(node,item){
        for(const key of ['rotation','offset_x','offset_y','layer','radius']){
            if(Number.isInteger(item[key]))node.classList.add('vl-'+key+'-'+(item[key]<0?'n'+Math.abs(item[key]):'p'+item[key]));
        }
        for(const device of ['tablet','phone']){
            const value=item[device+'_width'];
            if(Number.isInteger(value))node.classList.add('vl-'+device+'_width-'+value);
        }
    }
    const paletteDefaults={primary:'#d9ae75',secondary:'#b76b80',surface:'#17131b',text:'#f6f5fc',accent:'#a78bfa'};
    let globalColors=paletteDefaults;
    try{
        const parsed=JSON.parse(root.dataset.globalColors??'null');
        if(parsed&&Object.keys(paletteDefaults).every(key=>typeof parsed[key]==='string'&&/^#[0-9a-f]{6}$/i.test(parsed[key])))globalColors=parsed;
    }catch{}
    function paletteControl(label,item,key){
        return choiceControl(label,['local',...Object.keys(paletteDefaults)],item[key]??'local',v=>{
            if(v==='local')delete item[key];else item[key]=v;
        });
    }
    const globalStyleDefaults={
        body:{font:'sans',weight:'normal',color:'inherit',line_height:16},
        heading:{font:'serif',weight:'bold',color:'inherit',line_height:12},
        caption:{font:'sans',weight:'medium',color:'inherit',line_height:14}
    };
    let globalTextStyles=globalStyleDefaults;
    try{
        const parsed=JSON.parse(root.dataset.globalTextStyles??'null');
        if(parsed&&Object.keys(globalStyleDefaults).every(key=>{
            const s=parsed[key];
            return s&&['inherit','sans','serif','mono'].includes(s.font)&&['normal','medium','bold'].includes(s.weight)
                &&(s.color==='inherit'||/^#[0-9a-f]{6}$/i.test(s.color))&&Number.isInteger(s.line_height)&&s.line_height>=10&&s.line_height<=22;
        }))globalTextStyles=parsed;
    }catch{}
    const defaultTypography={line_height:15,letter_spacing:0,style:'normal',transform:'none',decoration:'none'};
    const textPresets={
        editorial:{font:'serif',weight:'medium',typography:{line_height:12,letter_spacing:0,style:'normal',transform:'none',decoration:'none'}},
        modern:{font:'sans',weight:'bold',typography:{line_height:12,letter_spacing:1,style:'normal',transform:'none',decoration:'none'}},
        body:{font:'sans',weight:'normal',typography:{line_height:16,letter_spacing:0,style:'normal',transform:'none',decoration:'none'}},
        caption:{font:'sans',weight:'medium',typography:{line_height:14,letter_spacing:2,style:'normal',transform:'uppercase',decoration:'none'}}
    };
    const styleKeys=['size','align','font','color','weight','color_hex','tablet_size','phone_size','typography','global_text_style','global_color'];
    let copiedTextStyle=null;
    function extractTextStyle(item){
        return Object.fromEntries(styleKeys.filter(key=>Object.hasOwn(item,key)).map(key=>[key,clone(item[key])]));
    }
    function applyTextStyle(item,style){
        for(const key of styleKeys)delete item[key];
        Object.assign(item,clone(style));
    }
    function allTextWidgets(){
        const result=[];
        for(const row of doc.rows)for(const column of row.columns)for(const item of column.elements){
            if(item.type==='text')result.push(item);
            if(item.type==='container')for(const child of item.elements)if(child.type==='text')result.push(child);
        }
        return result;
    }
    function typographyControls(item){
        const panel=el('div',null,'visual-typography-controls');
        const current={...defaultTypography,...item.typography};
        const set=(key,value)=>{item.typography={...defaultTypography,...item.typography,[key]:value};};
        const preset=el('select',null);preset.setAttribute('aria-label','Text style preset');
        const placeholder=el('option','Choose text style');placeholder.value='';preset.append(placeholder);
        for(const [key,label] of [['editorial','Editorial'],['modern','Modern'],['body','Body text'],['caption','Caption']]){
            const option=el('option',label);option.value=key;preset.append(option);
        }
        preset.addEventListener('change',()=>{
            if(!Object.hasOwn(textPresets,preset.value))return;
            change(()=>Object.assign(item,clone(textPresets[preset.value])));
        });
        panel.append(el('strong','Typography and reusable styles'),
            choiceControl('Linked global text style',['local','body','heading','caption'],item.global_text_style??'local',v=>{
                if(v==='local')delete item.global_text_style;else item.global_text_style=v;
            }),
            el('small','Linked styles use published font, weight, color and line height; other settings stay local.'),preset,
            control('Line height (×0.1)',10,22,current.line_height,v=>set('line_height',v)),
            control('Letter spacing (px)',-2,8,current.letter_spacing,v=>set('letter_spacing',v)),
            choiceControl('Font style',['normal','italic'],current.style,v=>set('style',v)),
            choiceControl('Text transform',['none','uppercase','lowercase','capitalize'],current.transform,v=>set('transform',v)),
            choiceControl('Text decoration',['none','underline','line-through'],current.decoration,v=>set('decoration',v)),
            button('Reset typography',()=>change(()=>{delete item.typography;})),
            button('Copy text style',()=>{copiedTextStyle=extractTextStyle(item);render();say('Text style copied in this editor.');}),
            button('Paste text style',()=>change(()=>{
                if(!copiedTextStyle){say('Copy a text style first.');return false;}
                applyTextStyle(item,copiedTextStyle);
            })));
        const apply=button('Apply style to all matching text roles',()=>change(()=>{
            const style=extractTextStyle(item),role=item.heading??'body';
            const targets=allTextWidgets().filter(other=>other!==item&&(other.heading??'body')===role);
            if(!targets.length){say('No other text widgets with this role.');return false;}
            if(!window.confirm('Apply this text style to '+targets.length+' matching widget(s) in this layout?'))return false;
            for(const target of targets)applyTextStyle(target,style);
        }));
        panel.append(apply);
        return panel;
    }
    function textAppearance(node,item){
        node.classList.add('vl-family-'+(item.font??'inherit'),'vl-color-'+(item.color??'inherit'),'vl-weight-'+(item.weight??'normal'));
        if(/^#[0-9a-f]{6}$/i.test(item.color_hex??''))node.style.color=item.color_hex;
        if(item.typography){
            const t=item.typography,n=t.letter_spacing;
            node.classList.add('vl-leading-'+t.line_height,'vl-tracking-'+(n<0?'n'+Math.abs(n):'p'+n),
                'vl-font-style-'+t.style,'vl-text-transform-'+t.transform,'vl-decoration-'+t.decoration);
        }
        if(Object.hasOwn(globalStyleDefaults,item.global_text_style)){
            const s=globalTextStyles[item.global_text_style];
            const fonts={inherit:'inherit',sans:'system-ui,sans-serif',serif:'Georgia,serif',mono:'monospace'};
            const weights={normal:400,medium:500,bold:700};
            node.classList.add('vl-global-text-'+item.global_text_style);
            node.style.fontFamily=fonts[s.font];node.style.fontWeight=String(weights[s.weight]);
            node.style.color=s.color;node.style.lineHeight=String(s.line_height/10);
        }
        if(Object.hasOwn(paletteDefaults,item.global_color)){
            node.classList.add('vl-global-color-'+item.global_color);
            node.style.color=globalColors[item.global_color];
        }
        for(const device of ['tablet','phone']){
            const value=item[device+'_size'];
            if(Number.isInteger(value))node.classList.add('vl-'+device+'_size-'+value);
        }
    }
    function rowAppearance(node,row){
        node.classList.add('vl-bg-'+(row.background??'none'),'vl-pad-'+(row.padding??0),'visual-background-grid');
        if(/^#[0-9a-f]{6}$/i.test(row.background_hex??''))node.style.backgroundColor=row.background_hex;
        if(Object.hasOwn(paletteDefaults,row.global_background)){
            node.classList.add('vl-global-bg-'+row.global_background);
            node.style.backgroundColor=globalColors[row.global_background];
        }
        if(row.background_gradient){
            const g=row.background_gradient;
            node.style.backgroundImage='linear-gradient('+g.angle+'deg,'+g.from+','+g.to+')';
        }
        if(row.vertical_align)node.classList.add('vl-vertical-'+row.vertical_align);
        if(row.phone_order)node.classList.add('vl-phone-order-'+row.phone_order);
        if(Number.isSafeInteger(row.background_asset_id)&&row.background_asset_id>0){
            const bg=el('img',null,'structured-row-background vl-fit-'+(row.background_fit??'cover')+' vl-opacity-'+(row.background_opacity??100));
            bg.src='/admin/design/asset/'+row.background_asset_id;bg.alt='';bg.setAttribute('aria-hidden','true');
            const p=row.background_position??{x:50,y:50};
            bg.style.objectPosition=p.x+'% '+p.y+'%';
            node.append(bg);
        }
        if(row.background_overlay){
            const overlay=el('span',null,'structured-row-overlay vl-overlay-opacity-'+row.background_overlay.opacity);
            overlay.style.backgroundColor=row.background_overlay.color;
            overlay.setAttribute('aria-hidden','true');
            node.append(overlay);
        }
    }
    function advancedBackgroundControls(row){
        const group=el('div',null,'visual-background-controls');
        const gradient=row.background_gradient??{from:'#17131b',to:'#52235a',angle:135};
        const overlay=row.background_overlay??{color:'#000000',opacity:35};
        const position=row.background_position??{x:50,y:50};
        const setGradient=(key,value)=>{row.background_gradient={...gradient,[key]:value};};
        const setOverlay=(key,value)=>{row.background_overlay={...overlay,[key]:value};};
        const setPosition=(key,value)=>{row.background_position={...position,[key]:value};};
        const toggle=(label,active,handler)=>{
            const wrap=el('label',label);
            const input=el('input',null);input.type='checkbox';input.checked=active;
            input.addEventListener('change',()=>change(()=>handler(input.checked)));
            wrap.append(input);return wrap;
        };
        group.append(el('strong','Advanced background'),
            toggle('Enable gradient',!!row.background_gradient,on=>{
                if(on)row.background_gradient={...gradient};else delete row.background_gradient;
            }),
            colorControl('Gradient start',gradient.from,v=>setGradient('from',v),()=>setGradient('from','#17131b')),
            colorControl('Gradient end',gradient.to,v=>setGradient('to',v),()=>setGradient('to','#52235a')),
            choiceControl('Gradient angle',['0','45','90','135','180','225','270','315'],String(gradient.angle),v=>setGradient('angle',Number(v))),
            choiceControl('Background horizontal position',Array.from({length:21},(_,i)=>String(i*5)),String(position.x),v=>setPosition('x',Number(v))),
            choiceControl('Background vertical position',Array.from({length:21},(_,i)=>String(i*5)),String(position.y),v=>setPosition('y',Number(v))),
            button('Reset image position',()=>change(()=>{delete row.background_position;})),
            toggle('Enable overlay',!!row.background_overlay,on=>{
                if(on)row.background_overlay={...overlay};else delete row.background_overlay;
            }),
            colorControl('Overlay color',overlay.color,v=>setOverlay('color',v),()=>setOverlay('color','#000000')),
            control('Overlay opacity (%)',0,100,overlay.opacity,v=>setOverlay('opacity',v)));
        return group;
    }
    function control(label,min,max,value,callback) {
        const wrap=el('label',label,'visual-range');
        const input=el('input',null); input.type='range'; input.min=min; input.max=max; input.value=value;
        const out=el('output',String(value));
        input.addEventListener('input',()=>{out.textContent=input.value;});
        input.addEventListener('change',()=>change(()=>callback(Number(input.value))));
        wrap.append(input,out); return wrap;
    }
    const subtreeCount=e=>1+(e.type==='container'?e.elements.reduce((n,child)=>n+subtreeCount(child),0):0);
    const rowElementCount=r=>r.columns.reduce((n,c)=>n+c.elements.reduce((m,e)=>m+subtreeCount(e),0),0);
    const elementCount=()=>doc.rows.reduce((n,r)=>n+rowElementCount(r),0);
    const capacity=column=>column.type==='container'?12:20;
    function splitColumn(row,index) {
        const column=row.columns[index];
        if(row.columns.length>=6||column.width<2){say('This column cannot be split further.');return false;}
        const width=Math.floor(column.width/2);
        column.width-=width;
        row.columns.splice(index+1,0,{width,elements:[]});
    }
    function mergeColumn(row,index) {
        if(row.columns.length===1){say('Keep at least one column in each row.');return false;}
        const source=row.columns[index];
        const target=row.columns[index===0?1:index-1];
        if(source.elements.length+target.elements.length>20){say('Combined column would exceed the element limit.');return false;}
        target.width+=source.width;
        if(index===0)target.elements.unshift(...source.elements);
        else target.elements.push(...source.elements);
        row.columns.splice(index,1);
    }
    function insertTemplate(key) {
        const text=(value,size,weight='normal')=>({type:'text',text:value,size,align:'left',weight});
        const column=(width,heading,body)=>({width,elements:[text(heading,28,'bold'),text(body,16)]});
        const templates={
            intro:{columns:[{width:12,elements:[text('Welcome',48,'bold'),text('Introduce your website here.',20)]}],gap:16,padding:24,background:'ink'},
            'two-column':{columns:[column(6,'About','Add a short introduction.'),column(6,'Discover more','Add information here.')],gap:24,padding:16},
            'three-column':{columns:[column(4,'First highlight','Add your text.'),column(4,'Second highlight','Add your text.'),column(4,'Third highlight','Add your text.')],gap:16,padding:16}
        };
        if(!Object.prototype.hasOwnProperty.call(templates,key))return false;
        const row=templates[key];
        if(doc.rows.length>=30||elementCount()+rowElementCount(row)>200){
            say('Layout limit reached.');return false;
        }
        doc.rows.push(row);
    }
    function applyStarterLayout(button) {
        let starter;
        try { starter=JSON.parse(button.dataset.starterLayout||''); }
        catch { say('This starter layout could not be read. Reload the editor.');return; }
        if(starter?.version!==1||!Array.isArray(starter.rows)||starter.rows.length<1||starter.rows.length>30){
            say('This starter layout is invalid. Reload the editor.');return;
        }
        const name=button.dataset.starterName||'Professional starter';
        if(doc.rows.length&&!window.confirm('Replace the current unsaved canvas with '+name+'? You can undo this change until you leave the editor.'))return;
        // A full-page replacement always requires a deliberate save, even if
        // the administrator had autosave enabled for smaller canvas edits.
        if(autoToggle?.checked){autoToggle.checked=false;clearTimeout(autosaveTimer);}
        change(()=>{
            doc=clone(starter);
            selectedCanvasImage=null;selectedLayerWidget=null;copiedWidget=null;
        });
        say(name+' loaded. Review and customize it, then save the private draft when ready.');
    }
    function insertSavedSection() {
        const select=root.querySelector('[data-section-choice]');
        const raw=select?.selectedOptions[0]?.dataset.sectionRow;
        if(!raw){say('Choose a saved section first.');return false;}
        let row;
        try{row=JSON.parse(raw);}catch{say('Saved section is invalid.');return false;}
        if(!Array.isArray(row?.columns)||doc.rows.length>=30||
            elementCount()+rowElementCount(row)>200||imageCount()+rowImageCount(row)>200){
            say('Layout limit reached.');return false;
        }
        const placement=root.querySelector('[data-section-position]')?.value??'end';
        const index=placement==='end'?doc.rows.length:Number(placement);
        if(!Number.isInteger(index)||index<0||index>doc.rows.length){say('Choose an insertion position.');return false;}
        const rows=[...doc.rows];
        rows.splice(index,0,row);
        const proposed={version:doc.version,rows};
        if(new TextEncoder().encode(JSON.stringify(proposed)).length>131072){
            say('Layout would exceed the size limit.');return false;
        }
        doc.rows.splice(index,0,clone(row));
    }
    function duplicateRow(index) {
        const row=doc.rows[index];
        if(doc.rows.length>=30||elementCount()+rowElementCount(row)>200){
            say('Layout limit reached.');return false;
        }
        if(imageCount()+rowImageCount(row)>200){say('Layout image limit reached.');return false;}
        doc.rows.splice(index+1,0,clone(row));
    }
    function insertWidgetCopy(target,index,item) {
        if(!item||!liveColumn(target)||!Number.isInteger(index)||index<0||index>target.elements.length){say('Choose a valid widget and destination.');return false;}
        if(target.type==='container'&&item.type==='container'){say('Containers cannot be nested.');return false;}
        if(elementCount()+subtreeCount(item)>200||target.elements.length>=capacity(target)){say('Element limit reached.');return false;}
        if(imageCount()+elementImageCount(item)>200){say('Layout image limit reached.');return false;}
        const copy=clone(item);
        const bytes=new TextEncoder();
        const size=bytes.encode(JSON.stringify(doc)).length+bytes.encode(JSON.stringify(copy)).length+(target.elements.length?1:0);
        if(size>131072){say('Layout would exceed the size limit.');return false;}
        target.elements.splice(index,0,copy);
    }
    function duplicateElement(column,index) {
        return insertWidgetCopy(column,index+1,column.elements[index]);
    }
    function copyWidget(item){
        copiedWidget=clone(item);
        say('Widget copied in this editor. Paste it at a destination.');
    }
    function pasteWidget(target,index){
        if(!copiedWidget){say('Copy a widget first.');return false;}
        return insertWidgetCopy(target,index,copiedWidget);
    }
    const elementImageCount=e=>e.type==='image'?1:['gallery','carousel'].includes(e.type)?e.items.length:e.type==='container'?e.elements.reduce((n,child)=>n+elementImageCount(child),0):0;
    const rowImageCount=r=>(r.background_asset_id?1:0)+r.columns.reduce((n,c)=>n+c.elements.reduce((m,e)=>m+elementImageCount(e),0),0);
    const imageCount=()=>doc.rows.reduce((n,r)=>n+rowImageCount(r),0);
    function selectedImage(){
        const id=Number(assets.value);
        if(!Number.isSafeInteger(id)||id<1){say('Select a design image first.');return null;}
        if(imageCount()>=200){say('Layout image limit reached.');return null;}
        return {asset_id:id,alt:''};
    }
    function galleryPreview(item){
        const gallery=el('div',null,'structured-gallery vl-gallery-'+item.columns+' vl-gap-'+item.gap);
        for(const image of item.items){
            if(!Number.isSafeInteger(image.asset_id)||image.asset_id<1)continue;
            const img=el('img',null);img.src='/admin/design/asset/'+image.asset_id;img.alt=image.alt;gallery.append(img);
        }
        return gallery;
    }
    function buttonPreview(item){
        const wrap=el('div',null,'vl-align-'+item.align);
        const node=el('span',item.label,'structured-button vl-button-'+item.variant);
        wrap.append(node);return wrap;
    }
    function stringControl(label,value,max,valid,callback){
        const wrap=el('label',label,'visual-range');
        const input=el('input',null);input.type='text';input.value=value;input.maxLength=max;
        input.addEventListener('change',()=>{
            if(!valid(input.value)){input.value=value;say('Invalid '+label.toLowerCase()+'.');return;}
            if(input.value!==value)change(()=>callback(input.value));
        });
        wrap.append(input);return wrap;
    }
    function widgetBodyControl(label,value,callback){
        const wrap=el('label',label,'visual-range');
        const input=el('textarea',null);input.value=value;input.rows=3;input.maxLength=2000;
        input.addEventListener('change',()=>{
            if(new TextEncoder().encode(input.value).length>2000||/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/.test(input.value)){
                input.value=value;say('Invalid or oversized widget text.');return;
            }
            if(input.value!==value)change(()=>callback(input.value));
        });
        wrap.append(input);return wrap;
    }
    function validWidgetTitle(value){
        return value.trim()!==''&&new TextEncoder().encode(value).length<=120&&!/[\x00-\x1f\x7f]/.test(value);
    }
    function tabsPreview(item){
        const node=el('div',null,'structured-tabs vl-tabs-'+item.variant);
        node.dataset.visualTabs='1';
        for(const entry of item.items){
            const panel=el('section',null);panel.dataset.tabPanel='1';
            const title=el('h3',entry.title);title.dataset.tabTitle='1';
            panel.append(title,el('div',entry.body,'structured-widget-body'));node.append(panel);
        }
        const scope=el('div',null);scope.append(node);window.AdultCoreVisualWidgets?.enhance(scope);
        return node;
    }
    function carouselPreview(item){
        const node=el('div',null,'structured-carousel vl-carousel-height-'+item.height+' vl-carousel-'+item.fit);
        node.dataset.visualCarousel='1';
        const track=el('div',null,'structured-carousel-track');track.tabIndex=0;
        track.setAttribute('aria-label','Image carousel, scroll to browse');
        for(const entry of item.items){
            const slide=el('div',null,'structured-carousel-slide'),img=el('img',null);
            img.src='/admin/design/asset/'+entry.asset_id;img.alt=entry.alt;slide.append(img);track.append(slide);
        }
        node.append(track);const scope=el('div',null);scope.append(node);window.AdultCoreVisualWidgets?.enhance(scope);
        return node;
    }
    const memberActionLabels={join:'Get access',login:'Sign in',account:'My account',library:'My library',recover:'Recover account'};
    function memberLinksPreview(item){
        const node=el('section',null,'structured-member-links vl-bg-'+item.background+' vl-align-'+item.align);
        const nav=el('div',null,'structured-member-actions');
        item.actions.forEach(action=>nav.append(el('span',memberActionLabels[action],'structured-button vl-button-outline')));
        node.append(el('h3',item.title),el('div',item.body,'structured-widget-body'),nav);return node;
    }
    function benefitsPreview(item){
        const node=el('section',null,'structured-benefits vl-benefits-'+item.variant),list=el('ul',null);
        item.items.forEach(value=>list.append(el('li',value)));
        node.append(el('h3',item.title),list);return node;
    }
    function accordionPreview(item){
        const group=el('div',null,'structured-accordion vl-accordion-'+item.variant);
        for(const entry of item.items){
            const details=el('details',null);details.open=entry.open;
            details.append(el('summary',entry.title),el('div',entry.body,'structured-widget-body'));
            group.append(details);
        }
        return group;
    }
    function calloutPreview(item){
        const node=el('aside',null,'structured-callout vl-bg-'+item.background+' vl-align-'+item.align);
        node.append(el('strong',item.title),el('div',item.body,'structured-widget-body'));
        return node;
    }
    function addElement(column,type,index=column.elements.length) {
        const count=elementCount();
        if(count>=200||column.elements.length>=capacity(column)||(type==='container'&&column.type==='container')){say('Element or nesting limit reached.');return false;}
        if(type==='text')column.elements.splice(index,0,{type,text:'Edit this text',size:24,align:'left'});
        else if(type==='spacer')column.elements.splice(index,0,{type,height:24});
        else if(type==='divider')column.elements.splice(index,0,{type,width:100,weight:1,color:'inherit'});
        else if(type==='button')column.elements.splice(index,0,{type,label:'Get access',target:'/join',variant:'solid',align:'center'});
        else if(type==='tabs')column.elements.splice(index,0,{type,items:[{title:'First tab',body:'Add your content here.'}],variant:'outlined'});
        else if(type==='carousel'){
            const image=selectedImage();if(!image)return false;
            column.elements.splice(index,0,{type,items:[image],height:320,fit:'contain'});
        }
        else if(type==='member_links')column.elements.splice(index,0,{type,title:'Member access',body:'Manage your membership or sign in.',actions:['join','login','account','library'],background:'ink',align:'center'});
        else if(type==='benefits')column.elements.splice(index,0,{type,title:'Membership information',items:['Describe an included benefit'],variant:'check'});
        else if(type==='accordion')column.elements.splice(index,0,{type,items:[{title:'Frequently asked question',body:'Add your answer here.',open:false}],variant:'outlined'});
        else if(type==='callout')column.elements.splice(index,0,{type,title:'Important information',body:'Add a note for your visitors.',background:'plum',align:'left'});
        else if(type==='container')column.elements.splice(index,0,{type,elements:[],direction:'stack',gap:12,padding:16,background:'none'});
        else if(type==='gallery'){
            const image=selectedImage();if(!image)return false;
            column.elements.splice(index,0,{type,items:[image],columns:2,gap:12});
        }
        else {
            if(type!=='image')return false;
            const image=selectedImage();if(!image)return false;
            column.elements.splice(index,0,{type:'image',asset_id:image.asset_id,width:100,alt:''});
        }
    }
    function liveColumn(target){
        return doc.rows.some(row=>row.columns.some(column=>column===target||
            column.elements.some(item=>item.type==='container'&&item===target)));
    }
    function canTransfer(source,index,target){
        return liveColumn(source)&&liveColumn(target)&&!!source.elements[index]&&
            (source===target||target.elements.length<capacity(target))&&
            !(target.type==='container'&&source.elements[index].type==='container');
    }
    function canvasDrop(node,target,index){
        node.addEventListener('dragover',event=>{
            if(!inlinePreview||!drag)return;
            const valid=drag.palette?
                target.elements.length<capacity(target)&&!(drag.palette==='container'&&target.type==='container'):
                canTransfer(drag.source,drag.ei,target);
            if(!valid)return;
            event.preventDefault();event.stopPropagation();
            event.dataTransfer.dropEffect=drag.palette?'copy':'move';
            node.classList.add('visual-canvas-drop-active');
        });
        node.addEventListener('dragleave',()=>node.classList.remove('visual-canvas-drop-active'));
        node.addEventListener('drop',event=>{
            if(!inlinePreview||!drag)return;
            event.preventDefault();event.stopPropagation();
            node.classList.remove('visual-canvas-drop-active');
            const current=drag;drag=null;
            if(!liveColumn(target))return;
            if(current.palette)change(()=>addElement(target,current.palette,index));
            else transfer(current.source,current.ei,target,index);
        });
    }
    function canvasDropZone(target,index){
        const zone=el('div','Drop widget here','visual-canvas-drop-zone');
        zone.dataset.canvasDropIndex=String(index);
        canvasDrop(zone,target,index);
        const paste=button('Paste widget',()=>change(()=>pasteWidget(target,index)));
        paste.dataset.canvasPaste='1';
        zone.append(paste);
        return zone;
    }
    function canvasWidgetTools(holder,source,index){
        const item=source.elements[index];
        const tools=el('div',null,'visual-canvas-widget-tools');
        const handle=button('Move '+item.type,()=>say('Drag to a drop zone or use the destination control.'));
        handle.draggable=true;handle.dataset.canvasWidgetDrag='1';
        handle.addEventListener('dragstart',event=>{
            drag={source,ei:index};
            event.dataTransfer.effectAllowed='move';event.dataTransfer.setData('text/plain','canvas-widget');
        });
        handle.addEventListener('dragend',()=>{drag=null;canvas.querySelectorAll('.visual-canvas-drop-active').forEach(node=>node.classList.remove('visual-canvas-drop-active'));});
        const up=button('↑',()=>change(()=>move(source.elements,index,-1)));
        const down=button('↓',()=>change(()=>move(source.elements,index,1)));
        up.disabled=index===0;down.disabled=index===source.elements.length-1;
        up.setAttribute('aria-label','Move '+item.type+' earlier');down.setAttribute('aria-label','Move '+item.type+' later');
        const destinations=new Map(),select=el('select',null);
        select.setAttribute('aria-label','Move canvas '+item.type+' to');
        const placeholder=el('option','Move to…');placeholder.value='';select.append(placeholder);
        const add=(target,key,label)=>{
            if(target===source||!canTransfer(source,index,target))return;
            const option=el('option',label);option.value=key;select.append(option);destinations.set(key,target);
        };
        doc.rows.forEach((row,ri)=>{
            if(!visibleOn(row,viewport))return;
            row.columns.forEach((column,ci)=>{
                if(!visibleOn(column,viewport))return;
                const key=ri+':'+ci,label='Row '+(ri+1)+', column '+(ci+1);
                add(column,key,label);
                column.elements.forEach((group,gi)=>{
                    if(group.type==='container'&&visibleOn(group,viewport))add(group,key+':'+gi,label+', container '+(gi+1));
                });
            });
        });
        select.disabled=destinations.size===0;
        select.addEventListener('change',()=>{
            const target=destinations.get(select.value);
            if(target)transfer(source,index,target,target.elements.length);
        });
        const duplicate=button('Duplicate widget',()=>change(()=>duplicateElement(source,index)));
        duplicate.dataset.canvasDuplicate='1';
        const copy=button('Copy widget',()=>copyWidget(item));copy.dataset.canvasCopy='1';
        tools.append(handle,up,down,select,duplicate,copy);
        if(source.type==='container'&&source.direction==='free'&&viewport!=='phone'){
            tools.append(freeAlignmentTools(item,index));
        }
        holder.prepend(tools);
    }
    function renderCanvasWidgets(host,source,nested=false){
        source.elements.forEach((item,index)=>{
            if(!visibleOn(item,viewport))return;
            if(inlinePreview)host.append(canvasDropZone(source,index));
            const holder=el('div',null,(nested?'structured-container-item':'visual-canvas-widget')+(inlinePreview?' visual-canvas-editable-widget':''));
            markPageNode(holder,item);
            previewElement(holder,item);
            if(inlinePreview)canvasWidgetTools(holder,source,index);
            host.append(holder);
        });
        if(inlinePreview)host.append(canvasDropZone(source,source.elements.length));
    }
    function placement(item,index){
        return item.placement??{x:0,y:Math.min(90,index*10),width:50,layer:0};
    }
    function snapCoordinate(value,step,min,max){
        return Math.max(min,Math.min(max,step?Math.round(value/step)*step:Math.round(value)));
    }
    function smartSnapControls(){
        const label=el('label','Snap to nearby widgets ');
        const input=el('input',null);input.type='checkbox';input.dataset.freeSmartSnap='1';input.checked=smartSnap;
        input.addEventListener('change',()=>{
            smartSnap=input.checked;
            for(const other of canvas.querySelectorAll('[data-free-smart-snap]'))other.checked=smartSnap;
            say(smartSnap?'Nearby widget snapping enabled.':'Nearby widget snapping disabled.');
        });
        label.append(input);return label;
    }
    function nearbyPlacement(p,peers){
        let bestX=null,bestY=null;
        const offsets=[0,p.width/2,p.width];
        for(const peer of peers){
            for(const edge of [peer.x,peer.x+peer.width/2,peer.x+peer.width]){
                for(const offset of offsets){
                    const x=Math.round(edge-offset),distance=Math.abs(x-p.x);
                    if(x>=0&&x+p.width<=100&&distance<=2&&(!bestX||distance<bestX.distance)){
                        bestX={value:x,guide:edge,distance};
                    }
                }
            }
            const distance=Math.abs(peer.y-p.y);
            if(distance<=2&&(!bestY||distance<bestY.distance))bestY={value:peer.y,guide:peer.y,distance};
        }
        return {p:{...p,x:bestX?.value??p.x,y:bestY?.value??p.y},x:bestX?.guide,y:bestY?.guide};
    }
    function gridControls(){
        const label=el('label','Snap pointer movement to grid','visual-range');
        const select=el('select',null);select.dataset.freeGridStep='1';
        for(const step of [0,5,10]){
            const option=el('option',step?step+'% grid':'Off');option.value=String(step);select.append(option);
        }
        select.value=String(gridStep);
        select.addEventListener('change',()=>{
            const next=Number(select.value);
            if(![0,5,10].includes(next))return;
            gridStep=next;
            for(const other of canvas.querySelectorAll('[data-free-grid-step]'))other.value=String(gridStep);
            for(const stage of canvas.querySelectorAll('[data-free-grid-stage]'))showGrid(stage);
            say(gridStep?'Pointer snapping enabled: '+gridStep+'%.':'Pointer snapping disabled.');
        });
        label.append(select);
        return label;
    }
    function rulerControls(){
        const label=el('label','Show canvas rulers ');
        const input=el('input',null);input.type='checkbox';input.checked=showRulers;input.dataset.freeRulerToggle='1';
        input.addEventListener('change',()=>{
            showRulers=input.checked;
            for(const other of canvas.querySelectorAll('[data-free-ruler-toggle]'))other.checked=showRulers;
            for(const ruler of canvas.querySelectorAll('[data-free-ruler]'))ruler.hidden=!showRulers;
        });
        label.append(input);return label;
    }
    function canvasRuler(axis){
        const ruler=el('div',null,'visual-free-ruler visual-free-ruler-'+axis);
        ruler.dataset.freeRuler=axis;ruler.hidden=!showRulers;ruler.setAttribute('aria-hidden','true');
        for(const value of [0,25,50,75,100]){
            const tick=el('span',value+'%');
            tick.style[axis==='x'?'left':'top']=value+'%';
            tick.dataset.rulerTick=String(value);ruler.append(tick);
        }
        return ruler;
    }
    function showGrid(stage){
        if(gridStep){
            stage.style.backgroundImage='linear-gradient(to right, rgba(128,128,128,.28) 1px, transparent 1px), linear-gradient(to bottom, rgba(128,128,128,.28) 1px, transparent 1px)';
            stage.style.backgroundSize=gridStep+'% '+gridStep+'%';
        }else{
            stage.style.removeProperty('background-image');stage.style.removeProperty('background-size');
        }
    }
    function freeLayerTools(group,stage,visibleOnly=false){
        const panel=el('details',null,'visual-free-layer-tools');
        panel.dataset.freeLayerTools='1';
        panel.append(el('summary','Canvas layers'));
        const entries=group.elements.map((item,index)=>({item,index,p:placement(item,index)}))
            .filter(e=>!visibleOnly||visibleOn(e.item,viewport))
            .sort((a,b)=>b.p.layer-a.p.layer||b.index-a.index);
        panel.open=entries.some(e=>e.item===selectedLayerWidget);
        function highlight(item){
            selectedLayerWidget=item;
            for(const node of canvas.querySelectorAll('.visual-free-widget-selected'))node.classList.remove('visual-free-widget-selected');
            for(const select of canvas.querySelectorAll('[data-free-layer-select]'))select.setAttribute('aria-pressed','false');
            const entry=entries.find(e=>e.item===item);
            if(!entry)return;
            stage.querySelector(':scope > [data-free-widget-index="'+entry.index+'"]')?.classList.add('visual-free-widget-selected');
            panel.querySelector('[data-free-layer-select="'+entry.index+'"]')?.setAttribute('aria-pressed','true');
        }
        panel.append(button('Clear layer selection',()=>highlight(null)));
        for(const entry of entries){
            const row=el('div',null,'visual-toolbar');
            const choose=button('Widget '+(entry.index+1)+' ('+entry.item.type+')',()=>highlight(entry.item));
            choose.dataset.freeLayerSelect=String(entry.index);
            choose.setAttribute('aria-pressed',String(selectedLayerWidget===entry.item));
            const label=el('label','Layer ');
            const level=el('select',null);level.dataset.freeLayerLevel=String(entry.index);
            level.setAttribute('aria-label','Layer of widget '+(entry.index+1));
            for(let i=0;i<=5;i++)level.add(new Option(String(i),String(i)));
            level.value=String(entry.p.layer);
            level.addEventListener('change',()=>{
                const value=Number(level.value);
                if(!Number.isInteger(value)||value<0||value>5)return;
                const p=placement(entry.item,entry.index);
                if(value===p.layer)return;
                selectedLayerWidget=entry.item;
                change(()=>{entry.item.placement={...p,layer:value};});
                const selected=canvas.querySelector('[data-free-layer-select][aria-pressed="true"]');
                selected?.closest('.visual-toolbar')?.querySelector('[data-free-layer-level]')?.focus({preventScroll:true});
            });
            const lockLabel=el('label','Lock pointer movement ');
            const lock=el('input',null);lock.type='checkbox';lock.dataset.freePointerLock=String(entry.index);
            lock.checked=pointerLocked.has(entry.item);
            lock.addEventListener('change',()=>{
                if(lock.checked)pointerLocked.add(entry.item);else pointerLocked.delete(entry.item);
                const holder=stage.querySelector(':scope > [data-free-widget-index="'+entry.index+'"]');
                if(holder){
                    holder.classList.toggle('visual-free-widget-locked',lock.checked);
                    holder.querySelectorAll(':scope > .visual-free-move,:scope > .visual-free-resize').forEach(handle=>{handle.disabled=lock.checked;});
                }
                say(lock.checked?'Widget pointer movement and resizing locked.':'Widget pointer movement and resizing unlocked.');
            });
            lockLabel.append(lock);
            label.append(level);row.append(choose,label,lockLabel);panel.append(row);
        }
        panel.append(el('small','Frontmost layers first. Equal layers follow reverse document order. Select a widget to outline it without changing its layout.'));
        return panel;
    }
    function freeGroupTools(group,visibleOnly=false,stage=null){
        const panel=el('details',null,'visual-free-group-tools');
        panel.dataset.freeGroupTools='1';
        panel.append(el('summary','Align or space multiple widgets'));
        const entries=group.elements.map((item,index)=>({item,index})).filter(e=>!visibleOnly||visibleOn(e.item,viewport));
        function updateHighlights(){
            if(!stage)return;
            for(const choice of choices){
                stage.querySelector(':scope > [data-free-widget-index="'+choice.entry.index+'"]')?.classList.toggle('visual-free-group-selected',choice.box.checked);
            }
            count.textContent=choices.filter(c=>c.box.checked).length+' selected';
        }
        const choices=entries.map(entry=>{
            const box=el('input',null);box.type='checkbox';box.dataset.freeGroupSelect=String(entry.index);
            box.addEventListener('change',updateHighlights);
            const label=el('label',null);label.append(box,document.createTextNode(' Widget '+(entry.index+1)+' ('+entry.item.type+')'));
            panel.append(label);
            return {entry,box};
        });
        const toolbar=el('div',null,'visual-toolbar');
        const count=el('output','0 selected');count.setAttribute('aria-live','polite');count.dataset.freeGroupCount='1';
        toolbar.append(button('Select all',()=>{choices.forEach(c=>{c.box.checked=true;});updateHighlights();}),
            button('Clear selection',()=>{choices.forEach(c=>{c.box.checked=false;});updateHighlights();}),count);
        const commands={left:'Align selected left',center:'Align selected center',right:'Align selected right',top:'Align selected top',horizontal:'Space horizontally',vertical:'Space vertical anchors',narrow:'Match smallest width',wide:'Match largest width',moveLeft:'Move group left 5%',moveRight:'Move group right 5%',moveUp:'Move group up 5%',moveDown:'Move group down 5%'};
        function apply(command){
            const selected=choices.filter(c=>c.box.checked).map(c=>({...c.entry,p:placement(c.entry.item,c.entry.index)}));
            if(selected.length<2){say('Select at least two widgets.');return;}
            let next;
            if(command==='horizontal'){
                const ordered=selected.slice().sort((a,b)=>a.p.x-b.p.x||a.index-b.index);
                const total=ordered.reduce((n,e)=>n+e.p.width,0);
                if(total>100){say('Selected widget widths exceed 100%; resize before spacing horizontally.');return;}
                const gap=(100-total)/(ordered.length-1);
                let cursor=0;
                next=ordered.map(e=>{const p={...e.p,x:Math.min(100-e.p.width,Math.round(cursor))};cursor+=e.p.width+gap;return {...e,p};});
            }else if(command==='vertical'){
                next=selected.slice().sort((a,b)=>a.p.y-b.p.y||a.index-b.index).map((e,i)=>({...e,p:{...e.p,y:Math.round(i*90/(selected.length-1))}}));
            }else if(command.startsWith('move')){
                const delta={moveLeft:[-5,0],moveRight:[5,0],moveUp:[0,-5],moveDown:[0,5]}[command];
                const minX=Math.min(...selected.map(e=>e.p.x));
                const maxX=Math.max(...selected.map(e=>e.p.x+e.p.width));
                const minY=Math.min(...selected.map(e=>e.p.y));
                const maxY=Math.max(...selected.map(e=>e.p.y));
                const dx=Math.max(-minX,Math.min(100-maxX,delta[0]));
                const dy=Math.max(-minY,Math.min(90-maxY,delta[1]));
                next=selected.map(e=>({...e,p:{...e.p,x:e.p.x+dx,y:e.p.y+dy}}));
            }else if(command==='narrow'||command==='wide'){
                const widths=selected.map(e=>e.p.width);
                const width=command==='narrow'?Math.min(...widths):Math.max(...widths);
                next=selected.map(e=>({...e,p:{...e.p,width,x:Math.min(e.p.x,100-width)}}));
            }else{
                next=selected.map(e=>({...e,p:command==='top'?{...e.p,y:0}:{...e.p,x:command==='left'?0:command==='right'?100-e.p.width:Math.round((100-e.p.width)/2)}}));
            }
            if(next.every(e=>JSON.stringify(e.p)===JSON.stringify(placement(e.item,e.index)))){say('Selected widgets are already positioned.');return;}
            change(()=>{for(const e of next)e.item.placement=e.p;});
        }
        for(const command of Object.keys(commands)){
            const control=button(commands[command],()=>apply(command));control.dataset.freeGroupAction=command;toolbar.append(control);
        }
        panel.append(toolbar,el('small','Horizontal spacing uses the full canvas width. Vertical spacing distributes top anchors, not widget heights. Check overlap in preview.'));
        return panel;
    }
    function freeAlignmentTools(item,index){
        const tools=el('div',null,'visual-toolbar');
        tools.setAttribute('role','group');
        tools.setAttribute('aria-label','Free canvas widget alignment');
        tools.dataset.freeAlignment='1';
        const commands={
            left:p=>({...p,x:0}),
            center:p=>({...p,x:Math.round((100-p.width)/2)}),
            right:p=>({...p,x:100-p.width}),
            top:p=>({...p,y:0}),
            stretch:p=>({...p,x:0,width:100}),
            front:p=>({...p,layer:5}),
            back:p=>({...p,layer:0})
        };
        const labels={left:'Align left',center:'Align center',right:'Align right',top:'Align top',stretch:'Full width',front:'Bring to front layer',back:'Send to back layer'};
        for(const key of Object.keys(commands)){
            const control=button(labels[key],()=>change(()=>{
                const old=placement(item,index),next=commands[key](old);
                if(JSON.stringify(old)===JSON.stringify(next))return false;
                item.placement=next;
            }));
            control.dataset.freeAlign=key;
            tools.append(control);
        }
        const nudge=button('Nudge with arrow keys',()=>say('Use arrow keys to move 1%; hold Shift to move 5%.'));
        nudge.dataset.freeNudge='1';
        nudge.title='Arrow keys move 1%; Shift + arrow keys move 5%';
        nudge.setAttribute('aria-keyshortcuts','ArrowLeft ArrowRight ArrowUp ArrowDown Shift+ArrowLeft Shift+ArrowRight Shift+ArrowUp Shift+ArrowDown');
        nudge.addEventListener('keydown',event=>{
            const direction={ArrowLeft:[-1,0],ArrowRight:[1,0],ArrowUp:[0,-1],ArrowDown:[0,1]}[event.key];
            if(!direction||event.altKey||event.ctrlKey||event.metaKey||event.isComposing)return;
            event.preventDefault();
            const p=placement(item,index),step=event.shiftKey?5:1;
            const x=Math.max(0,Math.min(100-p.width,p.x+direction[0]*step));
            const y=Math.max(0,Math.min(90,p.y+direction[1]*step));
            if(x===p.x&&y===p.y){say('Canvas boundary reached.');return;}
            // Placement does not reorder widgets, so the same control retains
            // its index after rendering. Restore keyboard focus after each nudge.
            const controlIndex=Array.from(canvas.querySelectorAll('[data-free-nudge]')).indexOf(nudge);
            change(()=>{item.placement={...p,x,y};});
            canvas.querySelectorAll('[data-free-nudge]')[controlIndex]?.focus({preventScroll:true});
            say('Widget position: X '+x+'%, Y '+y+'%.');
        });
        tools.append(nudge);
        return tools;
    }
    function applyPlacement(node,p){
        node.style.left=p.x+'%';node.style.top=p.y+'%';node.style.width=p.width+'%';node.style.zIndex=String(p.layer+1);
    }
    function canvasStage(group,interactive=false){
        const stage=el('div',null,interactive?'visual-free-stage':'structured-container vl-container-free');
        stage.style.height=(group.canvas_height??360)+'px';
        const pointerEditing=interactive||(inlinePreview&&viewport!=='phone');
        if(pointerEditing){stage.dataset.freeGridStage='1';showGrid(stage);stage.append(canvasRuler('x'),canvasRuler('y'));}
        const guideX=el('div',null,'visual-free-snap-guide visual-free-snap-guide-x');
        const guideY=el('div',null,'visual-free-snap-guide visual-free-snap-guide-y');
        guideX.hidden=true;guideY.hidden=true;
        if(pointerEditing){guideX.setAttribute('aria-hidden','true');guideY.setAttribute('aria-hidden','true');stage.append(guideX,guideY);}
        function guides(x,y){
            guideX.hidden=x===undefined;guideY.hidden=y===undefined;
            if(x!==undefined)guideX.style.left=x+'%';
            if(y!==undefined)guideY.style.top=y+'%';
        }
        group.elements.forEach((child,index)=>{
            if(!interactive&&!visibleOn(child,viewport))return;
            const holder=el('div',null,'structured-container-item');
            markPageNode(holder,child);
            const initial=placement(child,index);
            if(pointerEditing){
                holder.dataset.freeWidgetIndex=String(index);
                holder.classList.toggle('visual-free-widget-selected',selectedLayerWidget===child);
                holder.classList.toggle('visual-free-widget-locked',pointerLocked.has(child));
            }
            applyPlacement(holder,initial);
            previewElement(holder,child,interactive);
            if(pointerEditing){
                const moveHandle=button('↕ Move '+(index+1),()=>say('Drag to position this widget within its free canvas.'));
                const sizeHandle=button('↔ Resize '+(index+1),()=>say('Drag to resize this widget within its free canvas.'));
                moveHandle.classList.add('visual-free-move');sizeHandle.classList.add('visual-free-resize');
                moveHandle.disabled=pointerLocked.has(child);sizeHandle.disabled=pointerLocked.has(child);
                const bind=(handle,resize)=>{
                    let start=null;
                    handle.addEventListener('pointerdown',event=>{
                        if(event.button!==0||pointerLocked.has(child))return;
                        event.preventDefault();event.stopPropagation();
                        const bounds=stage.getBoundingClientRect();
                        if(!bounds.width||!bounds.height)return;
                        start={id:event.pointerId,x:event.clientX,y:event.clientY,p:{...placement(child,index)},w:bounds.width,h:bounds.height,step:gridStep,smart:smartSnap,peers:group.elements.map((item,i)=>({item,p:placement(item,i)})).filter(e=>e.item!==child&&(interactive||visibleOn(e.item,viewport))).map(e=>e.p)};
                        handle.setPointerCapture(event.pointerId);
                    });
                    const next=event=>{
                        const dx=Math.round((event.clientX-start.x)*100/start.w),dy=Math.round((event.clientY-start.y)*100/start.h);
                        const step=event.altKey?0:start.step;
                        const p=resize?{...start.p,width:snapCoordinate(start.p.width+dx,step,10,100-start.p.x)}:
                            {...start.p,x:snapCoordinate(start.p.x+dx,step,0,100-start.p.width),y:snapCoordinate(start.p.y+dy,step,0,90)};
                        if(!resize&&start.smart&&!event.altKey){
                            const snapped=nearbyPlacement(p,start.peers);
                            guides(snapped.x,snapped.y);
                            return snapped.p;
                        }
                        guides();return p;
                    };
                    handle.addEventListener('pointermove',event=>{
                        if(!start||event.pointerId!==start.id)return;
                        if(pointerLocked.has(child)){applyPlacement(holder,start.p);start=null;guides();return;}
                        applyPlacement(holder,next(event));
                    });
                    handle.addEventListener('pointerup',event=>{
                        if(!start||event.pointerId!==start.id)return;
                        const old=start.p;
                        if(pointerLocked.has(child)){applyPlacement(holder,old);start=null;guides();return;}
                        const moved=event.clientX!==start.x||event.clientY!==start.y;
                        const p=next(event);start=null;guides();
                        if(!moved||JSON.stringify(p)===JSON.stringify(old)){applyPlacement(holder,old);return;}
                        change(()=>{child.placement=p;});
                    });
                    const cancel=()=>{if(start){applyPlacement(holder,start.p);start=null;guides();}};
                    handle.addEventListener('pointercancel',cancel);handle.addEventListener('lostpointercapture',cancel);
                };
                bind(moveHandle,false);bind(sizeHandle,true);
                holder.append(moveHandle,sizeHandle);
            }
            if(inlinePreview&&!interactive)canvasWidgetTools(holder,group,index);
            stage.append(holder);
        });
        if(inlinePreview&&!interactive)canvasDrop(stage,group,group.elements.length);
        return stage;
    }
    function bindCanvasImage(frame,img,item){
        const select=()=>{
            selectedCanvasImage=item;render();
            canvas.querySelector('.visual-inline-image-selected img')?.focus();
        };
        img.tabIndex=0;img.setAttribute('role','button');
        img.setAttribute('aria-label','Select image for canvas editing');
        img.draggable=false;
        img.addEventListener('click',select);
        img.addEventListener('keydown',event=>{
            if(event.key==='Enter'||event.key===' '){event.preventDefault();select();}
        });
        if(selectedCanvasImage!==item)return;
        frame.classList.add('visual-inline-image-selected');
        img.setAttribute('aria-pressed','true');
        const widthKey=viewport==='desktop'?'width':viewport+'_width';
        const widthValue=()=>deviceValue(item,'width',item.width);
        const moveHandle=button('Move image',()=>say('Drag the move handle or use the offset controls.'));
        const resizeHandle=button('Resize image',()=>say('Drag the resize handle or use the width control.'));
        moveHandle.dataset.canvasImageMove='1';resizeHandle.dataset.canvasImageResize='1';
        const handles=el('div',null,'visual-inline-image-handles');
        handles.append(moveHandle,resizeHandle);frame.append(handles);
        const bind=(handle,resize)=>{
            let start=null;
            const clamp=(n,min,max)=>Math.max(min,Math.min(max,Math.round(n)));
            function next(event){
                const dx=event.clientX-start.x,dy=event.clientY-start.y;
                return resize?{width:clamp(start.width+dx*100/start.frameWidth,10,100)}:
                    {x:clamp(start.ox+dx/start.scale,-48,48),y:clamp(start.oy+dy/start.scale,-48,48)};
            }
            function show(value){
                if(resize)img.style.setProperty('width',value.width+'%','important');
                else{
                    img.style.setProperty('--vl-x',value.x+'px');
                    img.style.setProperty('--vl-y',value.y+'px');
                }
            }
            handle.addEventListener('pointerdown',event=>{
                if(event.button!==0||start)return;
                event.preventDefault();event.stopPropagation();
                const frameWidth=frame.getBoundingClientRect().width;
                if(!frameWidth||!frame.clientWidth)return;
                start={id:event.pointerId,x:event.clientX,y:event.clientY,frameWidth,scale:frameWidth/frame.clientWidth,width:widthValue(),ox:item.offset_x??0,oy:item.offset_y??0};
                handle.setPointerCapture(event.pointerId);
            });
            handle.addEventListener('pointermove',event=>{if(start&&event.pointerId===start.id)show(next(event));});
            handle.addEventListener('pointerup',event=>{
                if(!start||event.pointerId!==start.id)return;
                const p=next(event);start=null;
                change(()=>{
                    if(resize)item[widthKey]=p.width;
                    else {item.offset_x=p.x;item.offset_y=p.y;}
                });
            });
            const cancel=()=>{
                if(!start)return;
                show(resize?{width:start.width}:{x:start.ox,y:start.oy});start=null;
            };
            handle.addEventListener('pointercancel',cancel);handle.addEventListener('lostpointercapture',cancel);
        };
        bind(moveHandle,false);bind(resizeHandle,true);
        imageInspector.hidden=false;
        imageInspector.append(el('strong','Selected image — '+viewport),
            control('Canvas image width (%)',10,100,widthValue(),v=>{item[widthKey]=v;}),
            control('Canvas image rotation',-180,180,item.rotation??0,v=>{item.rotation=v;}),
            control('Canvas image horizontal offset',-48,48,item.offset_x??0,v=>{item.offset_x=v;}),
            control('Canvas image vertical offset',-48,48,item.offset_y??0,v=>{item.offset_y=v;}),
            control('Canvas image layer',0,5,item.layer??0,v=>{item.layer=v;}),
            button('Replace with selected library image',()=>change(()=>{
                const id=Number(assets.value);
                if(!Number.isSafeInteger(id)||id<1||!Array.from(assets.options).some(o=>o.value===String(id))){say('Select a design image first.');return false;}
                item.asset_id=id;item.alt='';
            })),
            button('Deselect image',()=>{selectedCanvasImage=null;render();}));
        if(viewport!=='desktop')imageInspector.append(button('Reset device image width',()=>change(()=>{delete item[widthKey];})));
    }
    function previewElement(col,item,ignoreVisibility=false){
        if(!ignoreVisibility&&!visibleOn(item,viewport))return;
        if(item.effects&&!inlinePreview&&!ignoreVisibility){
            const wrapper=el('div',null,'structured-widget-effect');
            applyEffects(wrapper,item);col.append(wrapper);col=wrapper;
        }
        if(item.type==='text'){
            const node=el(['h2','h3','h4'].includes(item.heading)?item.heading:'div',item.text,'visual-preview-text');
            node.style.fontSize=item.size+'px';node.style.textAlign=item.align;
            textAppearance(node,item);
            if(inlinePreview&&!ignoreVisibility)bindEditableText(node,item,'Edit text on canvas');
            col.append(node);
        }else if(item.type==='image'){
            if(!Number.isSafeInteger(item.asset_id)||item.asset_id<1)return;
            const img=el('img',null,'visual-image');
            img.src='/admin/design/asset/'+item.asset_id;
            img.alt=item.alt;img.style.width=item.width+'%';img.classList.add('vl-image-'+(item.align??'center'));imageAppearance(img,item);
            if(inlinePreview&&!ignoreVisibility){
                const frame=el('div',null,'visual-inline-image-frame');
                frame.append(img);col.append(frame);bindCanvasImage(frame,img,item);
            }else col.append(img);
        }else if(item.type==='button'){
            col.append(buttonPreview(item));
        }else if(item.type==='gallery'){
            col.append(galleryPreview(item));
        }else if(item.type==='tabs'){
            col.append(tabsPreview(item));
        }else if(item.type==='carousel'){
            col.append(carouselPreview(item));
        }else if(item.type==='member_links'){
            col.append(memberLinksPreview(item));
        }else if(item.type==='benefits'){
            col.append(benefitsPreview(item));
        }else if(item.type==='accordion'){
            col.append(accordionPreview(item));
        }else if(item.type==='callout'){
            col.append(calloutPreview(item));
        }else if(item.type==='divider'){
            const line=el('hr',null,'structured-divider vl-width-'+item.width+' vl-rule-'+item.weight+' vl-color-'+item.color);
            col.append(line);
        }else if(item.type==='container'){
            if(item.direction==='free'){
                const stage=canvasStage(item);
                stage.classList.add('vl-bg-'+item.background);
                col.append(stage);
                if(inlinePreview&&!ignoreVisibility){
                    const paste=button('Paste into free canvas',()=>change(()=>pasteWidget(item,item.elements.length)));
                    paste.dataset.freeCanvasPaste='1';
                    col.append(paste);
                    if(viewport!=='phone')col.append(gridControls(),smartSnapControls(),rulerControls(),freeGroupTools(item,true,stage),freeLayerTools(item,stage,true));
                }
                return;
            }
            const group=el('div',null,'structured-container vl-container-'+item.direction+' vl-gap-'+item.gap+' vl-pad-'+item.padding+' vl-bg-'+item.background);
            renderCanvasWidgets(group,item,true);
            col.append(group);
        }else if(item.type==='spacer'){
            const spacer=el('div',null);spacer.style.height=item.height+'px';
            spacer.setAttribute('aria-hidden','true');col.append(spacer);
        }
    }
    function applyCanvasZoom(){
        const active=preview&&canvasZoom!==100;
        if(!active){
            canvas.style.removeProperty('zoom');canvas.style.removeProperty('width');
            return;
        }
        const available=canvas.parentElement.clientWidth;
        const deviceWidth=viewport==='phone'?390:viewport==='tablet'?768:available;
        canvas.style.width=Math.min(available,deviceWidth)+'px';
        canvas.style.zoom=String(canvasZoom/100);
    }
    function render() {
        applyCanvasZoom();
        if(zoomControl){zoomControl.hidden=!preview;zoomSelect.value=String(canvasZoom);}
        imageInspector.replaceChildren();imageInspector.hidden=true;
        canvas.replaceChildren();
        canvas.classList.toggle('visual-clean-preview',preview);
        canvas.classList.toggle('visual-inline-edit',inlinePreview);
        canvas.dataset.viewport=viewport;
        renderPageLayers();
        if(preview){
            for(const row of doc.rows){
                if(!visibleOn(row,viewport))continue;
                const visibleColumns=row.columns.filter(column=>visibleOn(column,viewport));
                if(!visibleColumns.length)continue;
                const grid=el('div',null,'visual-grid visual-preview-row');
                markPageNode(grid,row);
                grid.style.gridTemplateColumns=visibleColumns.map(c=>'minmax(0,'+c.width+'fr)').join(' ');
                grid.style.gap=deviceValue(row,'gap',row.gap)+'px';
                rowAppearance(grid,row);
                applyEffects(grid,row);
                grid.style.padding=deviceValue(row,'padding',row.padding??0)+'px';
                for(const column of visibleColumns){
                    const col=el('div',null,'visual-preview-column');
                    markPageNode(col,column);
                    if(inlinePreview)renderCanvasWidgets(col,column);
                    else for(const item of column.elements)previewElement(col,item);
                    grid.append(col);
                }
                canvas.append(grid);
            }
            if(!doc.rows.length)canvas.append(el('p','This layout is empty.','muted'));
            return;
        }
        doc.rows.forEach((row,ri)=>{
            const section=el('section',null,'visual-row');
            markPageNode(section,row);
            const toolbar=el('div',null,'visual-toolbar');
            const rowHandle=button('↕ Move row',()=>say('Drag this row above or below another row, or use the arrow buttons.'));
            rowHandle.draggable=true;
            rowHandle.addEventListener('dragstart',event=>{
                drag={rowIndex:ri};event.dataTransfer.effectAllowed='move';
                event.dataTransfer.setData('text/plain','layout-row');
            });
            rowHandle.addEventListener('dragend',()=>{drag=null;});
            toolbar.addEventListener('dragover',event=>{if(Number.isInteger(drag?.rowIndex))event.preventDefault();});
            toolbar.addEventListener('drop',event=>{
                if(!Number.isInteger(drag?.rowIndex))return;
                event.preventDefault();event.stopPropagation();
                const source=drag.rowIndex;drag=null;
                if(source===ri||!doc.rows[source])return;
                change(()=>{
                    const [row]=doc.rows.splice(source,1);
                    doc.rows.splice(ri,0,row);
                });
            });
            toolbar.append(el('strong','Row '+(ri+1)),rowHandle,button('↑',()=>change(()=>move(doc.rows,ri,-1))),
                button('↓',()=>change(()=>move(doc.rows,ri,1))),
                button('Duplicate row',()=>change(()=>duplicateRow(ri))),
                button('Delete row',()=>change(()=>{doc.rows.splice(ri,1);})));
            toolbar.append(control('Gap',0,64,row.gap,v=>{row.gap=v;}),
                choiceControl('Background',['none','ink','slate','plum','burgundy','ivory'],row.background??'none',v=>{row.background=v;delete row.background_hex;}),
                colorControl('Custom background',row.background_hex??'#17131b',v=>{row.background_hex=v;},()=>{delete row.background_hex;}),
                paletteControl('Linked background color',row,'global_background'),
                button('Use selected image as background',()=>change(()=>{
                    const id=Number(assets.value);
                    if(!Number.isSafeInteger(id)||id<1){say('Select a design image first.');return false;}
                    if(!row.background_asset_id&&imageCount()>=200){say('Layout image limit reached.');return false;}
                    row.background_asset_id=id;
                })),
                button('Remove background image',()=>change(()=>{delete row.background_asset_id;})),
                choiceControl('Background fit',['cover','contain'],row.background_fit??'cover',v=>{row.background_fit=v;}),
                control('Background opacity',0,100,row.background_opacity??100,v=>{row.background_opacity=v;}),
                control('Padding',0,64,row.padding??0,v=>{row.padding=v;}),
                choiceControl('Vertical alignment',['stretch','start','center','end'],row.vertical_align??'stretch',v=>{row.vertical_align=v;}),
                choiceControl('Phone column order',['normal','reverse'],row.phone_order??'normal',v=>{row.phone_order=v;}));
            toolbar.append(advancedBackgroundControls(row),visibilityControl(row,'Row'),effectControls(row,'Row'),
                responsiveControls('row gap','gap',row,0,64,row.gap),
                responsiveControls('row padding','padding',row,0,64,row.padding??0));
            const grid=el('div',null,'visual-grid');
            grid.style.gridTemplateColumns=row.columns.map(c=>'minmax(0,'+c.width+'fr)').join(' ');
            grid.style.gap=row.gap+'px';
            rowAppearance(grid,row);
            row.columns.forEach((column,ci)=>{
                const col=el('div',null,'visual-column');
                markPageNode(col,column);
                const controls=el('div',null,'visual-toolbar');
                controls.append(el('strong','Column '+(ci+1)),
                    button('←',()=>change(()=>move(row.columns,ci,-1))),
                    button('→',()=>change(()=>move(row.columns,ci,1))),
                    button('Split',()=>change(()=>splitColumn(row,ci))),
                    button('Merge',()=>change(()=>mergeColumn(row,ci))));
                if(ci<row.columns.length-1) {
                    controls.append(control('Width',1,column.width+row.columns[ci+1].width-1,column.width,v=>{
                        row.columns[ci+1].width+=column.width-v; column.width=v;
                    }));
                }
                controls.append(visibilityControl(column,'Column'));
                col.append(controls);
                renderElements(col,column,ri,ci);
                grid.append(col);
            });
            section.append(toolbar,grid);canvas.append(section);
        });
    }
    function renderElements(col,column,ri,ci){
        column.elements.forEach((item,ei)=>{
            const card=el('article',null,'visual-element');
            markPageNode(card,item);
            const bar=el('div',null,'visual-toolbar');
            const handle=el('button','↕ Move','button-secondary');
            handle.type='button';handle.draggable=true;
            handle.addEventListener('dragstart',event=>{
                drag={source:column,ei};event.dataTransfer.effectAllowed='move';
                event.dataTransfer.setData('text/plain','layout-element');
            });
            handle.addEventListener('dragend',()=>{drag=null;});
            bar.append(handle,button('↑',()=>change(()=>move(column.elements,ei,-1))),
                button('↓',()=>change(()=>move(column.elements,ei,1))),
                button('Duplicate',()=>change(()=>duplicateElement(column,ei))),
                button('Copy widget',()=>copyWidget(item)),
                button('Paste after',()=>change(()=>pasteWidget(column,ei+1))),
                button('Delete',()=>change(()=>{column.elements.splice(ei,1);})));
            const destination=el('select',null);
            destination.setAttribute('aria-label','Move element to another column');
            const placeholder=el('option','Move to column…');placeholder.value='';destination.append(placeholder);
            const destinations=new Map();
            doc.rows.forEach((otherRow,r)=>otherRow.columns.forEach((otherColumn,c)=>{
                const addDestination=(target,key,label)=>{
                    if(target===column||target.elements.length>=capacity(target)||(target.type==='container'&&item.type==='container'))return;
                    const option=el('option',label);option.value=key;destination.append(option);destinations.set(key,target);
                };
                addDestination(otherColumn,r+':'+c,'Row '+(r+1)+', column '+(c+1));
                otherColumn.elements.forEach((group,i)=>{
                    if(group.type==='container')addDestination(group,r+':'+c+':'+i,'Row '+(r+1)+', column '+(c+1)+', container '+(i+1));
                });
            }));
            destination.disabled=destination.options.length===1;
            destination.addEventListener('change',()=>{
                const target=destinations.get(destination.value);
                if(!target)return;
                transfer(column,ei,target,target.elements.length);
            });
            bar.append(destination);
            card.append(bar,visibilityControl(item,'Widget'),effectControls(item,'Widget'));
            if(column.type==='container'&&column.direction==='free'){
                const p=placement(item,ei);
                const set=(key,value)=>{item.placement={...placement(item,ei),[key]:value};};
                card.append(control('Canvas X (%)',0,100-p.width,p.x,v=>set('x',v)),
                    control('Canvas Y (%)',0,90,p.y,v=>set('y',v)),
                    control('Canvas width (%)',10,100-p.x,p.width,v=>set('width',v)),
                    control('Canvas layer',0,5,p.layer,v=>set('layer',v)),freeAlignmentTools(item,ei));
            }
            if(item.type==='text') {
                const text=el('div',item.text,'visual-text');
                text.style.fontSize=item.size+'px';text.style.textAlign=item.align;
                textAppearance(text,item);bindEditableText(text,item);
                const align=el('select',null);align.setAttribute('aria-label','Text alignment');
                ['left','center','right'].forEach(v=>{const o=el('option',v);o.value=v;o.selected=item.align===v;align.append(o);});
                align.addEventListener('change',()=>change(()=>{item.align=align.value;}));
                card.append(text,control('Font size',12,96,item.size,v=>{item.size=v;}),align,
                    choiceControl('Typeface',['inherit','sans','serif','mono'],item.font??'inherit',v=>{item.font=v;}),
                    choiceControl('Text color',['inherit','white','ink','gold','rose','violet','muted'],item.color??'inherit',v=>{item.color=v;delete item.color_hex;}),
                    colorControl('Custom text color',item.color_hex??'#ffffff',v=>{item.color_hex=v;},()=>{delete item.color_hex;}),
                    paletteControl('Linked text color',item,'global_color'),
                    choiceControl('Weight',['normal','medium','bold'],item.weight??'normal',v=>{item.weight=v;}),
                    choiceControl('Text role',['body','h2','h3','h4'],item.heading??'body',v=>{item.heading=v;}),
                    responsiveControls('text size','size',item,12,96,item.size),typographyControls(item));
            } else if(item.type==='image') {
                const img=el('img',null,'visual-image');img.alt=item.alt;img.classList.add('vl-image-'+(item.align??'center'));
                img.src='/admin/design/asset/'+item.asset_id;img.style.width=item.width+'%';imageAppearance(img,item);
                const alt=el('input',null);alt.value=item.alt;alt.maxLength=240;alt.setAttribute('aria-label','Image alternative text');
                alt.addEventListener('change',()=>{
                    if(new TextEncoder().encode(alt.value).length>240||/[\x00-\x1f\x7f]/.test(alt.value)){
                        alt.value=item.alt;say('Invalid or oversized image description.');return;
                    }
                    if(alt.value!==item.alt)change(()=>{item.alt=alt.value;});
                });
                const stage=el('div',null,'visual-image-placement-stage');
                stage.append(img);
                const position=button('↔ Drag image position',()=>say('Drag this handle to move the image within its row, or use the offset sliders.'));
                position.style.touchAction='none';
                let placement=null;
                const clampOffset=n=>Math.max(-48,Math.min(48,Math.round(n)));
                function placementPreview(x,y){
                    img.style.setProperty('--vl-x',x+'px');
                    img.style.setProperty('--vl-y',y+'px');
                }
                position.addEventListener('pointerdown',e=>{
                    if(e.button!==0||placement)return;
                    placement={id:e.pointerId,x:e.clientX,y:e.clientY,ox:item.offset_x??0,oy:item.offset_y??0};
                    position.setPointerCapture(e.pointerId);
                });
                position.addEventListener('pointermove',e=>{
                    if(!placement||placement.id!==e.pointerId)return;
                    placementPreview(clampOffset(placement.ox+e.clientX-placement.x),clampOffset(placement.oy+e.clientY-placement.y));
                });
                position.addEventListener('pointerup',e=>{
                    if(!placement||placement.id!==e.pointerId)return;
                    const x=clampOffset(placement.ox+e.clientX-placement.x),y=clampOffset(placement.oy+e.clientY-placement.y);
                    placement=null;
                    if(x!==(item.offset_x??0)||y!==(item.offset_y??0))change(()=>{item.offset_x=x;item.offset_y=y;});
                    else placementPreview(x,y);
                });
                const cancelPlacement=()=>{placement=null;placementPreview(item.offset_x??0,item.offset_y??0);};
                position.addEventListener('pointercancel',cancelPlacement);
                position.addEventListener('lostpointercapture',()=>{if(placement)cancelPlacement();});
                const resize=button('↘ Resize image',()=>{});
                resize.style.touchAction='none';
                let start=null;
                resize.addEventListener('pointerdown',e=>{
                    if(e.button!==0)return;
                    start={x:e.clientX,w:item.width};resize.setPointerCapture(e.pointerId);
                });
                resize.addEventListener('pointermove',e=>{
                    if(!start)return;
                    const width=Math.max(10,Math.min(100,Math.round(start.w+(e.clientX-start.x)*100/Math.max(1,stage.clientWidth))));
                    img.style.width=width+'%';
                });
                resize.addEventListener('pointerup',()=>{
                    if(!start)return;start=null;
                    const w=parseInt(img.style.width,10);if(w!==item.width)change(()=>{item.width=w;});
                });
                resize.addEventListener('pointercancel',()=>{start=null;img.style.width=item.width+'%';});
                card.append(stage,resize,position,control('Image width (%)',10,100,item.width,v=>{item.width=v;}),alt,
                    choiceControl('Image alignment',['left','center','right'],item.align??'center',v=>{item.align=v;}),
                    responsiveControls('image width (%)','width',item,10,100,item.width),
                    control('Rotation',-180,180,item.rotation??0,v=>{item.rotation=v;}),
                    control('Horizontal offset',-48,48,item.offset_x??0,v=>{item.offset_x=v;}),
                    control('Vertical offset',-48,48,item.offset_y??0,v=>{item.offset_y=v;}),
                    control('Layer',0,5,item.layer??0,v=>{item.layer=v;}),
                    control('Corner radius',0,48,item.radius??0,v=>{item.radius=v;}),
                    button('Reset image placement',()=>change(()=>{for(const key of ['rotation','offset_x','offset_y','layer','radius'])delete item[key];})));
            } else if(item.type==='button') {
                card.append(buttonPreview(item),
                    stringControl('Button label',item.label,120,v=>v.trim()!==''&&new TextEncoder().encode(v).length<=120&&!/[\x00-\x1f\x7f]/.test(v),v=>{item.label=v;}),
                    stringControl('Local destination',item.target,83,v=>['/','/join','/members/login','/members','/members/library'].includes(v)||/^\/p\/[a-z0-9][a-z0-9-]{0,79}$/.test(v),v=>{item.target=v;}),
                    choiceControl('Button style',['solid','outline'],item.variant,v=>{item.variant=v;}),
                    choiceControl('Button alignment',['left','center','right'],item.align,v=>{item.align=v;}));
                card.append(el('small','Use /join, /members/login, /members, /members/library, /, or /p/your-page. Preview buttons are inactive.'));
            } else if(item.type==='gallery') {
                card.append(galleryPreview(item),control('Gallery columns',1,4,item.columns,v=>{item.columns=v;}),
                    control('Gallery gap',0,32,item.gap,v=>{item.gap=v;}));
                item.items.forEach((image,i)=>{
                    const line=el('div',null,'visual-toolbar');
                    line.append(el('strong','Image '+(i+1)+' (#'+image.asset_id+')'),
                        button('↑',()=>change(()=>move(item.items,i,-1))),
                        button('↓',()=>change(()=>move(item.items,i,1))),
                        stringControl('Alternative text',image.alt,240,v=>new TextEncoder().encode(v).length<=240&&!/[\x00-\x1f\x7f]/.test(v),v=>{image.alt=v;}));
                    if(item.items.length>1)line.append(button('Remove',()=>change(()=>{item.items.splice(i,1);})));
                    card.append(line);
                });
                card.append(button('Add selected image',()=>change(()=>{
                    if(item.items.length>=8){say('Gallery limit is eight images.');return false;}
                    const image=selectedImage();if(!image)return false;
                    item.items.push(image);
                })));
            } else if(item.type==='tabs') {
                card.append(tabsPreview(item),choiceControl('Tab style',['plain','outlined','filled'],item.variant,v=>{item.variant=v;}));
                item.items.forEach((entry,i)=>{
                    const group=el('div',null,'visual-accordion-entry');
                    group.append(el('strong','Tab '+(i+1)),
                        stringControl('Tab title',entry.title,120,validWidgetTitle,v=>{entry.title=v;}),
                        widgetBodyControl('Tab body',entry.body,v=>{entry.body=v;}),
                        button('↑',()=>change(()=>move(item.items,i,-1))),
                        button('↓',()=>change(()=>move(item.items,i,1))));
                    if(item.items.length>1)group.append(button('Remove tab',()=>change(()=>{item.items.splice(i,1);})));
                    card.append(group);
                });
                card.append(button('Add tab',()=>change(()=>{
                    if(item.items.length>=8){say('Tab limit is eight.');return false;}
                    item.items.push({title:'New tab',body:'Add your content here.'});
                })));
            } else if(item.type==='carousel') {
                card.append(carouselPreview(item),choiceControl('Carousel height',Array.from({length:25},(_,i)=>String(160+i*20)),String(item.height),v=>{item.height=Number(v);}),
                    choiceControl('Carousel fit',['contain','cover'],item.fit,v=>{item.fit=v;}));
                item.items.forEach((image,i)=>{
                    const line=el('div',null,'visual-toolbar');
                    line.append(el('strong','Slide '+(i+1)+' (#'+image.asset_id+')'),
                        button('↑',()=>change(()=>move(item.items,i,-1))),
                        button('↓',()=>change(()=>move(item.items,i,1))),
                        stringControl('Slide alternative text',image.alt,240,v=>new TextEncoder().encode(v).length<=240&&!/[\x00-\x1f\x7f]/.test(v),v=>{image.alt=v;}));
                    if(item.items.length>1)line.append(button('Remove slide',()=>change(()=>{item.items.splice(i,1);})));
                    card.append(line);
                });
                card.append(button('Add carousel image',()=>change(()=>{
                    if(item.items.length>=8){say('Carousel limit is eight images.');return false;}
                    const image=selectedImage();if(!image)return false;item.items.push(image);
                })));
            } else if(item.type==='member_links') {
                card.append(memberLinksPreview(item),
                    stringControl('Member panel title',item.title,120,validWidgetTitle,v=>{item.title=v;}),
                    widgetBodyControl('Member panel body',item.body,v=>{item.body=v;}),
                    choiceControl('Member panel background',['none','ink','slate','plum','burgundy','ivory'],item.background,v=>{item.background=v;}),
                    choiceControl('Member panel alignment',['left','center','right'],item.align,v=>{item.align=v;}));
                for(const [action,label] of Object.entries(memberActionLabels)){
                    const wrap=el('label',label),input=el('input',null);input.type='checkbox';input.checked=item.actions.includes(action);
                    input.addEventListener('change',()=>change(()=>{
                        if(input.checked){if(!item.actions.includes(action))item.actions.push(action);}
                        else if(item.actions.length>1)item.actions=item.actions.filter(a=>a!==action);
                        else{input.checked=true;say('Keep at least one membership link.');return false;}
                    }));
                    wrap.append(input);card.append(wrap);
                }
            } else if(item.type==='benefits') {
                card.append(benefitsPreview(item),
                    stringControl('Benefits title',item.title,120,validWidgetTitle,v=>{item.title=v;}),
                    choiceControl('Benefits style',['plain','check','outlined'],item.variant,v=>{item.variant=v;}));
                item.items.forEach((value,i)=>{
                    const line=el('div',null,'visual-toolbar');
                    line.append(stringControl('Benefit '+(i+1),value,240,v=>v.trim()!==''&&new TextEncoder().encode(v).length<=240&&!/[\x00-\x1f\x7f]/.test(v),v=>{item.items[i]=v;}),
                        button('↑',()=>change(()=>move(item.items,i,-1))),button('↓',()=>change(()=>move(item.items,i,1))));
                    if(item.items.length>1)line.append(button('Remove benefit',()=>change(()=>{item.items.splice(i,1);})));
                    card.append(line);
                });
                card.append(button('Add benefit',()=>change(()=>{
                    if(item.items.length>=8){say('Benefits limit is eight.');return false;}
                    item.items.push('Describe another benefit');
                })));
            } else if(item.type==='accordion') {
                card.append(accordionPreview(item),choiceControl('Accordion style',['plain','outlined','filled'],item.variant,v=>{item.variant=v;}));
                item.items.forEach((entry,i)=>{
                    const group=el('div',null,'visual-accordion-entry');
                    const open=el('input',null);open.type='checkbox';open.checked=entry.open;
                    open.addEventListener('change',()=>change(()=>{entry.open=open.checked;}));
                    const label=el('label','Initially expanded');label.append(open);
                    group.append(el('strong','Accordion item '+(i+1)),
                        stringControl('Question',entry.title,120,validWidgetTitle,v=>{entry.title=v;}),
                        widgetBodyControl('Answer',entry.body,v=>{entry.body=v;}),label,
                        button('↑',()=>change(()=>move(item.items,i,-1))),
                        button('↓',()=>change(()=>move(item.items,i,1))));
                    if(item.items.length>1)group.append(button('Remove item',()=>change(()=>{item.items.splice(i,1);})));
                    card.append(group);
                });
                card.append(button('Add accordion item',()=>change(()=>{
                    if(item.items.length>=8){say('Accordion limit is eight items.');return false;}
                    item.items.push({title:'New question',body:'Add your answer here.',open:false});
                })));
            } else if(item.type==='callout') {
                card.append(calloutPreview(item),
                    stringControl('Callout title',item.title,120,validWidgetTitle,v=>{item.title=v;}),
                    widgetBodyControl('Callout body',item.body,v=>{item.body=v;}),
                    choiceControl('Callout background',['none','ink','slate','plum','burgundy','ivory'],item.background,v=>{item.background=v;}),
                    choiceControl('Callout alignment',['left','center','right'],item.align,v=>{item.align=v;}));
            } else if(item.type==='divider') {
                const line=el('hr',null,'structured-divider vl-width-'+item.width+' vl-rule-'+item.weight+' vl-color-'+item.color);
                card.append(line,control('Divider width (%)',10,100,item.width,v=>{item.width=v;}),
                    control('Thickness',1,8,item.weight,v=>{item.weight=v;}),
                    choiceControl('Color',['inherit','white','ink','gold','rose','violet','muted'],item.color,v=>{item.color=v;}));
            } else if(item.type==='container') {
                card.append(el('strong','Content container'),
                    choiceControl('Container direction',['stack','row','free'],item.direction,v=>{item.direction=v;}),
                    control('Container gap',0,64,item.gap,v=>{item.gap=v;}),
                    control('Container padding',0,64,item.padding,v=>{item.padding=v;}),
                    choiceControl('Container background',['none','ink','slate','plum','burgundy','ivory'],item.background,v=>{item.background=v;}));
                if(item.direction==='free'){
                    const stage=canvasStage(item,true);
                    card.append(choiceControl('Canvas height (px)',Array.from({length:33},(_,i)=>String(160+i*20)),String(item.canvas_height??360),v=>{item.canvas_height=Number(v);}),
                        el('small','Drag the handles to position and resize widgets; phone preview stacks content.'),
                        gridControls(),smartSnapControls(),rulerControls(),stage,freeGroupTools(item,false,stage),freeLayerTools(item,stage));
                }
                card.append(button('Ungroup container',()=>change(()=>{
                    if(column.elements.length-1+item.elements.length>capacity(column)){
                        say('Ungrouping would exceed the column limit. Move some widgets first.');return false;
                    }
                    column.elements.splice(ei,1,...item.elements);
                })));
                const nested=el('div',null,'visual-nested-container');
                renderElements(nested,item,ri,ci);card.append(nested);
            } else if(item.type==='spacer') {
                const spacer=el('div','Spacer','visual-spacer');spacer.style.minHeight=item.height+'px';
                card.append(spacer,control('Height',4,160,item.height,v=>{item.height=v;}));
            }
            card.addEventListener('dragover',e=>{if(drag)e.preventDefault();});
            card.addEventListener('drop',e=>{e.preventDefault();e.stopPropagation();drop(ri,ci,ei,column);});
            col.append(card);
        });
        const add=el('div',null,'visual-toolbar');
        [['Text','text'],['Image','image'],['Spacer','spacer'],['Divider','divider'],['Button','button'],['Gallery','gallery'],['Tabs','tabs'],['Carousel','carousel'],['Member links','member_links'],['Benefits','benefits'],['Accordion','accordion'],['Callout','callout'],['Container','container']].filter(([,type])=>type!=='container'||column.type!=='container').forEach(([label,type])=>add.append(button('+ '+label,()=>change(()=>addElement(column,type)))));
        add.append(button('Paste widget',()=>change(()=>pasteWidget(column,column.elements.length))));
        col.append(add);
        col.addEventListener('dragover',e=>{if(drag)e.preventDefault();});
        col.addEventListener('drop',e=>{e.preventDefault();e.stopPropagation();drop(ri,ci,column.elements.length,column);});
    }
    function transfer(source,old,target,index){
        if(!canTransfer(source,old,target)){say('Move unavailable: check container and widget limits.');return;}
        if(source===target&&(index===old||index===old+1))return;
        change(()=>{
            const [item]=source.elements.splice(old,1);
            if(source===target&&old<index)index--;
            target.elements.splice(index,0,item);
        });
    }
    function drop(ri,ci,index,column=doc.rows[ri]?.columns[ci]) {
        if(!drag||Number.isInteger(drag.rowIndex))return;
        if(drag.palette){
            const type=drag.palette;drag=null;
            if(column&&['text','image','divider','spacer','button','gallery','tabs','carousel','member_links','benefits','accordion','callout','container'].includes(type))change(()=>addElement(column,type,index));
            return;
        }
        const source=drag.source;
        const old=drag.ei;drag=null;
        transfer(source,old,column,index);
    }
    const workspace=root.querySelector('[data-workspace-toggle]');
    function expand(value){
        expanded=value;
        root.classList.toggle('visual-workspace-expanded',expanded);
        document.body.classList.toggle('visual-workspace-active',expanded);
        if(workspace){workspace.setAttribute('aria-expanded',String(expanded));workspace.textContent=expanded?'Exit expanded editor':'Expand editor';}
    }
    workspace?.addEventListener('click',()=>expand(!expanded));
    document.addEventListener('keydown',event=>{if(event.key==='Escape'&&expanded){expand(false);workspace?.focus();}});
    root.querySelectorAll('[data-palette-type]').forEach(b=>{
        b.addEventListener('dragstart',event=>{
            if(preview&&!inlinePreview){event.preventDefault();return;}
            drag={palette:b.dataset.paletteType};
            event.dataTransfer.effectAllowed='copy';
            event.dataTransfer.setData('text/plain','layout-palette');
        });
        b.addEventListener('dragend',()=>{drag=null;canvas.querySelectorAll('.visual-canvas-drop-active').forEach(node=>node.classList.remove('visual-canvas-drop-active'));});
        b.addEventListener('click',()=>say('Drag this element into a column or canvas drop zone.'));
    });
    root.querySelectorAll('[data-preview-size]').forEach(b=>b.addEventListener('click',()=>{
        const size=b.dataset.previewSize;
        if(!['desktop','tablet','phone'].includes(size))return;
        viewport=size;
        root.querySelectorAll('[data-preview-size]').forEach(option=>option.setAttribute('aria-pressed',String(option===b)));
        render();
    }));
    const inlineToggle=button('Edit on canvas',()=>{
        inlinePreview=!inlinePreview;
        preview=inlinePreview;updatePreviewMode();
    });
    inlineToggle.dataset.inlinePreview='1';
    inlineToggle.setAttribute('aria-pressed','false');
    previewToggle?.after(inlineToggle);
    const zoomControl=el('label','Canvas zoom ','visual-range');
    zoomControl.dataset.canvasZoomControl='1';
    const zoomSelect=el('select',null);zoomSelect.dataset.canvasZoom='1';
    for(const level of [50,75,100,125,150,200])zoomSelect.add(new Option(level+'%',String(level)));
    zoomSelect.value='100';zoomControl.hidden=true;
    zoomControl.append(zoomSelect);inlineToggle.after(zoomControl);
    zoomSelect.addEventListener('change',()=>{
        const value=Number(zoomSelect.value);
        if(![50,75,100,125,150,200].includes(value))return;
        canvasZoom=value;applyCanvasZoom();
        say('Canvas zoom: '+canvasZoom+'%. Draft geometry is unchanged.');
    });
    if(typeof ResizeObserver==='function'){
        let lastWidth=canvas.parentElement.clientWidth;
        new ResizeObserver(()=>{
            const width=canvas.parentElement.clientWidth;
            if(width!==lastWidth){lastWidth=width;applyCanvasZoom();}
        }).observe(canvas.parentElement);
    }
    function updatePreviewMode(){
        drag=null;
        previewToggle?.setAttribute('aria-pressed',String(preview&&!inlinePreview));
        if(previewToggle)previewToggle.textContent=preview?'Return to editing':'Clean preview';
        inlineToggle.setAttribute('aria-pressed',String(inlinePreview));
        inlineToggle.textContent=inlinePreview?'Exit canvas editing':'Edit on canvas';
        if(!inlinePreview)selectedCanvasImage=null;
        updatePanelVisibility();sync();render();
        if(inlinePreview)say('Click visible text to edit or select an image to move and resize. Save to keep changes.');
    }
    previewToggle?.addEventListener('click',()=>{
        preview=!preview;inlinePreview=false;updatePreviewMode();
    });
    root.querySelector('[data-section-insert]')?.addEventListener('click',()=>change(insertSavedSection));
    root.querySelectorAll('[data-layout-template]').forEach(b=>b.addEventListener('click',()=>change(()=>insertTemplate(b.dataset.layoutTemplate))));
    root.querySelectorAll('[data-starter-layout]').forEach(b=>b.addEventListener('click',()=>applyStarterLayout(b)));
    root.querySelectorAll('[data-add-columns]').forEach(b=>b.addEventListener('click',()=>change(()=>{
        const count=Number(b.dataset.addColumns);
        if(doc.rows.length>=30||![1,2,3,4,5,6].includes(count)){say('Row limit reached.');return false;}
        doc.rows.push({columns:Array.from({length:count},(_,i)=>({width:Math.floor(12/count)+(i<12%count?1:0),elements:[]})),gap:16});
    })));
    const undoButton=root.querySelector('[data-action="undo"]');
    const redoButton=root.querySelector('[data-action="redo"]');
    undoButton.title='Undo layout change (Ctrl/Cmd+Z)';
    redoButton.title='Redo layout change (Ctrl/Cmd+Shift+Z or Ctrl/Cmd+Y)';
    undoButton.setAttribute('aria-keyshortcuts','Control+Z Meta+Z');
    redoButton.setAttribute('aria-keyshortcuts','Control+Shift+Z Meta+Shift+Z Control+Y Meta+Y');
    undoButton.addEventListener('click',()=>{
        if(!undo.length)return;redo.push(clone(doc));doc=undo.pop();sync();render();say('Undone.');scheduleAutosave();
    });
    redoButton.addEventListener('click',()=>{
        if(!redo.length)return;undo.push(clone(doc));doc=redo.pop();sync();render();say('Redone.');scheduleAutosave();
    });
    root.addEventListener('keydown',event=>{
        if(event.defaultPrevented||event.isComposing||event.altKey||event.ctrlKey===event.metaKey||submitting||(preview&&!inlinePreview))return;
        const target=event.target;
        // Text controls retain native undo/redo; never replace an active text selection.
        if(!(target instanceof Element)||target.isContentEditable||target.closest('input,textarea,select,[role="textbox"]'))return;
        const key=event.key.toLowerCase();
        const action=key==='z'?(event.shiftKey?redoButton:undoButton):key==='y'&&!event.shiftKey?redoButton:null;
        if(!action||action.disabled)return;
        event.preventDefault();
        const focused=document.activeElement;
        action.click();
        // Rendering replaces widget controls. Keep keyboard focus within the editor.
        if(focused instanceof Element&&!focused.isConnected){
            const fallback=action.disabled?(action===undoButton?redoButton:undoButton):action;
            fallback.focus({preventScroll:true});
        }
    });
    // Never let a revision-bound external action navigate away during a
    // pending draft save or apply a previous server-rendered revision.
    document.addEventListener('submit',event=>{
        const form=event.target;
        if(form===draftForm||!(form instanceof HTMLFormElement))return;
        const revisionBound=!!form.querySelector('[name="layout_revision"]');
        const libraryMutation=form.hasAttribute('data-template-mutation')||form.hasAttribute('data-section-mutation');
        if(!revisionBound&&!libraryMutation)return;
        if(autosaving||(revisionBound&&externalFormsStale)||field.value!==savedSnapshot){
            event.preventDefault();
            say(autosaving?'Autosave in progress.':revisionBound&&externalFormsStale?'Reload to refresh revision controls.':'Save your private draft before using these controls.');
            status.scrollIntoView({block:'nearest'});
        }
    },true);
    draftForm.addEventListener('submit',event=>{
        sync();if(save.disabled){event.preventDefault();say(autosaving?'Autosave in progress.':'Draft exceeds the size limit.');return;}
        clearTimeout(autosaveTimer);submitting=true;
    });
    window.addEventListener('beforeunload',event=>{
        if(!submitting&&(autosaving||JSON.stringify(doc)!==savedSnapshot)){event.preventDefault();event.returnValue='';}
    });
    updatePanelVisibility();sync();render();
})();

/* Portable design imports are read locally; the existing protected form
 * remains the only server write and performs authoritative validation. */
(() => {
    'use strict';
    document.querySelectorAll('[data-site-bundle-import],[data-layout-template-import]').forEach(form=>{
        const picker=form.querySelector('[data-bundle-file]');
        const wrapper=form.querySelector('[data-bundle-picker]');
        const status=form.querySelector('[data-bundle-status]');
        const json=form.querySelector('[name="bundle_json"],[name="template_json"]');
        const confirm=form.querySelector('[name="confirm_bundle"]');
        if(!picker||!wrapper||!status||!json)return;
        const maxBytes=form.hasAttribute('data-site-bundle-import')?1048576:131072;
        const sizeLabel=maxBytes===1048576?'1 MB':'128 KiB';
        const reviewMessage=confirm?'Review the JSON and confirm before importing.':'Review the JSON and template name before importing.';
        let generation=0,reading=false;
        function setReading(value){reading=value;if(confirm)confirm.disabled=value;}
        wrapper.hidden=false;
        form.addEventListener('submit',event=>{
            if(reading){event.preventDefault();status.textContent='Wait for the selected file to finish reading.';}
        });
        json.addEventListener('input',()=>{generation++;setReading(false);picker.value='';if(confirm)confirm.checked=false;status.textContent=reviewMessage;});
        picker.addEventListener('change',async()=>{
            const current=++generation;
            const file=picker.files?.[0];
            setReading(false);
            if(confirm)confirm.checked=false;
            if(!file){status.textContent='No file selected.';return;}
            if(file.size===0||file.size>maxBytes){status.textContent='Choose a nonempty JSON file of at most '+sizeLabel+'.';picker.value='';return;}
            setReading(true);
            status.textContent='Reading the local file…';
            try{
                const bytes=await file.arrayBuffer();
                if(current!==generation)return;
                if(bytes.byteLength===0||bytes.byteLength>maxBytes)throw Error('Invalid file length');
                const text=new TextDecoder('utf-8',{fatal:true}).decode(bytes);
                JSON.parse(text);
                json.value=text;
                if(confirm)confirm.checked=false;
                status.textContent='File loaded. '+reviewMessage;
            }catch{
                if(current!==generation)return;
                picker.value='';
                status.textContent='Cannot read valid UTF-8 JSON. Existing text was kept.';
            }finally{
                if(current===generation)setReading(false);
            }
        });
    });
})();
