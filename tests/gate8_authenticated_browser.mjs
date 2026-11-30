// Chromium real HTTP acceptance, invoked only inside the disposable SQL fixture.
import {spawn} from 'node:child_process';
import {mkdtempSync,readFileSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

const input=JSON.parse(readFileSync(0,'utf8'));
if(process.env.AC_TEST_DB_CONFIRM!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'
    ||!/^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/.test(input.origin)
    ||!Array.isArray(input.cookies)||input.cookies.length>20)
    throw Error('Disposable loopback fixture only');
const profile=mkdtempSync(join(tmpdir(),'ac-gate8-chrome-'));
const browser=spawn(process.env.CHROMIUM_BIN||'google-chrome',[
    '--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu',
    '--no-first-run','--no-default-browser-check','--remote-debugging-port=0',
    '--user-data-dir='+profile,'about:blank'
],{stdio:'ignore'});
let ws,sequence=0,checks=0;
const pending=new Map();
function check(value,label){if(!value)throw Error(label);checks++;}
async function until(fn,label){
    for(let i=0;i<100;i++){
        const result=await fn();
        if(result)return result;
        await delay(100);
    }
    throw Error(label);
}
try {
    const port=await until(()=>{
        try{return Number(readFileSync(join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]);}
        catch{return 0;}
    },'Browser did not start');
    const endpoint='http://127.0.0.1:'+port;
    const target=await until(async()=>{
        try{return (await (await fetch(endpoint+'/json/list')).json()).find(t=>t.type==='page');}
        catch{return null;}
    },'Browser target unavailable');
    if(!target.webSocketDebuggerUrl.startsWith('ws://127.0.0.1:'+port+'/'))
        throw Error('Unexpected browser debugging endpoint');
    ws=new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve,reject)=>{
        ws.addEventListener('open',resolve,{once:true});
        ws.addEventListener('error',reject,{once:true});
    });
    ws.addEventListener('message',event=>{
        const response=JSON.parse(event.data);
        const entry=pending.get(response.id);
        if(entry){pending.delete(response.id);response.error?entry.reject(Error('Browser command refused')):entry.resolve(response.result);}
    });
    async function send(method,params={}){
        const id=++sequence;
        return await new Promise((resolve,reject)=>{
            pending.set(id,{resolve,reject});
            ws.send(JSON.stringify({id,method,params}));
        });
    }
    async function evaluate(expression){
        const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
        if(result.exceptionDetails)throw Error('Page inspection failed');
        return result.result.value;
    }
    async function visit(path,expectedPath=path){
        const expected=new URL(expectedPath,input.origin).href;
        const response=await send('Page.navigate',{url:new URL(path,input.origin).href});
        if(response.errorText)throw Error('Page navigation failed');
        await until(async()=>{
            try{return await evaluate('location.href==='+JSON.stringify(expected)+' && document.readyState==="complete"');}
            catch{return false;}
        }, 'Unexpected route '+expectedPath);
    }
    await send('Page.enable');
    await send('Network.enable');
    await visit('/members/creator','/members/login');
    check(await evaluate('!document.querySelector("[name=summary]")'),'Anonymous creator workspace refused');
    for(const cookie of input.cookies){
        if(!/^[A-Za-z0-9_-]+$/.test(cookie.name)||typeof cookie.value!=='string'||typeof cookie.path!=='string')
            throw Error('Malformed fixture cookie');
        const result=await send('Network.setCookie',{name:cookie.name,value:cookie.value,url:input.origin,
            path:cookie.path,httpOnly:true,secure:false});
        check(result.success,'Fixture session cookie accepted');
    }
    if(input.mode==='editor'){
        await send('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
        await visit('/admin/design?frontend=1');
        await until(async()=>await evaluate('!!document.querySelector("[data-add-columns]") && !!document.querySelector("[data-layout-json]")'),'Editor unavailable');
        const marker='Gate8 browser private draft';
        const before=await evaluate(`(()=>{
            const form=document.querySelector('[data-visual-layout-editor] form');
            return {revision:Number(form.querySelector('[name=layout_revision]').value),
                rows:JSON.parse(form.querySelector('[data-layout-json]').value).rows.length};
        })()`);
        check(Number.isInteger(before.revision)&&before.revision>0,'Valid saved editor revision');
        check(await evaluate(`(()=>{
            document.querySelector('[data-add-columns="2"]').click();
            const row=[...document.querySelectorAll('.visual-row')].at(-1);
            const column=row.querySelector('.visual-column');
            const add=[...column.querySelectorAll('button')].find(b=>b.textContent==='+ Text');
            if(!add)return false;
            add.click();
            const text=[...document.querySelectorAll('.visual-row')].at(-1).querySelector('.visual-text');
            text.focus();text.textContent=${JSON.stringify(marker)};
            text.dispatchEvent(new Event('input',{bubbles:true}));
            const model=JSON.parse(document.querySelector('[data-layout-json]').value);
            return model.rows.length===${before.rows+1}&&model.rows.at(-1).columns.length===2
                &&model.rows.at(-1).columns[0].elements[0].text===${JSON.stringify(marker)};
        })()`),'Add row, columns and inline text through actual editor controls');
        check(await evaluate('!document.querySelector("[data-layout-save]").disabled'),'Save is enabled for changed draft');
        // Dispatch the real submit button; PHP must persist and redirect.
        await evaluate('document.querySelector("[data-layout-save]").click()');
        await until(async()=>{
            try{return await evaluate('new URL(location.href).searchParams.get("result")==="layout-saved" && document.readyState==="complete"');}
            catch{return false;}
        },'Private draft did not save through HTTP');
        await visit('/admin/design?frontend=1');
        check(await evaluate(`(()=>{
            const form=document.querySelector('[data-visual-layout-editor] form');
            const model=JSON.parse(form.querySelector('[data-layout-json]').value);
            return Number(form.querySelector('[name=layout_revision]').value)===${before.revision+1}
                &&model.rows.length===${before.rows+1}
                &&model.rows.at(-1).columns[0].elements[0].text===${JSON.stringify(marker)};
        })()`),'Reload recovers browser-edited text and incremented SQL revision');
        await visit('/');
        check(await evaluate('!document.body.innerText.includes('+JSON.stringify(marker)+') && !document.querySelector("[data-visual-layout-editor]")'),'Private draft absent from public rendering');
        console.log('Gate 8 disposable browser editor persistence: '+checks+' checks.');
    }else{
    for(const width of [320,390,768,1280]){
        await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
        for(const [path,heading,member] of [
            ['/members','Member account',true],
            ['/members/creator?state=private',null,true],
            ['/admin/tiers','Membership tiers',false],
        ]){
            await visit(path);
            const label=width+'px '+path;
            const facts=await evaluate(`(()=>{
                const main=document.querySelector('main#main-content'),skip=document.querySelector('.skip-link');
                const rect=main?.getBoundingClientRect();
                const fields=[...main?.querySelectorAll('input:not([type=hidden]),textarea,select')||[]];
                return {heading:main?.querySelector('h1')?.textContent,landmark:document.querySelectorAll('main#main-content').length,
                    skip:skip?.getAttribute('href'),width:innerWidth,mainFits:!!rect&&rect.left>=-1&&rect.right<=innerWidth+1,
                    noOverflow:document.documentElement.scrollWidth<=innerWidth+1,
                    fieldsLabelled:fields.every(field=>field.labels?.length||field.getAttribute('aria-label')||field.getAttribute('aria-labelledby')),
                    text:main?.innerText||'',current:main?.querySelector('nav[aria-label="Filter private plans"] [aria-current="page"]')?.getAttribute('href'),
                    noUpload:!main?.querySelector('input[type=file]')};
            })()`);
            check(facts.width===width&&facts.landmark===1&&facts.skip==='#main-content',label+' responsive landmark');
            check(facts.mainFits,label+' main fits viewport');
            if(member)check(facts.noOverflow,label+' no horizontal document overflow');
            if(heading)check(facts.heading===heading,label+' expected heading');
            check(facts.fieldsLabelled,label+' labelled form controls');
            if(path==='/members')check(facts.text.includes('member@test.example')&&facts.text.includes('confirmed'),label+' signed-in account');
            if(path.startsWith('/members/creator'))check(facts.text.includes('Workspace overview')
                &&facts.text.includes('Private <b>clip</b>')&&facts.current==='/members/creator?state=private'&&facts.noUpload,label+' own filtered private drafts');
            if(path==='/admin/tiers')check(facts.text.includes('Create tier label'),label+' owner tier controls');
            await evaluate('document.querySelector(".skip-link").focus()');
            check(await evaluate('document.activeElement===document.querySelector(".skip-link")'),label+' skip link focus');
            await send('Input.dispatchKeyEvent',{type:'keyDown',key:'Enter',code:'Enter',windowsVirtualKeyCode:13,nativeVirtualKeyCode:13});
            await send('Input.dispatchKeyEvent',{type:'keyUp',key:'Enter',code:'Enter',windowsVirtualKeyCode:13,nativeVirtualKeyCode:13});
            await until(async()=>await evaluate('document.activeElement?.id==="main-content"'),label+' keyboard skip target focus');
            checks++;
        }
    }
    console.log('Gate 8 disposable authenticated Chromium: '+checks+' checks across 12 route/viewport combinations.');
    }
}finally{
    if(ws)ws.close();
    browser.kill('SIGTERM');
    for(let i=0;i<30&&browser.exitCode===null&&browser.signalCode===null;i++)await delay(100);
    if(browser.exitCode===null&&browser.signalCode===null)browser.kill('SIGKILL');
    for(let i=0;i<5;i++){
        try{rmSync(profile,{recursive:true,force:true});break;}
        catch(error){if(i===4)throw error;await delay(200);}
    }
}
