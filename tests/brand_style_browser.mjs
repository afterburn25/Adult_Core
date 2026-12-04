import {copyFileSync,mkdirSync,mkdtempSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawnSync} from 'node:child_process';
import {fileURLToPath,pathToFileURL} from 'node:url';

const directory=mkdtempSync(join(tmpdir(),'brand-style-browser-'));
const cards=[
    ['noir-gold','Noir Atelier','Editorial serif headlines, warm gold accents and a deep neutral canvas.'],
    ['velvet-plum','Velvet Club','Expressive serif display type with plum surfaces and luminous pink accents.'],
    ['midnight-teal','Midnight Studio','Crisp modern typography, cinematic navy surfaces and clear teal focus.'],
    ['rose-ivory','Rose Editorial','Refined editorial type, light ivory surfaces and restrained rose details.'],
];
try {
    copyFileSync(fileURLToPath(new URL('../public/assets/style.css',import.meta.url)),join(directory,'style.css'));
    const cardHtml=cards.map(([id,name,description])=>`<article class="brand-style-card brand-style-${id}">
      <div class="brand-style-preview"><span class="brand-style-caption">Private collection</span><strong>Distinctly yours.</strong><p>A considered space for work, stories and membership.</p><span class="brand-style-action">Explore the edition</span></div>
      <div class="brand-style-details"><span class="eyebrow">Professional recipe</span><h3>${name}</h3><p>${description}</p><small>Customize before publishing.</small><div class="brand-style-swatches"><i class="brand-style-swatch brand-style-swatch-primary"></i><i class="brand-style-swatch brand-style-swatch-secondary"></i><i class="brand-style-swatch brand-style-swatch-surface"></i><i class="brand-style-swatch brand-style-swatch-text"></i><i class="brand-style-swatch brand-style-swatch-accent"></i></div></div>
      <form class="brand-style-apply"><label><input type="checkbox" required> Replace both private style drafts.</label><button class="button-secondary">Use ${name}</button></form>
    </article>`).join('');
    writeFileSync(join(directory,'index.html'),`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="default-src 'none';script-src 'self';style-src 'self'"><link rel="stylesheet" href="style.css"></head><body class="admin-site"><main class="site-main"><section class="panel brand-style-studio"><div class="brand-style-heading"><div><span class="eyebrow">Coordinated brand system</span><h2>Professional style recipes</h2></div><p>Start with a coordinated palette and typography system, then customize either private draft before publishing.</p></div><div class="brand-style-grid">${cardHtml}</div><output id="result">NOT RUN</output></section></main><script src="assertions.js"></script></body></html>`);
    writeFileSync(join(directory,'assertions.js'),`(() => {
      const result=document.querySelector('#result');
      const check=(condition,message)=>{if(!condition)throw Error(message);};
      try {
        const cards=[...document.querySelectorAll('.brand-style-card')],grid=document.querySelector('.brand-style-grid');
        check(cards.length===4,'four recipes');
        const expected=new URLSearchParams(location.search).get('mode')==='mobile'?1:4;
        check(getComputedStyle(grid).gridTemplateColumns.split(' ').length===expected,'responsive columns');
        check(new Set(cards.map(card=>getComputedStyle(card.querySelector('.brand-style-preview')).backgroundColor)).size===4,'distinct surfaces');
        check(new Set(cards.map(card=>getComputedStyle(card.querySelector('.brand-style-action')).backgroundColor)).size===4,'distinct accents');
        check(new Set(cards.map(card=>getComputedStyle(card.querySelector('strong')).fontFamily)).size>=2,'typography variation');
        for(const form of document.querySelectorAll('form')){check(!form.checkValidity(),'confirmation required');form.querySelector('input').checked=true;check(form.checkValidity(),'confirmed form valid');}
        check(document.documentElement.scrollWidth<=innerWidth,'no horizontal overflow');
        result.textContent='BRAND_STYLE_BROWSER_PASS';
      } catch(error) {result.textContent='BRAND_STYLE_BROWSER_FAIL: '+error.message;}
    })();`);
    const binary=process.env.CHROMIUM_BIN||'chromium';
    const base=pathToFileURL(join(directory,'index.html')).href;
    for(const [mode,size] of [['desktop','1440,1000'],['mobile','500,844']]) {
        const run=spawnSync(binary,['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--allow-file-access-from-files','--dump-dom','--window-size='+size,'--user-data-dir='+join(directory,'profile-'+mode),base+'?mode='+mode],{encoding:'utf8',timeout:30000,maxBuffer:2*1024*1024});
        if(run.error||run.status!==0||!run.stdout?.includes('<output id="result">BRAND_STYLE_BROWSER_PASS</output>')){
            console.error(run.error||run.stderr||'Chromium failed');
            console.error(run.stdout?.match(/<output id="result">.*?<\/output>/)?.[0]||'Browser result missing');
            process.exitCode=1;break;
        }
    }
    if(!process.exitCode&&process.env.BRAND_STYLE_SCREENSHOT_DIR){
        mkdirSync(process.env.BRAND_STYLE_SCREENSHOT_DIR,{recursive:true});
        for(const [mode,size] of [['desktop','1440,1000'],['mobile','500,844']]) {
            const output=join(process.env.BRAND_STYLE_SCREENSHOT_DIR,'brand-styles-'+mode+'.png');
            const shot=spawnSync(binary,['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--allow-file-access-from-files','--hide-scrollbars','--screenshot='+output,'--window-size='+size,'--user-data-dir='+join(directory,'shot-'+mode),base+'?mode='+mode],{encoding:'utf8',timeout:30000});
            if(shot.error||shot.status!==0){console.error(shot.error||shot.stderr||'Screenshot failed');process.exitCode=1;break;}
        }
    }
    if(!process.exitCode)console.log('Brand style desktop/mobile Chromium checks passed.');
} finally {
    rmSync(directory,{recursive:true,force:true});
}
