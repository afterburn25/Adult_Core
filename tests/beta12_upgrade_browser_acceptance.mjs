import {existsSync,mkdtempSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {spawn} from 'node:child_process';
import {setTimeout as delay} from 'node:timers/promises';

const [origin,outputArg]=process.argv.slice(2);
if(!origin?.startsWith('http://127.0.0.1:')||!outputArg)throw Error('Loopback origin and screenshot path required');
const output=resolve(outputArg);
const profile=mkdtempSync(join(tmpdir(),'ac-beta12-browser-'));
const browserPath=process.env.CHROMIUM_BIN||'google-chrome';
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
        const result=await fn();if(result)return result;await delay(100);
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
        ws.addEventListener('open',resolveOpen,{once:true});ws.addEventListener('error',reject,{once:true});
    });
    ws.addEventListener('message',event=>{
        const response=JSON.parse(event.data),entry=pending.get(response.id);
        if(entry){pending.delete(response.id);response.error?entry.reject(Error('Browser command refused')):entry.resolve(response.result);}
    });
    async function send(method,params={}){
        const id=++sequence;
        return await new Promise((resolveCommand,reject)=>{
            pending.set(id,{resolve:resolveCommand,reject});ws.send(JSON.stringify({id,method,params}));
        });
    }
    async function evaluate(expression){
        const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
        if(result.exceptionDetails)throw Error('Browser evaluation failed');
        return result.result.value;
    }
    await send('Page.enable');
    await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false});
    await send('Page.navigate',{url:origin+'/admin/login'});
    await until(async()=>await evaluate('document.readyState==="complete"'),'Installed login did not load');
    check(await evaluate(`document.querySelector('form')?.method.toLowerCase()==='post'`),'Login is a POST form');
    check(await evaluate(`!!document.querySelector('input[name=csrf][value]')`),'Login has CSRF protection');
    await evaluate(`(()=>{
      const email=document.querySelector('input[name=email]'),password=document.querySelector('input[name=password]');
      email.value='owner@example.test';password.value='strong-example-admin-password';
      email.dispatchEvent(new Event('input',{bubbles:true}));password.dispatchEvent(new Event('input',{bubbles:true}));
      document.querySelector('form').requestSubmit();return true;
    })()`);
    await until(async()=>await evaluate(`location.pathname==='/admin'&&document.readyState==='complete'`),'Administrator login did not reach dashboard');
    const facts=await evaluate(`({
      title:document.title,text:document.body.innerText,
      secret:document.body.innerText.includes('ABCD-EF12-3456-7890'),
      overflow:document.documentElement.scrollWidth>innerWidth+1,
      main:!!document.querySelector('main#main-content')
    })`);
    check(facts.main&&facts.text.includes('Signed beta.11 upgrade fixture'),'Installed beta.12 dashboard rendered');
    check(!facts.secret,'License secret is absent from dashboard');
    check(!facts.overflow,'Installed dashboard has no desktop overflow');
    const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
    writeFileSync(output,Buffer.from(shot.data,'base64'));
    check(existsSync(output),'Installed dashboard screenshot created');
    console.log('BETA12_INSTALLED_BROWSER_PASS '+checks);
}finally{
    if(ws)ws.close();await stop(browser);rmSync(profile,{recursive:true,force:true});
}
