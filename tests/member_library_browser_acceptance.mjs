// Focused no-database browser rendering. Installed HTTP/privacy acceptance
// remains in mysql_http_auth.py + gate8_authenticated_browser.mjs.
import {spawn,spawnSync} from 'node:child_process';
import {cpSync,mkdirSync,mkdtempSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
import {setTimeout as delay} from 'node:timers/promises';

const root=resolve(import.meta.dirname,'..');
const directory=mkdtempSync(join(tmpdir(),'adult-core-member-library-'));
let checks=0,browser,ws,sequence=0;
const pending=new Map();
function check(value,label){if(!value)throw Error(label);checks++;}
async function until(fn,label,attempts=200){
    for(let index=0;index<attempts;index++){
        const result=await fn();
        if(result)return result;
        await delay(100);
    }
    throw Error(label);
}
try{
    const render=spawnSync('php',['tests/rendered_member_library.php'],{
        cwd:root,encoding:'utf8',timeout:30000,maxBuffer:4*1024*1024
    });
    check(render.status===0&&render.stdout.includes('member-library-discovery'),
        'PHP member library fixture renders');
    cpSync(join(root,'public/assets/style.css'),join(directory,'style.css'));
    const html=render.stdout.replace('href="/assets/style.css"','href="./style.css"');
    const htmlPath=join(directory,'index.html');
    writeFileSync(htmlPath,html,'utf8');

    const profile=join(directory,'profile');
    const browserBinary=process.env.CHROMIUM_BIN||'chromium';
    let launchError=null,startupError='';
    browser=spawn(browserBinary,['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu',
        '--allow-file-access-from-files','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'],
        {stdio:['ignore','ignore','pipe']});
    browser.on('error',error=>{launchError=error;});
    browser.stderr.on('data',chunk=>{startupError=(startupError+chunk.toString()).slice(-4096);});
    const port=await until(()=>{
        if(launchError||browser.exitCode!==null)throw Error('Chromium launch failed: '+(launchError?.message||startupError));
        try{return Number(readFileSync(join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]);}
        catch{return 0;}
    },'Chromium debugging port unavailable');
    const target=await until(async()=>{
        try{return (await (await fetch('http://127.0.0.1:'+port+'/json/list')).json()).find(item=>item.type==='page');}
        catch{return null;}
    },'Chromium page target unavailable');
    ws=new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolveOpen,reject)=>{
        ws.addEventListener('open',resolveOpen,{once:true});
        ws.addEventListener('error',reject,{once:true});
    });
    ws.addEventListener('message',event=>{
        const response=JSON.parse(event.data),entry=pending.get(response.id);
        if(entry){pending.delete(response.id);response.error?entry.reject(Error('Browser command refused')):entry.resolve(response.result);}
    });
    async function send(method,params={}){
        const id=++sequence;
        return await new Promise((resolveCommand,reject)=>{
            pending.set(id,{resolve:resolveCommand,reject});
            ws.send(JSON.stringify({id,method,params}));
        });
    }
    async function evaluate(expression){
        const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
        if(result.exceptionDetails)throw Error('Browser page inspection failed');
        return result.result.value;
    }
    await send('Page.enable');
    for(const width of [390,1280]){
        await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
        const navigation=await send('Page.navigate',{url:pathToFileURL(htmlPath).href});
        if(navigation.errorText)throw Error('Member library fixture navigation failed');
        await until(async()=>{
            try{return await evaluate('document.readyState==="complete"');}catch{return false;}
        },'Member library fixture did not load');
        const facts=await evaluate(`(()=>{
            const query=document.querySelector('#member-library-query');
            const access=document.querySelector('#member-library-access');
            return {width:innerWidth,overflow:document.documentElement.scrollWidth>innerWidth+1,
                query:query?.value,queryLabel:query?.labels?.[0]?.textContent.trim(),
                access:access?.value,accessLabel:access?.labels?.[0]?.textContent.trim(),
                cards:document.querySelectorAll('.member-library>li').length,
                saveButtons:document.querySelectorAll('.member-save-controls button').length,
                pressed:document.querySelector('.member-save-controls button')?.getAttribute('aria-pressed'),
                collectionLabel:document.querySelector('.member-save-controls select')?.getAttribute('aria-label'),
                searchRole:document.querySelector('.member-library-search')?.getAttribute('role'),
                continuation:document.querySelector('.pagination a[href*="before="]')?.getAttribute('href')};
        })()`);
        check(facts.width===width&&!facts.overflow&&facts.query==='story'
            &&facts.queryLabel==='Search by title'&&facts.access==='all'
            &&facts.accessLabel==='Access type'&&facts.cards===12&&facts.saveButtons===24
            &&facts.pressed==='true'&&facts.collectionLabel==='Choose a saved collection'&&facts.searchRole==='search'
            &&facts.continuation.includes('q=story')&&facts.continuation.includes('before=88'),
            width+'px discovery controls, cards and continuation are usable');
        await evaluate('document.querySelector("#member-library-query").focus()');
        check(await evaluate('document.activeElement===document.querySelector("#member-library-query")'),
            width+'px title search accepts keyboard focus');
        await evaluate('document.querySelector(".member-save-controls button").focus()');
        check(await evaluate('document.activeElement===document.querySelector(".member-save-controls button")'),
            width+'px save control accepts keyboard focus');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
            const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
            check(typeof screenshot.data==='string'&&screenshot.data.length>1000,
                width+'px screenshot bytes captured');
            writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                'adult-core-beta12-member-saved-rendered-'+(width===390?'mobile':'desktop')+'.png'),
                Buffer.from(screenshot.data,'base64'));
        }
    }
    console.log('Passed '+checks+' focused member-library browser checks.');
}finally{
    if(ws)ws.close();
    if(browser&&browser.exitCode===null){
        browser.kill('SIGTERM');
        await Promise.race([new Promise(resolveExit=>browser.once('exit',resolveExit)),delay(3000)]);
        if(browser.exitCode===null)browser.kill('SIGKILL');
    }
    for(let attempt=0;attempt<5;attempt++){
        try{rmSync(directory,{recursive:true,force:true});break;}
        catch(error){if(attempt===4)throw error;await delay(200);}
    }
}
