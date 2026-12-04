'use strict';

for (const form of document.querySelectorAll('[data-membership-wizard]')) {
    const steps=[...form.querySelectorAll('[data-wizard-step]')];
    const progress=[...document.querySelectorAll('[data-wizard-progress] li')];
    const mode=form.querySelector('[data-billing-mode]');
    const amount=form.querySelector('[name="amount"]');
    const duration=form.querySelector('[name="duration_days"]');
    const renewal=form.querySelector('[name="renewal"]');
    let index=0;

    const show=next=>{
        index=Math.max(0,Math.min(steps.length-1,next));
        steps.forEach((step,position)=>{step.hidden=position!==index;});
        progress.forEach((item,position)=>{
            if(position===index)item.setAttribute('aria-current','step');
            else item.removeAttribute('aria-current');
        });
        if(index===steps.length-1)renderReview();
        const heading=steps[index]?.querySelector('h2');
        if(heading){heading.tabIndex=-1;heading.focus({preventScroll:true});}
        steps[index]?.scrollIntoView({behavior:'smooth',block:'start'});
    };
    const currentValid=()=>{
        for(const field of steps[index].querySelectorAll('input,textarea,select')){
            if(!field.reportValidity())return false;
        }
        return true;
    };
    const row=(list,label,value)=>{
        const dt=document.createElement('dt');dt.textContent=label;
        const dd=document.createElement('dd');dd.textContent=value;
        list.append(dt,dd);
    };
    const renderReview=()=>{
        const target=form.querySelector('[data-wizard-review]');
        target.replaceChildren();
        const list=document.createElement('dl');
        row(list,'Plan',form.elements.name.value.trim());
        row(list,'Description',form.elements.description.value.trim());
        row(list,'Benefits',form.elements.benefits.value.split(/\r?\n/).map(v=>v.trim()).filter(Boolean).join(' · '));
        const selected=mode.options[mode.selectedIndex]?.textContent||mode.value;
        row(list,'Duration',selected);
        row(list,'Display price',mode.value==='free'?'Free':amount.value+' '+form.elements.currency.value.toUpperCase());
        row(list,'Renewal',renewal.options[renewal.selectedIndex]?.textContent||renewal.value);
        row(list,'Access','Only explicitly assigned tier content; all authorization checks still apply');
        target.append(list);
    };
    const syncMode=()=>{
        const free=mode.value==='free';
        const fixed=mode.value==='fixed';
        amount.readOnly=free;
        if(free)amount.value='0.00';
        form.querySelector('label[for="duration-days"]')?.toggleAttribute('hidden',!fixed);
        duration.toggleAttribute('hidden',!fixed);
        duration.toggleAttribute('required',fixed);
        if(free||fixed){renewal.value='none';renewal.querySelectorAll('option').forEach(option=>{
            option.disabled=option.value!=='none';
        });}
        else renewal.querySelectorAll('option').forEach(option=>{option.disabled=option.value==='none';});
        if(!free&&!fixed&&renewal.value==='none')renewal.value='manual';
    };
    form.addEventListener('click',event=>{
        const next=event.target.closest('[data-wizard-next]');
        const back=event.target.closest('[data-wizard-back]');
        if(next&&currentValid())show(index+1);
        if(back)show(index-1);
    });
    mode.addEventListener('change',syncMode);
    syncMode();
    show(0);
}
