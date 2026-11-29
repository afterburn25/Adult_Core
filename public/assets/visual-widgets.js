(() => {
    'use strict';
    if(window.AdultCoreVisualWidgets)return;
    let nextId=0;
    function enhanceTabs(root){
        if(root.dataset.enhanced==='1')return;
        const panels=Array.from(root.querySelectorAll(':scope > [data-tab-panel]'));
        if(!panels.length)return;
        root.dataset.enhanced='1';
        const list=document.createElement('div');list.className='structured-tab-list';
        list.setAttribute('role','tablist');list.setAttribute('aria-label','Content tabs');
        const prefix='visual-tab-'+(++nextId)+'-';
        const buttons=panels.map((panel,i)=>{
            const heading=panel.querySelector('[data-tab-title]');
            const b=document.createElement('button');b.type='button';b.textContent=heading?.textContent??'Tab '+(i+1);
            b.id=prefix+'tab-'+i;b.setAttribute('role','tab');
            panel.id=prefix+'panel-'+i;panel.setAttribute('role','tabpanel');panel.setAttribute('aria-labelledby',b.id);panel.tabIndex=0;
            b.setAttribute('aria-controls',panel.id);
            if(heading)heading.hidden=true;
            list.append(b);return b;
        });
        function select(i,focus=false){
            buttons.forEach((b,j)=>{
                b.setAttribute('aria-selected',String(i===j));b.tabIndex=i===j?0:-1;
                panels[j].hidden=i!==j;
            });
            if(focus)buttons[i].focus();
        }
        buttons.forEach((b,i)=>{
            b.addEventListener('click',()=>select(i));
            b.addEventListener('keydown',event=>{
                let n=i;
                if(event.key==='ArrowRight')n=(i+1)%buttons.length;
                else if(event.key==='ArrowLeft')n=(i+buttons.length-1)%buttons.length;
                else if(event.key==='Home')n=0;
                else if(event.key==='End')n=buttons.length-1;
                else return;
                event.preventDefault();select(n,true);
            });
        });
        root.prepend(list);select(0);
    }
    function enhanceCarousel(root){
        if(root.dataset.enhanced==='1')return;
        const track=root.querySelector(':scope > .structured-carousel-track');
        if(!track||track.children.length<2)return;
        root.dataset.enhanced='1';
        const controls=document.createElement('div');controls.className='structured-carousel-controls';
        for(const [direction,label] of [[-1,'Previous image'],[1,'Next image']]){
            const button=document.createElement('button');button.type='button';button.textContent=label;
            button.addEventListener('click',()=>track.scrollBy({left:direction*track.clientWidth,behavior:'auto'}));
            controls.append(button);
        }
        root.append(controls);
    }
    const enhance=(scope=document)=>{
        scope.querySelectorAll('[data-visual-tabs]').forEach(enhanceTabs);
        scope.querySelectorAll('[data-visual-carousel]').forEach(enhanceCarousel);
    };
    window.AdultCoreVisualWidgets={enhance};
    enhance();
})();
