(() => {
    'use strict';
    const form=document.querySelector('[data-visual-navigation]');
    if(!form)return;
    const field=form.querySelector('[name="navigation_json"]'), list=form.querySelector('[data-nav-items]'),
        select=form.querySelector('[data-nav-page]'), status=form.querySelector('[data-nav-status]'),
        save=form.querySelector('[data-nav-save]');
    if(!field||!list||!select||!status||!save)return;
    let items;
    try{items=JSON.parse(field.value);if(!Array.isArray(items))throw Error();}catch{status.textContent='Invalid saved navigation.';return;}
    const original=JSON.stringify(items);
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
    function render(){
        list.replaceChildren();
        items.forEach((item,index)=>{
            const row=node('div');row.className='visual-toolbar visual-nav-item';
            const title=pageTitle(item.page_id);
            if(item.parent_id)row.classList.add('visual-nav-child');
            row.append(node('strong',title));
            const label=node('label','Custom label (optional)');const input=node('input');input.type='text';input.value=item.label;input.maxLength=80;
            input.addEventListener('input',()=>{
                if(new TextEncoder().encode(input.value).length>80||/[\x00-\x1f\x7f]/.test(input.value)){input.value=item.label;say('Invalid or oversized label.');return;}
                item.label=input.value;sync();
            });
            label.append(input);row.append(label);
            const parentLabel=node('label','Dropdown parent');
            const parent=node('select');parent.setAttribute('aria-label','Dropdown parent for '+title);
            const top=node('option','Top-level link');top.value='';parent.append(top);
            const hasChildren=items.some(other=>other.parent_id===item.page_id);
            if(!hasChildren)for(const candidate of items){
                if(candidate.page_id===item.page_id||candidate.parent_id)continue;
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
        sync();
        say(items.length+' of 30 custom links. Home and account links are always available.');
    }
    form.querySelector('[data-nav-add]').addEventListener('click',()=>{
        const id=Number(select.value);
        if(!Number.isSafeInteger(id)||id<1){say('Choose a page.');return;}
        if(items.length>=30||items.some(item=>item.page_id===id)){say('Link already included or limit reached.');return;}
        items.push({page_id:id,label:''});render();
    });
    form.addEventListener('submit',event=>{sync();if(save.disabled){event.preventDefault();return;}submitting=true;});
    window.addEventListener('beforeunload',event=>{if(!submitting&&field.value!==original){event.preventDefault();event.returnValue='';}});
    render();
})();
