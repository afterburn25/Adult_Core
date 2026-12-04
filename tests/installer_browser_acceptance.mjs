// Real Chromium interaction with the browser-only installer over loopback HTTP.
import {spawn} from 'node:child_process';
import {existsSync,mkdirSync,mkdtempSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {createServer} from 'node:net';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

const root=resolve(import.meta.dirname,'..');
const profile=mkdtempSync(join(tmpdir(),'ac-installer-browser-'));
const browserPath=process.env.CHROMIUM_BIN
    ||(process.platform==='win32'?'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe':'google-chrome');
const port=await new Promise((resolvePort,reject)=>{
    const probe=createServer();
    probe.once('error',reject);
    probe.listen(0,'127.0.0.1',()=>{
        const address=probe.address();
        probe.close(error=>error?reject(error):resolvePort(address.port));
    });
});
const origin='http://127.0.0.1:'+port;
const php=spawn('php',['-S','127.0.0.1:'+port,'-t','public',join(root,'public','router.php')],{
    cwd:root,stdio:['ignore','ignore','pipe']
});
let phpError='';
php.stderr.on('data',chunk=>{phpError=(phpError+chunk.toString()).slice(-3000);});
const browser=spawn(browserPath,[
    '--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--no-first-run',
    '--no-default-browser-check','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'
],{stdio:['ignore','ignore','pipe']});
let browserError='',ws,sequence=0,checks=0;
browser.stderr.on('data',chunk=>{browserError=(browserError+chunk.toString()).slice(-3000);});
const pending=new Map();
function check(value,label){if(!value)throw Error(label);checks++;}
async function until(fn,label,attempts=150){
    for(let i=0;i<attempts;i++){
        const result=await fn();
        if(result)return result;
        await delay(100);
    }
    throw Error(label);
}
async function stop(child){
    if(child.exitCode!==null||child.signalCode!==null)return;
    child.kill('SIGTERM');
    for(let i=0;i<30&&child.exitCode===null&&child.signalCode===null;i++)await delay(100);
    if(child.exitCode===null&&child.signalCode===null)child.kill('SIGKILL');
}

try{
    await until(async()=>{
        if(php.exitCode!==null)throw Error('PHP server exited: '+phpError);
        try{return (await fetch(origin+'/install/')).status===200;}catch{return false;}
    },'Installer HTTP server did not start');
    const debugPort=await until(()=>{
        if(browser.exitCode!==null)throw Error('Browser exited: '+browserError);
        try{return Number(readFileSync(join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]);}catch{return 0;}
    },'Chromium did not expose its debugging endpoint');
    const endpoint='http://127.0.0.1:'+debugPort;
    const target=await until(async()=>{
        try{return (await (await fetch(endpoint+'/json/list')).json()).find(item=>item.type==='page');}catch{return null;}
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
        if(result.exceptionDetails)throw Error('Browser evaluation failed');
        return result.result.value;
    }
    await send('Page.enable');
    await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:false});
    await send('Page.navigate',{url:origin+'/install/'});
    await until(async()=>await evaluate('document.readyState==="complete"'),'Installer document did not finish loading');
    const initialized=await until(async()=>await evaluate('!!document.querySelector("[data-install-wizard].is-enhanced")'),
        'Installer progressive enhancement did not initialize').catch(async error=>{
            const facts=await evaluate(`({title:document.title,text:document.body?.innerText.slice(0,500),
                form:!!document.querySelector('[data-install-wizard]'),script:document.querySelector('script[src]')?.src})`);
            throw Error(error.message+': '+JSON.stringify(facts));
        });
    check(initialized,'Installer progressive enhancement initialized');

    const initial=await evaluate(`(()=>({
        visible:[...document.querySelectorAll('[data-install-step]')].filter(step=>!step.hidden).length,
        current:document.querySelector('[data-install-step-tab][aria-current=step]')?.textContent.trim(),
        overflow:document.documentElement.scrollWidth>innerWidth+1,
        fields:[...document.querySelectorAll('[data-install-step] input')].every(input=>input.labels?.length),
        storage:localStorage.length+sessionStorage.length
    }))()`);
    check(initial.visible===1&&initial.current.includes('License'),'Installer starts at the licensed activation step');
    check(!initial.overflow&&initial.fields,'Installer is responsive and labels its fields');
    check(initial.storage===0,'Installer does not retain values in browser storage');

    async function fill(values){
        await evaluate(`(()=>{const values=${JSON.stringify(values)};for(const [name,value] of Object.entries(values)){
            const input=document.querySelector('[name="'+name+'"]');input.value=value;input.dispatchEvent(new Event('input',{bubbles:true}));
        }})()`);
    }
    async function next(){
        const before=await evaluate(`Number(document.querySelector('[data-install-step-tab][aria-current=step]').dataset.installStepTab)`);
        const selector='[data-install-step="'+before+'"] [data-install-next]';
        await evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);
        await until(async()=>await evaluate(`Number(document.querySelector('[data-install-step-tab][aria-current=step]').dataset.installStepTab)===${before+1}`),
            'Installer did not advance from step '+before);
    }

    await fill({license_key:'ABCD-EF12-3456-7890',license_domain:'127.0.0.1'});await next();
    await fill({site_name:'Installed Browser Site'});await next();
    await fill({db_host:'localhost',db_port:'3306',db_name:'browser_db',db_user:'browser_user',db_password:'private-db-secret'});await next();
    await fill({admin_email:'owner@example.test',admin_password:'private-admin-secret',admin_password_confirm:'private-admin-secret'});await next();
    const review=await evaluate(`(()=>({
        step:Number(document.querySelector('[data-install-step-tab][aria-current=step]').dataset.installStepTab),
        values:[...document.querySelectorAll('[data-review-value]')].map(node=>node.textContent.trim()),
        body:document.body.innerText,
        storage:localStorage.length+sessionStorage.length,
        visible:[...document.querySelectorAll('[data-install-step]')].filter(step=>!step.hidden).length
    }))()`);
    check(review.step===4&&review.visible===1,'Installer reaches a single visible review step');
    check(review.values.includes('Installed Browser Site')&&review.values.includes('browser_db')
        &&review.values.includes('owner@example.test'),'Review reflects entered non-secret settings');
    check(!review.body.includes('private-db-secret')&&!review.body.includes('private-admin-secret'),
        'Review does not display submitted credentials');
    check(review.storage===0,'Guided setup still leaves browser storage empty');
    check(!existsSync(join(root,'config','license.php'))&&!existsSync(join(root,'storage','install-state.json')),
        'Review-only interaction does not create installation state');
    if(process.env.AC_BROWSER_ARTIFACT_DIR){
        const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
        mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
        writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta4-installer-review.png'),Buffer.from(screenshot.data,'base64'));
    }
    console.log('Installer Chromium acceptance: '+checks+' checks.');
}finally{
    if(ws)ws.close();
    await stop(browser);
    await stop(php);
    for(let i=0;i<5;i++){
        try{rmSync(profile,{recursive:true,force:true});break;}
        catch(error){if(i===4)throw error;await delay(200);}
    }
}
