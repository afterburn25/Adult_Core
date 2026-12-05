// Installed anonymous Theme Blueprint v2 section-art acceptance.
import {spawn} from 'node:child_process';
import {mkdirSync,mkdtempSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

const input=JSON.parse(readFileSync(0,'utf8'));
if(process.env.AC_TEST_DB_CONFIRM!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'
    ||!/^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/.test(input.origin)
    ||!Array.isArray(input.routes)||input.routes.length<1||input.routes.length>16)
    throw Error('Disposable loopback fixture only');
for(const route of input.routes){
    if(typeof route.path!=='string'||!/^\/p\/[a-z0-9][a-z0-9-]{0,79}$/.test(route.path)
        ||typeof route.page!=='string'||!/^[a-z][a-z_]{1,31}$/.test(route.page)
        ||!Array.isArray(route.roles)||route.roles.length>12
        ||route.roles.some(role=>typeof role!=='string'||!/^[a-z][a-z0-9_]{1,63}$/.test(role)))
        throw Error('Invalid installed route fixture');
}

const profile=mkdtempSync(join(tmpdir(),'ac-theme-section-art-'));
const browser=spawn(process.env.CHROMIUM_BIN||'google-chrome',[
    '--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--no-first-run',
    '--no-default-browser-check','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'
],{stdio:['ignore','ignore','pipe'],detached:true});
let startupError='',launchError=null,ws,sequence=0,checks=0;
browser.stderr.on('data',chunk=>{startupError=(startupError+chunk.toString()).slice(-4096);});
browser.on('error',error=>{launchError=error;});
const pending=new Map();
function check(value,label){if(!value)throw Error(label);checks++;}
async function until(fn,label,attempts=120){
    for(let i=0;i<attempts;i++){const result=await fn();if(result)return result;await delay(100);}
    throw Error(label);
}

try{
    const port=await until(()=>{
        if(launchError||browser.exitCode!==null||browser.signalCode!==null)
            throw Error('Browser exited: '+(launchError?.message||browser.exitCode||browser.signalCode)+' '+startupError);
        try{return Number(readFileSync(join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]);}catch{return 0;}
    },'Browser did not start',300);
    const endpoint='http://127.0.0.1:'+port;
    const target=await until(async()=>{
        try{return (await (await fetch(endpoint+'/json/list')).json()).find(item=>item.type==='page');}
        catch{return null;}
    },'Browser target unavailable');
    if(!target.webSocketDebuggerUrl.startsWith('ws://127.0.0.1:'+port+'/'))
        throw Error('Unexpected browser endpoint');
    ws=new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve,reject)=>{ws.addEventListener('open',resolve,{once:true});ws.addEventListener('error',reject,{once:true});});
    ws.addEventListener('message',event=>{
        const response=JSON.parse(event.data),entry=pending.get(response.id);
        if(entry){pending.delete(response.id);response.error?entry.reject(Error('Browser command refused')):entry.resolve(response.result);}
    });
    async function send(method,params={}){
        const id=++sequence;
        return await new Promise((resolve,reject)=>{pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));});
    }
    async function evaluate(expression,context='page inspection'){
        const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
        if(result.exceptionDetails){
            const detail=result.exceptionDetails;
            const description=detail.exception?.description||detail.exception?.value||detail.text||'unknown exception';
            throw Error(context+' failed: '+description+' @ '+(detail.lineNumber??'?')+':'+(detail.columnNumber??'?'));
        }
        return result.result.value;
    }
    async function visit(path){
        const expected=new URL(path,input.origin).href;
        const response=await send('Page.navigate',{url:expected});
        if(response.errorText)throw Error('Navigation failed');
        await until(async()=>{try{return await evaluate('location.href==='+JSON.stringify(expected)+'&&document.readyState==="complete"');}catch{return false;}},'Unexpected route '+path);
    }
    await send('Page.enable');
    for(const width of [1440,820,390]){
        const label=width===1440?'desktop':(width===820?'tablet':'mobile');
        await send('Emulation.setDeviceMetricsOverride',{width,height:width===390?844:(width===820?1180:1100),deviceScaleFactor:1,mobile:false});
        for(const route of input.routes){
            await visit(route.path);
            await until(async()=>await evaluate('[...document.querySelectorAll(".theme-public-layer")].every(image=>image.complete&&image.naturalWidth>0)'),
                label+' '+route.path+' artwork did not decode');
            const facts=await evaluate(`(() => ({
                status:document.body.classList.contains('professional-theme'),
                schema:document.querySelector('.theme-composition')?.dataset.themeSchema,
                page:document.body.classList.contains(${JSON.stringify('theme-page-')}+${JSON.stringify(route.page)}),
                coreCss:[...document.styleSheets].some(sheet=>new URL(sheet.href).pathname==='/assets/theme-public-components.css'),
                roles:[...document.querySelectorAll('[data-theme-section-art] [data-theme-role]')].map(node=>node.dataset.themeRole),
                demo:[...document.images].some(image=>/demo-|demo-creator/.test(image.getAttribute('src')||'')),
                remote:[...document.querySelectorAll('[src]')].some(node=>/^https?:/.test(node.getAttribute('src')||'')),
                privateMedia:[...document.querySelectorAll('[src],[href]')].some(node=>{
                    const value=node.getAttribute('src')||node.getAttribute('href')||'';
                    return value.includes('/private-media/')||value.includes('/members/library/');
                }),
                prices:document.body.innerText.includes('$9.99')
                    ||document.body.innerText.includes('/ month')||document.body.innerText.includes('/month'),
                overflow:document.documentElement.scrollWidth>innerWidth+1
            }))()`,label+' '+route.path+' facts');
            check(facts.status&&facts.schema==='v2'&&facts.page&&facts.coreCss,label+' '+route.path+' signed core composition');
            check(route.roles.every(role=>facts.roles.includes(role)),label+' '+route.path+' exact signed section art');
            check(!facts.demo&&!facts.remote&&!facts.privateMedia&&!facts.prices,label+' '+route.path+' safe public boundary');
            check(!facts.overflow,label+' '+route.path+' no horizontal document overflow');
            if(process.env.AC_BROWSER_ARTIFACT_DIR&&['/p/galleries','/p/membership','/p/privacy'].includes(route.path)){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-section-art-'+route.page+'-'+label+'.png'),Buffer.from(screenshot.data,'base64'));
            }
        }
    }
    console.log('Installed v2 section-art Chromium: '+checks+' checks.');
}finally{
    if(ws)ws.close();
    const kill=signal=>{if(browser.pid){try{process.kill(-browser.pid,signal);}catch(error){if(error.code!=='ESRCH')throw error;}}};
    kill('SIGTERM');
    for(let i=0;i<30&&browser.exitCode===null&&browser.signalCode===null;i++)await delay(100);
    kill('SIGKILL');
    if(browser.pid&&browser.exitCode===null&&browser.signalCode===null)await new Promise(resolve=>browser.once('exit',resolve));
    for(let i=0;i<5;i++){try{rmSync(profile,{recursive:true,force:true});break;}catch(error){if(i===4)throw error;await delay(200);}}
}
