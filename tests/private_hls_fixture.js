(() => {
    'use strict';
    const video=document.querySelector('#video');
    let player,finished=false;
    const mode=new URLSearchParams(location.search).get('mode');
    function finish(value){
        if(finished)return;
        finished=true;
        document.querySelector('#result').textContent=value;
        if(player)player.close();
        fetch('/result',{method:'POST',body:value,credentials:'same-origin'}).catch(()=>{});
    }
    try{
        video.addEventListener('timeupdate',()=>{
            if(mode!=='revoke'&&video.currentTime>0.5&&video.videoWidth===320)
                finish('PASS decoded synthetic HLS');
        });
        player=AdultCorePrivatePlayer.create(video,'/video/42/master.m3u8',state=>{
            if(state==='ready'){
                video.play().catch(()=>{if(!finished)finish('FAIL play refused');});
            }else if(state==='unavailable'){
                finish(mode==='revoke'&&video.paused&&!video.hasAttribute('src')
                    ?'PASS revoked playback stopped':'FAIL private player unavailable');
            }
        });
        setTimeout(()=>finish('FAIL playback timeout ready='+video.readyState+' time='+video.currentTime+' width='+video.videoWidth),30000);
    }catch(e){finish('FAIL '+e.message);}
})();
