import assert from 'node:assert/strict';
import {mkdtempSync,readFileSync,rmSync,mkdirSync,readdirSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawn,spawnSync} from 'node:child_process';
import {createServer} from 'node:http';
import {createHash} from 'node:crypto';
import {setTimeout as delay} from 'node:timers/promises';

// Synthetic loopback HTTP only: real browser, real controls and exact saved
// bytes, but NOT a production route, payment provider or installed SQL test.
const dir=mkdtempSync(join(tmpdir(),'ac-mp4-browser-'));
const downloads=join(dir,'downloads');mkdirSync(downloads);
const source=Buffer.alloc(4194304+19);
for(let i=0;i<source.length;i++)source[i]=i%251;
const digest=createHash('sha256').update(source).digest('hex');
const token='ac_download_fixture=synthetic';
let mode='normal',requests=[],server,browser,ws;
async function until(fn,label,attempts=200){
    for(let i=0;i<attempts;i++){
        const result=await fn();
        if(result)return result;
        await delay(100);
    }
    throw Error(label);
}
try{
    const render=spawnSync('php',['-r',"require 'src/Support/Autoload.php'; echo \\AdultCore\\Membership\\PurchasedDownloadControls::render(42,true);"],{encoding:'utf8'});
    assert.equal(render.status,0,render.stderr);
    const html='<!doctype html><html lang="en"><meta charset="utf-8"><title>Download fixture</title><body>'
        +render.stdout+'<script defer src="/assembly.js"></script><script defer src="/controls.js"></script></body></html>';
    const scripts={'/assembly.js':readFileSync('public/assets/private-mp4-download.js'),
        '/controls.js':readFileSync('public/assets/private-mp4-controls.js')};
    server=createServer((req,res)=>{
        function send(status,type,body,headers={}){
            res.writeHead(status,{'Content-Type':type,'Content-Length':Buffer.byteLength(body),
                'Cache-Control':'private, no-store',...headers});res.end(body);
        }
        if(req.url==='/'||req.url==='/?revoked=1'){
            return send(200,'text/html',html,{'Set-Cookie':token+'; HttpOnly; SameSite=Strict; Path=/',
                'Content-Security-Policy':"default-src 'none'; script-src 'self'; connect-src 'self'; base-uri 'none'"});
        }
        if(Object.hasOwn(scripts,req.url))return send(200,'text/javascript',scripts[req.url]);
        if(req.url!=='/downloads/42/video.mp4')return send(404,'text/plain','');
        requests.push(req.headers.range);
        const match=/^bytes=(\d+)-(\d+)$/.exec(req.headers.range||'');
        if(req.method!=='GET'||req.headers.cookie!==token||!match)return send(404,'text/plain','');
        const start=Number(match[1]),end=Number(match[2]);
        if(end<start||end>=source.length||end-start>=4194304||mode==='revoked'&&start>0)
            return send(404,'text/plain','');
        const respond=()=>{if(!res.destroyed)send(206,'video/mp4',source.subarray(start,end+1),
            {'Content-Range':'bytes '+start+'-'+end+'/'+source.length,'X-AC-Download-SHA256':digest});};
        if(mode==='slow'&&start>0)setTimeout(respond,1500);else respond();
    });
    await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
    const origin='http://127.0.0.1:'+server.address().port;
    const profile=join(dir,'profile');
    browser=spawn(process.env.CHROMIUM_BIN||'chromium',['--headless','--no-sandbox','--disable-dev-shm-usage',
        '--disable-gpu','--no-first-run','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'],
        {stdio:'ignore',detached:true});
    let launchError;
    browser.on('error',e=>{launchError=e;});
    const port=await until(()=>{
        if(launchError||browser.exitCode!==null)throw Error('Chromium launch failed');
        try{return Number(readFileSync(join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]);}catch{return 0;}
    },'Chromium startup',300);
    const target=await until(async()=>{
        try{return (await (await fetch('http://127.0.0.1:'+port+'/json/list')).json()).find(t=>t.type==='page');}
        catch{return null;}
    },'Missing browser page');
    assert.ok(target.webSocketDebuggerUrl.startsWith('ws://127.0.0.1:'+port+'/'));
    ws=new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve,reject)=>{ws.addEventListener('open',resolve,{once:true});ws.addEventListener('error',reject,{once:true});});
    let seq=0;const pending=new Map();
    ws.addEventListener('message',e=>{
        const message=JSON.parse(e.data),p=pending.get(message.id);
        if(p){pending.delete(message.id);clearTimeout(p.timer);
            message.error?p.reject(Error('CDP command failed')):p.resolve(message.result);}
    });
    function send(method,params={}){
        const id=++seq;
        return new Promise((resolve,reject)=>{
            const timer=setTimeout(()=>{pending.delete(id);reject(Error('CDP deadline'));},15000);
            pending.set(id,{resolve,reject,timer});ws.send(JSON.stringify({id,method,params}));
        });
    }
    async function evaluate(expression){
        const r=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true,userGesture:true});
        if(r.exceptionDetails)throw Error('Browser expression failed');
        return r.result.value;
    }
    await send('Browser.setDownloadBehavior',{behavior:'allow',downloadPath:downloads});
    await send('Page.enable');
    await send('Page.navigate',{url:origin+'/'});
    const prepare='document.querySelector("[data-download-prepare]")';
    const save='document.querySelector("[data-download-save]")';
    const cancel='document.querySelector("[data-download-cancel]")';
    const status='document.querySelector("[role=status]").textContent';
    await until(()=>evaluate('!!'+prepare+'&&!'+prepare+'.disabled'),'Controls did not initialize');
    assert.equal(requests.length,0);
    await evaluate(prepare+'.focus();'+prepare+'.click()');
    await until(()=>evaluate('!'+save+'.disabled'),'Verified file never became ready');
    assert.deepEqual(requests,['bytes=0-0','bytes=1-4194304','bytes=4194305-'+(source.length-1)]);
    assert.deepEqual(readdirSync(downloads),[]);
    await evaluate(save+'.click()');
    const saved=join(downloads,'protected-video.mp4');
    await until(()=>{try{return readFileSync(saved).length===source.length;}catch{return false;}},'Browser did not save completed file');
    assert.deepEqual(readFileSync(saved),source);
    mode='revoked';requests=[];
    await send('Page.navigate',{url:origin+'/?revoked=1'}); // new document, no previous Blob retained
    await until(()=>evaluate('location.search==="?revoked=1"&&!!'+prepare+'&&!'+prepare+'.disabled'),'Revocation fixture unavailable');
    await evaluate(prepare+'.click()');
    await until(()=>evaluate(status+'.includes("No file was saved")'),'Denied range did not stop download');
    assert.equal(requests.length,2);
    assert.equal(await evaluate(save+'.disabled'),true);
    assert.deepEqual(readdirSync(downloads),['protected-video.mp4']);
    mode='slow';requests=[];
    await evaluate(prepare+'.click()');
    await until(()=>requests.length===2,'No in-flight range to cancel');
    await evaluate(cancel+'.click()');
    await delay(1800);
    assert.equal(await evaluate(save+'.disabled'),true);
    assert.ok(await evaluate(status+'.includes("canceled")'));
    assert.deepEqual(readdirSync(downloads),['protected-video.mp4']);
    console.log('PASS Chromium synthetic purchased MP4: exact saved file, explicit save, revocation and cancellation.');
}finally{
    ws?.close();
    if(browser?.pid){
        try{process.kill(-browser.pid,'SIGTERM');}catch(e){if(e.code!=='ESRCH')throw e;}
        await delay(500);
        try{process.kill(-browser.pid,'SIGKILL');}catch(e){if(e.code!=='ESRCH')throw e;}
        if(browser.exitCode===null&&browser.signalCode===null)await new Promise(resolve=>browser.once('exit',resolve));
    }
    if(server){server.closeAllConnections();await new Promise(resolve=>server.close(resolve));}
    rmSync(dir,{recursive:true,force:true,maxRetries:10,retryDelay:200});
}
