/* Explicit member-initiated playback; no automatic source requests. */
(function(){
    'use strict';
    for(const figure of document.querySelectorAll('[data-private-hls]')){
        const button=figure.querySelector('button'),video=figure.querySelector('video'),status=figure.querySelector('[role="status"]');
        if(!button||!video||!status)continue;
        const path=figure.dataset.privateHls;
        if(!/^\/video\/[1-9][0-9]{0,17}\/master\.m3u8$/.test(path))continue;
        if(!globalThis.AdultCorePrivatePlayer||!globalThis.Hls||Hls.version!=='1.7.4'){
            status.textContent='Verified player unavailable. Contact the site owner.';continue;
        }
        button.disabled=false;
        button.addEventListener('click',()=>{
            button.disabled=true;
            status.textContent='Preparing private video.';
            if(!Hls.isSupported()&&video.canPlayType('application/vnd.apple.mpegurl')){
                // Initial native selection only, never a fallback after a denial.
                video.src=path;
                status.textContent='Native playback ready. Use the video controls.';
                video.addEventListener('error',()=>{video.pause();video.removeAttribute('src');video.load();status.textContent='Private video unavailable.';},{once:true});
                return;
            }
            AdultCorePrivatePlayer.create(video,path,state=>{
                status.textContent=state==='ready'?'Video ready. Use the video controls.':'Private video unavailable. Reload to try again.';
            });
        },{once:true});
    }
})();
