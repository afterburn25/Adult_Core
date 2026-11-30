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
        hls.on(Hls.Events.ERROR,(_,error)=>{if(error.fatal)finish('FAIL '+error.type+' '+error.details);});
        video.addEventListener('error',()=>finish('FAIL media decode error'));
        video.addEventListener('timeupdate',()=>{if(video.currentTime>0.5&&video.videoWidth===320)finish('PASS decoded synthetic HLS');});
        hls.on(Hls.Events.MANIFEST_PARSED,()=>video.play().catch(()=>finish('FAIL play refused')));
        hls.attachMedia(video);
        hls.loadSource(location.origin+path);
        setTimeout(()=>finish('FAIL playback timeout'),30000);
    }catch(e){finish('FAIL '+e.message);}
})();
