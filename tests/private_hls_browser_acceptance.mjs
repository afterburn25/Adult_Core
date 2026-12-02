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
const delay=milliseconds=>new Promise(resolve=>setTimeout(resolve,milliseconds));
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
    const bootstrap=readFileSync(join(root,'public/assets/private-hls-member.js'));
    const css=readFileSync(join(root,'public/assets/style.css'));
    const render=spawnSync('php',[join(root,'tests/rendered_hls_gallery.php')],{encoding:'utf8'});
    assert.equal(render.status,0,render.stderr);
    const html=render.stdout.replace('</body>','<output id="result">PENDING</output><script defer src="/fixture.js"></script></body>');
    let prepared=false;
    let finish;
    const result=new Promise(resolve=>{finish=resolve;});
    server=createServer((req,res)=>{
        const send=(code,type,body)=>{res.writeHead(code,{'Content-Type':type,'Cache-Control':'private, no-store','Content-Length':Buffer.byteLength(body)});res.end(body);};
        const path=req.url;
        if(path==='/'||path==='/?mode=revoke'){
            res.setHeader('Set-Cookie',token+'; HttpOnly; SameSite=Strict; Path=/');
            res.setHeader('Content-Security-Policy',"default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; media-src 'self' blob:; base-uri 'none'; frame-ancestors 'none'");
            return send(200,'text/html',html);
        }
        if(path==='/members/hls-runtime.js'&&req.headers.cookie===token)return send(200,'text/javascript',hls);
        if(path==='/assets/private-hls-loader.js')return send(200,'text/javascript',loader);
        if(path==='/assets/private-hls-player.js')return send(200,'text/javascript',player);
        if(path==='/assets/private-hls-member.js')return send(200,'text/javascript',bootstrap);
        if(path==='/assets/style.css')return send(200,'text/css',css);
        if(path==='/theme.css')return send(200,'text/css','');
        if(path==='/prepare'&&req.method==='POST'&&req.headers.cookie===token){
            if(requests.length!==0){finish('FAIL video requested before preparation');return send(409,'text/plain','');}
            prepared=true;return send(200,'text/plain','ok');
        }
        if(path==='/fixture.js')return send(200,'text/javascript',fixture);
        if(path==='/result'&&req.method==='POST'){
            let body='';req.on('data',c=>{body+=c;if(body.length>500)req.destroy();});
            req.on('end',()=>{send(200,'text/plain','ok');finish(body);});return;
        }
        if(path==='/favicon.ico')return send(404,'text/plain','');
        requests.push({path,method:req.method,cookie:req.headers.cookie,range:req.headers.range});
        if(!prepared){finish('FAIL media requested before explicit preparation');return send(404,'text/plain','');}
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
    const args=firefox?['--headless','--no-remote','--width','390','--height','844','--profile',profile,address]
        :['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--window-size=390,844','--autoplay-policy=no-user-gesture-required','--user-data-dir='+profile,address];
    browser=spawn(firefox?(process.env.FIREFOX_BIN||'firefox'):(process.env.CHROMIUM_BIN||'chromium'),args,{stdio:'ignore',detached:true});
    browser.on('error',()=>finish('FAIL browser launch'));
    const timeout=setTimeout(()=>finish('FAIL browser deadline'),45000);
    const outcome=await result;clearTimeout(timeout);
    console.log('Synthetic request paths:',requests.map(x=>x.path).join(', '));
    assert.equal(outcome,revoke?'PASS revoked playback stopped':'PASS decoded synthetic HLS');
    if(revoke)assert.ok(segmentCount>1);
    assert.ok(prepared);
    assert.ok(requests.some(x=>x.path.endsWith('/master.m3u8')));
    assert.ok(requests.some(x=>x.path.endsWith('/index.m3u8')));
    assert.ok(requests.some(x=>x.path.endsWith('.ts')));
    assert.ok(requests.every(x=>x.cookie===token&&x.method==='GET'&&!x.range&&x.path.startsWith('/video/42/')));
    console.log(outcome+'; authenticated same-origin playlist and segment requests verified.');
}finally{
    if(browser&&browser.pid){
        // Terminate only this fixture's dedicated process group, including children.
        const exited=browser.exitCode!==null||browser.signalCode!==null
            ?Promise.resolve(true)
            :new Promise(resolve=>browser.once('exit',()=>resolve(true)));
        try{process.kill(-browser.pid,'SIGTERM');}catch(error){if(error.code!=='ESRCH')throw error;}
        await delay(500);
        try{process.kill(-browser.pid,'SIGKILL');}catch(error){if(error.code!=='ESRCH')throw error;}
        const observed=await Promise.race([exited,delay(5000).then(()=>false)]);
        if(!observed){
            // A browser wrapper must not hold the finite acceptance job open
            // after its entire isolated process group received SIGKILL.
            browser.unref();
            console.error('Browser cleanup exit was not observed within 5 seconds.');
        }
    }
    if(server){
        const closed=new Promise(resolve=>server.close(()=>resolve(true)));
        server.closeAllConnections();
        const observed=await Promise.race([closed,delay(5000).then(()=>false)]);
        if(!observed){
            server.unref();
            console.error('Fixture HTTP server cleanup was not observed within 5 seconds.');
        }
    }
    rmSync(dir,{recursive:true,force:true,maxRetries:10,retryDelay:200});
}
