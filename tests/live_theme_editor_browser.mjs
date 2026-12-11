import {copyFileSync,mkdtempSync,rmSync,writeFileSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const directory=mkdtempSync(join(tmpdir(),'adult-core-live-theme-editor-'));
try{
    copyFileSync(fileURLToPath(new URL('../public/assets/live-theme-editor.js',import.meta.url)),join(directory,'theme-editor.js'));
    copyFileSync(fileURLToPath(new URL('../public/assets/style.css',import.meta.url)),join(directory,'style.css'));
    const transform=(x,layer)=>({desktop:{x,y:50,scale:100,layer,alignment:'center',visible:true},tablet:{x,y:50,scale:95,layer,alignment:'center',visible:true},mobile:{x,y:55,scale:90,layer,alignment:'center',visible:true}});
    const effects={opacity:100,brightness:100,contrast:100,shadow:'none',glow:'none',outline:'none',soft_fade:'none'};
    const state={theme_id:'midnight-luxury',page_id:'home',revision:3,published_revision:2,
        customization:{version:1,theme_id:'midnight-luxury',slots:{hero_background:[{source:{kind:'none'}}],hero_cutout_primary:[{source:{kind:'none'}}]}},
        assignments:[
            {role:'hero_background',slot_index:0,type:'background',source:{kind:'package',logical_key:'hero_background'},responsive:transform(50,1),effects},
            {role:'hero_cutout_primary',slot_index:0,type:'creator_cutout',source:{kind:'package',logical_key:'demo-hero_cutout_primary'},responsive:transform(31,5),effects},
        ],
        defaults:[
            {role:'hero_background',slot_index:0,type:'background',source:{kind:'package',logical_key:'hero_background'},responsive:transform(50,1),effects},
            {role:'hero_cutout_primary',slot_index:0,type:'creator_cutout',source:{kind:'package',logical_key:'demo-hero_cutout_primary'},responsive:transform(31,5),effects},
        ],
        package_assets:[
            {key:'hero_background',path:'assets/hero-environment.webp',type:'background',demo:false,category:'environment'},
            {key:'demo-hero_cutout_primary',path:'assets/demo-cutout.webp',type:'creator_cutout',demo:true,category:'creator'},
        ],
        design_assets:[{id:44,mime:'image/webp',public_ok:true},{id:43,mime:'image/jpeg',public_ok:true},{id:42,mime:'image/png',public_ok:false}],design_assets_next_before:42,
    };
    writeFileSync(join(directory,'artwork.svg'),'<svg xmlns="http://www.w3.org/2000/svg" width="600" height="400"><rect width="600" height="400" fill="#42111d"/></svg>');
    writeFileSync(join(directory,'cutout.svg'),'<svg xmlns="http://www.w3.org/2000/svg" width="240" height="360"><rect x="60" width="120" height="360" rx="60" fill="#f5bfd1"/></svg>');
    writeFileSync(join(directory,'index.html'),`<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none';script-src 'self';style-src 'self';img-src 'self'"><link rel="stylesheet" href="style.css"><style>.theme-public-scene{position:relative;width:760px;height:480px}.theme-public-scene img{position:absolute;width:320px;height:360px;object-fit:cover}</style></head><body class="live-page-editor-active">
<main><section class="theme-public-scene" aria-hidden="true"><img src="artwork.svg" class="theme-public-background" data-theme-role="hero_background" data-canvas-slot-index="0" aria-hidden="true"><img src="cutout.svg" class="theme-public-creator_cutout" data-theme-role="hero_cutout_primary" data-canvas-slot-index="0" aria-hidden="true"></section></main>
<div data-live-page-editor><button type="button" data-live-device="desktop">Desktop</button><button type="button" data-live-device="tablet">Tablet</button><button type="button" data-live-device="phone">Mobile</button><button type="button" data-live-theme-cutouts>Preview without creator cutouts</button><button type="button" data-live-theme-undo disabled>Undo theme change</button><button type="button" data-live-theme-redo disabled>Redo theme change</button><nav data-live-theme-layer-tree></nav><nav data-live-theme-unified-layer-tree></nav><button type="submit" form="live-editor-theme-save" data-live-theme-save disabled>Save theme imagery draft</button><span data-live-selection-label></span><div data-live-empty></div><div data-live-fields hidden></div><div data-live-structure-fields hidden></div><div data-live-theme-inspector hidden></div><output data-live-status></output></div>
<form id="live-editor-theme-save"><textarea data-live-theme-customization>${JSON.stringify(state.customization)}</textarea><textarea data-live-theme-state>${JSON.stringify(state)}</textarea></form><output id="result">NOT RUN</output><script src="theme-editor.js"></script><script src="assertions.js"></script></body></html>`);
    writeFileSync(join(directory,'assertions.js'),`(async()=>{const q=s=>document.querySelector(s),qa=s=>[...document.querySelectorAll(s)],check=(value,message)=>{if(!value)throw Error(message);},doc=()=>JSON.parse(q('[data-live-theme-customization]').value),field=text=>{const label=qa('[data-live-theme-inspector] label').find(item=>item.firstChild?.textContent===text);if(!label)throw Error('Missing field '+text);return label.querySelector('input,select');};try{
const background=q('[data-theme-role="hero_background"]'),cutout=q('[data-theme-role="hero_cutout_primary"]');
const handlesHidden=()=>qa('.live-theme-handle').length===2&&qa('.live-theme-handle').every(handle=>getComputedStyle(handle).display==='none');
check(handlesHidden(),'unselected artwork handles are actually hidden by CSS');
check(q('.theme-public-scene').getAttribute('aria-hidden')===null&&background.tabIndex===0&&cutout.tabIndex===0,'editable artwork is available to pointer and keyboard users');
check(qa('[data-live-theme-layer-tree] button').length===2&&qa('[data-live-theme-unified-layer-tree] button').length===2,'the same real theme layers appear in both workspace views');
background.click();check(!q('[data-live-theme-inspector]').hidden&&q('[data-live-selection-label]').textContent==='Hero Background · 1','background opens the unified properties panel');
check(doc().slots.hero_background[0].source.kind==='none','selection alone does not materialize or dirty a default assignment');
check([...field('Uploaded Design Image').options].some(option=>option.value==='43'),'background source accepts JPEG candidates');
check(q('[data-live-theme-unified-layer-tree] button[aria-pressed="true"]')?.textContent.includes('Hero Background'),'canvas selection updates the unified artwork tree');
const horizontal=field('Horizontal position (%)');horizontal.value='67';horizontal.dispatchEvent(new Event('change',{bubbles:true}));
check(doc().slots.hero_background[0].responsive.desktop.x===67&&background.style.left==='67%','background position edits the rendered layer and private document');
cutout.click();check(q('[data-live-theme-inspector]').textContent.includes('Preview-only demo'),'demo cutout is explicitly preview-only before replacement');
check(handlesHidden(),'preview-only demo cannot expose move or resize handles');
const replacement=field('Uploaded transparent image');check([...replacement.options].every(option=>!option.textContent.includes('Image #43')),'creator replacement rejects JPEG choices');
const sourceBefore=q('[data-live-theme-customization]').value,search=q('[data-live-theme-asset-search]');
search.value='42 private';search.dispatchEvent(new Event('input',{bubbles:true}));
check(replacement.options.length===2&&replacement.options[1].value==='42'&&q('[data-live-theme-asset-results]').textContent.includes('1 of 2'),'theme media search narrows eligible candidates');
check(q('[data-live-theme-customization]').value===sourceBefore,'searching theme media does not mutate the private document');
replacement.value='42';replacement.dispatchEvent(new Event('change',{bubbles:true}));
check(doc().slots.hero_cutout_primary[0].source.kind==='design'&&doc().slots.hero_cutout_primary[0].source.asset_id===42,'transparent Design Image replaces only the selected cutout');
check(doc().slots.hero_cutout_primary[0].responsive.desktop.x===31&&doc().slots.hero_background[0].responsive.desktop.x===67,'replacement preserves cutout transforms and independent background edits');
const nextSearch=q('[data-live-theme-asset-search]');nextSearch.value='webp';nextSearch.dispatchEvent(new Event('input',{bubbles:true}));
const nextPicker=field('Uploaded transparent image');check(nextPicker.value==='42'&&[...nextPicker.options].some(option=>option.value==='44')&&q('[data-live-theme-asset-results]').textContent.includes('current source retained'),'filtering retains the assigned theme source');
nextSearch.value='no such image';nextSearch.dispatchEvent(new Event('input',{bubbles:true}));
check(nextPicker.value==='42'&&q('[data-live-theme-asset-results]').textContent.includes('0 of 2'),'empty results preserve current assignment');
check(doc().slots.hero_cutout_primary[0].source.asset_id===42,'filtering has no source mutation');
const beforeUpload=q('[data-live-theme-customization]').value;
window.dispatchEvent(new CustomEvent('adultcore-live-design-image-uploaded',{detail:{id:45,mime:'image/webp',public_ok:false}}));
window.dispatchEvent(new CustomEvent('adultcore-live-design-image-uploaded',{detail:{id:46,mime:'image/jpeg',public_ok:false}}));
const updatedPicker=field('Uploaded transparent image');
check(updatedPicker.value==='42'&&[...updatedPicker.options].some(option=>option.value==='45')&&![...updatedPicker.options].some(option=>option.value==='46'),'new upload becomes a role-eligible candidate, without assigning it');
check(q('[data-live-theme-customization]').value===beforeUpload,'upload inventory refresh leaves theme draft unchanged');
const realFetch=window.fetch,requests=[];
let failPage=false;
const fixtureAsset=(id,mime='image/png')=>({id,mime,byte_size:1024,public_ok:false});
window.fetch=async url=>{
    requests.push(url);
    if(failPage)return new Response('{}',{status:503,headers:{'Content-Type':'application/json'}});
    const assets=url.endsWith('before=42')?[fixtureAsset(41),fixtureAsset(40,'image/jpeg')]:[fixtureAsset(46,'image/jpeg'),fixtureAsset(45,'image/webp'),fixtureAsset(44,'image/webp'),fixtureAsset(43,'image/jpeg'),fixtureAsset(42)];
    return new Response(JSON.stringify({assets,next_before:null}),{status:200,headers:{'Content-Type':'application/json'}});
};
const settlePage=async()=>{
    for(let i=0;i<100;i++){
        if(!q('[data-live-theme-media-status]').textContent.includes('Loading theme image page'))return;
        await new Promise(resolve=>setTimeout(resolve,20));
    }
    throw Error('Theme image page did not settle');
};
check(!q('[data-live-theme-media-older]').disabled&&q('[data-live-theme-media-newer]').disabled,'theme cursor initially enables older page');
q('[data-live-theme-media-older]').click();await settlePage();
const olderPicker=field('Uploaded transparent image');
check(requests[0]==='/admin/design/assets?before=42'&&olderPicker.value==='42'
    &&olderPicker.selectedOptions[0].disabled&&[...olderPicker.options].some(option=>option.value==='41')
    &&![...olderPicker.options].some(option=>option.value==='40'),'older theme page retains assigned source and excludes JPEG cutout candidates');
check(q('[data-live-theme-customization]').value===beforeUpload,'theme page browse does not alter private assignment');
failPage=true;q('[data-live-theme-media-newer]').click();await settlePage();
check(q('[data-live-theme-media-status]').textContent.includes('Could not load')&&olderPicker.value==='42'&&!q('[data-live-theme-media-newer]').disabled,'theme media failure retains source and allows retry');
failPage=false;q('[data-live-theme-media-newer]').click();await settlePage();
check(requests.at(-1)==='/admin/design/assets'&&field('Uploaded transparent image').value==='42'&&q('[data-live-theme-media-newer]').disabled,'newest theme page restores known assigned source');
check(q('[data-live-theme-customization]').value===beforeUpload,'theme navigation leaves unsaved draft unchanged');
window.fetch=realFetch;
qa('[data-live-theme-inspector] button').find(button=>button.textContent==='Restore signed theme default').click();check(doc().slots.hero_cutout_primary[0].source.kind==='none'&&cutout.src.includes('demo-hero_cutout_primary'),'restore previews the actual signed default rather than the prior replacement');q('[data-live-theme-undo]').click();check(doc().slots.hero_cutout_primary[0].source.asset_id===42,'undo restores the replacement after signed-default preview');
const cutoutX=field('Horizontal position (%)');cutoutX.value='46';cutoutX.dispatchEvent(new Event('change',{bubbles:true}));check(doc().slots.hero_cutout_primary[0].responsive.desktop.x===46,'replacement cutout is positionable');
q('[data-live-theme-undo]').click();check(doc().slots.hero_cutout_primary[0].responsive.desktop.x===31,'theme undo restores the prior cutout position');q('[data-live-theme-redo]').click();check(doc().slots.hero_cutout_primary[0].responsive.desktop.x===46,'theme redo restores the cutout position');
q('[data-live-theme-unified-layer-tree] button[aria-pressed="true"]').click();check(q('[data-live-selection-label]').textContent==='Hero Cutout Primary · 1','unified layer selection opens the same theme inspector');
for(const cls of ['live-editor-previewing','live-editor-mobile-layers','live-editor-mobile-inspector']){
    document.body.classList.add(cls);check(handlesHidden(),cls+' suppresses canvas handles immediately');document.body.classList.remove(cls);
}
q('[data-live-theme-cutouts]').click();check(cutout.hidden&&!background.hidden,'cutout-free preview preserves environment artwork');check(handlesHidden(),'hidden artwork cannot retain visible handles');q('[data-live-theme-cutouts]').click();check(!cutout.hidden,'cutout-free preview is reversible');
q('[data-live-device="phone"]').click();check(field('Horizontal position (%)').value==='31','mobile mode exposes independent responsive placement');check(!q('[data-live-theme-save]').disabled,'theme changes enable the private draft save action');
let submitted=false;q('#live-editor-theme-save').addEventListener('submit',event=>{event.preventDefault();submitted=true;});q('#live-editor-theme-save').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));check(submitted&&doc().slots.hero_cutout_primary[0].source.asset_id===42,'save form receives the complete bounded theme customization');
window.dispatchEvent(new CustomEvent('adultcore-live-layout-select'));check(handlesHidden(),'switching to structural editing hides artwork handles');
q('#result').textContent='LIVE_THEME_EDITOR_BROWSER_PASS';}catch(error){q('#result').textContent='LIVE_THEME_EDITOR_BROWSER_FAIL: '+error.message;}})();`);
    const binary=process.env.CHROMIUM_BIN||(process.platform==='win32'?'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe':'chromium');
    for(const [device,size] of [['desktop','1440,1000'],['mobile','390,844']]){
        const run=spawnSync(binary,['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--allow-file-access-from-files','--dump-dom','--window-size='+size,'--virtual-time-budget=12000','--user-data-dir='+join(directory,'profile-'+device),'file://'+join(directory,'index.html')],{encoding:'utf8',timeout:60000,maxBuffer:8*1024*1024});
        if(run.error||run.status!==0||!run.stdout?.includes('<output id="result">LIVE_THEME_EDITOR_BROWSER_PASS</output>')){
            console.error(run.error||run.stderr||'Browser failed at '+device);console.error(run.stdout?.match(/<output id="result">.*?<\/output>/)?.[0]||'Browser result missing');process.exitCode=1;break;
        }
    }
    if(!process.exitCode)console.log('Live theme editor desktop/mobile Chromium interaction smoke passed.');
}finally{rmSync(directory,{recursive:true,force:true});}
