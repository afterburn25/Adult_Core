/* Experimental local MSE player. No automatic production activation. */
(function(root){
    'use strict';
    const pathPattern=/^\/video\/([1-9][0-9]{0,17})\/master\.m3u8$/;
    function create(video,path,onState){
        const id=pathPattern.exec(path)?.[1];
        if(!id||!(video instanceof HTMLVideoElement)||typeof onState!=='function')
            throw new Error('Invalid private player');
        let engine=null,stopped=false;
        const notify=(state)=>onState(state);
        function stop(state='closed'){
            if(stopped)return;
            stopped=true;
            root.removeEventListener('adultcore-private-video-denied',deny);
            root.removeEventListener('pagehide',close);
            video.removeEventListener('error',mediaError);
            video.pause();
            if(engine){engine.destroy();engine=null;}
            video.removeAttribute('src');
            video.querySelectorAll('source').forEach(source=>source.remove());
            video.load();
            notify(state);
        }
        function close(){stop();}
        function deny(event){if(event.detail?.assetId===id)stop('unavailable');}
        function mediaError(){stop('unavailable');}
        try{
            if(root.Hls?.version!=='1.7.4'||!root.Hls.isSupported()||!root.AdultCorePrivateHls)
                throw new Error('Unsupported private player');
            // No native-source fallback, external runtime, or alternate asset route.
            video.removeAttribute('src');
            video.querySelectorAll('source').forEach(source=>source.remove());
            root.addEventListener('adultcore-private-video-denied',deny);
            root.addEventListener('pagehide',close);
            video.addEventListener('error',mediaError);
            engine=new root.Hls({loader:root.AdultCorePrivateHls.createLoader(location.origin,path),
                enableWorker:false,autoStartLoad:true,maxBufferLength:4,backBufferLength:0});
            engine.on(root.Hls.Events.ERROR,(_,error)=>{if(error.fatal)stop('unavailable');});
            engine.on(root.Hls.Events.MANIFEST_PARSED,()=>{if(!stopped)notify('ready');});
            engine.attachMedia(video);
            engine.loadSource(location.origin+path);
        }catch(_){stop('unavailable');}
        return Object.freeze({close});
    }
    root.AdultCorePrivatePlayer=Object.freeze({create});
})(globalThis);
