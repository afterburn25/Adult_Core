/* Default-off download controls; loaded only by an authorized purchase gallery. */
(function(root){
    'use strict';
    let active=null;
    const pathPattern=/^\/downloads\/[1-9][0-9]{0,17}\/video\.mp4$/;
    function mount(panel,doc=root.document){
        const path=panel.dataset.privateDownload;
        const prepare=panel.querySelector('[data-download-prepare]');
        const save=panel.querySelector('[data-download-save]');
        const cancel=panel.querySelector('[data-download-cancel]');
        const progress=panel.querySelector('progress');
        const status=panel.querySelector('[role="status"]');
        if(typeof path!=='string'||pathPattern.exec(path)?.[0]!==path||
            !prepare||!save||!cancel||!progress||!status||!root.AdultCorePrivateDownload||
            !root.crypto?.subtle||!root.URL?.createObjectURL)return;
        let job=null,blob=null,url=null,expiry=null;
        const clearUrl=()=>{if(url!==null){root.URL.revokeObjectURL(url);url=null;}};
        function reset(message){
            if(job)job.abort();
            job=null;blob=null;
            clearTimeout(expiry);expiry=null;clearUrl();
            if(active===panel)active=null;
            prepare.disabled=false;save.disabled=true;cancel.disabled=true;
            progress.value=0;progress.max=100;progress.hidden=true;
            status.textContent=message;
        }
        reset('Prepare the purchased video to download.');
        prepare.addEventListener('click',async()=>{
            if(job||blob)return;
            if(active!==null){status.textContent='Finish or cancel the other download first.';return;}
            active=panel;
            const current=new AbortController();
            job=current;prepare.disabled=true;cancel.disabled=false;
            progress.hidden=false;progress.removeAttribute('value');
            status.textContent='Checking purchase and downloading.';
            try{
                const result=await root.AdultCorePrivateDownload.assemble(root.location.origin,path,{
                    signal:current.signal,onProgress:(received,total)=>{
                        if(job!==current||current.signal.aborted)return;
                        progress.max=total;progress.value=received;
                        status.textContent=received===total?'Verifying complete video.':'Downloading purchased video.';
                    }
                });
                if(job!==current||current.signal.aborted)return;
                job=null;blob=result;save.disabled=false;
                status.textContent='Video verified. Select Save MP4 within 60 seconds.';
                expiry=setTimeout(()=>reset('Prepared video expired. Prepare again.'),60000);
                if(doc.activeElement===prepare||doc.activeElement===cancel)save.focus();
            }catch(_){
                if(job===current)reset('Download unavailable or interrupted. No file was saved.');
            }
        });
        cancel.addEventListener('click',()=>{reset('Download canceled. No file was saved.');prepare.focus();});
        save.addEventListener('click',()=>{
            if(!blob||job||active!==panel)return;
            // Separate explicit user gesture after full verification. Never
            // create a persistent partial object or use a provider URL.
            try{
                url=root.URL.createObjectURL(blob);
                const link=doc.createElement('a');
                link.href=url;link.download='protected-video.mp4';
                link.rel='noopener noreferrer';doc.body.appendChild(link);
                try{link.click();}finally{link.remove();}
                blob=null;save.disabled=true;cancel.disabled=true;
                clearTimeout(expiry);
                status.textContent='Verified file sent to your browser for saving.';
                expiry=setTimeout(()=>reset('Prepare the purchased video to download again.'),30000);
            }catch(_){reset('Unable to save verified video. Prepare again.');}
        });
        root.addEventListener('adultcore-private-video-denied',event=>{
            if(String(event.detail?.assetId)===path.split('/')[2])reset('Private video unavailable.');
        });
        root.addEventListener('pagehide',()=>reset('Prepare the purchased video to download.'),{passive:true});
    }
    root.AdultCoreDownloadControls=Object.freeze({mount});
    if(root.document)for(const panel of root.document.querySelectorAll('[data-private-download]'))mount(panel);
})(globalThis);
