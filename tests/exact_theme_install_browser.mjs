// Hosted Chromium proof for exact-source, ephemeral-signed installed themes.
import {createHash} from 'node:crypto';
import {spawn} from 'node:child_process';
import {mkdirSync,mkdtempSync,readFileSync,rmSync,statSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

const input=JSON.parse(readFileSync(0,'utf8'));
const id=/^[a-z][a-z0-9-]{1,63}$/;
const hex=/^[a-f0-9]{64}$/;
if(process.env.AC_TEST_DB_CONFIRM!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'
    ||!/^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/.test(input.origin)
    ||!id.test(input.theme)||input.version!=='1.7.0'||!hex.test(input.generationId)
    ||typeof input.artifactDir!=='string'||!Array.isArray(input.routes)
    ||!Array.isArray(input.viewports)||!Array.isArray(input.cookies)
    ||!['baseline','creator-lifecycle'].includes(input.mode))
    throw Error('Exact theme browser fixture input refused');
const allowedPages=new Set(['home','galleries','videos','about','updates','membership','contact','legal_safety','signin']);
const routeContract=new Map([['home','/'],['galleries','/p/galleries'],['videos','/p/videos'],
    ['about','/p/about'],['updates','/p/updates'],['membership','/p/membership'],
    ['contact','/p/contact'],['legal_safety','/p/privacy'],['signin','/members/login']]);
const expectedHomeComponents=new Map([
    ['midnight-luxury',['hero','gallery-collections','membership-comparison','biography','update-journal']],
    ['red-velvet',['hero','gallery-collections','biography','membership-comparison','video-collections']],
    ['neon-nights',['hero','video-collections','gallery-collections','membership-comparison','biography']],
    ['pink-obsession',['hero','gallery-collections','update-journal','biography','membership-comparison']],
    ['monochrome',['hero','gallery-collections','video-collections','biography','membership-comparison']],
    ['cyber-afterdark',['hero','video-feature','video-collections','biography','membership-comparison']],
]);
if(!expectedHomeComponents.has(input.theme))throw Error('Unknown exact theme source identity');
if(input.mode==='baseline'){
    if(input.routes.length!==9||new Set(input.routes.map(route=>route.page)).size!==9
        ||input.routes.some(route=>!allowedPages.has(route.page)||route.path!==routeContract.get(route.page))
        ||input.viewports.length!==3
        ||input.viewports.some(view=>!['desktop','tablet','mobile'].includes(view.name)
            ||!Number.isInteger(view.width)||!Number.isInteger(view.height))
        ||input.creatorAssetSha256!==null)
        throw Error('Exact theme baseline matrix refused');
}else{
    const assigned=['public-creator-cutout-present','public-creator-cutout-replacement']
        .includes(input.creatorCutoutState);
    const background=input.heroBackground;
    const validBackground=background&&typeof background.package_asset==='string'
        &&background.package_asset.startsWith('assets/')&&background.responsive
        &&background.effects&&['desktop','tablet','mobile'].every(name=>{
            const value=background.responsive[name];
            return value&&['x','y','scale','layer'].every(key=>Number.isInteger(value[key]))
                &&['start','center','end'].includes(value.alignment)&&typeof value.visible==='boolean';
        });
    if(input.routes.length!==1||input.routes[0]?.page!=='home'||input.routes[0]?.path!=='/'
        ||input.viewports.length!==2
        ||input.viewports.some(view=>!['desktop','mobile'].includes(view.name)
            ||!Number.isInteger(view.width)||!Number.isInteger(view.height))
        ||!['public-creator-cutout-present','public-creator-cutout-removed',
            'public-creator-cutout-replacement'].includes(input.creatorCutoutState)
        ||!validBackground
        ||(assigned?(!/^[1-9][0-9]*$/.test(input.creatorAssetId)||!hex.test(input.creatorAssetSha256))
            :(input.creatorAssetId!==null||input.creatorAssetSha256!==null)))
        throw Error('Exact theme creator lifecycle matrix refused');
}

mkdirSync(input.artifactDir,{recursive:true});
const profile=mkdtempSync(join(tmpdir(),'ac-exact-theme-chrome-'));
const browser=spawn(process.env.CHROMIUM_BIN||'google-chrome',[
    '--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu',
    '--no-first-run','--no-default-browser-check','--remote-debugging-port=0',
    '--user-data-dir='+profile,'about:blank'
],{stdio:['ignore','ignore','pipe'],detached:true});
let startupError='',launchError=null,ws,sequence=0,checks=0;
const pending=new Map(),captures=[];
browser.stderr.on('data',chunk=>{startupError=(startupError+chunk.toString()).slice(-4096);});
browser.on('error',error=>{launchError=error;});
function check(value,label){if(!value)throw Error(label);checks++;}
async function until(fn,label,attempts=150){
    for(let attempt=0;attempt<attempts;attempt++){
        const result=await fn();if(result)return result;await delay(100);
    }
    throw Error(label);
}
function fileReceipt(filename,route,page,viewport,state){
    const path=join(input.artifactDir,filename);const bytes=readFileSync(path);
    return {theme_id:input.theme,route,page,viewport:viewport.name,width:viewport.width,
        height:viewport.height,creator_cutout_state:state,screenshot:filename,
        screenshot_sha256:createHash('sha256').update(bytes).digest('hex'),
        screenshot_bytes:statSync(path).size,generation_id:input.generationId,
        creator_asset_sha256:input.creatorAssetSha256};
}
try{
    const port=await until(()=>{
        if(launchError||browser.exitCode!==null||browser.signalCode!==null)
            throw Error('Browser launch exited: '+(launchError?.message||browser.exitCode||browser.signalCode)+' '+startupError);
        try{return Number(readFileSync(join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]);}catch{return 0;}
    },'Exact theme browser did not start',300);
    const endpoint='http://127.0.0.1:'+port;
    const target=await until(async()=>{
        try{return (await (await fetch(endpoint+'/json/list')).json()).find(item=>item.type==='page');}
        catch{return null;}
    },'Exact theme browser target unavailable');
    if(!target.webSocketDebuggerUrl.startsWith('ws://127.0.0.1:'+port+'/'))
        throw Error('Unexpected exact theme browser endpoint');
    ws=new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve,reject)=>{
        ws.addEventListener('open',resolve,{once:true});ws.addEventListener('error',reject,{once:true});
    });
    ws.addEventListener('message',event=>{
        const response=JSON.parse(event.data),entry=pending.get(response.id);
        if(entry){pending.delete(response.id);response.error?entry.reject(Error('Browser command refused')):entry.resolve(response.result);}
    });
    async function send(method,params={}){
        const id=++sequence;
        return await new Promise((resolve,reject)=>{pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));});
    }
    async function evaluate(expression){
        const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
        if(result.exceptionDetails)throw Error('Exact theme page inspection failed');
        return result.result.value;
    }
    async function visit(path){
        const expected=new URL(path,input.origin).href;
        const response=await send('Page.navigate',{url:expected});
        if(response.errorText)throw Error('Exact theme navigation failed');
        await until(async()=>{try{return await evaluate('location.href==='+JSON.stringify(expected)+'&&document.readyState==="complete"');}catch{return false;}},
            'Exact theme route did not load: '+path);
    }
    async function capture(filename,route,page,viewport,state){
        const image=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
        writeFileSync(join(input.artifactDir,filename),Buffer.from(image.data,'base64'));
        captures.push(fileReceipt(filename,route,page,viewport,state));
    }
    await send('Page.enable');await send('Network.enable');
    if(input.mode==='baseline'){
    for(const viewport of input.viewports){
        await send('Emulation.setDeviceMetricsOverride',{width:viewport.width,height:viewport.height,
            deviceScaleFactor:1,mobile:false});
        for(const route of input.routes){
            await visit(route.path);
            if(route.page==='signin'){
                const facts=await evaluate(`(()=>( {
                    member:document.body.classList.contains('member-theme'),
                    package:document.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)}),
                    protected:document.querySelector('.member-theme-mark')?.textContent.trim()
                        .endsWith('· Protected core access')===true,
                    protectedMark:document.querySelector('.member-theme-mark')?.textContent.trim()||null,
                    password:!!document.querySelector('input[type=password]'),
                    packageCss:[...document.styleSheets].some(sheet=>sheet.href&&['/theme.css','/theme-public.css'].includes(new URL(sheet.href).pathname)),
                    art:!!document.querySelector('.theme-public-scene,.theme-public-layer'),
                    noOverflow:document.documentElement.scrollWidth<=innerWidth+1
                }))()`);
                check(facts.member&&facts.package&&facts.protected&&facts.password&&!facts.packageCss&&!facts.art&&facts.noOverflow,
                    input.theme+' '+viewport.name+' protected sign-in boundary '+JSON.stringify(facts));
                await capture(`adult-core-exact-${input.theme}-signin-${viewport.name}-core-protected.png`,
                    route.path,route.page,viewport,'core-protected-no-theme-art');
                continue;
            }
            await until(async()=>await evaluate('[...document.querySelectorAll(".theme-public-layer")].every(image=>image.complete&&image.naturalWidth>0)'),
                input.theme+' '+route.page+' exact package art did not decode');
            const facts=await evaluate(`(()=>( {
                professional:document.body.classList.contains('professional-theme'),
                package:document.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)}),
                page:document.body.classList.contains(${JSON.stringify('theme-page-'+route.page)}),
                schema:document.querySelector('.theme-composition')?.dataset.themeSchema,
                blueprint:document.querySelector('.theme-composition')?.dataset.themeBlueprint,
                layers:document.querySelectorAll('.theme-public-layer').length,
                cutouts:document.querySelectorAll('.theme-public-creator_cutout').length,
                components:[...document.querySelectorAll('[data-theme-component]')]
                    .map(section=>section.dataset.themeComponent),
                demos:[...document.images].some(image=>/demo-|demo-creator/.test(image.getAttribute('src')||'')),
                privateMedia:[...document.querySelectorAll('[src],[href]')].some(node=>{
                    const value=node.getAttribute('src')||node.getAttribute('href')||'';
                    return value.includes('/private-media/')||value.includes('/members/library/');
                }),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1
            }))()`);
            const expectedComponents=expectedHomeComponents.get(input.theme);
            const homeStructure=route.page!=='home'
                ||JSON.stringify(facts.components)===JSON.stringify(expectedComponents);
            check(facts.professional&&facts.package&&facts.page&&facts.schema==='v2'
                &&facts.blueprint===input.theme+'-'+route.page+'-v2'&&facts.layers>0
                &&facts.cutouts===0&&homeStructure&&!facts.demos&&!facts.privateMedia&&facts.noOverflow,
                input.theme+' '+viewport.name+' '+route.page+' exact installed public composition '+JSON.stringify(facts));
            await capture(`adult-core-exact-${input.theme}-${route.page}-${viewport.name}-backgrounds-only.png`,
                route.path,route.page,viewport,'public-backgrounds-without-creator-cutout');
        }
    }
    for(const cookie of input.cookies){
        if(!/^[A-Za-z0-9_-]+$/.test(cookie.name)||typeof cookie.value!=='string'||typeof cookie.path!=='string')
            throw Error('Malformed exact-theme fixture cookie');
        const result=await send('Network.setCookie',{name:cookie.name,value:cookie.value,url:input.origin,
            path:cookie.path,httpOnly:true,secure:false});
        check(result.success,'Exact-theme administrator cookie accepted');
    }
    for(const viewport of input.viewports.filter(view=>view.name!=='tablet')){
        await send('Emulation.setDeviceMetricsOverride',{width:viewport.width,height:viewport.height,
            deviceScaleFactor:1,mobile:false});
        await visit('/?edit=1');
        await until(async()=>await evaluate(`!!document.querySelector('[data-live-theme-layer-tree] button')
            &&!!document.querySelector('[data-live-theme-customization]')`),
            input.theme+' '+viewport.name+' exact live theme editor did not become ready');
        const editorFacts=await evaluate(`(()=>{
            const background=document.querySelector('[data-theme-role="hero_background"][data-canvas-slot-index]');
            const cutout=document.querySelector('[data-theme-role^="hero_cutout_"][data-canvas-slot-index]');
            document.querySelector('[data-live-workspace-tab="themes"]')?.click();cutout?.click();
            const demoNotice=document.querySelector('[data-live-theme-inspector]')?.textContent.includes('Preview-only demo')===true;
            document.querySelector('[data-live-theme-cutouts]')?.click();const hidden=!!cutout&&cutout.hidden&&!background?.hidden;
            document.querySelector('[data-live-theme-cutouts]')?.click();background?.click();
            return {professional:document.body.classList.contains('professional-theme'),
                package:document.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)}),
                form:!!document.querySelector('[data-live-theme-customization]'),
                layers:document.querySelectorAll('[data-live-theme-layer-tree] button').length,
                background:!!background,cutout:!!cutout,demoNotice,hidden,cutoutRestored:!!cutout&&!cutout.hidden,
                inspector:document.querySelector('[data-live-theme-inspector]')?.hidden===false,
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1};
        })()`);
        check(editorFacts.professional&&editorFacts.package&&editorFacts.form&&editorFacts.layers>1
            &&editorFacts.background&&editorFacts.cutout&&editorFacts.demoNotice&&editorFacts.hidden
            &&editorFacts.cutoutRestored&&editorFacts.inspector&&editorFacts.noOverflow,
            input.theme+' '+viewport.name+' exact installed live theme editor '+JSON.stringify(editorFacts));
    }
    for(const viewport of input.viewports){
        await send('Emulation.setDeviceMetricsOverride',{width:viewport.width,height:viewport.height,
            deviceScaleFactor:1,mobile:false});
        const route='/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)
            +'&page=home&onboarding=creator-images&preview_cutouts=with';
        await visit(route);
        await until(async()=>await evaluate(`(()=>{const images=[...document.querySelectorAll('[data-demo-preview] img')];return images.length>0&&images.every(image=>image.complete&&image.naturalWidth>0)})()`),
            input.theme+' '+viewport.name+' exact Studio demo art did not decode');
        const facts=await evaluate(`(()=>( {
            workspace:!!document.querySelector('[data-theme-slot-editor][data-initial-cutouts="with"]'),
            theme:document.querySelector('[name="theme_id"]')?.value,
            demos:[...document.querySelectorAll('[data-demo-preview] img')].filter(image=>{
                const url=new URL(image.src);return url.pathname.startsWith('/admin/design/theme-slots/package-asset/demo-')
                    &&url.searchParams.get('theme')===${JSON.stringify(input.theme)};
            }).length,
            notice:document.body.innerText.includes('Preview-only demo; no creator image is assigned'),
            separated:document.querySelector('[data-slot-groups] [data-slot-type="background"] h3')
                ?.textContent.trim()==='Background and environment artwork'
                &&document.querySelector('[data-slot-groups] [data-slot-type="creator_cutout"] h3')
                    ?.textContent.trim()==='Replaceable creator images',
            noOverflow:document.documentElement.scrollWidth<=innerWidth+1
        }))()`);
        check(facts.workspace&&facts.theme===input.theme&&facts.demos>0&&facts.notice&&facts.separated&&facts.noOverflow,
            input.theme+' '+viewport.name+' exact installed authenticated Studio '+JSON.stringify(facts));
        await capture(`adult-core-exact-${input.theme}-design-studio-${viewport.name}-demo-preview.png`,
            route,'design_studio',viewport,'authenticated-preview-only-demo-cutouts');
    }
    }else{
        for(const viewport of input.viewports){
            await send('Emulation.setDeviceMetricsOverride',{width:viewport.width,height:viewport.height,
                deviceScaleFactor:1,mobile:false});
            await visit('/');
            await until(async()=>await evaluate('[...document.querySelectorAll(".theme-public-layer")].every(image=>image.complete&&image.naturalWidth>0)'),
                input.theme+' '+viewport.name+' creator lifecycle art did not decode');
            const facts=await evaluate(`(()=>( {
                professional:document.body.classList.contains('professional-theme'),
                package:document.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)}),
                schema:document.querySelector('.theme-composition')?.dataset.themeSchema,
                blueprint:document.querySelector('.theme-composition')?.dataset.themeBlueprint,
                backgrounds:document.querySelectorAll('.theme-public-background').length,
                background:(()=>{const image=document.querySelector('[data-theme-role="hero_background"]');
                    if(!image)return null;const style=getComputedStyle(image),matrix=new DOMMatrix(style.transform),
                        parent=image.offsetParent,parentWidth=parent?.clientWidth||0,parentHeight=parent?.clientHeight||0,
                        leftPixels=parseFloat(style.left),topPixels=parseFloat(style.top);
                    return {src:image.getAttribute('src'),left:style.left,top:style.top,zIndex:style.zIndex,
                        display:style.display,objectPosition:style.objectPosition,opacity:style.opacity,
                        brightnessContrast:style.filter,scale:matrix.a,parentWidth,parentHeight,
                        xPercent:parentWidth>0?leftPixels/parentWidth*100:null,
                        yPercent:parentHeight>0?topPixels/parentHeight*100:null};})(),
                cutouts:document.querySelectorAll('.theme-public-creator_cutout').length,
                cutout:document.querySelector('[data-theme-role="hero_cutout_primary"]')?.getAttribute('src')||null,
                demos:[...document.images].some(image=>/demo-|demo-creator/.test(image.getAttribute('src')||'')),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1
            }))()`);
            const assigned=input.creatorCutoutState!=='public-creator-cutout-removed';
            const expectedAsset=assigned?'/theme-public-asset/hero_cutout_primary/'+input.creatorAssetId:null;
            const geometry=input.heroBackground.responsive[viewport.name];
            const expectedObject={start:'0% 50%',center:'50% 50%',end:'100% 50%'}[geometry.alignment];
            const effects=input.heroBackground.effects;
            check(facts.professional&&facts.package&&facts.schema==='v2'
                &&facts.blueprint===input.theme+'-home-v2'&&facts.backgrounds>0
                &&facts.background?.src==='/theme-asset/hero_background'
                &&facts.background.parentWidth>0&&facts.background.parentHeight>0
                &&Math.abs(facts.background.xPercent-geometry.x)<0.2
                &&Math.abs(facts.background.yPercent-geometry.y)<0.2
                &&facts.background.zIndex===String(geometry.layer)
                &&facts.background.display===(geometry.visible?'block':'none')
                &&facts.background.objectPosition===expectedObject
                &&Math.abs(facts.background.scale-geometry.scale/100)<0.0001
                &&facts.background.opacity===String(effects.opacity/100)
                &&facts.background.brightnessContrast==='brightness('+(effects.brightness/100)
                    +') contrast('+(effects.contrast/100)+')'
                &&facts.cutouts===(assigned?1:0)&&facts.cutout===expectedAsset&&!facts.demos&&facts.noOverflow,
                input.theme+' '+viewport.name+' '+input.creatorCutoutState+' '+JSON.stringify(facts));
            const shortState=input.creatorCutoutState.replace('public-creator-cutout-','');
            await capture(`adult-core-exact-${input.theme}-home-${viewport.name}-creator-${shortState}.png`,
                '/','home',viewport,input.creatorCutoutState);
        }
    }
    process.stdout.write(JSON.stringify({checks,captures}));
}finally{
    try{ws?.close();}catch{}
    try{process.kill(-browser.pid,'SIGTERM');}catch{try{browser.kill('SIGTERM');}catch{}}
    await delay(100);
    if(browser.exitCode===null)try{process.kill(-browser.pid,'SIGKILL');}catch{try{browser.kill('SIGKILL');}catch{}}
    rmSync(profile,{recursive:true,force:true});
}
