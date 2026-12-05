(() => {
    'use strict';
    const form=document.querySelector('[data-visual-navigation]');
    if(!form)return;
    const field=form.querySelector('[name="navigation_json"]'), list=form.querySelector('[data-nav-items]'),
        select=form.querySelector('[data-nav-page]'), status=form.querySelector('[data-nav-status]'),
        save=form.querySelector('[data-nav-save]'), preview=form.querySelector('[data-nav-preview]');
    if(!field||!list||!select||!status||!save)return;
    let items;
    try{items=JSON.parse(field.value);if(!Array.isArray(items))throw Error();}catch{status.textContent='Invalid saved navigation.';return;}
    const settingsFields=Array.from(form.querySelectorAll('[name^="navigation_settings["]'));
    const settingsState=()=>settingsFields.map(el=>[el.name,el.type==='checkbox'?el.checked:el.value]);
    const original=JSON.stringify(items),originalSettings=JSON.stringify(settingsState());
    let submitting=false,drag=null;
    const say=value=>{status.textContent=value;};
    const sync=()=>{field.value=JSON.stringify(items);save.disabled=new TextEncoder().encode(field.value).length>8192;};
    const node=(tag,value)=>{const el=document.createElement(tag);if(value!==undefined)el.textContent=value;return el;};
    function button(label,action){
        const b=node('button',label);b.type='button';b.className='button-secondary';b.addEventListener('click',action);return b;
    }
    function move(from,to){
        if(from===to||to<0||to>=items.length||!items[from])return;
        items.splice(to,0,items.splice(from,1)[0]);render();
    }
    function pageTitle(id){
        const option=Array.from(select.options).find(o=>o.value===String(id));
        return option?.textContent??('Page #'+id+' — not currently selectable');
    }
    function externalTitle(item){return item.label||item.url||'External link';}
    function renderPreview(){
        if(!preview)return;
        const links=node('div');links.className='nav-preview-links';links.append(node('span','Home'));
        for(const item of items){
            const label=item.type==='external'?externalTitle(item):(item.label||pageTitle(item.page_id));
            const span=node('span',label+(item.type==='external'?' ↗':''));
            if(item.type==='external')span.dataset.externalPreview='';
            links.append(span);
        }
        const actions=node('div');actions.className='nav-preview-actions';
        const checked=name=>form.querySelector(`[name="${name}"]`)?.checked===true;
        const value=name=>form.querySelector(`[name="${name}"]`)?.value??'';
        if(checked('navigation_settings[signin][visible]'))actions.append(node('span',value('navigation_settings[signin][label]')));
        if(checked('navigation_settings[membership][visible]'))actions.append(node('strong',value('navigation_settings[membership][label]')));
        if(checked('navigation_settings[member][visible]'))actions.append(node('span',value('navigation_settings[member][label]')+' (signed-in preview)'));
        preview.replaceChildren(node('h3','Private responsive preview'),links,actions,node('p','Preview links are intentionally inactive. Public routes remain server-owned.'));
        preview.dataset.desktopLayout=value('navigation_settings[desktop][layout]');
        preview.dataset.desktopDensity=value('navigation_settings[desktop][density]');
        preview.dataset.mobileLayout=value('navigation_settings[mobile][layout]');
        preview.dataset.mobileActions=value('navigation_settings[mobile][actions]');
        preview.dataset.headerPosition=value('navigation_settings[position]');
        preview.classList.toggle('is-sticky',checked('navigation_settings[sticky]'));
        preview.classList.toggle('is-transparent',checked('navigation_settings[transparent]'));
    }
    function render(){
        list.replaceChildren();
        items.forEach((item,index)=>{
            const row=node('div');row.className='visual-toolbar visual-nav-item';
            const external=item.type==='external';
            const title=external?externalTitle(item):pageTitle(item.page_id);
            if(item.parent_id)row.classList.add('visual-nav-child');
            row.append(node('strong',title+(external?' · external HTTPS':'')));
            const label=node('label','Custom label (optional)');const input=node('input');input.type='text';input.value=item.label;input.maxLength=80;
            input.addEventListener('input',()=>{
                if(new TextEncoder().encode(input.value).length>80||/[\x00-\x1f\x7f]/.test(input.value)){input.value=item.label;say('Invalid or oversized label.');return;}
                item.label=input.value;sync();
            });
            label.append(input);row.append(label);
            if(external){
                const url=node('small',item.url);url.className='form-help';row.append(url);
            }else{
                const parentLabel=node('label','Dropdown parent');
                const parent=node('select');parent.setAttribute('aria-label','Dropdown parent for '+title);
                const top=node('option','Top-level link');top.value='';parent.append(top);
                const hasChildren=items.some(other=>other.parent_id===item.page_id);
                if(!hasChildren)for(const candidate of items){
                    if(candidate.type==='external'||candidate.page_id===item.page_id||candidate.parent_id)continue;
                    const option=node('option',pageTitle(candidate.page_id));option.value=String(candidate.page_id);parent.append(option);
                }
                parent.value=item.parent_id?String(item.parent_id):'';
                parent.disabled=hasChildren;
                parent.addEventListener('change',()=>{
                    if(parent.value==='')delete item.parent_id;
                    else item.parent_id=Number(parent.value);
                    render();
                });
                parentLabel.append(parent);row.append(parentLabel);
            }
            const handle=button('↕ Move link',()=>say('Drag onto another link, or use the arrow buttons.'));
            handle.draggable=true;
            handle.addEventListener('dragstart',event=>{drag=index;event.dataTransfer.setData('text/plain','navigation-row');event.dataTransfer.effectAllowed='move';});
            handle.addEventListener('dragend',()=>{drag=null;});
            row.addEventListener('dragover',event=>{if(drag!==null)event.preventDefault();});
            row.addEventListener('drop',event=>{if(drag===null)return;event.preventDefault();const from=drag;drag=null;move(from,index);});
            const up=button('↑',()=>move(index,index-1));up.disabled=index===0;up.setAttribute('aria-label','Move '+title+' up');
            const down=button('↓',()=>move(index,index+1));down.disabled=index===items.length-1;down.setAttribute('aria-label','Move '+title+' down');
            row.append(handle,up,down,button('Remove',()=>{for(const other of items)if(other.parent_id===item.page_id)delete other.parent_id;items.splice(index,1);render();}));list.append(row);
        });
        sync();renderPreview();
        say(items.length+' of 30 custom links. Home and server-owned account actions are managed separately.');
    }
    form.querySelector('[data-nav-add]').addEventListener('click',()=>{
        const id=Number(select.value);
        if(!Number.isSafeInteger(id)||id<1){say('Choose a page.');return;}
        if(items.length>=30||items.some(item=>item.page_id===id)){say('Link already included or limit reached.');return;}
        items.push({page_id:id,label:''});render();
    });
    form.querySelector('[data-nav-add-external]')?.addEventListener('click',()=>{
        const label=form.querySelector('[data-nav-external-label]')?.value.trim()??'';
        const raw=form.querySelector('[data-nav-external-url]')?.value.trim()??'';
        let parsed;
        try{parsed=new URL(raw);}catch{say('Enter a valid public HTTPS URL.');return;}
        if(!label||new TextEncoder().encode(label).length>80||parsed.protocol!=='https:'||parsed.username||parsed.password
            ||parsed.hash||!parsed.hostname.includes('.')||parsed.hostname==='localhost'||parsed.port&&parsed.port!=='443'){
            say('External links require a label and public HTTPS URL without credentials or fragments.');return;
        }
        if(items.length>=30||items.some(item=>item.type==='external'&&item.url.toLowerCase()===raw.toLowerCase())){
            say('Link already included or limit reached.');return;
        }
        items.push({type:'external',url:raw,label});
        form.querySelector('[data-nav-external-label]').value='';form.querySelector('[data-nav-external-url]').value='';render();
    });
    for(const input of settingsFields)input.addEventListener('input',renderPreview);
    for(const input of settingsFields)input.addEventListener('change',renderPreview);
    form.addEventListener('submit',event=>{sync();if(save.disabled){event.preventDefault();return;}submitting=true;});
    window.addEventListener('beforeunload',event=>{if(!submitting&&(field.value!==original||JSON.stringify(settingsState())!==originalSettings)){event.preventDefault();event.returnValue='';}});
    render();
})();
