(() => {
    'use strict';
    const figure=document.querySelector('[data-private-hls]');
    const video=figure.querySelector('video'),button=figure.querySelector('button'),status=figure.querySelector('[role=status]');
    let finished=false,started=false;
    const mode=new URLSearchParams(location.search).get('mode');
    function finish(value){
        if(finished)return;
        finished=true;
        document.querySelector('#result').textContent=value;
        video.pause();
        fetch('/result',{method:'POST',body:value,credentials:'same-origin'}).catch(()=>{});
    }
    async function run(){
        if(button.disabled||video.hasAttribute('src')||video.querySelector('source'))throw Error('Initial player state');
        if(button.getAttribute('aria-controls')!==video.id||video.getAttribute('aria-describedby')!==status.id
            ||status.getAttribute('aria-live')!=='polite')throw Error('Accessible player relationships');
        const fits=element=>{const rect=element.getBoundingClientRect();return rect.left>=-1&&rect.right<=innerWidth+1;};
        if(!fits(figure)||!fits(video)||!fits(button)||button.getBoundingClientRect().height<44
            ||document.documentElement.scrollWidth>innerWidth+1)throw Error('Responsive gallery overflow');
        button.focus();
        if(document.activeElement!==button)throw Error('Prepare control not focusable');
        video.muted=true;
        video.addEventListener('timeupdate',()=>{
            if(mode!=='revoke'&&video.currentTime>0.5&&video.videoWidth===320)
                finish('PASS decoded synthetic HLS');
        });
        new MutationObserver(()=>{
            if(status.textContent.startsWith('Private video unavailable')){
                finish(mode==='revoke'&&video.paused&&!video.hasAttribute('src')
                    ?'PASS revoked playback stopped':'FAIL private player unavailable');
            }else if(status.textContent.startsWith('Video ready')&&!started){
                started=true;
                if(document.activeElement!==video){finish('FAIL focus did not move to video');return;}
                video.play().catch(()=>{
                    // A deliberate denial can interrupt play() before the
                    // MutationObserver sees the terminal status in Firefox.
                    if(!finished&&!(mode==='revoke'&&status.textContent.startsWith('Private video unavailable')))
                        finish('FAIL play refused');
                });
            }
        }).observe(status,{childList:true,characterData:true,subtree:true});
        const response=await fetch('/prepare',{method:'POST',credentials:'same-origin'});
        if(!response.ok)throw Error('Fixture preparation boundary');
        button.focus();button.click();
        setTimeout(()=>finish('FAIL playback timeout ready='+video.readyState+' time='+video.currentTime+' width='+video.videoWidth),30000);
    }
    run().catch(e=>finish('FAIL '+e.message));
})();
