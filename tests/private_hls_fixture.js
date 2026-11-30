(() => {
    'use strict';
    const video=document.querySelector('#video');
    let hls,finished=false;
    function finish(value) {
        if(finished)return;
        finished=true;
        document.querySelector('#result').textContent=value;
        if(hls)hls.destroy();
        fetch('/result',{method:'POST',body:value,credentials:'same-origin'}).catch(()=>{});
    }
    try {
        if(Hls.version!=='1.7.4'||!Hls.isSupported())throw Error('MSE or pinned HLS version unavailable');
        const path='/video/42/master.m3u8';
        hls=new Hls({loader:AdultCorePrivateHls.createLoader(location.origin,path),
            enableWorker:false,autoStartLoad:true,maxBufferLength:4,backBufferLength:0});
        let lastError='none',revoked=false;
        const mode=new URLSearchParams(location.search).get('mode');
        hls.on(Hls.Events.ERROR,(_,error)=>{lastError=error.type+' '+error.details;if(error.fatal&&!revoked)finish('FAIL '+lastError);});
        window.addEventListener('adultcore-private-video-denied',event=>{
            if(event.detail.assetId!=='42')return;
            revoked=true;
            video.pause();
            hls.destroy();hls=null;
            video.removeAttribute('src');video.load();
            finish(mode==='revoke'&&video.paused&&!video.hasAttribute('src')?'PASS revoked playback stopped':'FAIL unexpected playback denial');
        });
        video.addEventListener('error',()=>finish('FAIL media decode error'));
        video.addEventListener('timeupdate',()=>{if(mode!=='revoke'&&video.currentTime>0.5&&video.videoWidth===320)finish('PASS decoded synthetic HLS');});
        hls.on(Hls.Events.MANIFEST_PARSED,()=>video.play().catch(()=>{if(!revoked)finish('FAIL play refused');}));
        hls.attachMedia(video);
        hls.loadSource(location.origin+path);
        setTimeout(()=>finish('FAIL playback timeout '+lastError+' ready='+video.readyState+' time='+video.currentTime+' width='+video.videoWidth),30000);
    }catch(e){finish('FAIL '+e.message);}
})();
