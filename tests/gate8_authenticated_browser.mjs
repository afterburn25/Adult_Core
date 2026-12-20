// Chromium real HTTP acceptance, invoked only inside the disposable SQL fixture.
import {spawn,spawnSync} from 'node:child_process';
import {mkdirSync,mkdtempSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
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
],{stdio:['ignore','ignore','pipe'],detached:true});
let startupError='',launchError=null;
browser.stderr.on('data',chunk=>{startupError=(startupError+chunk.toString()).slice(-4096);});
browser.on('error',error=>{launchError=error;});
let ws,sequence=0,checks=0;
const pending=new Map();
function check(value,label){if(!value)throw Error(label);checks++;}
async function until(fn,label,attempts=100){
    for(let i=0;i<attempts;i++){
        const result=await fn();
        if(result)return result;
        await delay(100);
    }
    throw Error(label);
}
try {
    const port=await until(()=>{
        if(launchError||browser.exitCode!==null||browser.signalCode!==null)throw Error('Browser launch exited: '+(launchError?.message||browser.exitCode||browser.signalCode)+' '+startupError);
        try{return Number(readFileSync(join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]);}
        catch{return 0;}
    },'Browser did not start',300);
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
    async function waitForLiveThemeDrawer(panel){
        // Fixed-position drawers align to the layout viewport, which can exclude a vertical scrollbar.
        let geometry;
        const label='Installed theme editor settles the mobile '+panel+' drawer before evidence capture';
        try{
            await until(async()=>{
                geometry=await evaluate(`(()=>{
                    const rect=selector=>{
                        const node=document.querySelector(selector);
                        if(!node)return null;
                        const {left,right,top,bottom,width}=node.getBoundingClientRect();
                        return {left,right,top,bottom,width};
                    };
                    return {viewport:document.documentElement.clientWidth,innerWidth,
                        mobile:matchMedia('(max-width: 760px)').matches,
                        layers:rect('.live-editor-layers'),inspector:rect('.live-editor-inspector'),
                        toolbar:rect('.live-editor-toolbar')};
                })()`);
                const {viewport,mobile,layers,inspector,toolbar}=geometry;
                if(!mobile||!layers||!inspector||!toolbar||layers.width<=200||inspector.width<=200)return false;
                return panel==='layers'
                    ? Math.abs(layers.left)<=1&&layers.right<=viewport+1&&inspector.left>=viewport-1&&layers.top>=toolbar.bottom-1
                    : layers.right<=1&&inspector.left>=-1&&Math.abs(inspector.right-viewport)<=1&&inspector.top>=toolbar.bottom-1;
            },label,50);
        }catch(error){throw Error(label+' '+JSON.stringify(geometry),{cause:error});}
        check(true,label);
    }
    async function waitForThemeArtwork(label,attempts=300){
        const count=await evaluate('document.querySelectorAll(".theme-public-layer").length');
        if(count<1)throw Error(label+': no theme artwork');
        for(let index=0;index<count;index++){
            const src=await evaluate(`document.querySelectorAll(".theme-public-layer")[${index}]
                .getAttribute('src')||''`);
            await evaluate(`document.querySelectorAll(".theme-public-layer")[${index}]
                .scrollIntoView({block:'center'})`);
            await until(async()=>await evaluate(`(()=>{const image=document.querySelectorAll(".theme-public-layer")[${index}];
                return image.complete&&image.naturalWidth>0})()`),label+' layer '+index+' '+src,attempts);
        }
        await evaluate('scrollTo(0,0)');
    }
    async function visit(path,expectedPath=path){
        const expected=new URL(expectedPath,input.origin).href;
        const response=await send('Page.navigate',{url:new URL(path,input.origin).href});
        if(response.errorText)throw Error('Page navigation failed');
        try{
            await until(async()=>{
                try{return await evaluate('location.href==='+JSON.stringify(expected)+' && document.readyState==="complete"');}
                catch{return false;}
            },'Unexpected route '+expectedPath,300);
        }catch(error){
            let state={href:'unavailable',readyState:'unavailable'};
            try{state=await evaluate('({href:location.href,readyState:document.readyState})');}catch{}
            throw Error('Unexpected route '+expectedPath+' (actual '+state.href+'; readyState '+state.readyState+')',{cause:error});
        }
    }
    await send('Page.enable');
    await send('Network.enable');
    if(input.mode==='theme-public-shell'){
        if(!/^[1-9][0-9]{0,18}$/.test(input.assetId))throw Error('Invalid public theme cutout fixture');
        if(!/^[a-z][a-z0-9-]{1,63}$/.test(input.theme))throw Error('Invalid public theme package fixture');
        await visit('/');
        check(await evaluate('document.body.classList.contains("professional-theme")'),
            'Anonymous public theme shell is visible without a session');
    }else if(input.mode==='theme-composition'){
        for(const field of ['theme','layout','family','navigation','hero','cards']){
            if(typeof input[field]!=='string'||!/^[a-z][a-z0-9-]{1,63}$/.test(input[field]))
                throw Error('Invalid theme composition fixture');
        }
        if(![1,2].includes(input.blueprintVersion))throw Error('Invalid theme blueprint fixture version');
        if(!['removed','replacement'].includes(input.cutoutState))throw Error('Invalid cutout state');
        if(input.cutoutState==='replacement'&&!/^[1-9][0-9]*$/.test(String(input.assetId)))
            throw Error('Invalid replacement identity');
        await visit('/');
        check(await evaluate('document.body.classList.contains("professional-theme")'),
            'Anonymous installed theme composition is visible without a session');
    }else if(input.mode==='theme-cutout-demo'){
        if(typeof input.theme!=='string'||!/^[a-z][a-z0-9-]{1,63}$/.test(input.theme))
            throw Error('Invalid demo theme fixture');
        if(input.geometryRole!==undefined&&!['hero_cutout_primary','hero_cutout_secondary','about_cutout','callout_cutout'].includes(input.geometryRole))
            throw Error('Invalid demo theme geometry role');
        if(input.expectDemo!==false&&(!input.geometry||typeof input.geometry!=='object'
            ||!['desktop','tablet','mobile'].every(device=>{
                const value=input.geometry[device];
                return value&&Number.isInteger(value.x)&&Number.isInteger(value.y)
                    &&Number.isInteger(value.scale)&&['start','center','end'].includes(value.alignment);
            })))throw Error('Invalid demo theme geometry fixture');
    }else if(input.mode==='theme-member-dashboard'){
        for(const field of ['theme','family']){
            if(typeof input[field]!=='string'||!/^[a-z][a-z0-9-]{1,63}$/.test(input[field]))
                throw Error('Invalid member theme fixture');
        }
    }else if(input.mode==='brand-styles'){
        await visit('/admin/design?brand_styles=1','/admin/login');
        check(await evaluate('!document.body.innerText.includes("Professional style recipes")'),
            'Anonymous brand style workspace refused');
    }else if(input.mode==='theme-preview'){
        if(!/^[a-z][a-z0-9-]{1,63}$/.test(input.theme))throw Error('Invalid synthetic theme fixture');
        await visit('/admin/theme-preview?id='+encodeURIComponent(input.theme),'/admin/login');
        check(await evaluate('!document.body.innerText.includes("PRIVATE SIGNED THEME PREVIEW")'),
            'Anonymous theme preview refused');
    }else if(input.mode==='theme-slot-studio'){
        if(!/^[a-z][a-z0-9-]{1,63}$/.test(input.theme))throw Error('Invalid synthetic theme fixture');
        await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme),'/admin/login');
        check(await evaluate('!document.body.innerText.includes("Replace Creator Images")'),
            'Anonymous theme-slot studio refused');
    }else if(input.mode==='theme-teaser-editor'){
        for(const field of ['theme','family']){
            if(typeof input[field]!=='string'||!/^[a-z][a-z0-9-]{1,63}$/.test(input[field]))
                throw Error('Invalid theme teaser-editor fixture');
        }
        await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)+'&page=galleries','/admin/login');
        check(await evaluate('!document.querySelector(`[data-core-editor-panel]`)'),
            'Anonymous contextual public component inspector refused');
    }else if(input.mode==='theme-shell-preview'){
        for(const field of ['theme','family']){
            if(typeof input[field]!=='string'||!/^[a-z][a-z0-9-]{1,63}$/.test(input[field]))
                throw Error('Invalid theme shell-preview fixture');
        }
        await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)+'&page=signin','/admin/login');
        check(await evaluate('!document.body.innerText.includes("CORE SHELL / INERT PREVIEW")'),
            'Anonymous theme shell preview refused');
    }else if(input.mode==='theme-creator-wizard'){
        if(typeof input.wizardPath!=='string'||!/^\/admin\/design\/theme-slots\/creator-wizard\?theme=[a-z][a-z0-9-]{1,63}&wizard=[a-f0-9]{32}&step=4$/.test(input.wizardPath))
            throw Error('Invalid creator wizard fixture');
        await visit(input.wizardPath,'/admin/login');
        check(await evaluate('!document.body.innerText.includes("FIVE-STEP PRIVATE WORKFLOW")'),
            'Anonymous creator-image wizard refused');
    }else if(input.mode==='addon-configuration'){
        if(!/^[a-z][a-z0-9-]{1,63}$/.test(input.addon))throw Error('Invalid synthetic add-on fixture');
        await visit('/admin/packages/configure?id='+encodeURIComponent(input.addon),'/admin/login');
        check(await evaluate('!document.body.innerText.includes("ADD-ON CONFIGURATION")'),
            'Anonymous add-on configuration refused');
    }else if(input.mode==='content-library'){
        await visit('/admin/content','/admin/login');
        check(await evaluate('!document.body.innerText.includes("ADVANCED CONTENT MANAGEMENT")'),
            'Anonymous content operations workspace refused');
    }else if(input.mode==='member-history'){
        await visit('/members/history','/members/login');
        check(await evaluate('!document.body.innerText.includes("Recently viewed")'),
            'Anonymous viewing history refused');
    }else if(input.mode==='member-notifications'){
        await visit('/members/notifications','/members/login');
        check(await evaluate('!document.body.innerText.includes("Notification preferences")'),
            'Anonymous member notifications refused');
    }else{
        await visit('/members/creator','/members/login');
        check(await evaluate('!document.querySelector("[name=summary]")'),'Anonymous creator workspace refused');
    }
    for(const cookie of input.cookies){
        if(!/^[A-Za-z0-9_-]+$/.test(cookie.name)||typeof cookie.value!=='string'||typeof cookie.path!=='string')
            throw Error('Malformed fixture cookie');
        const result=await send('Network.setCookie',{name:cookie.name,value:cookie.value,url:input.origin,
            path:cookie.path,httpOnly:true,secure:false});
        check(result.success,'Fixture session cookie accepted');
    }
    if(input.mode==='theme-teaser-editor'){
        for(const width of [1440,390]){
            await send('Emulation.setDeviceMetricsOverride',{width,height:width===390?844:1050,deviceScaleFactor:1,mobile:false});
            for(const page of ['galleries','videos','updates']){
                const kind=page==='updates'?'public-teasers':'public-catalogs';
                const endpoint=kind==='public-teasers'?'/admin/public-teasers':'/admin/public-catalogs';
                await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)+'&page='+page);
                await until(async()=>await evaluate(`document.querySelector('[data-theme-page-canvas]')?.contentDocument?.readyState==='complete'`),
                    width+'px '+page+' contextual public canvas did not load');
                check(await evaluate(`(()=>{
                    const button=document.querySelector('[data-select-core-editor="${kind}"][data-core-editor-section="${page}"]');
                    if(!button)return false;button.click();return true;
                })()`),width+'px '+page+' exposes its closed contextual public selector');
                const facts=await evaluate(`(()=>{
                    const root=document.querySelector('[data-theme-slot-editor]');
                    const panel=document.querySelector('[data-core-editor-panel="${kind}"]');
                    const layer=document.querySelector('[data-layer-inspector]');
                    const forms=[...(panel?.querySelectorAll('form')||[])];
                    const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    return {rootKind:root?.getAttribute('data-core-editor-kind')||'',rootSection:root?.getAttribute('data-core-editor-section')||'',
                        panelSection:panel?.getAttribute('data-core-editor-section')||'',
                        panelVisible:!!panel&&!panel.hidden,layerHidden:!!layer&&layer.hidden,
                        buttons:document.querySelectorAll('[data-select-core-editor="${kind}"][data-core-editor-section="${page}"]').length,
                        forms:forms.length,exactForms:forms.every(form=>form.method.toLowerCase()==='post'
                            &&new URL(form.getAttribute('action')||'',location.origin).pathname==='${endpoint}'
                            &&form.querySelector('[name=section]')?.value==='${page}'
                            &&form.querySelector('[name=return_context]')?.value==='theme-studio'
                            &&form.querySelector('[name=theme_id]')?.value===${JSON.stringify(input.theme)}),
                        fallback:panel?.querySelector('a[href="${endpoint}?section=${page}"]')?.getAttribute('href')||'',
                        framed:[...document.querySelectorAll('iframe')].some(item=>(item.getAttribute('src')||'').startsWith(${JSON.stringify(endpoint)})),
                        snapshot:!!doc?.querySelector(${JSON.stringify(page==='updates'?'[data-public-teaser-snapshot="updates"]':'[data-public-catalog="'+page+'"]')}),
                        package:doc?.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)})||false,
                        family:doc?.body.classList.contains(${JSON.stringify('theme-family-'+input.family)})||false,
                        noOuterOverflow:document.documentElement.scrollWidth<=innerWidth+1,
                        noInnerOverflow:doc?doc.documentElement.scrollWidth<=doc.documentElement.clientWidth+1:false};
                })()`);
                check(facts.rootKind===kind&&facts.rootSection===page&&facts.panelSection===page&&facts.panelVisible&&facts.layerHidden
                    &&facts.buttons>0&&facts.forms>=2&&facts.exactForms
                    &&facts.fallback===endpoint+'?section='+page&&!facts.framed
                    &&facts.snapshot&&facts.package&&facts.family
                    &&facts.noOuterOverflow&&facts.noInnerOverflow,
                    width+'px '+input.theme+' '+page+' contextual public inspector preserves owning-editor and canvas boundaries '+JSON.stringify(facts));
                if(page==='galleries'&&process.env.AC_BROWSER_ARTIFACT_DIR){
                    const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                    mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                        'adult-core-beta12-'+input.theme+'-public-catalog-studio-'+(width===390?'mobile':'desktop')+'.png'),
                        Buffer.from(screenshot.data,'base64'));
                }
            }
        }
        console.log('Beta.12 installed '+input.theme+' contextual public editors: '+checks+' checks.');
    }else if(input.mode==='theme-shell-preview'){
        for(const width of [1440,390]){
            await send('Emulation.setDeviceMetricsOverride',{width,height:width===390?844:1050,deviceScaleFactor:1,mobile:false});
            for(const page of ['signin','global_footer']){
                await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)+'&page='+page);
                await until(async()=>await evaluate(`document.querySelector('[data-theme-page-canvas]')?.contentDocument?.readyState==='complete'`),
                    width+'px '+page+' shell canvas did not load');
                const facts=await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    return {workspace:!!document.querySelector('[data-theme-shell-preview]'),selected:document.querySelector('[data-studio-page-picker]')?.value||'',
                        sandbox:frame?.getAttribute('sandbox')||'',inert:!!doc?.querySelector('[inert][data-theme-studio-shell-preview]'),
                        package:doc?.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)})||false,
                        family:doc?.body.classList.contains(${JSON.stringify('theme-family-'+input.family)})||false,
                        forms:doc?.querySelectorAll('form').length||0,passwords:doc?.querySelectorAll('input[type=password]:not([disabled])').length||0,
                        packageCss:[...doc.styleSheets].some(sheet=>sheet.href&&['/theme.css','/theme-public.css'].includes(new URL(sheet.href).pathname)),
                        artwork:!!doc?.querySelector('.theme-public-scene,.theme-public-layer,[src^="/theme-asset/"]'),
                        footer:!!doc?.querySelector('[data-global-footer-draft-preview]'),
                        safety:[...(doc?.querySelectorAll('.site-safety-links span,.site-safety-links a')||[])]
                            .map(node=>node.textContent.trim()),
                        noOuterOverflow:document.documentElement.scrollWidth<=innerWidth+1,
                        noInnerOverflow:doc?doc.documentElement.scrollWidth<=doc.documentElement.clientWidth+1:false};
                })()`);
                check(facts.workspace&&facts.selected===page&&facts.sandbox==='allow-same-origin'&&facts.inert
                    &&facts.package&&facts.family&&facts.forms===0&&facts.passwords===0&&!facts.packageCss&&!facts.artwork
                    &&facts.noOuterOverflow&&facts.noInnerOverflow
                    &&(page==='signin'?!facts.footer:facts.footer
                        &&facts.safety.join('|')==='18+|Privacy|Terms|Support|Report content'),
                    width+'px '+input.theme+' '+page+' shell preview preserves core isolation '+JSON.stringify(facts));
                if(process.env.AC_BROWSER_ARTIFACT_DIR){
                    const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                    mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                        'adult-core-beta12-'+input.theme+'-'+page+'-studio-'+(width===390?'mobile':'desktop')+'.png'),
                        Buffer.from(screenshot.data,'base64'));
                }
            }
        }
        console.log('Beta.12 installed '+input.theme+' shell preview: '+checks+' checks.');
    }else if(input.mode==='theme-public-shell'){
        for(const width of [1440,390]){
            await send('Emulation.setDeviceMetricsOverride',{width,height:width===390?844:1100,deviceScaleFactor:1,mobile:false});
            await visit('/');
            await until(async()=>await evaluate('[...document.querySelectorAll(".theme-public-layer")].every(image=>image.complete&&image.naturalWidth>0)'),
                width+'px public theme artwork did not decode');
            const facts=await evaluate(`(()=>( {
                professional:document.body.classList.contains('professional-theme'),
                package:document.body.classList.contains('theme-package-'+${JSON.stringify(input.theme)}),
                page:document.body.classList.contains('theme-page-home'),
                layout:document.body.classList.contains('theme-layout-editorial-split'),
                background:document.querySelector('[data-theme-role="hero_background"]')?.getAttribute('src'),
                cutout:document.querySelector('[data-theme-role="hero_cutout_primary"]')?.getAttribute('src'),
                demos:[...document.images].some(image=>/demo-|demo-creator/.test(image.getAttribute('src')||'')),
                stylesheet:[...document.styleSheets].some(sheet=>new URL(sheet.href).pathname==='/theme-public.css'),
                legal:[...document.querySelectorAll('.site-safety-links a')].map(a=>a.textContent.trim()),
                age:document.querySelector('.site-safety-links span')?.textContent.trim(),
                scene:!!document.querySelector('.theme-public-scene'),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1
            }))()`);
            check(facts.professional&&facts.package&&facts.page&&facts.layout&&facts.scene,
                width+'px signed page-aware public theme identity');
            check(facts.background==='/theme-asset/hero_background'
                &&facts.cutout==='/theme-public-asset/hero_cutout_primary/'+input.assetId&&!facts.demos,
                width+'px independent signed background and explicitly published creator cutout');
            check(facts.stylesheet&&facts.age==='18+'
                &&['Privacy','Terms','Support','Report content'].every(label=>facts.legal.includes(label)),
                width+'px bounded placement CSS and safety navigation');
            check(facts.noOverflow,width+'px public theme shell has no document overflow');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-theme-public-shell-'+(width===390?'mobile':'desktop')+'.png'),
                    Buffer.from(screenshot.data,'base64'));
            }
        }
        console.log('Beta.12 installed anonymous public theme shell: '+checks+' checks.');
    }else if(input.mode==='theme-composition'){
        for(const width of [1440,820,390]){
            const height=width===390?844:(width===820?1180:1100);
            await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
            await visit('/');
            await waitForThemeArtwork(width+'px installed composition artwork did not decode');
            const facts=await evaluate(`(()=>( {
                professional:document.body.classList.contains('professional-theme'),
                package:document.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)}),
                layout:document.body.classList.contains(${JSON.stringify('theme-layout-'+input.layout)}),
                family:document.body.classList.contains(${JSON.stringify('theme-family-'+input.family)}),
                navigation:document.body.classList.contains(${JSON.stringify('theme-nav-'+input.navigation)}),
                cards:document.body.classList.contains(${JSON.stringify('theme-cards-'+input.cards)}),
                hero:!!document.querySelector(${JSON.stringify('.theme-hero-'+input.hero)}),
                blueprint:document.querySelector('.theme-composition')?.dataset.themeBlueprint,
                schema:document.querySelector('.theme-composition')?.dataset.themeSchema,
                profile:document.querySelector('.theme-composition')?.dataset.themeProfile||null,
                v2sections:[...document.querySelectorAll('[data-theme-section]')].map(section=>section.dataset.themeComponent),
                background:document.querySelector('[data-theme-role="hero_background"]')?.getAttribute('src'),
                heroCutouts:document.querySelectorAll('[data-theme-role="hero_cutout_primary"].theme-public-creator_cutout').length,
                creatorCutouts:document.querySelectorAll('.theme-public-creator_cutout').length,
                demo:[...document.images].some(image=>/demo-|demo-creator/.test(image.getAttribute('src')||'')),
                components:[...document.querySelectorAll('[class*="theme-composition"],.theme-highlight-stage')].length,
                actions:[...document.querySelectorAll('.theme-composition-actions a')].map(a=>new URL(a.href).pathname),
                prices:new RegExp('[$][0-9]|USD[ ]*/|/[ ]*month','i').test(document.body.innerText),
                privateMedia:[...document.querySelectorAll('[src],[href]')].some(node=>{
                    const value=node.getAttribute('src')||node.getAttribute('href')||'';
                    return value.includes('/members/library/')||value.includes('/private-media/');
                }),
                legal:[...document.querySelectorAll('.site-safety-links a')].map(a=>a.textContent.trim()),
                age:document.querySelector('.site-safety-links span')?.textContent.trim(),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1
            }))()`);
            check(facts.professional&&facts.package&&facts.layout&&facts.family&&facts.navigation
                &&facts.cards&&facts.hero&&facts.blueprint===input.theme+'-home-v'+input.blueprintVersion
                &&facts.schema==='v'+input.blueprintVersion
                &&(input.blueprintVersion===2
                    ? facts.profile===input.profile&&facts.v2sections.join(',')===input.sections.join(',')
                    : facts.profile===null&&facts.v2sections.length===0),
                width+'px '+input.theme+' core-owned component identity');
            const expectedCutouts=input.cutoutState==='replacement'?1:0;
            check(facts.background==='/theme-asset/hero_background'&&facts.heroCutouts===expectedCutouts
                &&facts.creatorCutouts>=facts.heroCutouts&&!facts.demo,
                width+'px '+input.theme+' retains signed scene with explicit '+input.cutoutState+' cutout state');
            check(facts.components>=3&&facts.actions.includes('/join')&&facts.actions.includes('/members/login')
                &&!facts.prices&&!facts.privateMedia,
                width+'px '+input.theme+' full-page components avoid fake prices and private media URLs');
            check(facts.age==='18+'&&['Privacy','Terms','Support','Report content'].every(label=>facts.legal.includes(label)),
                width+'px '+input.theme+' legal and safety entry points');
            check(facts.noOverflow,width+'px '+input.theme+' has no document overflow');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                const label=width===390?'mobile':(width===820?'tablet':'desktop');
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-'+input.theme+'-'+input.cutoutState+'-'+label+'.png'),Buffer.from(screenshot.data,'base64'));
            }
            await visit('/members/login');
            const member=await evaluate(`(()=>( {
                themed:document.body.classList.contains('member-theme'),
                package:document.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)}),
                family:document.body.classList.contains(${JSON.stringify('theme-family-'+input.family)}),
                mark:document.querySelector('.member-theme-mark')?.textContent,
                password:!!document.querySelector('input[type=password]'),
                packageCss:[...document.styleSheets].some(sheet=>['/theme.css','/theme-public.css'].includes(new URL(sheet.href).pathname)),
                artwork:!!document.querySelector('.theme-public-scene,.theme-public-layer'),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1
            }))()`);
            check(member.themed&&member.package&&member.family&&member.mark?.includes('Protected core access')
                &&member.password&&!member.packageCss&&!member.artwork,
                width+'px '+input.theme+' core-only branded sign-in preserves the protected credential shell');
            check(member.noOverflow,width+'px '+input.theme+' sign-in has no document overflow');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                const label=width===390?'mobile':(width===820?'tablet':'desktop');
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-'+input.theme+'-signin-'+label+'.png'),Buffer.from(screenshot.data,'base64'));
            }
        }
        console.log('Beta.12 installed '+input.theme+' composition: '+checks+' checks.');
    }else if(input.mode==='theme-cutout-demo'){
        for(const width of [1440,820,390]){
            const height=width===390?844:(width===820?1180:1100);
            await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
            await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)
                +'&onboarding=creator-images&preview_cutouts=with');
            await until(async()=>await evaluate('(()=>{const images=[...document.querySelectorAll(".theme-slot-thumb img")];return images.length>0&&images.every(image=>image.complete&&image.naturalWidth>0)})()'),
                width+'px demo artwork did not decode');
            const geometryRole=input.geometryRole||'about_cutout';
            const facts=await evaluate(`(()=>( {
                workspace:!!document.querySelector('[data-theme-slot-editor][data-initial-cutouts="with"]'),
                demo:[...document.querySelectorAll('[data-demo-preview] img')].some(image=>{
                    const url=new URL(image.src);
                    return url.pathname.startsWith('/admin/design/theme-slots/package-asset/demo-')
                        &&url.searchParams.get('theme')===${JSON.stringify(input.theme)};
                }),
                hidden:document.querySelector('[data-theme-slot-editor]')?.classList.contains('hide-creator-cutouts'),
                notice:!!document.querySelector('[data-demo-preview-notice]:not([hidden])')
                    &&document.body.innerText.includes('Preview-only demo; no creator image is assigned'),
                publishWarning:document.body.innerText.includes('never happens automatically'),
                geometry:Object.fromEntries(['desktop','tablet','mobile'].map(device=>[device,{
                    x:Number(document.querySelector('[name="slots[${geometryRole}][0]['+device+'_x]"]')?.value),
                    y:Number(document.querySelector('[name="slots[${geometryRole}][0]['+device+'_y]"]')?.value),
                    scale:Number(document.querySelector('[name="slots[${geometryRole}][0]['+device+'_scale]"]')?.value),
                    alignment:document.querySelector('[name="slots[${geometryRole}][0]['+device+'_alignment]"]')?.value||''
                }])),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1
            }))()`);
            if(input.geometry)check(JSON.stringify(facts.geometry)===JSON.stringify(input.geometry),
                width+'px '+input.theme+' exposes its signed distinct responsive creator geometry '+JSON.stringify(facts.geometry));
            if(input.expectDemo===false){
                check(facts.workspace&&!facts.demo&&!facts.notice&&!facts.hidden&&facts.publishWarning,
                    width+'px '+input.theme+' truthfully omits unavailable demo fallback '+JSON.stringify(facts));
            }else{
                check(facts.workspace&&facts.demo&&!facts.hidden&&facts.notice&&facts.publishWarning,
                    width+'px '+input.theme+' renders demo cutouts only inside authenticated preview '+JSON.stringify(facts));
                check(await evaluate(`(()=>{
                    const notice=document.querySelector('[data-demo-preview-notice]');
                    const toggle=document.querySelector('[data-toggle-cutouts]');
                    if(!notice||!toggle)return false;toggle.click();const hidden=notice.hidden;toggle.click();
                    return hidden&&!notice.hidden;
                })()`),width+'px without-cutouts mode suppresses and restores the transient demo notice');
                check(await evaluate(`(()=>{
                    const cards=[...document.querySelectorAll('[data-slot-type="creator_cutout"][data-demo-preview]')];
                    if(!cards.length)return false;
                    for(const card of cards){
                        const source=card.querySelector('[data-source-kind]');const artwork=card.querySelector('[data-package-asset]');
                        if(!source||!artwork||artwork.options.length<2)return false;
                        if(!artwork.value)artwork.selectedIndex=1;source.value='package';
                        source.dispatchEvent(new Event('change',{bubbles:true}));
                    }
                    return document.querySelector('[data-demo-preview-notice]')?.hidden===true
                        &&cards.every(card=>card.querySelector('[data-source-kind]').value!=='none');
                })()`),width+'px assigning every demo-capable layer immediately removes the transient demo notice');
                check(await evaluate(`(()=>{
                    const card=document.querySelector('[data-slot-type="creator_cutout"][data-demo-preview]');
                    const source=card?.querySelector('[data-source-kind]');const notice=document.querySelector('[data-demo-preview-notice]');
                    if(!source||!notice||!notice.hidden)return false;source.value='none';
                    source.dispatchEvent(new Event('change',{bubbles:true}));
                    return !notice.hidden&&card.querySelector('[data-assignment-preview] img')!==null;
                })()`),width+'px removing an assignment immediately restores its truthful transient demo notice');
            }
            check(facts.noOverflow,width+'px '+input.theme+' demo preview has no document overflow');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                const label=width===390?'mobile':(width===820?'tablet':'desktop');
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-'+input.theme+'-demo-preview-'+label+'.png'),Buffer.from(screenshot.data,'base64'));
            }
        }
        console.log('Beta.12 installed '+input.theme+' demo preview: '+checks+' checks.');
    }else if(input.mode==='theme-demo-assigned-reload'){
        await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false});
        await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)
            +'&onboarding=creator-images&preview_cutouts=with');
        const before=await evaluate(`(()=>{
            const cards=[...document.querySelectorAll('[data-slot-type="creator_cutout"][data-demo-preview]')];
            const card=cards[0];
            const notice=document.querySelector('[data-demo-preview-notice]');
            return {cards:cards.length,assigned:cards.every(card=>card.querySelector('[data-source-kind]')?.value!=='none'),
                noticeHidden:notice?.hidden===true,visibleNotice:document.body.innerText.includes('Preview-only demo; no creator image is assigned'),
                demoFallback:card?.dataset.demoPreview||'',
                previewOnly:card?.querySelector('[data-assignment-preview]')?.classList.contains('is-preview-only')||false,
                handles:card?.querySelectorAll('[data-slot-move],[data-slot-resize]').length||0};
        })()`);
        check(before.cards>0&&before.assigned&&before.noticeHidden&&!before.visibleNotice
            &&before.demoFallback!==''&&!before.previewOnly&&before.handles===2,
            'Persisted fully assigned creator slots retain inert demo fallback metadata '+JSON.stringify(before));
        const removed=await evaluate(`(()=>{
            const card=document.querySelector('[data-slot-type="creator_cutout"][data-demo-preview]');
            const source=card?.querySelector('[data-source-kind]');if(!card||!source)return null;
            const expected=new URL(card.dataset.demoPreview,location.origin);
            source.value='none';source.dispatchEvent(new Event('change',{bubbles:true}));
            const image=card.querySelector('[data-assignment-preview] img');const notice=document.querySelector('[data-demo-preview-notice]');
            const actual=image?new URL(image.src):null;
            return {noticeVisible:notice?.hidden===false,preview:image?.src||'',expected:expected.href,
                exactPreview:actual?.href===expected.href,
                exactPath:actual?.pathname==='/admin/design/theme-slots/package-asset/demo-'+card.dataset.slotRole,
                exactTheme:actual?.searchParams.get('theme')===${JSON.stringify(input.theme)},
                previewOnly:card.querySelector('[data-assignment-preview]')?.classList.contains('is-preview-only')||false,
                handles:card.querySelectorAll('[data-slot-move],[data-slot-resize]').length};
        })()`);
        check(removed!==null&&removed.noticeVisible&&removed.exactPreview&&removed.exactPath&&removed.exactTheme
            &&removed.previewOnly&&removed.handles===0,
            'Reloaded assigned slot removal restores signed demo fallback and truthful notice '+JSON.stringify(removed));
        console.log('Beta.12 installed assigned demo reload: '+checks+' checks.');
    }else if(input.mode==='theme-member-dashboard'){
        for(const width of [1440,820,390]){
            const height=width===390?844:(width===820?1180:1100);
            await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
            await visit('/members');
            const facts=await evaluate(`(()=>( {
                themed:document.body.classList.contains('member-theme'),
                dashboard:document.body.classList.contains('member-dashboard-page'),
                package:document.body.classList.contains(${JSON.stringify('theme-package-'+input.theme)}),
                family:document.body.classList.contains(${JSON.stringify('theme-family-'+input.family)}),
                account:!!document.querySelector('[data-member-account-dashboard]'),
                mark:document.querySelector('.member-theme-mark')?.textContent,
                packageCss:[...document.styleSheets].some(sheet=>['/theme.css','/theme-public.css'].includes(new URL(sheet.href).pathname)),
                artwork:!!document.querySelector('.theme-public-scene,.theme-public-layer'),
                password:!!document.querySelector('input[type=password]'),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1
            }))()`);
            check(facts.themed&&facts.dashboard&&facts.package&&facts.family&&facts.account
                &&facts.mark?.includes('Protected core access')&&!facts.packageCss&&!facts.artwork&&!facts.password,
                width+'px '+input.theme+' core-only branded member dashboard preserves authenticated content');
            check(facts.noOverflow,width+'px '+input.theme+' member dashboard has no document overflow');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                const label=width===390?'mobile':(width===820?'tablet':'desktop');
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-'+input.theme+'-member-dashboard-'+label+'.png'),Buffer.from(screenshot.data,'base64'));
            }
        }
        console.log('Beta.12 installed '+input.theme+' member dashboard: '+checks+' checks.');
    }else if(input.mode==='theme-slot-studio'){
        for(const width of [1440,1200,820,390]){
            const height=width===390?844:(width===820?1180:1100);
            await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
            await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)+'&onboarding=creator-images');
            await until(async()=>await evaluate(`(()=>{
                const frame=document.querySelector('[data-theme-page-canvas]');
                return !!frame?.contentDocument?.querySelector('[data-theme-blueprint][data-theme-schema="v2"]');
            })()`),width+'px private page canvas did not finish its same-origin core render');
            const previewOnly=await evaluate(`(()=>{
                const cards=[...document.querySelectorAll('[data-slot-type="creator_cutout"][data-demo-preview]')];
                const card=cards.find(item=>item.querySelector('[data-source-kind]')?.value==='none');
                if(!card)return null;const role=card.getAttribute('data-slot-role'),index=card.getAttribute('data-slot-index');
                const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                const layer=doc?.querySelector('[data-theme-role="'+role+'"][data-canvas-slot-index="'+index+'"]');
                const other=[...document.querySelectorAll('[data-slot-assignment]')].find(item=>item!==card);
                document.querySelector('[data-select-card="'+other?.id+'"]')?.click();
                const before=document.querySelector('[data-slot-assignment].is-selected')?.id||'';layer?.click();
                const after=document.querySelector('[data-slot-assignment].is-selected')?.id||'';
                document.querySelector('[data-select-card="'+card.id+'"]')?.click();
                return {role,index,before,after:document.querySelector('[data-slot-assignment].is-selected')?.id||'',
                    source:card.querySelector('[data-source-kind]').value,cardHandles:card.querySelectorAll('[data-slot-move],[data-slot-resize]').length,
                    visible:!!layer&&!layer.hidden,marked:layer?.classList.contains('is-canvas-preview-only')||false,
                    disabled:layer?.getAttribute('aria-disabled')==='true',childAfter:after,
                    inspectorDisabled:document.querySelector('[data-inspector-controls]')?.disabled===true
                        &&document.querySelector('[data-inspector-effects]')?.disabled===true,
                    actionsDisabled:[...document.querySelectorAll('[data-inspector-action]:not([data-inspector-action="replace"])')]
                        .every(button=>button.disabled)};
            })()`);
            check(previewOnly!==null&&previewOnly.source==='none'&&previewOnly.cardHandles===0
                &&previewOnly.visible&&previewOnly.marked&&previewOnly.disabled
                &&previewOnly.childAfter===previewOnly.before&&previewOnly.inspectorDisabled&&previewOnly.actionsDisabled,
                width+'px demo creator art is visibly preview-only and cannot create phantom edits '+JSON.stringify(previewOnly));
            check(await evaluate(`(()=>{
                const card=document.querySelector('[data-slot-role="hero_cutout_primary"]');
                const source=card?.querySelector('[data-source-kind]');
                const artwork=card?.querySelector('[data-package-asset]');
                if(!source||!artwork||artwork.options.length<2)return false;
                if(!artwork.value)artwork.selectedIndex=1;
                source.value='package';source.dispatchEvent(new Event('change',{bubbles:true}));
                return !!card.querySelector('[data-slot-move]')&&!!card.querySelector('[data-slot-resize]');
            })()`),width+'px signed cutout selection exposes unsaved pointer controls');
            await until(async()=>await evaluate(`document.querySelector('[data-theme-page-canvas]')?.contentDocument?.querySelector('[data-theme-role="hero_cutout_primary"]')!==null`),
                width+'px assigned creator layer did not enter the private canvas');
            const facts=await evaluate(`(()=>( {
                topbar:!!document.querySelector('.theme-studio-topbar'),
                structure:!!document.querySelector('.theme-studio-left'),
                canvas:!!document.querySelector('.theme-slot-main'),
                properties:!!document.querySelector('.theme-studio-properties'),
                tabs:document.querySelectorAll('.theme-studio-tabs a,.theme-studio-tabs button').length,
                devices:document.querySelectorAll('[data-studio-device]').length,
                quickActions:document.querySelectorAll('[data-inspector-action]').length,
                privatePreview:!!document.querySelector('[data-studio-preview]'),
                inspectorFields:document.querySelectorAll('[data-inspector-field]').length,
                backgroundInspector:!!document.querySelector('[data-background-inspector]'),
                backgroundSourceControls:document.querySelectorAll('[data-inspector-source-kind],[data-inspector-package-asset],[data-inspector-design-asset],[data-background-source-action]').length,
                creatorReplacement:!!document.querySelector('[data-creator-replacement]'),
                selected:document.querySelectorAll('[data-slot-assignment].is-selected').length,
                inventory:document.querySelectorAll('[data-slot-inventory] button').length,
                groups:document.querySelectorAll('.theme-slot-group').length,
                cards:document.querySelectorAll('[data-slot-assignment]').length,
                cutouts:document.querySelectorAll('[data-slot-type="creator_cutout"]').length,
                backgrounds:document.querySelectorAll('[data-slot-type="background"]').length,
                galleryDefaults:[...document.querySelectorAll('[data-slot-role="gallery_preview_backgrounds"]')].map(card=>({
                    index:card.getAttribute('data-slot-index'),source:card.querySelector('[data-source-kind]')?.value||'',
                    fallback:card.getAttribute('data-default-preview')||'',id:card.id})),
                layers:document.querySelectorAll('[data-layer-panel] li').length,
                coreNodes:document.querySelectorAll('[data-core-component-node]').length,
                editableTargets:document.querySelectorAll('[data-layer-role]').length,
                ownerLinks:[...document.querySelectorAll('[data-core-component-node] a')].every(link=>link.pathname.startsWith('/admin/')),
                pages:document.querySelectorAll('[data-studio-page-picker] option').length,
                undo:!!document.querySelector('[data-slot-undo]'),redo:!!document.querySelector('[data-slot-redo]'),
                toggle:!!document.querySelector('[data-toggle-cutouts]'),upload:!!document.querySelector('[data-cutout-upload]'),
                moveHandles:document.querySelectorAll('[data-slot-move]').length,
                resizeHandles:document.querySelectorAll('[data-slot-resize]').length,
                onboarding:!!document.querySelector('.theme-creator-onboarding'),
                onboardingSlots:document.querySelectorAll('.theme-onboarding-slots article').length,
                frame:(()=>{const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    const scripts=doc?[...doc.scripts].map(script=>script.getAttribute('src')||'inline'):[];
                    return {exists:!!frame,srcdoc:frame?.hasAttribute('srcdoc')??true,sandbox:frame?.getAttribute('sandbox')||'',
                        width:frame?.contentWindow?.innerWidth||0,privateBody:doc?.body.classList.contains('theme-studio-canvas-page')||false,
                        schema:doc?.querySelector('[data-theme-schema="v2"]')?.getAttribute('data-theme-blueprint')||'',
                        components:doc?.querySelectorAll('[data-theme-component]').length||0,
                        art:doc?.querySelectorAll('[data-theme-role]').length||0,scripts,
                        noOverflow:doc?doc.documentElement.scrollWidth<=doc.documentElement.clientWidth+1:false};})(),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1,
                labelled:[...document.querySelectorAll('.theme-slot-card input,.theme-slot-card select')].every(field=>field.labels?.length)
            }))()`);
            check(facts.groups===2&&facts.cards>=11&&facts.cutouts>0&&facts.backgrounds>0&&facts.layers>0,
                width+'px installed slot studio separates backgrounds, cutouts and layers');
            check(facts.galleryDefaults.length===3
                &&facts.galleryDefaults[0].index==='0'&&facts.galleryDefaults[0].source==='none'
                &&new URL(facts.galleryDefaults[0].fallback,input.origin).pathname
                    ==='/admin/design/theme-slots/package-asset/gallery_preview_backgrounds-1'
                &&facts.galleryDefaults[1].index==='1'&&facts.galleryDefaults[1].source==='none'
                &&new URL(facts.galleryDefaults[1].fallback,input.origin).pathname
                    ==='/admin/design/theme-slots/package-asset/gallery_preview_backgrounds-2'
                &&facts.galleryDefaults[2].index==='2'&&facts.galleryDefaults[2].source==='none'
                &&facts.galleryDefaults[2].fallback==='',
                width+'px signed list defaults retain two distinct stable controls and one empty append control '
                    +JSON.stringify(facts.galleryDefaults));
            check(facts.topbar&&facts.structure&&facts.canvas&&facts.properties,
                width+'px installed slot studio exposes three distinct editor regions '+JSON.stringify(facts));
            check(facts.tabs===6&&facts.devices===3&&facts.quickActions===7&&facts.privatePreview
                &&facts.inspectorFields===13&&facts.backgroundInspector&&facts.backgroundSourceControls===6
                &&facts.creatorReplacement,
                width+'px installed slot studio exposes structure, device and contextual controls '+JSON.stringify(facts));
            check(facts.pages===10&&facts.coreNodes>0&&facts.editableTargets>0&&facts.ownerLinks,
                width+'px layer tree distinguishes read-only core owners from editable declared image children '+JSON.stringify(facts));
            check(facts.frame.exists&&!facts.frame.srcdoc&&facts.frame.sandbox==='allow-same-origin allow-scripts'
                &&facts.frame.width===1280&&facts.frame.privateBody&&facts.frame.schema==='midnight-luxury-home-v2'
                &&facts.frame.components>0&&facts.frame.art>0&&facts.frame.noOverflow
                &&facts.frame.scripts.every(source=>source==='/assets/visual-widgets.js'||source==='/assets/theme-slot-canvas.js'),
                width+'px canvas is a same-origin core composition without package markup or scripts '+JSON.stringify(facts.frame));
            check(facts.selected===1&&facts.inventory===facts.cards,
                width+'px installed slot studio selects one layer and inventories every signed slot '+JSON.stringify(facts));
            check(facts.undo&&facts.redo&&facts.toggle&&facts.upload&&facts.labelled&&facts.onboarding
                &&facts.onboardingSlots===4
                &&facts.moveHandles>0&&facts.resizeHandles>0,
                width+'px installed slot studio has labelled editing, pointer placement and replacement controls');
            check(facts.noOverflow,width+'px installed slot studio has no document overflow');
            if(width===1440){
                check(await evaluate(`(()=>{
                    const card=document.querySelector('[data-slot-role="gallery_preview_backgrounds"][data-slot-index="1"]');
                    const button=card&&document.querySelector('[data-select-card="'+CSS.escape(card.id)+'"]');
                    if(!card||!button)return false;button.click();
                    return card.classList.contains('is-selected')
                        &&document.querySelectorAll('[data-slot-assignment].is-selected').length===1;
                })()`),'Second signed list default is independently selectable from the layer inventory');
                const contextualBackground=await evaluate(`(()=>{
                    const card=document.querySelector('[data-slot-role="hero_background"]');
                    const select=card&&document.querySelector('[data-select-card="'+CSS.escape(card.id)+'"]');
                    const cutout=document.querySelector('[data-slot-role="hero_cutout_primary"] [data-source-kind]');
                    if(!card||!select||!cutout)return {ok:false,reason:'missing background or cutout control'};
                    const cutoutBefore=cutout.value;select.click();
                    const panel=document.querySelector('[data-background-inspector]');
                    const creator=document.querySelector('[data-creator-replacement]');
                    const effects=document.querySelector('[data-inspector-effects]');
                    const packageChoice=document.querySelector('[data-inspector-package-asset]');
                    const sourceChoice=document.querySelector('[data-inspector-source-kind]');
                    const canonicalSource=card.querySelector('[data-source-kind]');
                    const canonicalPackage=card.querySelector('[data-package-asset]');
                    if(!panel||!packageChoice||packageChoice.options.length<2)return {ok:false,reason:'missing contextual package choices'};
                    packageChoice.selectedIndex=1;packageChoice.dispatchEvent(new Event('change',{bubbles:true}));
                    const assigned=!panel.hidden&&creator.hidden&&effects.hidden
                        &&canonicalSource.value==='package'&&canonicalPackage.value===packageChoice.value
                        &&sourceChoice.value==='package'&&cutout.value===cutoutBefore;
                    document.querySelector('[data-background-source-action="none"]').click();
                    const defaulted=canonicalSource.value==='none'&&sourceChoice.value==='none'
                        &&document.querySelector('[data-background-source-status]').textContent.includes('no private override');
                    document.querySelector('[data-slot-undo]').click();
                    const undone=document.querySelector('[data-slot-role="hero_background"] [data-source-kind]').value==='package';
                    document.querySelector('[data-slot-redo]').click();
                    const redone=document.querySelector('[data-slot-role="hero_background"] [data-source-kind]').value==='none';
                    document.querySelector('[data-slot-undo]').click();
                    const restored=document.querySelector('[data-slot-role="hero_background"] [data-source-kind]').value==='package';
                    return {ok:assigned&&defaulted&&undone&&redone&&restored,assigned,defaulted,undone,redone,restored,
                        cutoutBefore,cutoutAfter:document.querySelector('[data-slot-role="hero_cutout_primary"] [data-source-kind]').value};
                })()`);
                check(contextualBackground.ok&&contextualBackground.cutoutAfter===contextualBackground.cutoutBefore,
                    'Contextual background source editor preserves cutouts and participates in undo/redo '+JSON.stringify(contextualBackground));
                const sameKindPackageHistory=await evaluate(`(()=>{
                    const card=document.querySelector('[data-slot-role="gallery_preview_backgrounds"][data-slot-index="0"]');
                    const select=card&&document.querySelector('[data-select-card="'+CSS.escape(card.id)+'"]');
                    if(!card||!select)return {ok:false,reason:'missing signed list background'};
                    select.click();
                    const inspector=document.querySelector('[data-inspector-package-asset]');
                    const canonical=card.querySelector('[data-package-asset]');
                    const source=card.querySelector('[data-source-kind]');
                    if(!inspector||!canonical||!source||inspector.options.length<3){
                        return {ok:false,reason:'fixture does not expose two declared signed package images',
                            optionCount:inspector?.options.length||0};
                    }
                    const first=inspector.options[1].value;const second=inspector.options[2].value;
                    inspector.value=first;inspector.dispatchEvent(new Event('change',{bubbles:true}));
                    const assignedA=source.value==='package'&&canonical.value===first;
                    inspector.value=second;inspector.dispatchEvent(new Event('change',{bubbles:true}));
                    const assignedB=source.value==='package'&&canonical.value===second;
                    document.querySelector('[data-slot-undo]').click();
                    const current=()=>document.querySelector('[data-slot-role="gallery_preview_backgrounds"][data-slot-index="0"]');
                    const undone=current().querySelector('[data-source-kind]').value==='package'
                        &&current().querySelector('[data-package-asset]').value===first
                        &&document.querySelector('[data-inspector-package-asset]').value===first;
                    document.querySelector('[data-slot-redo]').click();
                    const redone=current().querySelector('[data-source-kind]').value==='package'
                        &&current().querySelector('[data-package-asset]').value===second
                        &&document.querySelector('[data-inspector-package-asset]').value===second;
                    document.querySelector('[data-slot-undo]').click();
                    const replayedA=current().querySelector('[data-source-kind]').value==='package'
                        &&current().querySelector('[data-package-asset]').value===first;
                    document.querySelector('[data-slot-undo]').click();
                    const resetInitial=current().querySelector('[data-source-kind]').value==='none'
                        &&current().querySelector('[data-package-asset]').value==='';
                    return {ok:assignedA&&assignedB&&undone&&redone&&replayedA&&resetInitial,
                        assignedA,assignedB,undone,redone,replayedA,resetInitial,first,second};
                })()`);
                check(sameKindPackageHistory.ok,
                    'Installed package artwork A to B records the exact prior selection for undo and redo '
                        +JSON.stringify(sameKindPackageHistory));
                const fallbackSetup=await evaluate(`(()=>{
                    const card=document.querySelector('[data-slot-role="hero_background"]');
                    const source=card?.querySelector('[data-source-kind]');const frame=document.querySelector('[data-theme-page-canvas]');
                    const layer=frame?.contentDocument?.querySelector('[data-theme-role="hero_background"][data-canvas-slot-index="0"]');
                    const artwork=card?.querySelector('[data-package-asset]');
                    if(!source||!layer||!artwork||artwork.options.length<2)return null;
                    if(source.value==='none'){
                        if(!artwork.value)artwork.selectedIndex=1;source.value='package';
                        source.dispatchEvent(new Event('change',{bubbles:true}));
                    }
                    const before={src:layer.src,hidden:layer.hidden};
                    source.value='none';source.dispatchEvent(new Event('change',{bubbles:true}));
                    return {before};
                })()`);
                check(fallbackSetup!==null&&!fallbackSetup.before.hidden&&fallbackSetup.before.src!=='',
                    'Background override starts from a visible signed scene '+JSON.stringify(fallbackSetup));
                await until(async()=>await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');
                    const layer=frame?.contentDocument?.querySelector('[data-theme-role="hero_background"][data-canvas-slot-index="0"]');
                    return !!layer&&!layer.hidden&&layer.src===${JSON.stringify(fallbackSetup.before.src)}
                        &&layer.getAttribute('aria-disabled')==='true';
                })()`),'Background removal did not reach the asynchronous private canvas');
                const fallback=await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');
                    const layer=frame?.contentDocument?.querySelector('[data-theme-role="hero_background"][data-canvas-slot-index="0"]');
                    const after={src:layer?.src||'',hidden:layer?.hidden??true,
                        disabled:layer?.getAttribute('aria-disabled')||''};
                    document.querySelector('[data-slot-undo]').click();return {after};
                })()`);
                check(fallback!==null&&!fallback.after.hidden&&fallback.after.src!==''
                    &&fallback.after.src===fallbackSetup.before.src&&fallback.after.disabled==='true',
                    'Removing a background override retains the signed server fallback scene '+JSON.stringify(fallback));
                await until(async()=>await evaluate(`(()=>{
                    const card=document.querySelector('[data-slot-role="hero_background"]');
                    const layer=document.querySelector('[data-theme-page-canvas]')?.contentDocument
                        ?.querySelector('[data-theme-role="hero_background"][data-canvas-slot-index="0"]');
                    return card?.querySelector('[data-source-kind]')?.value==='package'
                        &&layer?.getAttribute('aria-disabled')!== 'true';
                })()`),'Background undo did not restore the editable canvas assignment');
                check(await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');
                    const layer=frame?.contentDocument?.querySelector('[data-theme-role="hero_cutout_primary"][data-canvas-slot-index="0"]');
                    if(!layer)return false;layer.click();return true;
                })()`),'Core canvas creator layer accepts a direct selection gesture');
                await until(async()=>await evaluate(`document.querySelector('[data-slot-role="hero_cutout_primary"][data-slot-index="0"]')?.classList.contains('is-selected')===true`),
                    'Canvas-to-layer-to-inspector selection did not synchronize');
                const bridgeBefore=await evaluate(`Number(document.querySelector('[data-slot-role="hero_cutout_primary"] [name$="[desktop_x]"]').value)`);
                const bridgeTarget=bridgeBefore===19?21:19;
                check(await evaluate(`(()=>{
                    const inspector=document.querySelector('[data-inspector-field="x"]');
                    if(!inspector)return false;inspector.value='${bridgeTarget}';
                    inspector.dispatchEvent(new Event('change',{bubbles:true}));return true;
                })()`),'Contextual inspector accepts a canonical desktop edit');
                await until(async()=>await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');
                    const layer=frame?.contentDocument?.querySelector('[data-theme-role="hero_cutout_primary"][data-canvas-slot-index="0"]');
                    return layer?.style.left==='${bridgeTarget}%';
                })()`),'Inspector-to-canonical-to-canvas state did not synchronize');
                await until(async()=>await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    const cutout=doc?.querySelector('[data-theme-role="hero_cutout_primary"]');
                    const background=doc?.querySelector('[data-theme-role="hero_background"]');
                    return !!cutout&&!!background&&!cutout.hidden&&!background.hidden;
                })()`),'Assigned creator and background layers were not both visible before isolation preview');
                const isolationBefore=await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    const cutout=doc?.querySelector('[data-theme-role="hero_cutout_primary"]');
                    const background=doc?.querySelector('[data-theme-role="hero_background"]');
                    const toggle=document.querySelector('[data-toggle-cutouts]');
                    if(!cutout||!background||!toggle)return null;
                    const before={cutout:cutout.hidden,background:background.hidden};toggle.click();return {before};
                })()`);
                await until(async()=>await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    const cutout=doc?.querySelector('[data-theme-role="hero_cutout_primary"]');
                    const background=doc?.querySelector('[data-theme-role="hero_background"]');
                    const toggle=document.querySelector('[data-toggle-cutouts]');
                    return !!cutout&&!!background&&cutout.hidden&&!background.hidden
                        &&toggle?.getAttribute('aria-pressed')==='true';
                })()`),'Without-cutouts preview did not reach the asynchronous private canvas');
                const without=await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    const cutout=doc?.querySelector('[data-theme-role="hero_cutout_primary"]');
                    const background=doc?.querySelector('[data-theme-role="hero_background"]');
                    const toggle=document.querySelector('[data-toggle-cutouts]');
                    const state={cutout:cutout?.hidden??false,background:background?.hidden??true,
                        pressed:toggle?.getAttribute('aria-pressed')||''};toggle?.click();return state;
                })()`);
                await until(async()=>await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    const cutout=doc?.querySelector('[data-theme-role="hero_cutout_primary"]');
                    const background=doc?.querySelector('[data-theme-role="hero_background"]');
                    const toggle=document.querySelector('[data-toggle-cutouts]');
                    return !!cutout&&!!background&&!cutout.hidden&&!background.hidden
                        &&toggle?.getAttribute('aria-pressed')==='false';
                })()`),'Restored cutout preview did not reach the asynchronous private canvas');
                const isolation={before:isolationBefore?.before||null,without,
                    restored:await evaluate(`(()=>{const doc=document.querySelector('[data-theme-page-canvas]')?.contentDocument;
                        return {cutout:doc?.querySelector('[data-theme-role="hero_cutout_primary"]')?.hidden??true,
                            background:doc?.querySelector('[data-theme-role="hero_background"]')?.hidden??true};})()`)};
                check(isolation.before!==null&&!isolation.before.cutout&&!isolation.before.background
                    &&isolation.without.cutout&&!isolation.without.background&&isolation.without.pressed==='true'
                    &&!isolation.restored.cutout&&!isolation.restored.background,
                    'Preview without cutouts hides only replaceable creator art '+JSON.stringify(isolation));
                await until(async()=>await evaluate(`document.querySelector('[data-theme-page-canvas]')?.contentDocument
                    ?.querySelector('[data-theme-canvas-handle="move"]')!==null`),
                    'Restored selected creator layer did not recreate its move handle');
                const canvasDrag=await evaluate(`(()=>{
                    const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                    const handle=doc?.querySelector('[data-theme-canvas-handle="move"]');
                    const field=document.querySelector('[data-slot-role="hero_cutout_primary"] [name$="[desktop_x]"]');
                    if(!handle||!field)return null;const rect=handle.getBoundingClientRect();
                    const stage=handle.closest('.theme-v2-section-art,.theme-public-scene,.site-main');
                    if(!stage)return null;const before=Number(field.value);
                    const x=rect.left+rect.width/2,y=rect.top+rect.height/2,pointerId=47;
                    handle.dispatchEvent(new frame.contentWindow.PointerEvent('pointerdown',{bubbles:true,button:0,pointerId,clientX:x,clientY:y}));
                    const dx=(25-before)*stage.getBoundingClientRect().width/100;
                    doc.dispatchEvent(new frame.contentWindow.PointerEvent('pointermove',{bubbles:true,button:0,buttons:1,pointerId,clientX:x+dx,clientY:y}));
                    const guideDuring=!!doc.querySelector('.theme-canvas-alignment-guide.is-x');
                    const spacingDuring=!!doc.querySelector('.theme-canvas-spacing-feedback');
                    doc.dispatchEvent(new frame.contentWindow.PointerEvent('pointerup',{bubbles:true,button:0,pointerId,clientX:x+dx,clientY:y}));
                    return {before,guideDuring,spacingDuring};
                })()`);
                check(canvasDrag!==null&&canvasDrag.guideDuring&&canvasDrag.spacingDuring,
                    'Selected creator layer exposes live alignment guides and spacing feedback '+JSON.stringify(canvasDrag));
                await until(async()=>await evaluate(`Number(document.querySelector('[data-slot-role="hero_cutout_primary"] [name$="[desktop_x]"]').value)===25`),
                    'Canvas drag did not snap the canonical m40 desktop transform to the closed 25% anchor');
                const canvasDragAfter=await evaluate(`Number(document.querySelector('[data-slot-role="hero_cutout_primary"] [name$="[desktop_x]"]').value)`);
                check(await evaluate(`(()=>{const undo=document.querySelector('[data-slot-undo]');if(undo.disabled)return false;undo.click();return true})()`),
                    'Canvas drag creates one undoable canonical edit');
                await until(async()=>await evaluate(`Number(document.querySelector('[data-slot-role="hero_cutout_primary"] [name$="[desktop_x]"]').value)===${bridgeTarget}`),
                    'Undo did not restore the exact pre-drag canonical transform');
                check(await evaluate(`(()=>{const redo=document.querySelector('[data-slot-redo]');if(redo.disabled)return false;redo.click();return true})()`),
                    'Canvas drag creates one redoable canonical edit');
                await until(async()=>await evaluate(`Number(document.querySelector('[data-slot-role="hero_cutout_primary"] [name$="[desktop_x]"]').value)===${canvasDragAfter}`),
                    'Redo did not restore the exact canvas-dragged canonical transform');
                const drag=await evaluate(`(()=>{
                    const canonical=document.querySelector('.theme-slot-canonical-controls');
                    if(canonical)canonical.open=true;
                    const card=document.querySelector('[data-slot-role="hero_cutout_primary"]');
                    const handle=card?.querySelector('[data-slot-move]');
                    const field=card?.querySelector('[name$="[desktop_x]"]');
                    if(!handle||!field)return null;
                    document.documentElement.style.scrollBehavior='auto';
                    handle.scrollIntoView({behavior:'instant',block:'center',inline:'center'});
                    const rect=handle.getBoundingClientRect();
                    const x=rect.left+rect.width/2,y=rect.top+rect.height/2;
                    return {x,y,before:Number(field.value),visible:handle.contains(document.elementFromPoint(x,y))};
                })()`);
                check(drag!==null&&drag.visible,'Signed cutout provides a visible native pointer target');
                await send('Input.dispatchMouseEvent',{type:'mousePressed',x:drag.x,y:drag.y,button:'left',clickCount:1});
                await send('Input.dispatchMouseEvent',{type:'mouseMoved',x:drag.x+30,y:drag.y+12,button:'left',buttons:1});
                await send('Input.dispatchMouseEvent',{type:'mouseReleased',x:drag.x+30,y:drag.y+12,button:'left',clickCount:1});
                check(await evaluate(`Number(document.querySelector('[data-slot-role="hero_cutout_primary"] [name$="[desktop_x]"]').value)!==${drag.before}`),
                    'Native pointer drag updates the active responsive creator position');
                check(await evaluate(`(()=>{
                    const mobile=document.querySelector('[data-studio-device="mobile"]');mobile.click();
                    const inspector=document.querySelector('[data-inspector-field="x"]');
                    const card=document.querySelector('[data-slot-role="hero_cutout_primary"].is-selected');
                    const canonical=card?.querySelector('[name$="[mobile_x]"]');
                    if(!inspector||!canonical||document.querySelector('[data-theme-slot-editor]').dataset.canvasDevice!=='mobile')return false;
                    inspector.value='27';inspector.dispatchEvent(new Event('change',{bubbles:true}));
                    return canonical.value==='27'&&mobile.getAttribute('aria-pressed')==='true';
                })()`),'Contextual inspector updates the selected canonical mobile transform');
                check(await evaluate(`(()=>{
                    const card=document.querySelector('[data-slot-role="hero_cutout_primary"].is-selected');
                    const visibility=card?.querySelector('[name$="[mobile_visible]"]');
                    const action=document.querySelector('[data-inspector-action="visibility"]');
                    if(!visibility||!action)return false;
                    const before=visibility.value;action.click();
                    return visibility.value!==before&&['Hide','Show'].includes(action.textContent.trim());
                })()`),'Contextual quick action changes only the active responsive visibility field');
                const duplicateProof=await evaluate(`(()=>{
                    const role='section_backgrounds';
                    const card=document.querySelector('[data-slot-role="'+role+'"]');
                    const canonical=card=>{
                        const value=suffix=>card.querySelector('[name$="['+suffix+']"]')?.value??null;
                        const sourceKind=card.querySelector('[data-source-kind]')?.value??null;
                        return {source:{kind:sourceKind,packageAsset:card.querySelector('[data-package-asset]')?.value??null,
                            designAsset:card.querySelector('[data-design-asset]')?.value??null},
                            responsive:Object.fromEntries(['desktop','tablet','mobile'].map(device=>[device,{
                                x:value(device+'_x'),y:value(device+'_y'),scale:value(device+'_scale'),
                                layer:value(device+'_layer'),alignment:value(device+'_alignment'),visible:value(device+'_visible')}])),
                            effects:{opacity:value('opacity'),brightness:value('brightness'),contrast:value('contrast'),
                                shadow:value('shadow'),glow:value('glow'),outline:value('outline'),softFade:value('soft_fade')}};
                    };
                    const equal=(left,right)=>JSON.stringify(left)===JSON.stringify(right);
                    const before=document.querySelectorAll('[data-slot-role="'+role+'"]').length;
                    if(!card)return {ok:false,reason:'missing original list card'};
                    const source=card.querySelector('[data-source-kind]');
                    const packageAsset=card.querySelector('[data-package-asset]');
                    if(!source||!packageAsset||packageAsset.options.length<2)return {ok:false,reason:'missing signed list artwork'};
                    if(!packageAsset.value)packageAsset.selectedIndex=1;
                    source.value='package';
                    const values={desktop_x:'31',desktop_y:'-12',desktop_scale:'143',desktop_layer:'11',desktop_alignment:'end',desktop_visible:'1',
                        tablet_x:'7',tablet_y:'22',tablet_scale:'117',tablet_layer:'9',tablet_alignment:'center',tablet_visible:'0',
                        mobile_x:'-18',mobile_y:'41',mobile_scale:'83',mobile_layer:'6',mobile_alignment:'start',mobile_visible:'1',
                        opacity:'73',brightness:'121',contrast:'88',shadow:'strong',glow:'soft',outline:'accent',soft_fade:'soft'};
                    Object.entries(values).forEach(([suffix,value])=>{card.querySelector('[name$="['+suffix+']"]').value=value;});
                    source.dispatchEvent(new Event('change',{bubbles:true}));
                    card.click();
                    const original=canonical(card);
                    const heroBackground=canonical(document.querySelector('[data-slot-role="hero_background"]'));
                    const heroCutout=canonical(document.querySelector('[data-slot-role="hero_cutout_primary"]'));
                    const duplicate=document.querySelector('[data-inspector-action="duplicate"]');
                    if(!duplicate||duplicate.disabled)return {ok:false,reason:'duplicate unavailable'};duplicate.click();
                    let cards=[...document.querySelectorAll('[data-slot-role="'+role+'"]')];
                    const clone=cards[cards.length-1];
                    const added=cards.length===before+1&&equal(canonical(clone),original)
                        &&equal(canonical(card),original)
                        &&equal(canonical(document.querySelector('[data-slot-role="hero_background"]')),heroBackground)
                        &&equal(canonical(document.querySelector('[data-slot-role="hero_cutout_primary"]')),heroCutout);
                    document.querySelector('[data-slot-undo]').click();
                    const undone=document.querySelectorAll('[data-slot-role="'+role+'"]').length===before;
                    document.querySelector('[data-slot-redo]').click();
                    cards=[...document.querySelectorAll('[data-slot-role="'+role+'"]')];
                    const restored=cards[cards.length-1];
                    const redone=cards.length===before+1&&equal(canonical(restored),original)
                        &&equal(canonical(cards[0]),original);
                    restored.click();
                    document.querySelector('[data-inspector-action="delete"]').click();
                    const deleted=canonical(restored);
                    const isolated=deleted.source.kind==='none'&&equal(canonical(cards[0]),original)
                        &&equal(canonical(document.querySelector('[data-slot-role="hero_background"]')),heroBackground)
                        &&equal(canonical(document.querySelector('[data-slot-role="hero_cutout_primary"]')),heroCutout);
                    return {ok:added&&undone&&redone&&isolated,added,undone,redone,isolated,original,heroBackground};
                })()`);
                check(duplicateProof.ok,
                    'Duplicate and Delete preserve exact canonical assignments and one atomic history entry '+JSON.stringify(duplicateProof));
                const layerControlProof=await evaluate(`(()=>{
                    document.querySelector('[data-studio-device="desktop"]')?.click();
                    const card=document.querySelector('[data-slot-role="section_backgrounds"]');
                    const reorderCard=document.querySelector('[data-slot-role="hero_cutout_primary"]');
                    const target=document.querySelector('[data-slot-role="hero_background"]');
                    if(!card||!reorderCard||!target)return {ok:false,reason:'missing reorder cards'};
                    const current=()=>document.querySelector('[data-slot-role="section_backgrounds"]');
                    const currentReorder=()=>document.querySelector('[data-slot-role="hero_cutout_primary"]');
                    document.querySelector('[data-select-card="'+CSS.escape(reorderCard.id)+'"]')?.click();
                    const layers=()=>Object.fromEntries(['desktop','tablet','mobile'].map(device=>[device,
                        currentReorder()?.querySelector('[name$="['+device+'_layer]"]')?.value??null]));
                    const before=layers();
                    const sourceItem=document.querySelector('[data-layer-card="'+CSS.escape(reorderCard.id)+'"]');
                    const targetItem=document.querySelector('[data-layer-card="'+CSS.escape(target.id)+'"]');
                    if(!sourceItem||!targetItem)return {ok:false,reason:'missing generated layer items'};
                    const rect=targetItem.getBoundingClientRect();
                    sourceItem.dispatchEvent(new DragEvent('dragstart',{bubbles:true}));
                    targetItem.dispatchEvent(new DragEvent('dragover',{bubbles:true,cancelable:true,clientY:rect.top+1}));
                    targetItem.dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,clientY:rect.top+1}));
                    sourceItem.dispatchEvent(new DragEvent('dragend',{bubbles:true}));
                    const reordered=layers();
                    const onlyDesktop=reordered.desktop!==before.desktop&&reordered.tablet===before.tablet&&reordered.mobile===before.mobile;
                    document.querySelector('[data-slot-undo]')?.click();const undone=JSON.stringify(layers())===JSON.stringify(before);
                    document.querySelector('[data-slot-redo]')?.click();const redone=JSON.stringify(layers())===JSON.stringify(reordered);
                    document.querySelector('[data-slot-undo]')?.click();const reorderRestored=JSON.stringify(layers())===JSON.stringify(before);
                    document.querySelector('[data-select-card="'+CSS.escape(card.id)+'"]')?.click();
                    const label=document.querySelector('[data-inspector-label]');
                    if(!label)return {ok:false,reason:'missing private label'};
                    label.value='Supporting scene';label.dispatchEvent(new Event('change',{bubbles:true}));
                    const lock=document.querySelector('[data-inspector-action="lock"]');lock?.click();
                    const locked=current()?.classList.contains('is-editor-locked')&&label.disabled
                        &&[...document.querySelectorAll('[data-inspector-action]:not([data-inspector-action="lock"])')].every(button=>button.disabled);
                    lock?.click();document.querySelector('[data-slot-undo]')?.click();
                    const undoLocked=current()?.classList.contains('is-editor-locked');
                    document.querySelector('[data-slot-redo]')?.click();const redoUnlocked=!current()?.classList.contains('is-editor-locked');
                    document.querySelector('[data-inspector-action="lock"]')?.click();
                    const finalCard=current();
                    const expected={source:{kind:finalCard.querySelector('[data-source-kind]').value,
                        packageAsset:finalCard.querySelector('[data-package-asset]')?.value??null,
                        designAsset:finalCard.querySelector('[data-design-asset]')?.value??null},
                        responsive:Object.fromEntries(['desktop','tablet','mobile'].map(device=>[device,{
                            x:finalCard.querySelector('[name$="['+device+'_x]"]').value,
                            y:finalCard.querySelector('[name$="['+device+'_y]"]').value,
                            scale:finalCard.querySelector('[name$="['+device+'_scale]"]').value,
                            layer:finalCard.querySelector('[name$="['+device+'_layer]"]').value,
                            alignment:finalCard.querySelector('[name$="['+device+'_alignment]"]').value,
                            visible:finalCard.querySelector('[name$="['+device+'_visible]"]').value}])),
                        effects:{opacity:finalCard.querySelector('[name$="[opacity]"]').value,
                            brightness:finalCard.querySelector('[name$="[brightness]"]').value,
                            contrast:finalCard.querySelector('[name$="[contrast]"]').value,
                            shadow:finalCard.querySelector('[name$="[shadow]"]').value,
                            glow:finalCard.querySelector('[name$="[glow]"]').value,
                            outline:finalCard.querySelector('[name$="[outline]"]').value,
                            softFade:finalCard.querySelector('[name$="[soft_fade]"]').value}};
                    const visibility=[...document.querySelectorAll('[data-layer-card="'+CSS.escape(reorderCard.id)+'"] span')]
                        .some(node=>/D: (shown|hidden) @/.test(node.textContent)&&/T: (shown|hidden) @/.test(node.textContent)&&/M: (shown|hidden) @/.test(node.textContent));
                    return {ok:onlyDesktop&&undone&&redone&&reorderRestored&&locked&&undoLocked&&redoUnlocked&&visibility,
                        onlyDesktop,undone,redone,reorderRestored,locked,undoLocked,redoUnlocked,visibility,expected};
                })()`);
                check(layerControlProof.ok,
                    'Layer reorder, responsive visibility, private rename, lock and undo/redo controls remain canonical '
                        +JSON.stringify(layerControlProof));
                check(await evaluate(`(()=>{
                    const preview=document.querySelector('[data-studio-preview]');preview.click();
                    const open=document.querySelector('[data-theme-slot-editor]').classList.contains('is-preview-mode')
                        &&preview.getAttribute('aria-pressed')==='true'
                        &&getComputedStyle(document.querySelector('.theme-studio-left')).display==='none'
                        &&getComputedStyle(document.querySelector('.theme-studio-properties')).display==='none';
                    preview.click();
                    return open&&!document.querySelector('[data-theme-slot-editor]').classList.contains('is-preview-mode')
                        &&preview.getAttribute('aria-pressed')==='false';
                })()`),'Private slot preview hides editing sidebars and clearly returns to edit mode');
                check(await evaluate(`(()=>{
                    const card=document.querySelector('[data-slot-role="hero_background"]');
                    const source=card?.querySelector('[data-source-kind]');
                    if(!source||source.value!=='package')return false;
                    source.value='none';source.dispatchEvent(new Event('change',{bubbles:true}));
                    const undo=document.querySelector('[data-slot-undo]');
                    if(undo.disabled)return false;
                    undo.click();
                    return document.querySelector('[data-slot-role="hero_background"] [data-source-kind]').value==='package'
                        &&!document.querySelector('[data-slot-redo]').disabled;
                })()`),'Client undo restores the prior source without submitting the private draft');
                check(await evaluate(`(()=>{
                    const toggle=document.querySelector('[data-toggle-cutouts]');toggle.click();
                    return document.querySelector('[data-theme-slot-editor]').classList.contains('hide-creator-cutouts')
                        &&toggle.getAttribute('aria-pressed')==='true';
                })()`),'Preview-without-cutouts toggle updates visible and accessibility state');
                await evaluate(`(()=>{
                    document.querySelector('[data-slot-role="hero_cutout_primary"] [data-source-kind]').value='none';
                    document.querySelector('#theme-slot-form').requestSubmit();
                    return true;
                })()`);
                await until(async()=>await evaluate(`location.pathname==='/admin/design/theme-slots'&&new URLSearchParams(location.search).get('result')==='saved'`),
                    'Private Design Studio draft did not save and redirect');
                await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)+'&onboarding=creator-images');
                const persisted=await evaluate(`(()=>{
                    const canonical=card=>{
                        const value=suffix=>card.querySelector('[name$="['+suffix+']"]')?.value??null;
                        const sourceKind=card.querySelector('[data-source-kind]')?.value??null;
                        return {source:{kind:sourceKind,packageAsset:card.querySelector('[data-package-asset]')?.value??null,
                            designAsset:card.querySelector('[data-design-asset]')?.value??null},
                            responsive:Object.fromEntries(['desktop','tablet','mobile'].map(device=>[device,{
                                x:value(device+'_x'),y:value(device+'_y'),scale:value(device+'_scale'),
                                layer:value(device+'_layer'),alignment:value(device+'_alignment'),visible:value(device+'_visible')}])),
                            effects:{opacity:value('opacity'),brightness:value('brightness'),contrast:value('contrast'),
                                shadow:value('shadow'),glow:value('glow'),outline:value('outline'),softFade:value('soft_fade')}};
                    };
                    const equal=(left,right)=>JSON.stringify(left)===JSON.stringify(right);
                    const cards=[...document.querySelectorAll('[data-slot-role="section_backgrounds"]')];
                    const assigned=cards.filter(card=>card.querySelector('[data-source-kind]').value!=='none');
                    return {assigned:assigned.length,cards:cards.length,original:assigned[0]?canonical(assigned[0]):null,
                        background:canonical(document.querySelector('[data-slot-role="hero_background"]')),
                        cutout:document.querySelector('[data-slot-role="hero_cutout_primary"] [data-source-kind]').value,
                        demos:[...document.querySelectorAll('[data-slot-type="creator_cutout"][data-demo-preview]')]
                            .filter(card=>card.querySelector('[data-source-kind]').value==='none')
                            .map(card=>({role:card.getAttribute('data-slot-role'),handles:card.querySelectorAll('[data-slot-move],[data-slot-resize]').length})),
                        editor:assigned[0]?{label:assigned[0].querySelector('[data-editor-label]')?.value??'',
                            locked:assigned[0].querySelector('[data-editor-locked]')?.value??''}:null,
                        ok:assigned.length===1&&equal(canonical(assigned[0]),${JSON.stringify(layerControlProof.expected)})
                            &&equal(canonical(document.querySelector('[data-slot-role="hero_background"]')),${JSON.stringify(duplicateProof.heroBackground)})
                            &&assigned[0].querySelector('[data-editor-label]')?.value==='Supporting scene'
                            &&assigned[0].querySelector('[data-editor-locked]')?.value==='1'
                            &&document.querySelector('[data-slot-role="hero_cutout_primary"] [data-source-kind]').value==='none'
                            &&[...document.querySelectorAll('[data-slot-type="creator_cutout"][data-demo-preview]')]
                                .filter(card=>card.querySelector('[data-source-kind]').value==='none')
                                .every(card=>card.querySelectorAll('[data-slot-move],[data-slot-resize]').length===0)};
                })()`);
                check(persisted.ok,
                    'Installed save and reload persists only the canonical original and removes only the deleted assignment '+JSON.stringify(persisted));
                const pageProfiles={home:'editorial',galleries:'catalog',videos:'cinema',about:'editorial',
                    updates:'journal',membership:'comparison',contact:'direct',legal_safety:'policy'};
                for(const [page,profile] of Object.entries(pageProfiles)){
                    await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)+'&page='+encodeURIComponent(page));
                    await until(async()=>await evaluate(`(()=>{
                        const frame=document.querySelector('[data-theme-page-canvas]');
                        return frame?.contentDocument?.querySelector('[data-theme-blueprint="${input.theme}-${page}-v2"]')!==null;
                    })()`),page+' private page canvas did not load its exact signed composition');
                    const pageFacts=await evaluate(`(()=>{
                        const frame=document.querySelector('[data-theme-page-canvas]');const doc=frame?.contentDocument;
                        const root=doc?.querySelector('[data-theme-blueprint="${input.theme}-${page}-v2"]');
                        return {selected:document.querySelector('[data-studio-page-picker]')?.value||'',
                            profile:root?.getAttribute('data-theme-profile')||'',components:doc?.querySelectorAll('[data-theme-component]').length||0,
                            coreNodes:document.querySelectorAll('[data-core-component-node]').length,
                            pageLayers:document.querySelectorAll('[data-layer-role]').length,
                            links:[...document.querySelectorAll('[data-core-component-node] a')].map(link=>link.pathname),
                            noOverflow:doc?doc.documentElement.scrollWidth<=doc.documentElement.clientWidth+1:false};
                    })()`);
                    check(pageFacts.selected===page&&pageFacts.profile===profile&&pageFacts.components>0
                        &&pageFacts.coreNodes>0&&pageFacts.links.every(path=>path.startsWith('/admin/'))&&pageFacts.noOverflow,
                        page+' selector, layer tree and private core composition stay route-scoped '+JSON.stringify(pageFacts));
                    if(process.env.AC_BROWSER_ARTIFACT_DIR&&['videos','membership'].includes(page)){
                        const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
                        mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                        writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                            'adult-core-beta12-theme-page-canvas-'+page+'-desktop.png'),Buffer.from(screenshot.data,'base64'));
                    }
                }
                await visit('/admin/design/theme-slots?theme='+encodeURIComponent(input.theme)+'&page=home&onboarding=creator-images');
                await until(async()=>await evaluate(`document.querySelector('[data-theme-page-canvas]')?.contentDocument?.querySelector('[data-theme-blueprint="${input.theme}-home-v2"]')!==null`),
                    'Home page canvas did not restore after route-scoped page checks');
            }
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                await evaluate(`(()=>{window.scrollTo(0,0);return true})()`);
                await delay(120);
                const framing=await evaluate(`(()=>{
                    const workspace=document.querySelector('[data-theme-slot-editor]');
                    const onboarding=document.querySelector('.theme-creator-onboarding');
                    const topbar=document.querySelector('.theme-studio-topbar');
                    const left=document.querySelector('.theme-studio-left');
                    const canvas=document.querySelector('.theme-slot-main');
                    const properties=document.querySelector('.theme-studio-properties');
                    if(!workspace||!onboarding||!topbar||!left||!canvas||!properties)return null;
                    const wr=workspace.getBoundingClientRect(),or=onboarding.getBoundingClientRect();
                    const tr=topbar.getBoundingClientRect(),lr=left.getBoundingClientRect();
                    const cr=canvas.getBoundingClientRect(),pr=properties.getBoundingClientRect();
                    const box=rect=>({left:rect.left,top:rect.top,right:rect.right,bottom:rect.bottom,width:rect.width,height:rect.height});
                    return {gap:wr.top-or.bottom,topbarOffset:tr.top-wr.top,workspace:box(wr),topbar:box(tr),
                        left:box(lr),canvas:box(cr),properties:box(pr),
                        rowSpread:Math.max(lr.top,cr.top,pr.top)-Math.min(lr.top,cr.top,pr.top),
                        rowGap:Math.min(lr.top,cr.top,pr.top)-tr.bottom};
                })()`);
                check(framing!==null&&framing.gap>=0&&framing.gap<=48&&Math.abs(framing.topbarOffset)<=2,
                    width+'px workspace follows onboarding without a capture-layout gap '+JSON.stringify(framing));
                const panes=['left','canvas','properties'];
                check(panes.every(name=>framing[name].width>0&&framing[name].left>=framing.workspace.left-2
                    &&framing[name].right<=framing.workspace.right+2),
                    width+'px all three panes have positive contained widths '+JSON.stringify(framing));
                if(width===1440)check(framing.rowSpread<=2&&framing.rowGap>=0&&framing.rowGap<=20
                    &&framing.left.right<=framing.canvas.left+2&&framing.canvas.right<=framing.properties.left+2,
                    'Desktop uses three ordered non-overlapping columns beneath the top bar '+JSON.stringify(framing));
                if(width===1200)check(Math.abs(framing.left.top-framing.canvas.top)<=2
                    &&framing.left.right<=framing.canvas.left+2
                    &&framing.properties.top>=Math.max(framing.left.bottom,framing.canvas.bottom)-2,
                    'Compact desktop uses two ordered columns and a non-overlapping full-row properties pane '+JSON.stringify(framing));
                if(width<=820)check(framing.canvas.top>=framing.left.bottom-2
                    &&framing.properties.top>=framing.canvas.bottom-2,
                    width+'px single-column studio preserves left, canvas, properties order without overlap '+JSON.stringify(framing));
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                const label=width===1440?'desktop':(width===1200?'compact':(width===820?'tablet':'mobile'));
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-theme-slot-studio-'+label+'.png'),Buffer.from(screenshot.data,'base64'));
                await evaluate(`(()=>{document.querySelector('[data-theme-slot-editor]').scrollIntoView({block:'start'});return true})()`);
                await delay(120);
                const workspaceScreenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-theme-slot-workspace-'+label+'.png'),Buffer.from(workspaceScreenshot.data,'base64'));
            }
        }
        for(const [device,width,height] of [['desktop',1440,1000],['mobile',390,844]]){
            await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
            await visit('/p/videos?edit=1');
            // Keep the same readiness assertion; report redacted DOM state if it fails.
            let liveThemeReadiness;
            try {
                await until(async()=>{
                    liveThemeReadiness=await evaluate(`({
                        editor:!!document.querySelector('[data-live-page-editor]'),
                        tree:!!document.querySelector('[data-live-theme-layer-tree]'),
                        layerButtons:document.querySelectorAll('[data-live-theme-layer-tree] button').length,
                        customization:!!document.querySelector('[data-live-theme-customization]'),
                        inspector:!!document.querySelector('[data-live-theme-inspector]'),
                        artwork:document.querySelectorAll('[data-theme-role][data-canvas-slot-index]').length,
                        historyUnavailable:!!document.querySelector('[data-live-layout-history-unavailable]'),
                        maintenance:document.title.includes('Temporarily unavailable')
                    })`);
                    return liveThemeReadiness.layerButtons>0&&liveThemeReadiness.customization&&liveThemeReadiness.inspector;
                },device+' installed live theme editor did not become ready');
            } catch(error) {
                throw Error(device+' installed live theme editor readiness '+JSON.stringify(liveThemeReadiness),{cause:error});
            }
            const liveTheme=await evaluate(`(()=>{
                const field=document.querySelector('[data-live-theme-customization]');
                const background=document.querySelector('[data-theme-role="section_backgrounds"][data-canvas-slot-index]');
                const before=field?.value||'';
                document.querySelector('[data-live-workspace-tab="themes"]')?.click();background?.click();
                const inspector=document.querySelector('[data-live-theme-inspector]');
                const unlock=[...inspector?.querySelectorAll('button')||[]].find(button=>button.textContent==='Unlock layer');
                unlock?.click();
                const position=[...inspector?.querySelectorAll('label')||[]].find(label=>label.firstChild?.textContent==='Horizontal position (%)')?.querySelector('input');
                if(!field||!background||!position||inspector.hidden)return {passed:false,ready:false};
                position.value=String(Math.min(200,Number(position.value)+1));position.dispatchEvent(new Event('change',{bubbles:true}));
                const changed=field.value!==before&&background.classList.contains('live-theme-selected')
                    &&document.querySelector('[data-live-theme-save]')?.disabled===false;
                document.querySelector('[data-live-theme-undo]')?.click();
                if(unlock)document.querySelector('[data-live-theme-undo]')?.click();
                const restored=field.value===before&&document.querySelector('[data-live-theme-save]')?.disabled===true;
                const parent=background.closest('.theme-v2-section-art,.theme-public-scene');
                return {passed:changed&&restored&&parent?.getAttribute('aria-hidden')===null,
                    ready:true,changed,restored,unlocked:!!unlock,
                    accessible:parent?.getAttribute('aria-hidden')===null};
            })()`);
            check(liveTheme.passed,device+' installed live editor directly edits the real m40 theme layer '+JSON.stringify(liveTheme));
            const contextFacts=await evaluate(`(()=>{
                const q=s=>document.querySelector(s),layout=q('[data-live-layout-json]'),theme=q('[data-live-theme-customization]');
                const background=q('[data-theme-role="section_backgrounds"][data-canvas-slot-index]');
                const undo=q('[data-live-undo]'),redo=q('[data-live-redo]');
                if(!layout||!theme||!background||!undo||!redo)return {setup:false};
                const originalLayout=layout.value,originalTheme=theme.value;
                background.click();
                const themeContext=undo.dataset.liveHistoryContext==='theme'&&undo.textContent==='Undo artwork';
                const inspector=q('[data-live-theme-inspector]');
                const unlock=[...inspector.querySelectorAll('button')].find(button=>button.textContent==='Unlock layer');
                unlock?.click();
                const position=[...inspector.querySelectorAll('label')].find(label=>label.firstChild?.textContent==='Horizontal position (%)')?.querySelector('input');
                if(!position||position.disabled)return {setup:false};
                const before=theme.value;
                position.value=String(Number(position.value)===200?199:Number(position.value)+1);
                position.dispatchEvent(new Event('change',{bubbles:true}));
                const modified=theme.value,changed=modified!==before&&!undo.disabled;
                undo.click();
                const undid=theme.value===before&&layout.value===originalLayout&&!redo.disabled;
                redo.click();
                const redid=theme.value===modified&&layout.value===originalLayout;
                undo.click();if(unlock)undo.click();
                const themeRestored=theme.value===originalTheme;
                q('[data-live-add-columns="1"]').click();
                const layoutContext=undo.dataset.liveHistoryContext==='layout'&&undo.textContent==='Undo layout'&&layout.value!==originalLayout;
                undo.click();
                const layoutRestored=layout.value===originalLayout&&theme.value===originalTheme;
                background.click();
                return {setup:true,themeContext,changed,undid,redid,themeRestored,layoutContext,layoutRestored};
            })()`);
            check(contextFacts.setup&&contextFacts.themeContext&&contextFacts.changed&&contextFacts.undid&&contextFacts.redid
                &&contextFacts.themeRestored&&contextFacts.layoutContext&&contextFacts.layoutRestored,
                device+' toolbar history follows selected artwork or layout without crossing draft boundaries '+JSON.stringify(contextFacts));
            const chronologicalFacts=await evaluate(`(()=>{
                const q=s=>document.querySelector(s),layout=q('[data-live-layout-json]'),theme=q('[data-live-theme-customization]');
                const toggle=q('[data-live-chronological-history]'),undo=q('[data-live-undo]'),redo=q('[data-live-redo]');
                const background=q('[data-theme-role="section_backgrounds"][data-canvas-slot-index]');
                if(!layout||!theme||!toggle||!undo||!redo||!background)return {setup:false};
                const originalLayout=layout.value,originalTheme=theme.value;
                background.click();
                const inspector=q('[data-live-theme-inspector]');
                const unlock=[...inspector.querySelectorAll('button')].find(button=>button.textContent==='Unlock layer');
                unlock?.click();const beforeTheme=theme.value;
                const position=[...inspector.querySelectorAll('label')].find(label=>label.firstChild?.textContent==='Horizontal position (%)')?.querySelector('input');
                if(!position||position.disabled)return {setup:false};
                position.value=String(Number(position.value)===200?199:Number(position.value)+1);
                position.dispatchEvent(new Event('change',{bubbles:true}));const changedTheme=theme.value;
                q('[data-live-add-columns="1"]').click();const changedLayout=layout.value;
                background.click();toggle.checked=true;toggle.dispatchEvent(new Event('change',{bubbles:true}));
                const nextLayout=undo.dataset.liveHistoryContext==='layout'&&!undo.disabled;
                undo.click();const layoutFirst=layout.value===originalLayout&&theme.value===changedTheme&&undo.dataset.liveHistoryContext==='theme';
                undo.click();const themeSecond=theme.value===beforeTheme&&layout.value===originalLayout&&redo.dataset.liveHistoryContext==='theme';
                redo.click();const themeRedo=theme.value===changedTheme&&layout.value===originalLayout&&redo.dataset.liveHistoryContext==='layout';
                redo.click();const layoutRedo=layout.value===changedLayout&&theme.value===changedTheme;
                undo.click();undo.click();if(unlock)undo.click();
                const restored=layout.value===originalLayout&&theme.value===originalTheme;
                q('[data-live-add-columns="1"]').click();
                const redoCleared=redo.disabled&&q('[data-live-theme-redo]').disabled;
                undo.click();toggle.checked=false;toggle.dispatchEvent(new Event('change',{bubbles:true}));background.click();
                return {setup:true,nextLayout,layoutFirst,themeSecond,themeRedo,layoutRedo,restored,redoCleared,final:layout.value===originalLayout&&theme.value===originalTheme};
            })()`);
            check(chronologicalFacts.setup&&chronologicalFacts.nextLayout&&chronologicalFacts.layoutFirst&&chronologicalFacts.themeSecond
                &&chronologicalFacts.themeRedo&&chronologicalFacts.layoutRedo&&chronologicalFacts.restored&&chronologicalFacts.redoCleared&&chronologicalFacts.final,
                device+' chronological history follows actual cross-context edit order and invalidates redo after new changes '+JSON.stringify(chronologicalFacts));
            const stackFacts=await evaluate(`(()=>{
                const q=s=>document.querySelector(s), field=q('[data-live-theme-customization]');
                const tree=q('[data-live-theme-unified-layer-tree]'),layout=q('[data-live-layout-json]');
                const inspector=q('[data-live-theme-inspector]');
                const original=field?.value,layoutBefore=layout?.value;
                if(!tree||!inspector||!original)return {setup:false};
                q('[data-live-workspace-tab="layers"]').click();
                if(matchMedia('(max-width: 760px)').matches&&!document.body.classList.contains('live-editor-mobile-layers'))
                    q('[data-live-mobile-panel="layers"]').click();
                const selected=()=>tree.querySelector('[data-live-theme-layer-action="select"][aria-pressed="true"]');
                if(!selected())return {setup:false};
                const key=selected().dataset.liveThemeLayerKey;
                const find=kind=>[...tree.querySelectorAll('[data-live-theme-layer-key]')].find(node=>node.dataset.liveThemeLayerKey===key&&node.dataset.liveThemeLayerAction===kind);
                const unlock=[...inspector.querySelectorAll('button')].find(button=>button.textContent==='Unlock layer');
                const lockedSafe=!unlock||(find('forward')?.disabled&&find('backward')?.disabled);
                unlock?.click();
                const layer=()=>[...inspector.querySelectorAll('label')].find(label=>label.firstChild?.textContent==='Layer order')?.querySelector('input');
                const before=Number(layer()?.value);
                const delta=find('forward')?.disabled?-1:1,kind=delta===1?'forward':'backward';
                if(!find(kind)||find(kind).disabled||!Number.isInteger(before))return {setup:false,lockedSafe};
                find(kind).click();
                const changed=Number(layer()?.value)===before+delta&&field.value!==original;
                const focus=document.activeElement?.dataset.liveThemeLayerKey===key;
                find('select').dispatchEvent(new KeyboardEvent('keydown',{key:delta===1?'ArrowDown':'ArrowUp',altKey:true,bubbles:true,cancelable:true}));
                const keyboard=Number(layer()?.value)===before;
                q('[data-live-theme-undo]').click();q('[data-live-theme-undo]').click();
                if(unlock)q('[data-live-theme-undo]').click();
                q('[data-live-workspace-tab="themes"]').click();
                if(matchMedia('(max-width: 760px)').matches&&!document.body.classList.contains('live-editor-mobile-inspector'))
                    q('[data-live-mobile-panel="inspector"]').click();
                return {setup:true,lockedSafe,changed,focus,keyboard,restored:field.value===original,layoutUnchanged:layout?.value===layoutBefore};
            })()`);
            check(stackFacts.setup&&stackFacts.lockedSafe&&stackFacts.changed&&stackFacts.focus&&stackFacts.keyboard&&stackFacts.restored&&stackFacts.layoutUnchanged,
                device+' unified Layers artwork ordering preserves separate layout history, lock rules and keyboard focus '+JSON.stringify(stackFacts));
            const handleEvidence=await evaluate(`(()=>{
                const handles=[...document.querySelectorAll('.live-theme-handle')];
                const shown=handles.filter(handle=>getComputedStyle(handle).display!=='none');
                const toolbar=document.querySelector('.live-editor-toolbar').getBoundingClientRect();
                const layers=document.querySelector('.live-editor-layers').getBoundingClientRect();
                const inspector=document.querySelector('.live-editor-inspector').getBoundingClientRect();
                const left=Math.max(0,layers.width?layers.right:0);
                const right=Math.min(document.documentElement.clientWidth,inspector.width?inspector.left:document.documentElement.clientWidth);
                return {count:handles.length,visible:shown.length,within:shown.every(handle=>{
                    const rect=handle.getBoundingClientRect();
                    return rect.left>=left-1&&rect.right<=right+1&&rect.top>=toolbar.bottom-1
                        &&rect.bottom<=document.documentElement.clientHeight+1;
                })};
            })()`);
            check(handleEvidence.count===2&&handleEvidence.within
                &&(!(liveTheme.unlocked||device==='mobile')||handleEvidence.visible===0),
                device+' installed artwork handles remain outside editor chrome and hidden when locked or obstructed '+JSON.stringify(handleEvidence));
            if(device==='desktop'){
                const alignment=await evaluate(`(()=>{
                    const q=s=>document.querySelector(s),field=q('[data-live-theme-customization]'),layout=q('[data-live-layout-json]');
                    const ref=q('[data-theme-role="section_backgrounds"][data-canvas-slot-index]'),inspector=q('[data-live-theme-inspector]');
                    if(!ref||!field||!layout||!inspector)return {setup:false};
                    const original=field.value,layoutBefore=layout.value;
                    ref.click();const unlock=[...inspector.querySelectorAll('button')].find(b=>b.textContent==='Unlock layer');unlock?.click();
                    const handle=q('.live-theme-move-handle'),stage=ref.closest('.theme-v2-section-art,.theme-public-scene,.site-main');
                    if(!handle||!stage)return {setup:false};
                    const before=field.value,rect=stage.getBoundingClientRect(),x=parseFloat(ref.style.left),y=parseFloat(ref.style.top);
                    const pos=handle.getBoundingClientRect(),startX=pos.left+pos.width/2,startY=pos.top+pos.height/2;
                    const fire=(target,type,px,py,altKey=false)=>target.dispatchEvent(new PointerEvent(type,{bubbles:true,cancelable:true,pointerId:74,button:0,buttons:type==='pointerup'?0:1,clientX:px,clientY:py,altKey}));
                    const dx=(26-x)*rect.width/100,dy=(49-y)*rect.height/100;
                    fire(handle,'pointerdown',startX,startY);fire(document,'pointermove',startX+dx,startY+dy);
                    const snapped=parseFloat(ref.style.left)===25&&parseFloat(ref.style.top)===50&&!!q('.live-theme-alignment-guide.is-x')&&!!q('.live-theme-alignment-guide.is-y');
                    const feedback=q('.live-theme-alignment-feedback')?.textContent==='X 25% · Y 50%';
                    fire(document,'pointerup',startX+dx,startY+dy);
                    const cleanup=!q('.live-theme-alignment-guide')&&!q('.live-theme-alignment-feedback');
                    q('[data-live-theme-undo]').click();const undo=field.value===before;
                    fire(handle,'pointerdown',startX,startY);fire(document,'pointermove',startX+dx,startY+dy,true);
                    const exact=parseFloat(ref.style.left)===26&&parseFloat(ref.style.top)===49&&!q('.live-theme-alignment-guide');
                    fire(document,'pointercancel',startX+dx,startY+dy,true);
                    const cancel=field.value===before&&!q('.live-theme-alignment-feedback');
                    if(unlock)q('[data-live-theme-undo]').click();
                    return {setup:true,snapped,feedback,cleanup,undo,exact,cancel,restored:field.value===original,layoutUnchanged:layout.value===layoutBefore};
                })()`);
                check(Object.values(alignment).every(Boolean),'Live artwork snaps to bounded anchors, supports Alt bypass and cancels cleanly '+JSON.stringify(alignment));
            }
            if(device==='mobile')check(await evaluate(`(()=>{
                return document.body.classList.contains('live-editor-mobile-inspector')
                    &&!document.body.classList.contains('live-editor-mobile-layers')
                    &&document.querySelector('[data-live-mobile-panel="inspector"]')?.getAttribute('aria-pressed')==='true';
            })()`),'Selecting real theme artwork opens the mobile Properties drawer');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                if(device==='mobile'){
                    check(await evaluate(`(()=>{
                        document.querySelector('[data-live-mobile-panel="layers"]')?.click();
                        return document.body.classList.contains('live-editor-mobile-layers')
                            &&!document.body.classList.contains('live-editor-mobile-inspector');
                    })()`),'Installed theme editor opens only the mobile Layers drawer');
                    await waitForLiveThemeDrawer('layers');
                    check(await evaluate(`[...document.querySelectorAll('.live-theme-handle')].length===2
                        &&[...document.querySelectorAll('.live-theme-handle')].every(handle=>getComputedStyle(handle).display==='none')`),
                        'Open mobile drawer suppresses canvas manipulation handles');
                }
                const layersShot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-live-theme-editor-'+input.theme+'-'+device+'-layers.png'),Buffer.from(layersShot.data,'base64'));
                if(device==='mobile'){
                    check(await evaluate(`(()=>{
                        document.querySelector('[data-live-mobile-panel="inspector"]')?.click();
                        return document.body.classList.contains('live-editor-mobile-inspector')
                            &&!document.body.classList.contains('live-editor-mobile-layers');
                    })()`),'Installed theme editor opens only the mobile Properties drawer');
                    await waitForLiveThemeDrawer('inspector');
                    check(await evaluate(`[...document.querySelectorAll('.live-theme-handle')].length===2
                        &&[...document.querySelectorAll('.live-theme-handle')].every(handle=>getComputedStyle(handle).display==='none')`),
                        'Open mobile drawer suppresses canvas manipulation handles');
                }
                const propertiesShot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-live-theme-editor-'+input.theme+'-'+device+'-properties.png'),Buffer.from(propertiesShot.data,'base64'));
            }
        }
        console.log('Beta.12 installed private theme-slot studio: '+checks+' checks.');
    }else if(input.mode==='theme-creator-wizard'){
        for(const [device,width,height] of [['desktop',1440,1050],['tablet',900,1000],['mobile',390,844]]){
            await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
            await visit(input.wizardPath);
            await until(async()=>await evaluate('[...document.querySelectorAll("[data-wizard-static-preview] img")].every(image=>image.complete&&image.naturalWidth>0)'),
                device+' creator wizard previews did not decode');
            const facts=await evaluate(`(()=>{
                const previews=[...document.querySelectorAll('[data-wizard-static-preview]')];
                const images=previews.map(card=>{
                    const image=card.querySelector('[data-wizard-image]');
                    const stage=card.querySelector('.theme-slot-thumb');
                    const imageRect=image.getBoundingClientRect(),stageRect=stage.getBoundingClientRect();
                    const canvas=document.createElement('canvas');
                    canvas.width=image.naturalWidth;canvas.height=image.naturalHeight;
                    const context=canvas.getContext('2d',{willReadFrequently:true});
                    context.drawImage(image,0,0);
                    const pixels=context.getImageData(0,0,canvas.width,canvas.height).data;
                    let transparent=0,nontransparent=0,opaque=0,colorful=0;
                    for(let index=0;index<pixels.length;index+=4){
                        const alpha=pixels[index+3];
                        if(alpha===0){transparent++;continue;}
                        nontransparent++;
                        if(alpha===255)opaque++;
                        if(Math.max(pixels[index],pixels[index+1],pixels[index+2])
                            -Math.min(pixels[index],pixels[index+1],pixels[index+2])>=40)colorful++;
                    }
                    const intersectionWidth=Math.max(0,Math.min(imageRect.right,stageRect.right)
                        -Math.max(imageRect.left,stageRect.left));
                    const intersectionHeight=Math.max(0,Math.min(imageRect.bottom,stageRect.bottom)
                        -Math.max(imageRect.top,stageRect.top));
                    const style=getComputedStyle(image);
                    return {naturalWidth:image.naturalWidth,naturalHeight:image.naturalHeight,
                        renderedWidth:imageRect.width,renderedHeight:imageRect.height,
                        intersectionArea:intersectionWidth*intersectionHeight,
                        transparent,nontransparent,opaque,colorful,
                        displayed:style.display!=='none'&&style.visibility==='visible'&&Number(style.opacity)>0};
                });
                return {
                    heading:document.querySelector('main h1')?.textContent,
                    current:document.querySelector('.creator-wizard-progress [aria-current="step"]')?.textContent.trim(),
                    steps:document.querySelectorAll('.creator-wizard-progress li').length,
                    previews:previews.length,images,
                    devices:[...document.querySelectorAll('[data-wizard-static-preview] h5')].map(node=>node.textContent.trim()),
                    demos:[...document.images].some(image=>/demo-|demo-creator/.test(image.getAttribute('src')||'')),
                    saveButtons:[...document.querySelectorAll('button')].filter(button=>/Save private creator-image draft/.test(button.textContent)).length,
                    labelled:[...document.querySelectorAll('input:not([type=hidden]),select')].every(field=>field.labels?.length),
                    noOverflow:document.documentElement.scrollWidth<=innerWidth+1
                };
            })()`);
            check(facts.heading==='Replace Creator Images'&&facts.current.includes('Preview')&&facts.steps===5,
                device+' wizard exposes the five-step server workflow at private preview');
            check(facts.previews===6&&['Desktop','Tablet','Mobile'].every(label=>facts.devices.includes(label))&&!facts.demos,
                device+' wizard previews both assigned cutouts at every breakpoint without demo assets');
            check(facts.images.length===6&&facts.images.every(image=>image.naturalWidth===16&&image.naturalHeight===16
                &&image.renderedWidth>20&&image.renderedHeight>20&&image.intersectionArea>400
                &&image.transparent>0&&image.nontransparent>0&&image.opaque>0&&image.colorful>0&&image.displayed),
                device+' wizard panes visibly compose decoded RGBA pixels within each preview stage');
            check(facts.saveButtons===0&&facts.labelled&&facts.noOverflow,
                device+' preview has labelled controls, no premature save and no document overflow');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-creator-batch-wizard-'+device+'.png'),Buffer.from(screenshot.data,'base64'));
            }
        }
        console.log('Beta.12 installed creator batch wizard: '+checks+' checks.');
    }else if(input.mode==='content-library'){
        for(const width of [320,1280]){
            await send('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:false});
            await visit('/admin/content');
            const facts=await evaluate(`(()=>{
                const main=document.querySelector('main#main-content');
                const fields=[...main.querySelectorAll('input:not([type=hidden]),select')];
                return {heading:main.querySelector('h1')?.textContent,
                    cards:main.querySelectorAll('.content-library-card').length,
                    filters:main.querySelectorAll('.content-library-filters select').length,
                    labelled:fields.every(field=>field.labels?.length),
                    noOverflow:document.documentElement.scrollWidth<=innerWidth+1,
                    scheduleForms:main.querySelectorAll('form[method=post] input[name=action]').length,
                    calendar:!!main.querySelector('.content-publication-calendar'),
                    secrets:main.innerText.includes('private_storage_key')||main.innerText.includes('input_key')};
            })()`);
            check(facts.heading==='Content library'&&facts.cards>0&&facts.cards<=24,
                width+'px installed bounded content catalog');
            check(facts.filters>=4&&facts.labelled&&facts.scheduleForms>0&&facts.calendar&&!facts.secrets,
                width+'px labelled scheduling controls without private keys');
            check(facts.noOverflow,width+'px content library has no document overflow');
            await evaluate('document.querySelector(".skip-link").focus()');
            check(await evaluate('document.activeElement===document.querySelector(".skip-link")'),
                width+'px content library skip link focus');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta10-content-library-'+(width===320?'mobile':'desktop')+'.png'),Buffer.from(screenshot.data,'base64'));
            }
        }
        console.log('Beta.10 disposable installed content-library Chromium: '+checks+' checks.');
    }else if(input.mode==='brand-styles'){
        await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
        await visit('/admin/design?brand_styles=1&result=brand-style-applied');
        const brandStyles=await evaluate(`(()=>({
            cards:document.querySelectorAll('.brand-style-card').length,
            forms:[...document.querySelectorAll('.brand-style-apply')].every(form=>!form.checkValidity()),
            colors:new Set([...document.querySelectorAll('.brand-style-preview')].map(node=>getComputedStyle(node).backgroundColor)).size,
            status:document.body.innerText.includes('Recipe copied to both private style drafts'),
            boundary:document.body.innerText.includes('Published snapshots remain independent'),
            noOverflow:document.documentElement.scrollWidth<=innerWidth+1
        }))()`);
        check(brandStyles.cards===4&&brandStyles.forms&&brandStyles.colors===4
            &&brandStyles.status&&brandStyles.boundary&&brandStyles.noOverflow,
            'Installed coordinated brand style workspace is complete and private');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
            mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
            writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta7-brand-styles-installed.png'),Buffer.from(screenshot.data,'base64'));
        }
        console.log('Installed coordinated brand style workspace: '+checks+' checks.');
    }else if(input.mode==='playback'){
        if(!/^\/members\/library\/[1-9][0-9]{0,17}$/.test(input.gallery)||!Number.isSafeInteger(input.asset)||input.asset<1)
            throw Error('Invalid synthetic gallery fixture');
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:false});
        // Hold subsequent real segment requests at the browser network boundary.
        // Release them unchanged after the disposable SQL consent withdrawal.
        // No fake HTTP responses or injected production endpoint.
        const held=[],denials=[],segments=[];
        let released=false,interceptionError=null;
        const assetPrefix=input.origin+'/video/'+input.asset+'/';
        ws.addEventListener('message',event=>{
            const msg=JSON.parse(event.data);
            if(msg.method==='Network.responseReceived'&&msg.params.response.url.startsWith(assetPrefix)
                &&msg.params.response.status===404)denials.push(msg.params.response.url);
            if(msg.method!=='Fetch.requestPaused')return;
            const {requestId,request}=msg.params;
            if(!request.url.startsWith(assetPrefix)||!request.url.endsWith('.ts')){
                send('Fetch.continueRequest',{requestId}).catch(e=>{interceptionError=e;});return;
            }
            segments.push(request.url);
            if(segments.length===1||released){
                send('Fetch.continueRequest',{requestId}).catch(e=>{interceptionError=e;});
            }else held.push(requestId);
        });
        await send('Network.setCacheDisabled',{cacheDisabled:true});
        await send('Fetch.enable',{patterns:[{urlPattern:assetPrefix+'*.ts',requestStage:'Request'}]});
        await visit(input.gallery);
        check(segments.length===0,'No segment requested before explicit preparation');
        const state=await evaluate(`(()=>{
            const figure=document.querySelector('[data-private-hls]');
            const video=figure?.querySelector('video'),button=figure?.querySelector('button');
            return {path:figure?.dataset.privateHls,enabled:!!button&&!button.disabled,source:video?.hasAttribute('src'),
                sourceChild:!!video?.querySelector('source'),overflow:document.documentElement.scrollWidth>innerWidth+1};
        })()`);
        check(state.path==='/video/'+input.asset+'/master.m3u8'&&state.enabled&&!state.source&&!state.sourceChild&&!state.overflow,
            'Installed gallery renders responsive explicit preparation control without automatic source');
        await evaluate(`(()=>{
            const figure=document.querySelector('[data-private-hls]');
            const video=figure.querySelector('video'),button=figure.querySelector('button');
            video.muted=true;button.focus();button.click();
        })()`);
        await until(async()=>await evaluate(`document.querySelector('[data-private-hls] [role=status]').textContent.startsWith('Video ready')`),
            'Installed authenticated HLS player did not become ready');
        check(await evaluate('document.activeElement===document.querySelector("[data-private-hls] video")'),'Preparation moves focus to video');
        check(await evaluate(`document.querySelector('[data-private-hls] video').play().then(()=>true,()=>false)`),'Installed video play accepted');
        await until(async()=>await evaluate(`(()=>{
            const video=document.querySelector('[data-private-hls] video');
            return video.currentTime>0.5&&video.videoWidth===320;
        })()`),'Installed authorized synthetic video did not decode');
        checks++;
        await until(()=>{if(interceptionError)throw interceptionError;return held.length>0;},'Subsequent segment was not requested');
        check(await evaluate('!document.querySelector("[data-private-hls] video").paused'),'Playback active before consent withdrawal');
        const revoke=spawnSync('php',['tests/gate8_pro_pattern_fixture.php','revoke'],{timeout:30000,encoding:'utf8'});
        check(revoke.status===0,'Disposable CLI consent withdrawal committed');
        released=true;
        await Promise.all(held.splice(0).map(requestId=>send('Fetch.continueRequest',{requestId})));
        await until(async()=>{
            if(interceptionError)throw interceptionError;
            return await evaluate(`(()=>{
                const figure=document.querySelector('[data-private-hls]'),video=figure.querySelector('video');
                return figure.querySelector('[role=status]').textContent.startsWith('Private video unavailable')
                    &&video.paused&&!video.hasAttribute('src')&&!video.querySelector('source');
            })()`);
        },'Player did not stop and clear source after real authorization denial');
        await until(()=>denials.some(url=>url.endsWith('.ts')),'Missing actual HTTP 404 segment denial');
        checks+=2;
        await send('Fetch.disable');
        console.log('Gate 8 installed Pro Chromium HLS live consent revocation: '+checks+' checks.');
    }else if(input.mode==='addon-configuration'){
        await send('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
        await visit('/admin/packages/configure?id='+encodeURIComponent(input.addon));
        const configuration=await evaluate(`(()=>({
            heading:document.body.innerText.includes('ADD-ON CONFIGURATION'),
            steps:document.querySelectorAll('.package-config-step').length,
            setting:document.querySelector('[name="settings[display_mode]"]')?.value,
            secret:!!document.querySelector('input[type=password],textarea,[name*=secret],[name*=url]'),
            exact:!!document.querySelector('[name=manifest_sha256][value]')&&!!document.querySelector('[name=settings_revision][value]'),
            saved:document.body.innerText.includes('Current configuration is saved.'),
            noOverflow:document.documentElement.scrollWidth<=innerWidth+1
        }))()`);
        check(configuration.heading&&configuration.steps===3&&configuration.setting==='Detailed'
            &&!configuration.secret&&configuration.exact&&configuration.saved&&configuration.noOverflow,
            'Installed signed add-on configuration workspace is complete and responsive');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
            mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
            writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta7-addon-configuration.png'),Buffer.from(screenshot.data,'base64'));
        }
        console.log('Installed signed add-on configuration: '+checks+' checks.');
    }else if(input.mode==='member-history'){
        for(const width of [390,1280]){
            await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
            await visit('/members/history');
            const facts=await evaluate(`(()=>{
                const main=document.querySelector('main#main-content');
                const controls=[...main.querySelectorAll('.viewing-history-controls button')];
                return {heading:main?.querySelector('h1')?.textContent,
                    section:main?.querySelector('#viewing-history-title')?.textContent,
                    items:main?.querySelectorAll('.viewing-history-list>li').length||0,
                    controls:controls.map(node=>node.textContent.trim()),
                    labelled:controls.every(node=>node.textContent.trim().length>0),
                    noOverflow:document.documentElement.scrollWidth<=innerWidth+1,
                    privateTerms:/private_storage_key|input_key|provider/i.test(main?.innerText||'')};
            })()`);
            const label=width+'px viewing history';
            check(facts.heading==='Viewing history'&&facts.section==='Viewing history and privacy'
                &&facts.items===1,label+' authorized recent item');
            check(facts.labelled&&facts.controls.includes('Clear viewing history')
                &&facts.controls.includes('Turn off and clear')&&!facts.privateTerms,
                label+' explicit keyboard controls without private storage metadata');
            check(facts.noOverflow,label+' has no document overflow');
            await evaluate('document.querySelector(".skip-link").focus()');
            check(await evaluate('document.activeElement===document.querySelector(".skip-link")'),
                label+' skip link focus');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-viewing-history-'+(width===390?'mobile':'desktop')+'.png'),
                    Buffer.from(screenshot.data,'base64'));
            }
        }
        console.log('Beta.12 disposable member viewing history: '+checks+' checks.');
    }else if(input.mode==='member-notifications'){
        for(const width of [390,1280]){
            await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
            await visit('/members/notifications');
            const view=await evaluate(`(()=>( {
                heading:document.querySelector('main#main-content h1')?.textContent,
                preference:document.querySelector('[name="new_content"]')?.checked,
                labelled:document.querySelector('[name="new_content"]')?.labels?.[0]?.textContent.trim(),
                notice:document.querySelector('.member-library a')?.textContent.trim(),
                guarded:document.querySelector('.member-library a')?.getAttribute('href'),
                emailFields:document.querySelectorAll('input[type="email"],input[name*="push"],input[name*="provider"]').length,
                mark:!!document.querySelector('[name="action"][value="mark_read"]'),
                noOverflow:document.documentElement.scrollWidth<=innerWidth+1
            }))()`);
            const label=width+'px member notifications';
            check(view.heading==='Notification preferences'&&view.preference===true
                &&view.labelled.includes('Show on-site notices')&&view.mark&&view.emailFields===0,
                label+' explicit private opt-in controls without external delivery fields');
            check(view.notice==='Fresh <notification> fixture'
                &&/^\/members\/library\/[1-9][0-9]{0,17}$/.test(view.guarded)&&view.noOverflow,
                label+' authorized escaped notice and guarded gallery navigation');
            await evaluate(`document.querySelector('[name="new_content"]').focus()`);
            await send('Input.dispatchKeyEvent',{type:'keyDown',key:' ',code:'Space'});
            await send('Input.dispatchKeyEvent',{type:'keyUp',key:' ',code:'Space'});
            check(await evaluate(`document.querySelector('[name="new_content"]').checked===false`),
                label+' keyboard can disable the preference control');
            await send('Input.dispatchKeyEvent',{type:'keyDown',key:' ',code:'Space'});
            await send('Input.dispatchKeyEvent',{type:'keyUp',key:' ',code:'Space'});
            check(await evaluate(`document.querySelector('[name="new_content"]').checked===true`),
                label+' keyboard can restore the preference control');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-member-notifications-'+(width===390?'mobile':'desktop')+'.png'),
                    Buffer.from(screenshot.data,'base64'));
            }
        }
        console.log('Gate 8 installed member notifications: '+checks+' checks across mobile and desktop.');
    }else if(input.mode==='member-library'){
        await visit('/members/saved');
        check(await evaluate(`!!document.querySelector('#collection-name')
            &&document.querySelector('form[action="/members/saved"] input[name="csrf"]')?.value.length===64`),
            'Installed saved-content page exposes labelled CSRF-bound collection form');
        await evaluate(`(()=>{const input=document.querySelector('#collection-name');input.value='Browser keyboard list';input.focus();return document.activeElement===input;})()`);
        check(await evaluate(`document.activeElement===document.querySelector('#collection-name')`),
            'Installed collection name accepts keyboard focus');
        await evaluate(`document.querySelector('#collection-name').form.requestSubmit()`);
        await until(async()=>{
            try{return await evaluate(`location.pathname==='/members/saved'&&location.search.includes('result=updated')`);}
            catch{return false;}
        },'Installed collection form did not navigate');
        check(await evaluate(`document.body.innerText.includes('Browser keyboard list')
            &&document.body.innerText.includes('Your private saved-content list was updated.')`),
            'Installed browser collection mutation persisted after navigation');
        for(const width of [390,1280]){
            await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
            await visit('/members/library?q=HTTP%20authorized%20page&access=members');
            const first=await evaluate(`(()=>{
                const main=document.querySelector('main#main-content');
                const query=main?.querySelector('#member-library-query');
                const access=main?.querySelector('#member-library-access');
                return {heading:main?.querySelector('h1')?.textContent,
                    role:main?.querySelector('.member-library-search')?.getAttribute('role'),
                    query:query?.value,queryLabel:query?.labels?.[0]?.textContent.trim(),
                    access:access?.value,accessLabel:access?.labels?.[0]?.textContent.trim(),
                    cards:main?.querySelectorAll('.member-library>li').length||0,
                    saveButtons:main?.querySelectorAll('.member-save-controls button').length||0,
                    saveSelects:main?.querySelectorAll('.member-save-controls select[aria-label="Choose a saved collection"]').length||0,
                    text:main?.innerText||'',
                    older:main?.querySelector('.pagination a[href*="before="]')?.getAttribute('href'),
                    noOverflow:document.documentElement.scrollWidth<=innerWidth+1};
            })()`);
            const label=width+'px member library';
            check(first.heading==='Private member library'&&first.role==='search'
                &&first.query==='HTTP authorized page'&&first.queryLabel==='Search by title'
                &&first.access==='members'&&first.accessLabel==='Access type',label+' labelled discovery controls');
            check(first.cards===24&&first.text.includes('HTTP authorized page 29')
                &&first.text.includes('HTTP authorized page 06')
                &&!first.text.includes('HTTP unauthorized noise')&&first.saveButtons>=48
                &&first.saveSelects===24&&first.noOverflow,
                label+' authorized results without unavailable metadata');
            check(typeof first.older==='string'&&first.older.includes('q=HTTP%20authorized%20page')
                &&first.older.includes('access=members')&&first.older.includes('before='),
                label+' continuation retains discovery state');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-member-library-'+(width===390?'mobile':'desktop')+'.png'),
                    Buffer.from(screenshot.data,'base64'));
            }
            await visit('/members/saved');
            check(await evaluate(`document.body.innerText.includes('Approved local fixture album')
                &&document.body.innerText.includes('HTTP saved list')
                &&document.body.innerText.includes('Browser keyboard list')
                &&document.documentElement.scrollWidth<=innerWidth+1
                &&!!document.querySelector('.member-saved-items button')`),
                label+' saved page is private, persisted and responsive');
            await evaluate(`document.querySelector('.member-saved-items button').focus()`);
            check(await evaluate(`document.activeElement===document.querySelector('.member-saved-items button')`),
                label+' saved-item removal accepts keyboard focus');
            if(process.env.AC_BROWSER_ARTIFACT_DIR){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-member-saved-'+(width===390?'mobile':'desktop')+'.png'),
                    Buffer.from(screenshot.data,'base64'));
            }
            await visit(first.older);
            check(await evaluate(`document.body.innerText.includes('HTTP authorized page 05')
                &&document.body.innerText.includes('HTTP authorized page 00')
                &&!document.body.innerText.includes('HTTP authorized page 06')
                &&!document.body.innerText.includes('HTTP unauthorized noise')
                &&!!document.querySelector('a[href*="q=HTTP%20authorized%20page"][href*="access=members"]')`),
                label+' matching older page remains scoped and private');
            await visit('/members/library?q=noise%20259&access=members');
            check(await evaluate(`document.querySelectorAll('.member-library>li').length===0
                &&document.body.innerText.includes('No approved content matches this search and access filter')
                &&!document.body.innerText.includes('HTTP unauthorized noise 259')`),
                label+' unavailable-title search is neutral');
        }
        console.log('Gate 8 disposable authenticated member-library discovery: '+checks+' checks across mobile and desktop.');
    }else if(input.mode==='theme-preview'){
        await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false});
        await visit('/admin/packages');
        const manager=await evaluate(`(()=>({
            metrics:document.querySelectorAll('.package-metric').length,
            search:!!document.querySelector('#package-search'),
            filters:!!document.querySelector('#package-type')&&!!document.querySelector('#package-status'),
            cards:document.querySelectorAll('.package-card').length,
            themeCards:document.querySelectorAll('.theme-market-card').length,
            responsiveCards:[...document.querySelectorAll('.theme-market-card')].every(card=>(card.querySelector('.theme-market-desktop')&&card.querySelector('.theme-market-mobile'))||card.querySelector('.theme-market-preview-images picture')),
            signedPreviewCards:document.querySelectorAll('.theme-market-preview-images').length,
            signedPreviewImages:[...document.querySelectorAll('.theme-market-preview-images picture img')].every(img=>img.alt.startsWith('Responsive installed preview of ')&&img.complete&&img.naturalWidth>0),
            backgroundsOnly:[...document.querySelectorAll('.theme-market-background-preview')].every(link=>link.href.includes('/admin/theme-preview-image/backgrounds-only?id=')&&link.rel.includes('noopener')),
            distinctPreviews:new Set([...document.querySelectorAll('.theme-market-previews')].map(node=>getComputedStyle(node).backgroundImage+'|'+getComputedStyle(node).backgroundColor)).size,
            noOverflow:document.documentElement.scrollWidth<=innerWidth+1
        }))()`);
        check(manager.metrics===6&&manager.search&&manager.filters&&manager.cards>0
            &&manager.themeCards===6&&manager.responsiveCards
            &&(manager.signedPreviewCards===0||(manager.signedPreviewImages&&manager.backgroundsOnly))
            &&manager.noOverflow,
            'Installed visual package manager is complete and responsive');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
            mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
            writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta9-professional-theme-marketplace.png'),Buffer.from(screenshot.data,'base64'));
        }
        await visit('/admin/theme-catalog-preview?id=cyber-afterdark');
        check(await evaluate(`document.body.innerText.includes('BUNDLED CATALOG PREVIEW — NOT INSTALLED OR ACTIVE')
            &&!!document.querySelector('link[href="/admin/theme-catalog-preview.css?id=cyber-afterdark"]')
            &&document.documentElement.scrollWidth<=innerWidth+1`),'Desktop bundled catalog preview is private and responsive');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
            writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta9-cyber-afterdark-desktop.png'),Buffer.from(screenshot.data,'base64'));
        }
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:false});
        await visit('/admin/theme-catalog-preview?id=cyber-afterdark');
        check(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1
            &&getComputedStyle(document.querySelector('.site-hero-grid')).gridTemplateColumns.split(' ').length===1`),
            'Mobile bundled catalog preview stacks without horizontal overflow');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
            writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta9-cyber-afterdark-mobile.png'),Buffer.from(screenshot.data,'base64'));
        }
        await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false});
        await visit('/admin/packages');
        const previewHref='/admin/theme-preview?id='+encodeURIComponent(input.theme);
        check(await evaluate(`!!document.querySelector('a[href=${JSON.stringify(previewHref)}]')`),
            'Compatible signed theme exposes preview action');
        await evaluate(`document.querySelector('a[href=${JSON.stringify(previewHref)}]').click()`);
        await until(async()=>{
            try{return await evaluate('location.pathname==="/admin/theme-preview" && new URL(location.href).searchParams.get("id")==='+JSON.stringify(input.theme)+' && document.readyState==="complete"');}
            catch{return false;}
        },'Theme preview link did not open');
        check(await evaluate('document.body.innerText.includes("PRIVATE SIGNED THEME PREVIEW — NOT ACTIVE")'),
            'Browser visibly identifies private non-active preview');
        check(await evaluate(`document.querySelector('link[rel="stylesheet"][href=${JSON.stringify('/admin/theme-preview.css?id='+input.theme)}]')!==null`),
            'Preview document binds isolated authenticated CSS');
        await until(async()=>await evaluate(`getComputedStyle(document.querySelector('.site-frame')).getPropertyValue('--http-theme-preview').trim()==='verified'`),
            'Signed preview CSS did not apply');
        check(await evaluate(`document.querySelector('a[href="/admin/packages"]')!==null`),
            'Preview offers return to package manager');
        console.log('Gate 8 disposable signed-theme preview: '+checks+' checks.');
    }else if(input.mode==='theme-marketplace-images'){
        await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false});
        await visit('/admin/packages');
        await evaluate('scrollTo(0,document.documentElement.scrollHeight)');
        await until(async()=>await evaluate('[...document.querySelectorAll(".theme-market-preview-images picture img")].every(img=>img.complete&&img.naturalWidth>0)'),
            'Signed marketplace preview images did not decode');
        check(await evaluate(`(()=>{const figure=document.querySelector('.theme-market-preview-images');
            const picture=figure?.querySelector('picture');const image=picture?.querySelector('img');
            const sources=[...picture?.querySelectorAll('source')||[]];
            const background=figure?.querySelector('.theme-market-background-preview');
            return !!figure&&sources.length===2&&sources[0].srcset.includes('/admin/theme-preview-image/desktop?id=')
                &&sources[1].srcset.includes('/admin/theme-preview-image/tablet?id=')
                &&image.alt.startsWith('Responsive installed preview of ')&&image.currentSrc.includes('/admin/theme-preview-image/desktop?id=')
                &&background.href.includes('/admin/theme-preview-image/backgrounds-only?id=')
                &&document.documentElement.scrollWidth<=innerWidth+1})()`),
            'Desktop marketplace uses verified responsive and backgrounds-only images');
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:false});
        await visit('/admin/packages');
        await evaluate('scrollTo(0,document.documentElement.scrollHeight)');
        await until(async()=>await evaluate(`document.querySelector('.theme-market-preview-images picture img')?.complete===true`),
            'Mobile signed marketplace preview did not decode');
        check(await evaluate(`document.querySelector('.theme-market-preview-images picture img').currentSrc.includes('/admin/theme-preview-image/mobile?id=')
            &&document.documentElement.scrollWidth<=innerWidth+1`),
            'Mobile marketplace selects the fixed signed mobile preview without overflow');
        console.log('Gate 8 signed marketplace preview images: '+checks+' checks.');
    }else if(input.mode==='image-editor'){
        if(!/^[1-9][0-9]{0,15}$/.test(input.assetId))throw Error('Missing disposable image ID');
        await send('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
        await visit('/admin/design');
        const initial=await evaluate(`(()=>{
            const form=document.querySelector('[data-visual-layout-editor] form');
            return {revision:Number(form.querySelector('[name=layout_revision]').value),
                rows:JSON.parse(form.querySelector('[data-layout-json]').value).rows.length};
        })()`);
        check(await evaluate(`(()=>{
            const assets=document.querySelector('[data-layout-assets]');
            assets.value=${JSON.stringify(input.assetId)};
            if(assets.value!==${JSON.stringify(input.assetId)})return false;
            document.querySelector('[data-add-columns="1"]').click();
            const row=[...document.querySelectorAll('.visual-row')].at(-1);
            const add=[...row.querySelectorAll('.visual-column button')].find(b=>b.textContent==='+ Image');
            if(!add)return false;
            add.click();
            const last=[...document.querySelectorAll('.visual-row')].at(-1);
            const width=[...last.querySelectorAll('label')].find(l=>l.firstChild?.textContent==='Image width (%)')?.querySelector('input');
            if(!width)return false;
            width.value='60';width.dispatchEvent(new Event('change',{bubbles:true}));
            return JSON.parse(document.querySelector('[data-layout-json]').value).rows.at(-1).columns[0].elements[0].width===60;
        })()`),'Insert uploaded image and set initial width');
        const item=()=>evaluate('JSON.parse(document.querySelector("[data-layout-json]").value).rows.at(-1).columns[0].elements[0]');
        await until(async()=>await evaluate(`(()=>{
            const image=[...document.querySelectorAll('.visual-row')].at(-1).querySelector('.visual-image');
            return image?.complete&&image.naturalWidth===2;
        })()`),'Private uploaded image did not decode');
        async function drag(label,dx,dy){
            const rect=await evaluate(`(()=>{
                const row=[...document.querySelectorAll('.visual-row')].at(-1);
                const handle=[...row.querySelectorAll('button')].find(b=>b.textContent===${JSON.stringify(label)});
                handle.scrollIntoView({behavior:'instant',block:'center',inline:'center'});
                const box=handle.getBoundingClientRect();
                const x=box.left+box.width/2,y=box.top+box.height/2;
                return {x,y,stage:row.querySelector('.visual-image-placement-stage').clientWidth,
                    hit:handle.contains(document.elementFromPoint(x,y)),viewportWidth:innerWidth,viewportHeight:innerHeight};
            })()`);
            const x=Math.round(rect.x),y=Math.round(rect.y),delta=Math.round(dx*rect.stage);
            check(rect.hit&&rect.stage>0&&x>0&&x+delta>0&&x+delta<rect.viewportWidth&&y>0&&y+dy<rect.viewportHeight,
                'Drag points within browser viewport: '+JSON.stringify(rect));
            await send('Input.dispatchMouseEvent',{type:'mouseMoved',x,y});
            await send('Input.dispatchMouseEvent',{type:'mousePressed',x,y,button:'left',buttons:1,clickCount:1});
            await send('Input.dispatchMouseEvent',{type:'mouseMoved',x:x+delta,y:y+dy,button:'left',buttons:1});
            await send('Input.dispatchMouseEvent',{type:'mouseReleased',x:x+delta,y:y+dy,button:'left',buttons:0,clickCount:1});
            return delta;
        }
        const delta=await drag('↔ Drag image position',0.025,12);
        const moved=await item();
        check(moved.offset_x===Math.min(48,delta)&&moved.offset_y===12,'Native pointer drag updates image placement');
        await drag('↘ Resize image',0.15,0);
        const resized=await item();
        check(resized.width>=74&&resized.width<=76&&resized.asset_id===Number(input.assetId),'Native pointer resize updates image width');
        await evaluate('document.querySelector("[data-layout-save]").click()');
        await until(async()=>{
            try{return await evaluate('new URL(location.href).searchParams.get("result")==="layout-saved" && document.readyState==="complete"');}
            catch{return false;}
        },'Image draft did not save');
        await visit('/admin/design');
        const restored=await item();
        check(restored.width===resized.width&&restored.offset_x===moved.offset_x&&restored.offset_y===12
            &&restored.asset_id===Number(input.assetId),'Image dimensions and placement survive reload');
        check(await evaluate('Number(document.querySelector("[data-visual-layout-editor] [name=layout_revision]").value)==='+String(initial.revision+1)),'Image draft advances revision');
        await visit('/');
        check(await evaluate(`![...document.images].some(img=>img.getAttribute('src')==='/design/asset/${input.assetId}'||img.getAttribute('src')==='/admin/design/asset/${input.assetId}') && !document.querySelector('[data-visual-layout-editor]')`),'Private image draft remains absent publicly');
        console.log('Gate 8 disposable native image drag/resize: '+checks+' checks.');
    }else if(input.mode==='editor'){
        await send('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
        await visit('/admin/design');
        await until(async()=>await evaluate('!!document.querySelector("[data-add-columns]") && !!document.querySelector("[data-layout-json]")'),'Editor unavailable');
        const starters=await evaluate(`(()=>({cards:document.querySelectorAll('[data-starter-layout]').length,
            noOverflow:document.documentElement.scrollWidth<=innerWidth+1,
            names:[...document.querySelectorAll('[data-starter-name]')].map(button=>button.dataset.starterName)}))()`);
        check(starters.cards===4&&starters.names.length===4&&new Set(starters.names).size===4&&starters.noOverflow,
            'Installed builder exposes four distinct responsive professional starters');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
            mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
            writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta3-builder-starters.png'),Buffer.from(screenshot.data,'base64'));
        }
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
        const layers=await evaluate(`(()=>{
            const widgets=[...document.querySelectorAll('[data-page-layer-kind="widget"]')];
            const target=widgets.at(-1);
            target?.click();
            const inspector=document.querySelector('[data-page-inspector]');
            const phone=[...inspector?.querySelectorAll('label')||[]].find(label=>label.textContent.includes('Show on phone'))?.querySelector('input');
            phone?.click();
            const model=JSON.parse(document.querySelector('[data-layout-json]').value);
            return {rows:document.querySelectorAll('[data-page-layer-kind="row"]').length,
                columns:document.querySelectorAll('[data-page-layer-kind="column"]').length,
                widgets:document.querySelectorAll('[data-page-layer-kind="widget"]').length,
                selected:!!document.querySelector('[data-page-layer-selected="true"]'),
                inspector:inspector?.textContent.includes('properties')===true,
                phoneHidden:model.rows.at(-1).columns[0].elements[0].hidden_on?.includes('phone')===true};
        })()`);
        check(layers.rows===before.rows+1&&layers.columns>=2&&layers.widgets>=1
            &&layers.selected&&layers.inspector&&layers.phoneHidden,
            'Installed page layer navigator selects a widget and edits responsive private properties');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
            for(const [device,width,height] of [['desktop',1440,1000],['tablet',900,1000],['mobile',390,844]]){
                await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
                const fits=await evaluate('document.documentElement.scrollWidth<=innerWidth+1 && !!document.querySelector(".visual-page-layers")');
                check(fits,'Installed '+device+' page layer workspace fits viewport');
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta8-page-layers-'+device+'.png'),Buffer.from(screenshot.data,'base64'));
            }
            await send('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
        }
        check(await evaluate('!document.querySelector("[data-layout-save]").disabled'),'Save is enabled for changed draft');
        // Dispatch the real submit button; PHP must persist and redirect.
        await evaluate('document.querySelector("[data-layout-save]").click()');
        await until(async()=>{
            try{return await evaluate('new URL(location.href).searchParams.get("result")==="layout-saved" && document.readyState==="complete"');}
            catch{return false;}
        },'Private draft did not save through HTTP');
        await visit('/admin/design');
        check(await evaluate(`(()=>{
            const form=document.querySelector('[data-visual-layout-editor] form');
            const model=JSON.parse(form.querySelector('[data-layout-json]').value);
            return Number(form.querySelector('[name=layout_revision]').value)===${before.revision+1}
                &&model.rows.length===${before.rows+1}
                &&model.rows.at(-1).columns[0].elements[0].text===${JSON.stringify(marker)}
                &&model.rows.at(-1).columns[0].elements[0].hidden_on?.includes('phone');
        })()`),'Reload recovers browser-edited text and incremented SQL revision');
        await visit('/?edit=1');
        await until(async()=>await evaluate('!!document.querySelector("[data-live-page-editor]") && !!document.querySelector("[data-live-layout-canvas]")'),
            'True live page editor unavailable on the public URL');
        check(await evaluate(`(()=>{
            const tabs=[...document.querySelectorAll('[data-live-workspace-tab]')];
            const pages=document.querySelector('[data-live-workspace-tab="pages"]');
            pages?.click();
            const panel=document.querySelector('[data-live-workspace-panel="pages"]');
            const pagesOpen=panel?.hidden===false;
            const pageLinks=[...panel?.querySelectorAll('a')||[]].map(link=>link.getAttribute('href'));
            const active=panel?.querySelector('[aria-current="page"]')?.getAttribute('href');
            document.querySelector('[data-live-workspace-tab="layers"]')?.click();
            return tabs.length===8&&pagesOpen&&pageLinks.includes('/?edit=1')&&active==='/?edit=1'
                &&document.querySelector('[data-live-workspace-panel="layers"]')?.hidden===false
                &&!!document.querySelector('[data-live-workspace-tab="components"]')
                &&!!document.querySelector('[data-live-workspace-tab="styles"]');
        })()`),'True live editor exposes the unified eight-panel website workspace and editor-mode page navigation');
        check(await evaluate(`(()=>{
            const panel=document.querySelector('[data-live-workspace-panel="themes"]');
            return !document.querySelector('[data-live-theme-customization]')
                &&panel?.textContent.includes('No freshly verified active theme artwork is editable on this page')===true;
        })()`),'Base-theme live editor truthfully omits m40 controls when no verified Professional Theme is active');
        check(await evaluate(`(()=>{
            const before=JSON.parse(document.querySelector('[data-live-layout-json]').value);
            document.querySelector('[data-live-column="0:0"]')?.click();
            document.querySelector('[data-live-workspace-tab="components"]')?.click();
            document.querySelector('[data-live-component="callout"]')?.click();
            const after=JSON.parse(document.querySelector('[data-live-layout-json]').value);
            const added=after.rows[0].columns[0].elements.length===before.rows[0].columns[0].elements.length+1
                &&after.rows[0].columns[0].elements.at(-1).type==='callout'
                &&!!document.querySelector('[data-live-node="0:0:'+before.rows[0].columns[0].elements.length+'"]');
            document.querySelector('[data-live-undo]')?.click();
            document.querySelector('[data-live-workspace-tab="layers"]')?.click();
            return added&&JSON.parse(document.querySelector('[data-live-layout-json]').value).rows[0].columns[0].elements.length===before.rows[0].columns[0].elements.length;
        })()`),'Unified live editor adds a native component on the actual canvas and undoes it without leaving the page');
        const componentSearchFacts=await evaluate(`(()=>{
            const q=s=>document.querySelector(s),field=q('[data-live-layout-json]');
            q('[data-live-workspace-tab="components"]')?.click();
            const search=q('[data-live-component-search]'),clear=q('[data-live-component-clear]'),result=q('[data-live-component-results]');
            if(!field||!search||!clear||!result)return {setup:false};
            const original=field.value,buttons=[...document.querySelectorAll('[data-live-component]')];
            const visible=()=>buttons.filter(b=>!b.hidden&&getComputedStyle(b).display!=='none').map(b=>b.dataset.liveComponent);
            const filter=value=>{search.value=value;search.dispatchEvent(new Event('input',{bubbles:true}));return visible();};
            const all=visible().length===13;
            const keyword=filter('FAQ  questions').join(',')==='accordion';
            const byName=filter('MEMBER LINKS').join(',')==='member_links';
            const none=filter('no-such-component').length===0&&result.textContent.includes('No matching');
            q('[data-live-component="callout"]').click();
            const noMutation=field.value===original;
            clear.click();
            const cleared=visible().length===13&&clear.disabled&&search.value===''&&document.activeElement===search;
            filter('notice');q('[data-live-component="callout"]').click();
            const inserted=field.value!==original;
            q('[data-live-undo]').click();clear.click();
            const restored=field.value===original;
            q('[data-live-workspace-tab="layers"]').click();
            return {setup:true,all,keyword,byName,none,noMutation,cleared,inserted,restored};
        })()`);
        check(Object.values(componentSearchFacts).every(Boolean),
            'Component palette search supports labels, keywords, empty state, focus, safe filtering and insertion '+JSON.stringify(componentSearchFacts));
        const layerActions=await evaluate(`(()=>{
            const q=key=>[...document.querySelectorAll('[data-live-layer-key]')].find(button=>button.dataset.liveLayerKey===key);
            const field=document.querySelector('[data-live-layout-json]');
            const original=field.value;
            const added=JSON.parse(original).rows.length===1;
            if(added){
                document.querySelector('[data-live-workspace-tab="sections"]').click();
                document.querySelector('[data-live-add-columns="1"]').click();
                document.querySelector('[data-live-workspace-tab="layers"]').click();
            }
            const before=field.value, model=JSON.parse(before);
            if(model.rows.length<2||!q('row:0:toggle'))return {setup:false,rows:model.rows.length};
            q('row:0:toggle').click();
            const collapsed=q('row:0:toggle').getAttribute('aria-expanded')==='false'&&field.value===before;
            q('row:0:toggle').click();q('row:0').click();
            q('row:0:following').click();
            const after=JSON.parse(field.value);
            const reordered=JSON.stringify(after.rows[1])===JSON.stringify(model.rows[0])
                &&document.querySelector('[data-live-row="1"]').classList.contains('live-editor-selected');
            document.querySelector('[data-live-undo]').click();
            const undoRestored=field.value===before;
            if(added)document.querySelector('[data-live-undo]').click();
            return {setup:true,collapsed,reordered,undoRestored,originalRestored:field.value===original};
        })()`);
        check(layerActions.setup&&layerActions.collapsed&&layerActions.reordered&&layerActions.undoRestored&&layerActions.originalRestored,
            'Installed layer tree collapses branches and reorders actual sections with undo '+JSON.stringify(layerActions));
        const transferFacts=await evaluate(`(()=>{
            const q=selector=>document.querySelector(selector), field=q('[data-live-layout-json]');
            const original=field.value, row=JSON.parse(original).rows.length;
            q('[data-live-workspace-tab="sections"]').click();
            q('[data-live-add-columns="2"]').click();
            if(JSON.parse(field.value).rows.length!==row+1)return {setup:false};
            q('[data-live-column="'+row+':0"]').click();
            q('[data-live-workspace-tab="components"]').click();
            q('[data-live-component="container"]').click();
            q('[data-live-node="'+row+':0:0"]').click();
            q('[data-live-component="callout"]').click();
            const inside=JSON.parse(field.value).rows[row].columns[0].elements[0]?.elements?.[0]?.type==='callout';
            const source=q('[data-live-node="'+row+':0:0/0"]');
            if(!inside||!source)return {setup:false,inside};
            source.click();
            const picker=q('[data-live-transfer-destination]');
            const target=[...picker.options].find(option=>option.textContent==='Section '+(row+1)+' · Column 2');
            if(!target)return {setup:false,inside,target:false};
            picker.value=target.value;picker.dispatchEvent(new Event('change',{bubbles:true}));
            q('[data-live-transfer-submit]').click();
            const moved=JSON.parse(field.value).rows[row];
            const transferred=moved.columns[0].elements[0].elements.length===0
                &&moved.columns[1].elements[0]?.type==='callout'
                &&q('[data-live-node="'+row+':1:0"]').classList.contains('live-editor-selected');
            const dataTransfer=new DataTransfer();
            q('[data-live-node="'+row+':1:0"]').dispatchEvent(new DragEvent('dragstart',{bubbles:true,cancelable:true,dataTransfer}));
            q('[data-live-container-drop="'+row+':0:0"]').dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer}));
            const returned=JSON.parse(field.value).rows[row].columns[0].elements[0].elements[0]?.type==='callout';
            for(let i=0;i<5;i++)q('[data-live-undo]').click();
            q('[data-live-workspace-tab="layers"]').click();
            return {setup:true,inside,transferred,returned,restored:field.value===original};
        })()`);
        check(transferFacts.setup&&transferFacts.inside&&transferFacts.transferred&&transferFacts.returned&&transferFacts.restored,
            'Installed container transfer through destination picker and drag preserves the private draft on undo '+JSON.stringify(transferFacts));
        const appearanceFacts=await evaluate(`(()=>{
            const q=selector=>document.querySelector(selector), field=q('[data-live-layout-json]');
            const original=field.value;
            const text=[...document.querySelectorAll('[data-live-node][data-live-type="text"]')][0];
            if(!text)return {setup:false};
            const path=text.dataset.liveNode;
            const node=()=>[...document.querySelectorAll('[data-live-node]')].find(item=>item.dataset.liveNode===path);
            text.click();
            const change=(key,value)=>{
                const control=[...document.querySelectorAll('[data-live-appearance]')].find(item=>item.dataset.liveAppearance===key);
                if(!control)return false;
                control.value=String(value);control.dispatchEvent(new Event('change',{bubbles:true}));return true;
            };
            const family=change('font','mono');
            const weight=change('weight','medium');
            const line=change('typography.line_height',18);
            const effect=change('effects.entrance','rise');
            const preview=node()?.querySelector('.structured-text');
            const rendered=preview?.classList.contains('vl-family-mono')
                &&preview.classList.contains('vl-weight-medium')&&preview.classList.contains('vl-leading-18')
                &&node()?.querySelector('.structured-widget-effect')?.classList.contains('vl-entrance-rise');
            const valid=field.value;
            const invalid=change('phone_size',200)&&field.value===valid;
            let undoCount=0;
            while(field.value!==original&&undoCount<4){q('[data-live-undo]').click();undoCount++;}
            return {setup:true,family,weight,line,effect,rendered,invalid,restored:field.value===original};
        })()`);
        check(appearanceFacts.setup&&appearanceFacts.family&&appearanceFacts.weight&&appearanceFacts.line&&appearanceFacts.effect
            &&appearanceFacts.rendered&&appearanceFacts.invalid&&appearanceFacts.restored,
            'Installed appearance controls use bounded canonical fields and undo restores private document '+JSON.stringify(appearanceFacts));
        const responsiveFacts=await evaluate(`(()=>{
            const q=s=>document.querySelector(s), field=q('[data-live-layout-json]'), original=field.value;
            const row=q('[data-live-row="0"]');
            if(!row)return {setup:false};
            row.click();
            const read=()=>JSON.parse(field.value).rows[0];
            const write=(key,value)=>{
                const control=q('[data-live-appearance="'+key+'"]');
                if(!control)return false;
                control.value=String(value);control.dispatchEvent(new Event('change',{bubbles:true}));return true;
            };
            const originalRow=read(), tablet=originalRow.tablet_gap===23?24:23, phone=originalRow.phone_padding===9?10:9;
            const setTablet=write('tablet_gap',tablet), setPhone=write('phone_padding',phone);
            const rendered=q('[data-live-row="0"]').classList.contains('vl-tablet_gap-'+tablet)
                &&q('[data-live-row="0"]').classList.contains('vl-phone_padding-'+phone);
            const desktopUnchanged=read().gap===originalRow.gap&&read().padding===originalRow.padding;
            const valid=field.value, rejected=write('phone_padding',65)&&field.value===valid;
            const reset=q('[data-live-reset-override="tablet_gap"]');
            if(!reset)return {setup:false};
            reset.click();
            const independent=!Object.hasOwn(read(),'tablet_gap')&&read().phone_padding===phone
                &&q('[data-live-reset-override="tablet_gap"]').disabled
                &&q('[data-live-appearance="tablet_gap"]').value===String(originalRow.gap);
            q('[data-live-undo]').click();
            const undoReset=read().tablet_gap===tablet;
            q('[data-live-undo]').click();q('[data-live-undo]').click();
            return {setup:true,setTablet,setPhone,rendered,desktopUnchanged,rejected,independent,undoReset,restored:field.value===original};
        })()`);
        check(responsiveFacts.setup&&responsiveFacts.setTablet&&responsiveFacts.setPhone&&responsiveFacts.rendered
            &&responsiveFacts.desktopUnchanged&&responsiveFacts.rejected&&responsiveFacts.independent&&responsiveFacts.undoReset&&responsiveFacts.restored,
            'Live section responsive overrides inherit independently, reject invalid values and undo safely '+JSON.stringify(responsiveFacts));
        check(await evaluate(`(()=>{
            const node=[...document.querySelectorAll('[data-live-node]')].find(item=>item.textContent.includes(${JSON.stringify(marker)}));
            if(!node)return false;
            node.click();
            const text=node.querySelector('.structured-text');
            if(!text||text.getAttribute('contenteditable')!=='plaintext-only')return false;
            text.focus();text.textContent=${JSON.stringify(marker+' — live edited')};
            text.dispatchEvent(new Event('input',{bubbles:true}));
            return document.querySelector('[data-live-selection-label]')?.textContent.startsWith('Text · ')===true
                &&document.querySelector('[data-live-status]')?.textContent.includes('unsaved')===true;
        })()`),'Select and directly edit the real rendered component in place');
        const uploadBefore=await evaluate(`(()=>{
            document.querySelector('[data-live-workspace-tab="images"]')?.click();
            const form=document.querySelector('[data-live-image-upload]');
            const input=form?.querySelector('[name="design_image"]');
            if(!form||form.hidden||!input)return null;
            const draft=document.querySelector('[data-live-layout-json]').value;
            const url=location.href;
            const bytes=Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAFElEQVR4nGMUcUthwAaYsIoOWgkAmawAzrAomVYAAAAASUVORK5CYII='),c=>c.charCodeAt(0));
            const transfer=new DataTransfer();
            transfer.items.add(new File([bytes],'synthetic-design-image.png',{type:'image/png'}));
            input.files=transfer.files;
            form.requestSubmit();
            return {draft,url,old:[...document.querySelector('[data-live-asset-picker]').options].map(option=>option.value)};
        })()`);
        check(!!uploadBefore,'Live Images exposes the existing authenticated upload form');
        const editorPolicy=await evaluate(`(async()=>{const response=await fetch(location.href,{credentials:'same-origin'});return response.headers.get('content-security-policy')||'';})()`);
        check(editorPolicy.split(';').some(value=>value.trim()==="connect-src 'self'"),'Authorized live editor permits only same-origin network requests');
        const uploadResult=await until(async()=>await evaluate(`(()=>{
            const status=document.querySelector('[data-live-upload-status]')?.textContent||'';
            return status.includes('Image uploaded and selected')||status.includes('Upload could not be confirmed')?status:null;
        })()`),'Private live image upload did not complete',100);
        check(uploadResult.includes('Image uploaded and selected'),'Live upload result: '+uploadResult);
        const uploaded=await evaluate(`(async()=>{
            const picker=document.querySelector('[data-live-asset-picker]');
            const id=picker.value,option=picker.selectedOptions[0];
            const preview=await fetch('/admin/design/asset/'+id,{credentials:'same-origin'});
            return {id,private:option?.dataset.liveAssetPublic==='no',
                preview:preview.status===200&&preview.headers.get('content-type')?.startsWith('image/png'),
                sameDraft:document.querySelector('[data-live-layout-json]').value===${JSON.stringify(uploadBefore.draft)},
                samePage:location.href===${JSON.stringify(uploadBefore.url)},
                selectedPreview:document.querySelector('[data-live-asset-preview]')?.getAttribute('src')==='/admin/design/asset/'+id};
        })()`);
        check(/^[1-9][0-9]*$/.test(uploaded.id)&&!uploadBefore.old.includes(uploaded.id)&&uploaded.private
            &&uploaded.preview&&uploaded.sameDraft&&uploaded.samePage&&uploaded.selectedPreview,
            'Live upload creates one private selectable Design Image without navigating or modifying the unsaved layout');
        const invalidUpload=await evaluate(`(async()=>{
            const form=document.querySelector('[data-live-image-upload]');
            const data=new FormData(form);
            data.set('design_image',new File(['not an image'],'invalid.png',{type:'image/png'}));
            const response=await fetch('/admin/design/upload?live=1',{method:'POST',body:data,credentials:'same-origin'});
            const invalid=await response.json();
            data.set('csrf','invalid-token');
            const denied=await fetch('/admin/design/upload?live=1',{method:'POST',body:data,credentials:'same-origin'});
            return {rejected:response.status===422&&typeof invalid.error==='string'&&!invalid.asset,
                csrfDenied:denied.status===403};
        })()`);
        check(invalidUpload.rejected&&invalidUpload.csrfDenied,'Live upload rejects invalid bytes and invalid CSRF without returning an asset');
        const pageFacts=await evaluate(`(async()=>{
            const endpoint='/admin/design/assets';
            const response=await fetch(endpoint,{credentials:'same-origin'});
            const page=await response.json();
            const olderResponse=await fetch(endpoint+'?before='+${JSON.stringify(uploaded.id)},{credentials:'same-origin'});
            const older=await olderResponse.json();
            const invalid=await fetch(endpoint+'?before=0',{credentials:'same-origin'});
            const array=await fetch(endpoint+'?before%5B%5D=1',{credentials:'same-origin'});
            const denied=await fetch(endpoint,{method:'POST',credentials:'same-origin'});
            const bounded=body=>Array.isArray(body.assets)&&body.assets.length<=50&&body.assets.every((asset,i)=>
                Object.keys(asset).sort().join(',')==='byte_size,id,mime,public_ok'
                &&Number.isSafeInteger(asset.id)&&asset.id>0&&Number.isSafeInteger(asset.byte_size)
                &&typeof asset.public_ok==='boolean'&&(i===0||asset.id<body.assets[i-1].id))
                &&(body.next_before===null||(body.assets.length===50&&body.next_before===body.assets.at(-1).id));
            return {ok:response.status===200&&olderResponse.status===200&&bounded(page)&&bounded(older),
                privateCache:response.headers.get('cache-control')?.includes('no-store'),
                present:page.assets?.some(asset=>asset.id===Number(${JSON.stringify(uploaded.id)})),
                olderOnly:older.assets?.every(asset=>asset.id<Number(${JSON.stringify(uploaded.id)})),
                rejects:invalid.status===400&&array.status===400&&denied.status===405,
                draftUnchanged:document.querySelector('[data-live-layout-json]').value===${JSON.stringify(uploadBefore.draft)}};
        })()`);
        check(pageFacts.ok&&pageFacts.privateCache&&pageFacts.present&&pageFacts.olderOnly&&pageFacts.rejects&&pageFacts.draftUnchanged,
            'Authenticated image pagination uses bounded metadata, strict descending cursors, private cache and read-only access '+JSON.stringify(pageFacts));
        const usageFacts=await evaluate(`(async()=>{
            const q=s=>document.querySelector(s),id=Number(${JSON.stringify(uploaded.id)}),endpoint='/admin/design/assets?usage=';
            const response=await fetch(endpoint+id,{credentials:'same-origin'}),report=await response.json();
            const invalid=await fetch(endpoint+'0',{credentials:'same-origin'});
            const mixed=await fetch(endpoint+id+'&before=1',{credentials:'same-origin'});
            const unknown=await fetch(endpoint+'9007199254740991',{credentials:'same-origin'});
            const before=q('[data-live-layout-json]').value,check=q('[data-live-asset-usage-check]');
            if(!check||check.disabled)return {setup:false};
            check.click();
            const expected=['catalog_drafts','catalog_publications','hero','layout_drafts','layout_history',
                'layout_publications','sections','teaser_drafts','teaser_publications','templates',
                'theme_drafts','theme_history','theme_publications'];
            return {setup:true,privateCache:response.headers.get('cache-control')?.includes('no-store'),
                exact:response.ok&&report.asset_id===id&&typeof report.complete==='boolean'
                    &&Object.keys(report.counts).sort().join(',')===expected.join(',')
                    &&expected.every(key=>report.counts[key]===0),
                rejects:invalid.status===400&&mixed.status===400&&unknown.status===404,
                unchanged:q('[data-live-layout-json]').value===before};
        })()`);
        check(Object.values(usageFacts).every(Boolean),'Read-only image usage reports bounded metadata without modifying private layout '+JSON.stringify(usageFacts));
        await until(async()=>await evaluate("document.querySelector('[data-live-asset-usage-status]')?.textContent.includes('advisory, not deletion clearance')"),
            'Live image usage result did not appear');
        if(process.env.AC_BROWSER_ARTIFACT_DIR){
            mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
            await evaluate('document.querySelector(\'[data-live-workspace-tab="components"]\')?.click()');
            const componentShot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
            writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-live-page-editor-components-desktop.png'),Buffer.from(componentShot.data,'base64'));
            await evaluate('document.querySelector(\'[data-live-workspace-tab="layers"]\')?.click()');
            for(const [device,width,height] of [['desktop',1440,1000],['mobile',390,844]]){
                await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
                if(device==='mobile')await evaluate(`(()=>{
                    document.body.classList.remove('live-editor-mobile-layers','live-editor-mobile-inspector');
                    document.querySelectorAll('[data-live-mobile-panel]').forEach(button=>button.setAttribute('aria-pressed','false'));
                })()`);
                if(device==='mobile'){
                    await new Promise(resolve=>setTimeout(resolve,300));
                    check(await evaluate(`(()=>{
                        const layers=document.querySelector('.live-editor-layers').getBoundingClientRect();
                        const inspector=document.querySelector('.live-editor-inspector').getBoundingClientRect();
                        const toolbar=document.querySelector('.live-editor-toolbar').getBoundingClientRect();
                        const site=document.querySelector('.site-frame').getBoundingClientRect();
                        const actions=document.querySelector('.live-editor-actions');
                        const measured=parseFloat(getComputedStyle(document.body).getPropertyValue('--live-toolbar'));
                        return layers.right<=1&&inspector.left>=innerWidth-1&&Math.abs(measured-toolbar.height)<=1
                            &&site.top>=toolbar.bottom-1&&actions.scrollWidth<=actions.clientWidth+1
                            &&[...actions.children].every(item=>item.getBoundingClientRect().right<=innerWidth-11);
                    })()`),'Mobile editor measures its complete toolbar and keeps both drawers outside the closed viewport');
                }
                const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-live-page-editor-'+device+'.png'),Buffer.from(shot.data,'base64'));
                if(device==='mobile'){
                    check(await evaluate(`(()=>{
                        document.querySelector('[data-live-mobile-panel="layers"]').click();
                        return document.body.classList.contains('live-editor-mobile-layers')
                            &&!document.body.classList.contains('live-editor-mobile-inspector');
                    })()`),'Mobile editor opens only the Layers drawer');
                    await new Promise(resolve=>setTimeout(resolve,300));
                    check(await evaluate(`(()=>{
                        const layers=document.querySelector('.live-editor-layers').getBoundingClientRect();
                        const inspector=document.querySelector('.live-editor-inspector').getBoundingClientRect();
                        const toolbar=document.querySelector('.live-editor-toolbar').getBoundingClientRect();
                        return layers.left>=-1&&layers.right>200&&inspector.left>=innerWidth-1&&layers.top>=toolbar.bottom-1;
                    })()`),'Mobile Layers drawer settles alone inside the viewport');
                    const layersShot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-live-page-editor-mobile-layers.png'),Buffer.from(layersShot.data,'base64'));
                    check(await evaluate(`(()=>{
                        document.querySelector('[data-live-mobile-panel="inspector"]').click();
                        return document.body.classList.contains('live-editor-mobile-inspector')
                            &&!document.body.classList.contains('live-editor-mobile-layers');
                    })()`),'Mobile editor opens only the Properties drawer');
                    await new Promise(resolve=>setTimeout(resolve,300));
                    check(await evaluate(`(()=>{
                        const layers=document.querySelector('.live-editor-layers').getBoundingClientRect();
                        const inspector=document.querySelector('.live-editor-inspector').getBoundingClientRect();
                        const toolbar=document.querySelector('.live-editor-toolbar').getBoundingClientRect();
                        return layers.right<=1&&inspector.left<innerWidth-200&&inspector.right<=innerWidth+1
                            &&inspector.top>=toolbar.bottom-1;
                    })()`),'Mobile Properties drawer settles alone inside the viewport');
                    const propertiesShot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-live-page-editor-mobile-properties.png'),Buffer.from(propertiesShot.data,'base64'));
                    await evaluate(`(()=>{
                        document.querySelector('[data-live-mobile-panel="inspector"]').click();
                    })()`);
                }
            }
            await send('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});
        }
        await evaluate('document.querySelector(".live-editor-save").click()');
        await until(async()=>{
            try{return await evaluate('new URL(location.href).searchParams.get("result")==="layout-saved" && !!document.querySelector("[data-live-page-editor]")');}
            catch{return false;}
        },'Direct live-page edit did not save through the protected draft form');
        check(await evaluate('document.body.innerText.includes('+JSON.stringify(marker+' — live edited')+')'),
            'Saved direct edit reloads inside the actual page canvas');
        await visit('/');
        check(await evaluate('!document.body.innerText.includes('+JSON.stringify(marker)+') && !document.querySelector("[data-visual-layout-editor]")'),'Private draft absent from public rendering');
        const sharedOriginal={};
        for(const region of ['header','footer']){
            await visit('/?edit=1&layout_region='+region);
            const facts=await evaluate(`(()=>{
                const region=${JSON.stringify(region)}, q=s=>document.querySelector(s);
                const canvas=q('[data-live-layout-canvas]');
                const save=q('#live-editor-save'),publish=q('#live-editor-publish');
                return {scope:canvas?.closest('.global-visual-'+region)!==null&&document.querySelectorAll('[data-live-layout-canvas]').length===1,
                    save:save?.querySelector('[name="layout_region"]')?.value===region&&save?.querySelector('[name="design_action"]')?.value==='global_layout_draft',
                    publish:publish?.querySelector('[name="layout_region"]')?.value===region&&publish?.querySelector('[name="design_action"]')?.value==='global_layout_publish',
                    noPage:!save?.querySelector('[name="layout_page"]'),
                    safety:!!q('.site-safety-links a[href="/members/report"]')&&!!q('.site-nav'),
                    noTheme:!q('[data-live-theme-customization]'),draft:q('[data-live-layout-json]')?.value||''};
            })()`);
            check(facts.scope&&facts.save&&facts.publish&&facts.noPage&&facts.safety&&facts.noTheme&&facts.draft,
                'Shared '+region+' is the sole editable canvas and has scoped forms '+JSON.stringify({...facts,draft:!!facts.draft}));
            sharedOriginal[region]=facts.draft;
        }
        await visit('/?edit=1&layout_region=header');
        const sharedMarker='Private shared header '+Date.now();
        const changed=await evaluate(`(()=>{
            const q=s=>document.querySelector(s),field=q('[data-live-layout-json]');
            q('[data-live-workspace-tab="sections"]').click();
            q('[data-live-add-columns="1"]').click();
            q('[data-live-workspace-tab="components"]').click();q('[data-live-component="text"]').click();
            const last=JSON.parse(field.value).rows.length-1;
            const node=q('[data-live-node="'+last+':0:0"] .structured-text');
            if(!node)return false;
            node.focus();node.textContent=${JSON.stringify(sharedMarker)};node.dispatchEvent(new Event('input',{bubbles:true}));
            return field.value.includes(${JSON.stringify(sharedMarker)});
        })()`);
        check(changed,'Shared header supports direct editing on its real canvas');
        await evaluate('document.querySelector(".live-editor-save").click()');
        await until(async()=>{try{return await evaluate('new URL(location.href).searchParams.get("layout_region")==="header" && new URL(location.href).searchParams.get("result")==="layout-saved" && document.readyState==="complete"');}catch{return false;}},
            'Shared header draft save did not return to its own scope');
        check(await evaluate('document.querySelector("[data-live-layout-json]").value.includes('+JSON.stringify(sharedMarker)+')'),'Shared header reloads its own saved private draft');
        await evaluate(`(()=>{const field=document.querySelector('[data-live-layout-json]');field.value=${JSON.stringify(sharedOriginal.header)};document.getElementById('live-editor-save').submit();})()`);
        await until(async()=>{try{return await evaluate('document.querySelector("[data-live-layout-json]")?.value==='+JSON.stringify(sharedOriginal.header));}catch{return false;}},'Original shared header draft was not restored');
        await visit('/?edit=1&layout_region=footer');
        check(await evaluate('document.querySelector("[data-live-layout-json]").value==='+JSON.stringify(sharedOriginal.footer)),'Header draft save cannot change footer draft');
        check(await evaluate('!document.querySelector("[data-live-page-starters]")'),'Full page starters are absent from shared region editors');
        const recipeFacts=await evaluate(`(async()=>{
            const form=(doc,action)=>doc.querySelector('form:has(input[name="design_action"][value="'+action+'"])');
            const recipe=form(document,'brand_style_apply'),color=form(document,'global_colors_save'),style=form(document,'global_styles_save');
            if(!recipe||!color||!style)return {setup:false};
            const post=(target,body)=>fetch(target.action,{method:'POST',body,credentials:'same-origin'});
            const publicCss=async()=>await (await fetch('/design.css',{cache:'no-store'})).text();
            const before=await publicCss(), oldColor=new FormData(color), oldStyle=new FormData(style);
            const body=new FormData(recipe);body.set('brand_style_id','midnight-teal');
            const noConfirmation=await post(recipe,body);
            body.set('confirm_brand_style','1');
            body.set('layout_page','1');
            const ambiguous=await post(recipe,body);body.delete('layout_page');
            const response=await post(recipe,body),scope=new URL(response.url);
            const doc=new DOMParser().parseFromString(await response.text(),'text/html');
            const next=form(doc,'brand_style_apply');
            if(!next)return {setup:true,status:response.status,scope:scope.search};
            const nextRevisions=new FormData(next),saved={};
            for(const field of ['colors_revision','styles_revision']) saved[field]=Number(nextRevisions.get(field))===Number(body.get(field))+1;
            const draft=form(doc,'global_colors_save')?.elements.namedItem('colors[primary]')?.value==='#6ce0d3'
                &&form(doc,'global_styles_save')?.elements.namedItem('styles[caption][font]')?.value==='mono';
            const stale=await post(recipe,body);
            oldColor.set('colors_revision',nextRevisions.get('colors_revision'));
            oldStyle.set('styles_revision',nextRevisions.get('styles_revision'));
            const colorsRestored=(await post(color,oldColor)).ok;
            const stylesRestored=(await post(style,oldStyle)).ok;
            return {setup:true,confirmed:noConfirmation.status===422,ambiguous:ambiguous.status===422,stale:stale.status===422,
                scope:response.ok&&scope.pathname==='/'&&scope.searchParams.get('layout_region')==='footer'
                    &&scope.searchParams.get('result')==='brand-style-applied',
                revisions:Object.values(saved).every(Boolean),draft,restored:colorsRestored&&stylesRestored,publicUnchanged:before===await publicCss()};
        })()`);
        check(Object.values(recipeFacts).every(value=>value===true)&&recipeFacts.draft===true,
            'Live brand recipe updates both private drafts atomically and returns to the shared footer '+JSON.stringify(recipeFacts));
        await visit('/');
        check(await evaluate('!document.querySelector("[data-live-layout-canvas]") && !document.body.innerText.includes('+JSON.stringify(sharedMarker)+')'),'Anonymous page excludes shared private draft');
        await visit('/?edit=1');
        const styleFacts=await evaluate(`(async()=>{
            const forms=[...document.querySelectorAll('.live-editor-global-style-form')];
            const save=forms.find(form=>form.querySelector('[name="design_action"]')?.value==='global_colors_save');
            if(!save||forms.length!==4)return {setup:false};
            const original=new FormData(save), changed=new FormData(save);
            const marker=original.get('colors[primary]')==='#123456'?'#234567':'#123456';
            changed.set('colors[primary]',marker);
            const publicBefore=await (await fetch('/design.css',{cache:'no-store'})).text();
            const response=await fetch(save.action,{method:'POST',body:changed,credentials:'same-origin'});
            const result=new URL(response.url).searchParams.get('result');
            const page=new DOMParser().parseFromString(await response.text(),'text/html');
            const next=page.querySelector('input[name="colors_revision"]')?.value;
            const css=await (await fetch('/admin/design/live.css',{cache:'no-store'})).text();
            const publicAfter=await (await fetch('/design.css',{cache:'no-store'})).text();
            let restored=false;
            if(next&&Number(next)===Number(original.get('colors_revision'))+1){
                original.set('colors_revision',next);
                const restore=await fetch(save.action,{method:'POST',body:original,credentials:'same-origin'});
                const restoredCss=await (await fetch('/admin/design/live.css',{cache:'no-store'})).text();
                restored=restore.ok&&restoredCss.includes('.structured-text.vl-global-color-primary{color:'+original.get('colors[primary]')+'}');
            }
            return {setup:true,saved:response.ok&&result==='colors-updated',privatePreview:css.includes('.structured-text.vl-global-color-primary{color:'+marker+'}'),
                publicUnchanged:publicBefore===publicAfter,restored};
        })()`);
        check(styleFacts.setup&&styleFacts.saved&&styleFacts.privatePreview&&styleFacts.publicUnchanged&&styleFacts.restored,
            'Integrated global palette draft saves privately, previews in authorized CSS and restores without publishing '+JSON.stringify(styleFacts));
        await visit('/?edit=1&navigation=1');
        const navFacts=await evaluate(`(async()=>{
            const form=document.querySelector('[data-live-navigation-workspace] [data-visual-navigation]');
            const nav=document.querySelector('[data-live-navigation-preview]');
            if(!form||!nav)return {setup:false};
            const original=new FormData(form), changed=new FormData(form);
            const marker='Private navigation preview '+Date.now();
            const label='navigation_settings[signin][label]';
            changed.set(label,marker);changed.set('navigation_settings[signin][visible]','1');
            const before=await (await fetch('/',{cache:'no-store'})).text();
            const response=await fetch(form.action,{method:'POST',body:changed,credentials:'same-origin'});
            const page=new DOMParser().parseFromString(await response.text(),'text/html');
            const next=page.querySelector('[data-visual-navigation] [name="navigation_revision"]')?.value;
            const preview=page.querySelector('.header-actions')?.textContent.includes(marker)
                &&page.querySelector('[data-live-navigation-preview]')?.hasAttribute('inert');
            const after=await (await fetch('/',{cache:'no-store'})).text();
            let restored=false;
            if(next&&Number(next)===Number(original.get('navigation_revision'))+1){
                original.set('navigation_revision',next);
                const restore=await fetch(form.action,{method:'POST',body:original,credentials:'same-origin'});
                const restoredPage=new DOMParser().parseFromString(await restore.text(),'text/html');
                restored=restore.ok&&restoredPage.querySelector('[data-visual-navigation] [name="'+label+'"]')?.value===original.get(label);
            }
            return {setup:true,scope:new URL(response.url).searchParams.get('navigation')==='1',
                preview:!!preview,publicUnchanged:!before.includes(marker)&&!after.includes(marker),restored};
        })()`);
        check(navFacts.setup&&navFacts.scope&&navFacts.preview&&navFacts.publicUnchanged&&navFacts.restored,
            'Live navigation saves and previews private header without changing public menu '+JSON.stringify(navFacts));
        await visit('/');
        check(await evaluate('!document.querySelector("[data-live-navigation-preview]") && !document.querySelector("[data-visual-navigation]")'),
            'Public page never includes private navigation controls');
        await visit('/?edit=1');
        const newDraftSlug='private-visual-'+Date.now();
        const draftPage=await evaluate(`(async()=>{
            const form=document.querySelector('[data-live-create-page]');
            if(!form)return {setup:false};
            const data=new FormData(form);
            data.set('slug',${JSON.stringify(newDraftSlug)});data.set('title','Private visual fixture');
            data.set('body','Private page body');data.set('status','published');data.set('show_in_menu','1');
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:data,credentials:'same-origin'});
            const url=new URL(response.url),page=new DOMParser().parseFromString(await response.text(),'text/html');
            return {setup:true,ok:response.ok,path:url.pathname,id:url.searchParams.get('id'),edit:url.searchParams.get('edit'),
                privateEditor:page.body.textContent.includes('PRIVATE PAGE EDITOR'),privateBody:page.body.textContent.includes('Private page body')};
        })()`);
        check(draftPage.setup&&draftPage.ok&&draftPage.path==='/admin/page/preview'&&Number.isSafeInteger(Number(draftPage.id))&&Number(draftPage.id)>0&&String(Number(draftPage.id))===draftPage.id&&draftPage.edit==='1'
            &&draftPage.privateEditor&&draftPage.privateBody,'New page is forced to private visual draft despite injected publication fields '+JSON.stringify(draftPage));
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1');
        const draftLayoutFacts=await evaluate(`(()=>{
            const q=s=>document.querySelector(s);
            const form=q('#live-editor-save');
            q('[data-live-workspace-tab="sections"]').click();q('[data-live-add-columns="1"]').click();
            return {scope:form.querySelector('[name="layout_page"]').value===${JSON.stringify(draftPage.id)},
                rows:JSON.parse(q('[data-live-layout-json]').value).rows.length};
        })()`);
        check(draftLayoutFacts.scope&&draftLayoutFacts.rows===1,'New private page accepts layout editing in its own scope');
        await evaluate('document.querySelector(".live-editor-save").click()');
        await until(async()=>{try{return await evaluate('location.pathname==="/admin/page/preview" && new URL(location.href).searchParams.get("result")==="layout-saved" && document.readyState==="complete"');}catch{return false;}},'Private page layout did not save back to private preview');
        check(await evaluate('JSON.parse(document.querySelector("[data-live-layout-json]").value).rows.length===1'),'Private page layout reloads saved draft');
        const starterFacts=await evaluate(`(async()=>{
            const q=selector=>document.querySelector(selector),field=q('[data-live-layout-json]');
            const original=field.value,scope=q('#live-editor-save [name="layout_revision"]').value;
            const select=q('[data-live-starter-select]'),confirm=q('[data-live-starter-confirm]'),load=q('[data-live-starter-apply]');
            if(!select||!confirm||!load)return {setup:false};
            q('[data-live-workspace-tab="templates"]').click();q('[data-live-page-starters]').open=true;
            select.value='noir-gold';select.dispatchEvent(new Event('change',{bubbles:true}));
            const acknowledgement=load.disabled&&field.value===original;
            confirm.click();load.click();
            const changed=field.value!==original&&q('[data-live-layout-canvas]').textContent.includes('Make the first impression unmistakably yours.')&&!confirm.checked;
            const response=await fetch(location.href,{cache:'no-store'});
            const saved=new DOMParser().parseFromString(await response.text(),'text/html');
            const privateDraft= response.ok&&saved.querySelector('[data-live-layout-json]')?.value===original
                &&saved.querySelector('#live-editor-save [name="layout_revision"]')?.value===scope;
            q('[data-live-undo]').click();
            return {setup:true,acknowledgement,changed,privateDraft,restored:field.value===original};
        })()`);
        check(Object.values(starterFacts).every(value=>value===true)&&starterFacts.restored===true,
            'Starter loads into the real private canvas, stays unsaved and is undoable '+JSON.stringify(starterFacts));
        const publicStatus=await evaluate('fetch("/p/"+'+JSON.stringify(newDraftSlug)+',{cache:"no-store"}).then(response=>response.status)');
        check(publicStatus===404,'New draft remains unavailable through ordinary public URL');
        const unsignedDraft=await evaluate(`(async()=>{
            const response=await fetch('/admin/page/preview?id='+${JSON.stringify(draftPage.id)}+'&edit=1',{credentials:'omit',cache:'no-store',redirect:'manual'});
            const html=await response.text();
            return {status:response.status,redirect:response.type==='opaqueredirect',leaked:html.includes('Private page body')||html.includes('PRIVATE PAGE EDITOR')};
        })()`);
        check(!unsignedDraft.leaked&&(unsignedDraft.redirect||[302,303,401,403].includes(unsignedDraft.status)),
            'Unauthenticated preview cannot expose the draft '+JSON.stringify(unsignedDraft));
        await visit('/');
        check(await evaluate('!document.querySelector(".site-nav").textContent.includes("Private visual fixture")'),'New private page stays out of published navigation');
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1&seo=1');
        const seoFacts=await evaluate(`(async()=>{
            const workspace=document.querySelector('[data-live-seo-workspace]');
            const form=workspace?.querySelector('form:has([name="action"][value="save"])');
            if(!form)return {setup:false};
            const payload=new FormData(form),marker='Private SEO '+Date.now();
            payload.set('meta_title',marker);payload.set('meta_description','Private draft search description');
            payload.set('social_title','Private social title');
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin'});
            const url=new URL(response.url),html=await response.text(),doc=new DOMParser().parseFromString(html,'text/html');
            const next=doc.querySelector('[data-live-seo-workspace] form:has([name="action"][value="publish"])');
            const saved=doc.querySelector('[data-live-seo-workspace] input[name="meta_title"]')?.value===marker;
            if(!next)return {setup:true,saved,publishForm:false};
            const publish=new FormData(next);
            publish.set('confirmation','wrong');
            const rejected=await fetch(new URL(next.getAttribute('action'),response.url),{method:'POST',body:publish,credentials:'same-origin'});
            const sitemap=await (await fetch('/sitemap.xml',{cache:'no-store'})).text();
            const publicResponse=await fetch('/p/'+${JSON.stringify(newDraftSlug)},{cache:'no-store'});
            return {setup:true,saved,publishForm:true,scope:url.pathname==='/admin/page/preview'&&url.searchParams.get('id')===${JSON.stringify(draftPage.id)}&&url.searchParams.get('seo_result')==='draft',
                noindex:doc.querySelector('meta[name="robots"]')?.content.includes('noindex')===true,
                wrongConfirmationRejected:rejected.status===422,publicHidden:publicResponse.status===404&&!sitemap.includes('/p/'+${JSON.stringify(newDraftSlug)})};
        })()`);
        check(seoFacts.setup&&seoFacts.saved&&seoFacts.publishForm&&seoFacts.scope&&seoFacts.noindex&&seoFacts.wrongConfirmationRejected&&seoFacts.publicHidden,
            'Integrated private SEO save remains page-scoped, noindex, and requires explicit publication '+JSON.stringify(seoFacts));
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1');
        const libraryFacts=await evaluate(`(async()=>{
            const q=(doc,action)=>doc.querySelector('.live-editor-library-form:has([name="design_action"][value="'+action+'"])');
            const save=q(document,'template_save'),section=q(document,'section_save');
            if(!save||!section)return {setup:false};
            const name='Gate 8 library '+Date.now();
            const post=async(form,fields)=>{
                const body=new FormData(form);for(const [key,value] of Object.entries(fields))body.set(key,value);
                const response=await fetch(form.getAttribute('action'),{method:'POST',body,credentials:'same-origin'});
                return {response,doc:new DOMParser().parseFromString(await response.text(),'text/html')};
            };
            const template=await post(save,{template_name:name});
            const reusable=await post(section,{section_name:name,section_row:'0'});
            const apply=q(template.doc,'template_apply');
            const option=apply&&[...apply.querySelectorAll('option')].find(item=>item.textContent===name);
            const inserted=[...reusable.doc.querySelectorAll('[data-live-insert-section]')].some(item=>item.textContent==='Insert '+name);
            return {setup:true,name,templateSaved:template.response.ok&&!!option,
                sectionSaved:reusable.response.ok&&inserted,
                privateScope:new URL(reusable.response.url).pathname==='/admin/page/preview',
                sameLayout:template.doc.querySelector('[data-live-layout-json]')?.value===document.querySelector('[data-live-layout-json]').value};
        })()`);
        check(libraryFacts.setup&&libraryFacts.templateSaved&&libraryFacts.sectionSaved&&libraryFacts.privateScope&&libraryFacts.sameLayout,
            'Private template and section creation preserves the current layout and returns to draft scope '+JSON.stringify(libraryFacts));
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1');
        const insertedFacts=await evaluate(`(()=>{
            const q=s=>document.querySelector(s),field=q('[data-live-layout-json]'),original=field.value;
            const insert=[...document.querySelectorAll('[data-live-insert-section]')].find(item=>item.textContent==='Insert '+${JSON.stringify(libraryFacts.name)});
            if(!insert)return {setup:false};
            insert.click();
            const copied=JSON.parse(field.value).rows.length===JSON.parse(original).rows.length+1;
            const form=q('.live-editor-library-form:has([name="design_action"][value="template_save"])');
            const blocked=!form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
            q('[data-live-undo]').click();
            return {setup:true,copied,blocked,restored:field.value===original};
        })()`);
        check(insertedFacts.setup&&insertedFacts.copied&&insertedFacts.blocked&&insertedFacts.restored,
            'Reusable section inserts independent private copy, blocks unsaved library actions and supports undo '+JSON.stringify(insertedFacts));
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1&result=template-updated');
        const management = await evaluate(`(async()=>{
            const q=(doc,action)=>doc.querySelector('.live-editor-library-form:has([name="design_action"][value="'+action+'"])');
            const detail=document.querySelector('[data-live-layout-json]'),original=detail?.value;
            const currentName=${JSON.stringify(libraryFacts.name)}, renamed=currentName+' renamed', portableName=currentName+' portable';
            const template=q(document,'template_rename'),section=q(document,'section_rename');
            const exportForm=q(document,'template_export'),importForm=q(document,'template_import');
            if(!template||!section||!exportForm||!importForm||!original)return {setup:false};
            const choose=(form,name)=>{
                const select=form?.querySelector('select');
                if(!select)return false;
                const option=[...select.options].find(item=>item.textContent===name);
                if(option)select.value=option.value;
                return !!option;
            };
            if(![template,section,exportForm].every(form=>choose(form,currentName)))return {setup:false};
            const send=async form=>{
                if(!form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true})))return null;
                return fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),credentials:'same-origin'});
            };
            const savedScope=response=>{
                const url=new URL(response.url);
                return response.ok&&url.pathname==='/admin/page/preview'
                    &&url.searchParams.get('id')===${JSON.stringify(draftPage.id)};
            };
            const doc=async response=>new DOMParser().parseFromString(await response.text(),'text/html');
            template.querySelector('[name="template_name"]').value=renamed;
            const templateResponse=await send(template);
            const stale=await send(template);
            section.querySelector('[name="section_name"]').value=renamed;
            const sectionResponse=await send(section);
            const exported=await send(exportForm);
            if(!templateResponse||!sectionResponse||!exported)return {setup:true,formsSubmitted:false};
            const templateDoc=await doc(templateResponse),sectionDoc=await doc(sectionResponse);
            const portableJson=await exported.text();
            let portable;
            try{portable=JSON.parse(portableJson);}catch(_){return {setup:true,exported:false,exportCode:exported.status};}
            const fileInput=importForm.querySelector('input[type="file"]'),button=importForm.querySelector('button[type="submit"]');
            const field=importForm.querySelector('[name="template_json"]'),status=importForm.querySelector('[role="status"]');
            const setFile=file=>{
                const transfer=new DataTransfer();
                transfer.items.add(file);
                fileInput.files=transfer.files;
                fileInput.dispatchEvent(new Event('change',{bubbles:true}));
            };
            setFile(new File([new Uint8Array(Number(field.dataset.maxBytes)+1)],'too-large.json',{type:'application/json'}));
            const oversizedDenied=button.disabled&&field.value===''&&status.textContent.includes('size limit');
            setFile(new File([portableJson],'portable.json',{type:'application/json'}));
            for(let i=0;i<40&&button.disabled;i++)await new Promise(resolve=>setTimeout(resolve,25));
            const ready=!button.disabled&&field.value===portableJson;
            importForm.querySelector('[name="template_name"]').value=portableName;
            const imported=ready?await send(importForm):null;
            const importedDoc=imported?await doc(imported):null;
            return {setup:true,formsSubmitted:true,
                renamedTemplate:savedScope(templateResponse)&&choose(q(templateDoc,'template_rename'),renamed),
                renamedSection:savedScope(sectionResponse)&&choose(q(sectionDoc,'section_rename'),renamed),
                staleDenied:stale?.status===422,
                exported:exported.ok&&exported.headers.get('content-disposition')?.startsWith('attachment;')
                    &&exported.headers.get('cache-control')?.includes('no-store')&&portable.version===1
                    &&Array.isArray(portable.rows)&&!portableJson.includes('"asset_id"')&&!portableJson.includes('"background_asset_id"'),
                oversizedDenied,ready,
                imported:!!imported&&savedScope(imported)&&choose(q(importedDoc,'template_apply'),portableName),
                sameDraft:importedDoc?.querySelector('[data-live-layout-json]')?.value===original&&detail.value===original};
        })()`);
        check(Object.values(management).every(value=>value===true)&&management.imported===true,
            'Live library renames managed items, refuses stale names, exports and imports portable templates without changing the private draft '+JSON.stringify(management));
        const bundle = await evaluate(`(async()=>{
            const form=(doc,action)=>doc.querySelector('.live-editor-library-form:has([name="design_action"][value="'+action+'"])');
            const exported=form(document,'site_bundle_export'),imported=form(document,'site_bundle_import');
            const draft=document.querySelector('[data-live-layout-json]').value;
            if(!exported||!imported)return {setup:false};
            const post=(target,body)=>fetch(target.getAttribute('action'),{method:'POST',body,credentials:'same-origin'});
            const download=await post(exported,new FormData(exported));
            const raw=await download.text();
            if(!download.ok||!download.headers.get('content-disposition')?.includes('site-design-bundle.json'))return {setup:true,exportCode:download.status};
            const file=imported.querySelector('[type="file"]'),button=imported.querySelector('button[type="submit"]');
            const transfer=new DataTransfer();transfer.items.add(new File([raw],'site-design-bundle.json',{type:'application/json'}));
            file.files=transfer.files;file.dispatchEvent(new Event('change',{bubbles:true}));
            for(let i=0;i<40&&button.disabled;i++)await new Promise(resolve=>setTimeout(resolve,25));
            if(button.disabled||!imported.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true})))return {setup:true,fileReady:false};
            const input=new FormData(imported);
            const unconfirmed=await post(imported,input);
            input.set('confirm_bundle','1');
            const result=await post(imported,input);
            const url=new URL(result.url);
            const doc=new DOMParser().parseFromString(await result.text(),'text/html');
            const next=form(doc,'site_bundle_import');
            const stale=await post(imported,input);
            return {setup:true,fileReady:true,confirmation:unconfirmed.status===422,stale:stale.status===422,
                scope:result.ok&&url.pathname==='/admin/page/preview'&&url.searchParams.get('id')===${JSON.stringify(draftPage.id)}
                    &&url.searchParams.get('result')==='bundle-imported',
                revisions:['colors_revision','styles_revision'].every(name=>Number(next?.elements.namedItem(name)?.value)===Number(input.get(name))+1),
                sameDraft:doc.querySelector('[data-live-layout-json]')?.value===draft};
        })()`);
        check(bundle.setup&&bundle.fileReady&&bundle.confirmation&&bundle.stale&&bundle.scope&&bundle.revisions&&bundle.sameDraft,
            'Portable site bundle imports privately and returns to the original live draft '+JSON.stringify(bundle));
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1');
        const autoStart=await evaluate(`(()=>{
            const q=s=>document.querySelector(s),form=q('#live-editor-save');
            const revision=Number(form.querySelector('[name="layout_revision"]').value);
            const rows=JSON.parse(q('[data-live-layout-json]').value).rows.length;
            const toggle=q('[data-live-autosave]');
            if(!toggle||toggle.checked)return {setup:false};
            toggle.click();q('[data-live-add-columns="1"]').click();
            return {setup:true,revision,rows};
        })()`);
        check(autoStart.setup,'Layout autosave is opt-in');
        await until(async()=>{try{return await evaluate('Number(document.querySelector("#live-editor-save [name=layout_revision]").value)==='+String(autoStart.revision+1)+' && document.querySelector(".live-editor-publish").disabled');}catch{return false;}},'Private autosave did not advance revision and disable stale publication');
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1');
        check(await evaluate('JSON.parse(document.querySelector("[data-live-layout-json]").value).rows.length==='+String(autoStart.rows+1)),'Autosaved rows persist after reload');
        const competing=await evaluate(`(async()=>{
            const q=s=>document.querySelector(s),form=q('#live-editor-save'),payload=new FormData(form);
            const revision=Number(payload.get('layout_revision'));
            payload.set('layout_autosave','1');
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin'});
            const result=await response.json();
            if(!response.ok||result.revision!==revision+1)return false;
            q('[data-live-autosave]').click();q('[data-live-add-columns="1"]').click();
            return true;
        })()`);
        check(competing,'Simulated concurrent saved revision uses existing private draft authority');
        await until(async()=>{try{return await evaluate('document.querySelector("[data-live-autosave]").disabled && !document.querySelector("[data-live-recovery-show]").hidden');}catch{return false;}},'Autosave conflict did not stop and expose recovery');
        const recovered=await evaluate(`(()=>{
            const q=s=>document.querySelector(s),original=q('[data-live-layout-json]').value;
            q('[data-live-recovery-show]').click();
            return q('[data-live-recovery-json]').value===original
                &&q('.live-editor-save').disabled
                &&!q('#live-editor-publish').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}))
                &&q('[data-live-autosave-notice]').textContent.includes('newer revision');
        })()`);
        check(recovered,'Conflicting local edits remain available without a forced overwrite or publication');
        const exported=await evaluate(`(async()=>{
            const q=s=>document.querySelector(s),expected=q('[data-live-layout-json]').value;
            const button=q('[data-live-recovery-download]');
            if(!button)return {setup:false};
            const originalCreate=URL.createObjectURL,originalClick=HTMLAnchorElement.prototype.click;
            let blob=null,filename=null,clicks=0;
            try {
                URL.createObjectURL=function(value){blob=value;return originalCreate.call(URL,value);};
                HTMLAnchorElement.prototype.click=function(){clicks++;filename=this.download;};
                const revision=q('#live-editor-save [name="layout_revision"]').value;
                button.click();
                const content=blob?await blob.text():null;
                return {setup:true,exact:content===expected,format:blob?.type==='application/json',
                    filename:filename==='adult-core-private-layout-recovery.json',clicks,
                    revisionUnchanged:q('#live-editor-save [name="layout_revision"]').value===revision,
                    blocked:q('.live-editor-save').disabled};
            } finally {
                URL.createObjectURL=originalCreate;HTMLAnchorElement.prototype.click=originalClick;
            }
        })()`);
        check(exported.setup&&exported.exact&&exported.format&&exported.filename&&exported.clicks===1&&exported.revisionUnchanged&&exported.blocked,
            'Explicit recovery export contains only the unsaved layout and preserves the conflict guard '+JSON.stringify(exported));
        const recoveryCopy=await evaluate('document.querySelector("[data-live-recovery-json]").value');
        check(await evaluate('!document.querySelector(".live-editor-recovery-import-form").dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}))'),'Unresolved conflict blocks recovery import');
        check(await evaluate('!document.querySelector(".live-editor-history-form").dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}))'),'Conflict blocks history restoration');
        // A same-URL navigation can satisfy visit() before the old document is replaced.
        // Use a distinct URL and require the competing saved revision, not the stale form.
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1&result=layout-saved');
        await until(async()=>await evaluate('Number(document.querySelector("#live-editor-save [name=layout_revision]")?.value)==='+String(autoStart.revision+2)+' && !document.querySelector("[data-live-autosave]")?.disabled'),
            'Reload must expose the competing saved revision and fresh editor');
        const restored=await evaluate(`(async()=>{
            const q=s=>document.querySelector(s),form=q('.live-editor-history-form'),field=q('[data-live-layout-json]');
            if(!form||!field)return {setup:false};
            const before=Number(form.querySelector('[name="layout_revision"]').value);
            const previous=${JSON.stringify(autoStart.revision)};
            const select=form.querySelector('[name="source_revision"]');
            select.value=String(previous);
            if(select.value!==String(previous))return {setup:false};
            q('[data-live-add-columns="1"]').click();
            const blocked=!form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
            q('[data-live-undo]').click();
            const payload=new FormData(form);
            const refused=await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin'});
            payload.set('confirm_restore','1');
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin'});
            const doc=new DOMParser().parseFromString(await response.text(),'text/html');
            return {setup:true,blocked,confirmationRequired:refused.status===422,status:response.status,before,previous,
                reason:response.ok?'':(doc.querySelector('[role="alert"]')?.textContent||'').slice(0,180),
                ok:response.ok,scope:response.url.includes('/admin/page/preview?id=')&&response.url.includes('result=layout-restored'),
                revision:Number(doc.querySelector('#live-editor-save [name="layout_revision"]')?.value)===before+1,
                rows:JSON.parse(doc.querySelector('[data-live-layout-json]')?.value||'{}').rows?.length===${JSON.stringify(autoStart.rows)}};
        })()`);
        check(restored.setup&&restored.blocked&&restored.confirmationRequired&&restored.ok&&restored.scope&&restored.revision&&restored.rows,
            'Live history restores an earlier layout as a new scoped private revision '+JSON.stringify(restored));
        await visit('/admin/page/preview?id='+draftPage.id+'&edit=1&result=layout-restored');
        await until(async()=>await evaluate('Number(document.querySelector("#live-editor-save [name=layout_revision]")?.value)==='+String(autoStart.revision+3)+' && !document.querySelector("[data-live-autosave]")?.disabled'),
            'Recovery import requires the freshly loaded competing revision');
        const importFacts=await evaluate(`(async()=>{
            const q=s=>document.querySelector(s),form=q('.live-editor-recovery-import-form');
            if(!form)return {setup:false};
            const before=q('[data-live-layout-json]').value;
            const revision=Number(form.querySelector('[name="layout_revision"]').value);
            const json=form.querySelector('[data-live-recovery-import-json]');
            const file=form.querySelector('[data-live-recovery-file]');
            const recovery=${JSON.stringify(recoveryCopy)};
            const transfer=new DataTransfer();transfer.items.add(new File([recovery],'recovery.json',{type:'application/json'}));
            file.files=transfer.files;file.dispatchEvent(new Event('change'));
            for(let i=0;i<30&&json.value!==recovery;i++)await new Promise(resolve=>setTimeout(resolve,50));
            const localOnly=json.value===recovery&&q('[data-live-layout-json]').value===before;
            const payload=new FormData(form);
            const unconfirmed=await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin'});
            payload.set('confirm_recovery_import','1');
            payload.set('layout_json','{"version":1,"rows":[{"bad":true}]}');
            const malformed=await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin'});
            payload.set('layout_json',recovery);
            payload.set('layout_revision',String(revision-1));
            const stale=await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin'});
            payload.set('layout_revision',String(revision));
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:payload,credentials:'same-origin'});
            const doc=new DOMParser().parseFromString(await response.text(),'text/html');
            return {setup:true,localOnly,unconfirmed:unconfirmed.status===422,malformed:malformed.status===422,stale:stale.status===422,
                saved:response.ok&&response.url.includes('result=layout-saved'),
                revision:Number(doc.querySelector('#live-editor-save [name="layout_revision"]')?.value)===revision+1,
                rows:JSON.parse(doc.querySelector('[data-live-layout-json]')?.value||'{}').rows?.length===JSON.parse(recovery).rows.length};
        })()`);
        check(importFacts.setup&&importFacts.localOnly&&importFacts.unconfirmed&&importFacts.malformed&&importFacts.stale&&importFacts.saved&&importFacts.revision&&importFacts.rows,
            'Recovery file loads locally, rejects unsafe or stale submissions and saves only a new private draft '+JSON.stringify(importFacts));
        const pageCopySlug=newDraftSlug+'-copy';
        const pageRenameSlug=newDraftSlug+'-renamed';
        const pageDetails=await evaluate(`(async()=>{
            const q=(doc,action)=>doc.querySelector('.live-editor-page-details-form:has([name="action"][value="'+action+'"])');
            const rename=q(document,'rename_live_draft'),copy=q(document,'duplicate_live_draft');
            if(!rename||!copy)return {setup:false};
            const target=new URL(rename.getAttribute('action'),location.href);
            if(target.searchParams.get('id')!==${JSON.stringify(draftPage.id)})return {setup:false,scope:false};
            const payload=new FormData(rename),originalRevision=Number(payload.get('revision'));
            payload.set('title','Renamed private page');payload.set('slug',${JSON.stringify(pageRenameSlug)});
            payload.set('revision',String(originalRevision+1));
            const stale=await fetch(target,{method:'POST',body:payload,credentials:'same-origin'});
            payload.set('revision',String(originalRevision));payload.set('status','published');payload.set('body','Untrusted replacement');
            const renamed=await fetch(target,{method:'POST',body:payload,credentials:'same-origin'});
            const doc=new DOMParser().parseFromString(await renamed.text(),'text/html');
            const next=q(doc,'duplicate_live_draft');
            if(!next)return {setup:false,stale:stale.status,renameStatus:renamed.status,
                path:new URL(renamed.url).pathname,reason:(doc.querySelector('[role="alert"],h1')?.textContent||'').slice(0,160)};
            const copyData=new FormData(next);copyData.set('new_slug',${JSON.stringify(pageCopySlug)});copyData.set('status','published');
            const copied=await fetch(new URL(next.getAttribute('action'),renamed.url),{method:'POST',body:copyData,credentials:'same-origin'});
            const copiedDoc=new DOMParser().parseFromString(await copied.text(),'text/html'),url=new URL(copied.url);
            const visual=q(doc,'duplicate_live_visual_draft');
            if(!visual)return {setup:false,visualForm:false};
            const visualSlug=${JSON.stringify(pageCopySlug)}+'-visual';
            const visualData=new FormData(visual),layoutRevision=Number(visualData.get('layout_revision'));
            const visualAction=new URL(visual.getAttribute('action'),renamed.url);
            visualData.set('new_slug',visualSlug);
            const missingConfirm=await fetch(visualAction,{method:'POST',body:visualData,credentials:'same-origin'});
            const confirmRefused=missingConfirm.status===422&&(await missingConfirm.text()).includes('Confirm copying the saved private visual layout.');
            visualData.set('confirm_visual_copy','1');
            visualData.set('layout_revision',String(layoutRevision+1));
            const staleLayout=await fetch(visualAction,{method:'POST',body:visualData,credentials:'same-origin'});
            const staleRefused=staleLayout.status===422&&(await staleLayout.text()).includes('Page layout changed; reload before copying.');
            visualData.set('layout_revision',String(layoutRevision));
            visualData.set('status','published');visualData.set('layout_json','{"version":1,"rows":[]}');
            const visualCopy=await fetch(visualAction,{method:'POST',body:visualData,credentials:'same-origin'});
            const visualDoc=new DOMParser().parseFromString(await visualCopy.text(),'text/html');
            const sourceLayout=doc.querySelector('[data-live-layout-json]')?.value;
            const copiedLayout=visualDoc.querySelector('[data-live-layout-json]')?.value;
            const visualExact=visualCopy.ok&&sourceLayout===copiedLayout&&JSON.parse(copiedLayout||'{}').rows?.length>0
                &&visualDoc.querySelector('#live-editor-save [name="layout_revision"]')?.value==='1'
                &&new URL(visualCopy.url).searchParams.get('id')!==${JSON.stringify(draftPage.id)};
            const hidden=await Promise.all([${JSON.stringify(pageRenameSlug)},${JSON.stringify(pageCopySlug)},visualSlug].map(slug=>fetch('/p/'+slug,{cache:'no-store'}).then(r=>r.status)));
            const publish=q(visualDoc,'publish_live_page');
            if(!publish)return {setup:false,publishForm:false};
            const publishAction=new URL(publish.getAttribute('action'),visualCopy.url);
            const publishData=new FormData(publish),pageRevision=Number(publishData.get('revision'));
            const wrong=await fetch(publishAction,{method:'POST',body:publishData,credentials:'same-origin'});
            publishData.set('page_confirmation','PUBLISH PAGE');publishData.set('revision',String(pageRevision+1));
            const stalePublish=await fetch(publishAction,{method:'POST',body:publishData,credentials:'same-origin'});
            publishData.set('revision',String(pageRevision));publishData.set('body','Untrusted replacement');
            const published=await fetch(publishAction,{method:'POST',body:publishData,credentials:'same-origin'});
            const publishedDoc=new DOMParser().parseFromString(await published.text(),'text/html');
            const unpublish=q(publishedDoc,'unpublish_live_page');
            const publicResponse=await fetch('/p/'+visualSlug,{cache:'no-store'});
            const publicDoc=new DOMParser().parseFromString(await publicResponse.text(),'text/html');
            const publicSafe=publicResponse.ok&&publicDoc.body.textContent.includes('Private page body')
                &&!publicDoc.body.textContent.includes('Untrusted replacement')
                &&!publicDoc.querySelector('[data-live-layout-json]');
            if(!unpublish)return {setup:false,published:published.status,publicSafe};
            const unpublishData=new FormData(unpublish),unpublishAction=new URL(unpublish.getAttribute('action'),published.url);
            unpublishData.set('page_confirmation','UNPUBLISH PAGE');
            const unpublished=await fetch(unpublishAction,{method:'POST',body:unpublishData,credentials:'same-origin'});
            const privateDoc=new DOMParser().parseFromString(await unpublished.text(),'text/html');
            const visibilityCycle=wrong.status===422&&stalePublish.status===422&&published.ok
                &&new URL(published.url).pathname==='/p/'+visualSlug&&Number(unpublishData.get('revision'))===pageRevision+1
                &&publicSafe&&unpublished.ok&&new URL(unpublished.url).pathname==='/admin/page/preview'
                &&privateDoc.querySelector('[data-live-layout-json]')?.value===copiedLayout
                &&(await fetch('/p/'+visualSlug,{cache:'no-store'})).status===404;
            return {setup:true,visibilityCycle,stale:stale.status===422,renamed:renamed.ok&&doc.body.textContent.includes('Renamed private page'),
                revision:Number(copyData.get('revision'))===originalRevision+1,
                copy:copied.ok&&url.pathname==='/admin/page/preview'&&url.searchParams.get('id')!==${JSON.stringify(draftPage.id)}
                    &&copiedDoc.body.textContent.includes('PRIVATE PAGE EDITOR')&&copiedDoc.body.textContent.includes('Private page body')
                    &&!copiedDoc.body.textContent.includes('Untrusted replacement'),
                noLayout:JSON.parse(copiedDoc.querySelector('[data-live-layout-json]')?.value||'{}').rows?.length===0,
                visualExact,missingConfirm:confirmRefused,staleLayout:staleRefused,
                hidden:hidden.every(status=>status===404)};
        })()`);
        check(pageDetails.setup&&pageDetails.stale&&pageDetails.renamed&&pageDetails.revision&&pageDetails.copy&&pageDetails.noLayout&&pageDetails.visualExact&&pageDetails.missingConfirm&&pageDetails.staleLayout&&pageDetails.hidden&&pageDetails.visibilityCycle,
            'Live draft rename and text duplication retain revision, body, private visibility and independent layout scope '+JSON.stringify(pageDetails));
        const autoPublic=await evaluate('fetch("/p/"+'+JSON.stringify(newDraftSlug)+',{cache:"no-store"}).then(response=>response.status)');
        check(autoPublic===404,'Autosaving private layout does not publish draft page');
        console.log('Gate 8 disposable browser editor persistence: '+checks+' checks.');
    }else{
    for(const width of [320,390,768,1280]){
        await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
        for(const [path,heading,member] of [
            ['/members','Member account',true],
            ['/members/creator?state=private',null,true],
            ['/admin','Welcome to your workspace.',false],
            ['/admin/tiers','Membership tiers',false],
            ['/admin/tiers?view=wizard','Create membership plan',false],
            ['/admin/tiers?view=promotion','Create promotion draft',false],
            ['/admin/design?navigation=1',null,false],
            ['/admin/marketing/seo','Search & social metadata',false],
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
                    privateUpload:!!main?.querySelector('form[enctype="multipart/form-data"] input[name="creator_image"][type="file"]'),
                    memberDashboard:!!main?.querySelector('[data-member-account-dashboard]'),
                    adminGuide:!!main?.querySelector('[data-admin-setup-guide]'),
                    adminSteps:main?.querySelectorAll('[data-admin-setup-guide] .setup-guide-step').length||0,
                    adminGroups:[...document.querySelectorAll('.admin-nav-group')].map(node=>node.textContent.trim()),
                    navHelp:document.querySelectorAll('.admin-nav-link[aria-describedby][title]').length,
                    memberSections:[...main?.querySelectorAll('[data-member-account-dashboard] h2')||[]].map(node=>node.textContent.trim()),
                    memberActions:[...main?.querySelectorAll('nav[aria-label="Member account actions"] a')||[]].map(node=>node.getAttribute('href')),
                    memberCards:main?.querySelectorAll('.member-status-grid article').length||0,
                    navigationBuilder:!!main?.querySelector('[data-visual-navigation]'),
                    navigationRows:main?.querySelectorAll('[data-nav-items] .visual-nav-item').length||0,
                    navigationExternal:!!main?.querySelector('[data-nav-preview] [data-external-preview]'),
                    navigationPreview:main?.querySelector('[data-nav-preview]')?.innerText||'',
                    navigationControls:main?.querySelectorAll('.navigation-setting-control,.navigation-setting-check').length||0,
                    navigationGridColumns:[...main?.querySelectorAll('.navigation-settings-grid,.navigation-action-grid')||[]]
                        .map(grid=>(getComputedStyle(grid).gridTemplateColumns.match(/px/g)||[]).length),
                    navigationPublication:[...main?.querySelectorAll('.navigation-publication-form')||[]].map(form=>{
                        const label=form.querySelector('.navigation-publication-confirm')?.getBoundingClientRect();
                        const button=form.querySelector('button')?.getBoundingClientRect();
                        return {copy:form.querySelector('.navigation-publication-confirm')?.innerText||'',
                            separated:!!label&&!!button&&button.top>=label.bottom&&button.left>=form.getBoundingClientRect().left-1
                                &&button.right<=form.getBoundingClientRect().right+1,
                            fullWidth:!!button&&Math.abs(button.width-form.getBoundingClientRect().width)<=2};
                    })};
            })()`);
            check(facts.width===width&&facts.landmark===1&&facts.skip==='#main-content',label+' responsive landmark');
            check(facts.mainFits,label+' main fits viewport');
            if(member||path==='/admin'||path==='/admin/design?navigation=1'||path==='/admin/marketing/seo')check(facts.noOverflow,label+' no horizontal document overflow');
            if(heading)check(facts.heading===heading,label+' expected heading');
            check(facts.fieldsLabelled,label+' labelled form controls');
            if(path==='/members'){
                check(facts.text.includes('member@test.example')&&facts.text.includes('confirmed'),label+' signed-in account');
                check(facts.memberDashboard&&facts.memberCards===3
                    &&facts.memberSections.includes('Account at a glance')
                    &&facts.memberSections.includes('What would you like to do?')
                    &&facts.memberSections.includes('Membership and billing'),label+' semantic dashboard sections');
                check(['/members/library','/members/notifications','/members/profile','/members/email','/members/password',
                    '/members/sessions','/members/report'].every(route=>facts.memberActions.includes(route)),
                    label+' guarded member task navigation');
                if(width===1280&&process.env.AC_BROWSER_ARTIFACT_DIR){
                    const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                    mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta5-member-account.png'),Buffer.from(screenshot.data,'base64'));
                }
            }
            if(path.startsWith('/members/creator'))check(facts.text.includes('Workspace overview')
                &&facts.text.includes('Private <b>clip</b>')&&facts.current==='/members/creator?state=private'
                &&facts.privateUpload,label+' own filtered private draft and controlled image intake');
            if(path==='/admin'){
                check(facts.adminGuide&&facts.adminSteps===5&&facts.navHelp>=17
                    &&['START HERE','WEBSITE','PEOPLE & ACCESS','SAFETY','OPERATIONS'].every(group=>facts.adminGroups.includes(group)),
                    label+' guided setup and organized contextual navigation');
                if(width===1280&&process.env.AC_BROWSER_ARTIFACT_DIR){
                    const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                    mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-admin-guided-dashboard.png'),Buffer.from(screenshot.data,'base64'));
                }
            }
            if(path==='/admin/tiers')check(facts.text.includes('Create tier label'),label+' owner tier controls');
            if(path==='/admin/tiers?view=wizard'){
                check(facts.text.includes('STEP 1 OF 4')&&facts.text.includes('Plan basics')
                    &&facts.text.includes('Saving does not activate checkout'),label+' guided safe membership plan setup');
                if(width===1280&&process.env.AC_BROWSER_ARTIFACT_DIR){
                    const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                    mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-beta11-membership-wizard.png'),Buffer.from(screenshot.data,'base64'));
                }
            }
            if(path==='/admin/tiers?view=promotion'){
                check(facts.text.includes('DISABLED BY DESIGN')&&facts.text.includes('Campaign details')
                    &&facts.text.includes('Saving cannot activate a code'),label+' private safe promotion planning');
                if(width===1280&&process.env.AC_BROWSER_ARTIFACT_DIR){
                    const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                    mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-membership-promotion-draft.png'),Buffer.from(screenshot.data,'base64'));
                }
            }
            if(path==='/admin/design?navigation=1'){
                check(facts.navigationBuilder&&facts.navigationRows===2&&facts.navigationExternal
                    &&facts.navigationPreview.includes('Support <safe>')
                    &&facts.navigationControls>=12
                    &&facts.navigationGridColumns.every(columns=>columns===(width<=760?1:2))
                    &&facts.navigationPublication.length===2
                    &&facts.navigationPublication.every(item=>item.separated&&item.copy.length>20
                        &&(width>760||item.fullWidth))
                    &&facts.text.includes('Always routes to /members/login')
                    &&facts.text.includes('Billing and entitlement decisions remain server-owned'),
                    label+' installed private global navigation draft and server-owned actions');
                if((width===390||width===1280)&&process.env.AC_BROWSER_ARTIFACT_DIR){
                    const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                    mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-global-navigation-builder-'+(width===390?'mobile':'desktop')+'.png'),Buffer.from(screenshot.data,'base64'));
                }
            }
            if(path==='/admin/marketing/seo'){
                check(facts.text.includes('MARKETING / PUBLIC DISCOVERY')
                    &&facts.text.includes('Private SEO draft')
                    &&facts.text.includes('PUBLISH PAGE SEO')
                    &&facts.text.includes('licensed HTTPS hostname')
                    &&facts.fieldsLabelled,
                    label+' installed private SEO draft and explicit publication controls');
                if((width===390||width===1280)&&process.env.AC_BROWSER_ARTIFACT_DIR){
                    const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                    mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                    writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,'adult-core-page-seo-'+(width===390?'mobile':'desktop')+'.png'),Buffer.from(screenshot.data,'base64'));
                }
            }
            await evaluate('document.querySelector(".skip-link").focus()');
            check(await evaluate('document.activeElement===document.querySelector(".skip-link")'),label+' skip link focus');
            await send('Input.dispatchKeyEvent',{type:'keyDown',key:'Enter',code:'Enter',windowsVirtualKeyCode:13,nativeVirtualKeyCode:13});
            await send('Input.dispatchKeyEvent',{type:'keyUp',key:'Enter',code:'Enter',windowsVirtualKeyCode:13,nativeVirtualKeyCode:13});
            await until(async()=>await evaluate('document.activeElement?.id==="main-content"'),label+' keyboard skip target focus');
            checks++;
        }
    }
    console.log('Gate 8 disposable authenticated Chromium: '+checks+' checks across responsive route/viewport combinations.');
    }
}finally{
    if(ws)ws.close();
    const killGroup=signal=>{if(browser.pid){try{process.kill(-browser.pid,signal);}catch(error){if(error.code!=='ESRCH')throw error;}}};
    killGroup('SIGTERM');
    for(let i=0;i<30&&browser.exitCode===null&&browser.signalCode===null;i++)await delay(100);
    killGroup('SIGKILL');
    if(browser.pid&&browser.exitCode===null&&browser.signalCode===null)
        await new Promise(resolve=>browser.once('exit',resolve));
    for(let i=0;i<5;i++){
        try{rmSync(profile,{recursive:true,force:true});break;}
        catch(error){if(i===4)throw error;await delay(200);}
    }
}
