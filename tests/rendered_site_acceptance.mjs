import {mkdtempSync,writeFileSync,copyFileSync,rmSync,mkdirSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
const root=fileURLToPath(new URL('../',import.meta.url));
const dir=mkdtempSync(join(tmpdir(),'ac-rendered-acceptance-'));
const themes=['noir-gold','velvet-plum','midnight-teal','rose-ivory'];
try {
    mkdirSync(join(dir,'assets'));
    for(const asset of ['style.css','visual-widgets.js']){
        copyFileSync(join(root,'public/assets',asset),join(dir,'assets',asset));
    }
    // The real PHP renderer supplies the document. Only asset URL locations
    // are rewritten for this offline same-origin fixture; no customer data.
    for(const theme of themes){
        const render=spawnSync('php',[join(root,'tests/rendered_site_acceptance.php'),theme],{encoding:'utf8'});
        if(render.status!==0)throw Error('PHP renderer failed: '+render.stderr);
        const html=render.stdout.replaceAll('href="/assets/','href="assets/').replaceAll('src="/assets/','src="assets/')
            .replace('href="/theme.css"','href="theme.css"').replace('href="/design.css"','href="design.css"');
        writeFileSync(join(dir,theme+'.html'),html);
    }
    writeFileSync(join(dir,'theme.css'),'');writeFileSync(join(dir,'design.css'),'');
    const cases=themes.flatMap(theme=>[320,390,768,1280].map(width=>({theme,width})));
    writeFileSync(join(dir,'index.html'),'<!doctype html><html><body><output id="result">NOT RUN</output>'+
        cases.map(({theme,width})=>'<iframe title="'+theme+' '+width+'" width="'+width+'" height="900" src="'+theme+'.html"></iframe>').join('')+
        '<script src="assert.js"></script></body></html>');
    writeFileSync(join(dir,'assert.js'),`
    window.addEventListener('load',()=>{
      const output=document.querySelector('#result');
      try{
        let checks=0;
        const check=(v,label)=>{if(!v)throw Error(label);checks++;};
        for(const frame of document.querySelectorAll('iframe')){
          const doc=frame.contentDocument,w=frame.contentWindow,label=frame.title;
          const q=s=>doc.querySelector(s),visible=e=>!!e&&e.getBoundingClientRect().width>0&&e.getBoundingClientRect().height>0;
          check(doc.documentElement.lang==='en',label+' document language');
          check(doc.querySelectorAll('main#main-content').length===1,label+' unique main landmark');
          check(doc.querySelectorAll('h1').length===1,label+' unique heading');
          check(q('.skip-link').getAttribute('href')==='#main-content',label+' skip target');
          q('.skip-link').focus();
          check(doc.activeElement===q('.skip-link'),label+' focusable skip link');
          check(visible(q('nav[aria-label="Main navigation"]')),label+' visible navigation');
          check(doc.querySelectorAll('[aria-current="page"]').length===1&&q('[aria-current="page"]').getAttribute('href')==='/p/contact',label+' route-specific current page');
          const details=q('.site-nav-dropdown');
          check(details.open&&visible(q('.site-nav-children a')),label+' active child visible');
          const summary=details.querySelector('summary');
          check(summary.getAttribute('aria-label')==='More pages under About',label+' named disclosure');
          summary.focus();check(doc.activeElement===summary,label+' focusable disclosure');
          summary.click();check(!details.open,label+' disclosure closes');
          summary.click();check(details.open,label+' disclosure reopens');
          const main=q('main'),rect=main.getBoundingClientRect();
          check(rect.left>=-1&&rect.right<=w.innerWidth+1,label+' main fits viewport');
          const heading=q('h1').getBoundingClientRect();
          check(heading.left>=-1&&heading.right<=w.innerWidth+1,label+' heading fits viewport');
          check(doc.documentElement.scrollWidth<=w.innerWidth+1,label+' no document horizontal overflow');
          check(visible(q('.hero-actions a[href="/join"]'))&&visible(q('.hero-actions a[href="/members/login"]')),label+' visible member entry links');
          check(!q('[data-visual-layout-editor]'),label+' public page excludes editor');
        }
        output.textContent='RENDERED_ACCEPTANCE_PASS '+checks;
      }catch(e){output.textContent='RENDERED_ACCEPTANCE_FAIL '+e.message;}
    });
    `);
    const run=spawnSync(process.env.CHROMIUM_BIN||'chromium',['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--allow-file-access-from-files','--dump-dom','--virtual-time-budget=10000','--user-data-dir='+join(dir,'profile'),'file://'+join(dir,'index.html')],{encoding:'utf8',timeout:60000,maxBuffer:8*1024*1024});
    const result=run.stdout?.match(/<output id="result">(.*?)<\/output>/)?.[1];
    if(run.error||run.status!==0||!result?.startsWith('RENDERED_ACCEPTANCE_PASS '))throw Error(result||String(run.error||run.stderr));
    console.log(result+' across 16 theme/viewport combinations');
}finally{rmSync(dir,{recursive:true,force:true});}
