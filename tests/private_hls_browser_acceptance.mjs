import {mkdtempSync,readFileSync,rmSync,mkdirSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawn,spawnSync} from 'node:child_process';
import {createServer} from 'node:http';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';

const root=fileURLToPath(new URL('../',import.meta.url));
const dir=mkdtempSync(join(tmpdir(),'ac-hls-browser-'));
let server,browser;
const requests=[];
const revoke=process.env.AC_HLS_REVOKE==='1';
const firefox=process.env.AC_HLS_BROWSER==='firefox';
let segmentCount=0;
const token='ac_synthetic_session=fixture';
try {
    mkdirSync(join(dir,'low'));
    const ff=spawnSync('/usr/bin/ffmpeg',['-hide_banner','-loglevel','error','-f','lavfi',
        '-i','testsrc2=size=320x180:rate=30','-t','8','-c:v','libx264','-pix_fmt','yuv420p',
        '-g','60','-keyint_min','60','-sc_threshold','0','-threads','1','-an',
        '-f','hls','-hls_time','2','-hls_playlist_type','vod','-hls_flags','independent_segments',
        '-hls_segment_filename',join(dir,'low','seg-%05d.ts'),join(dir,'low','index.m3u8')],{encoding:'utf8',timeout:30000});
    assert.equal(ff.status,0,ff.stderr);
    const hls=readFileSync(process.env.AC_HLS_JS);
    const loader=readFileSync(join(root,'public/assets/private-hls-loader.js'));
    const fixture=readFileSync(join(root,'tests/private_hls_fixture.js'));
    const player=readFileSync(join(root,'public/assets/private-hls-player.js'));
    const html='<!doctype html><html><head><meta charset="utf-8"></head><body><video id="video" muted playsinline controls></video><output id="result">PENDING</output><script src="/hls.js"></script><script src="/loader.js"></script><script src="/player.js"></script><script src="/fixture.js"></script></body></html>';
    let finish;
    const result=new Promise(resolve=>{finish=resolve;});
    server=createServer((req,res)=>{
        const send=(code,type,body)=>{res.writeHead(code,{'Content-Type':type,'Cache-Control':'private, no-store','Content-Length':Buffer.byteLength(body)});res.end(body);};
        const path=req.url;
        if(path==='/'||path==='/?mode=revoke'){
            res.setHeader('Set-Cookie',token+'; HttpOnly; SameSite=Strict; Path=/');
            res.setHeader('Content-Security-Policy',"default-src 'none'; script-src 'self'; connect-src 'self'; media-src 'self' blob:; base-uri 'none'; frame-ancestors 'none'");
            return send(200,'text/html',html);
        }
        if(path==='/hls.js')return send(200,'text/javascript',hls);
        if(path==='/loader.js')return send(200,'text/javascript',loader);
        if(path==='/player.js')return send(200,'text/javascript',player);
        if(path==='/fixture.js')return send(200,'text/javascript',fixture);
        if(path==='/result'&&req.method==='POST'){
            let body='';req.on('data',c=>{body+=c;if(body.length>500)req.destroy();});
            req.on('end',()=>{send(200,'text/plain','ok');finish(body);});return;
        }
        if(path==='/favicon.ico')return send(404,'text/plain','');
        requests.push({path,method:req.method,cookie:req.headers.cookie,range:req.headers.range});
        if(req.method!=='GET'||req.headers.cookie!==token||req.headers.range)return send(404,'text/plain','');
        if(path==='/video/42/master.m3u8')return send(200,'application/vnd.apple.mpegurl','#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-STREAM-INF:BANDWIDTH=500000,RESOLUTION=320x180\nlow/index.m3u8\n');
        const match=/^\/video\/42\/low\/(index\.m3u8|seg-0000[0-3]\.ts)$/.exec(path);
        if(!match)return send(404,'text/plain','');
        if(revoke&&match[1].endsWith('.ts')&&++segmentCount>1)return send(404,'text/plain','');
        return send(200,match[1].endsWith('.ts')?'video/mp2t':'application/vnd.apple.mpegurl',readFileSync(join(dir,'low',match[1])));
    });
    await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
    const address='http://127.0.0.1:'+server.address().port+(revoke?'/?mode=revoke':'/');
    const profile=join(dir,'profile');
    mkdirSync(profile);
    if(firefox){
        writeFileSync(join(profile,'user.js'),'user_pref("media.autoplay.default", 0);\nuser_pref("browser.shell.checkDefaultBrowser", false);\nuser_pref("browser.startup.page", 0);\nuser_pref("datareporting.healthreport.uploadEnabled", false);\n');
    }
    const args=firefox?['--headless','--no-remote','--profile',profile,address]
        :['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--autoplay-policy=no-user-gesture-required','--user-data-dir='+profile,address];
    browser=spawn(firefox?(process.env.FIREFOX_BIN||'firefox'):(process.env.CHROMIUM_BIN||'chromium'),args,{stdio:'ignore',detached:true});
    browser.on('error',()=>finish('FAIL browser launch'));
    const timeout=setTimeout(()=>finish('FAIL browser deadline'),45000);
    const outcome=await result;clearTimeout(timeout);
    console.log('Synthetic request paths:',requests.map(x=>x.path).join(', '));
    assert.equal(outcome,revoke?'PASS revoked playback stopped':'PASS decoded synthetic HLS');
    if(revoke)assert.ok(segmentCount>1);
    assert.ok(requests.some(x=>x.path.endsWith('/master.m3u8')));
    assert.ok(requests.some(x=>x.path.endsWith('/index.m3u8')));
    assert.ok(requests.some(x=>x.path.endsWith('.ts')));
    assert.ok(requests.every(x=>x.cookie===token&&x.method==='GET'&&!x.range&&x.path.startsWith('/video/42/')));
    console.log(outcome+'; authenticated same-origin playlist and segment requests verified.');
}finally{
    if(browser&&browser.pid){
        // Terminate only this fixture's dedicated process group, including children.
        try{process.kill(-browser.pid,'SIGTERM');}catch(error){if(error.code!=='ESRCH')throw error;}
        await new Promise(resolve=>setTimeout(resolve,500));
        try{process.kill(-browser.pid,'SIGKILL');}catch(error){if(error.code!=='ESRCH')throw error;}
        await new Promise(resolve=>{if(browser.exitCode!==null||browser.signalCode!==null)resolve();else browser.once('exit',resolve);});
    }
    if(server){server.closeAllConnections();await new Promise(resolve=>server.close(resolve));}
    rmSync(dir,{recursive:true,force:true,maxRetries:10,retryDelay:200});
}
