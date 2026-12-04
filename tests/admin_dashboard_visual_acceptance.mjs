import {copyFileSync,existsSync,mkdirSync,mkdtempSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const root=fileURLToPath(new URL('../',import.meta.url));
const temp=mkdtempSync(join(tmpdir(),'ac-admin-dashboard-'));
const browser=process.env.CHROMIUM_BIN
    ||(process.platform==='win32'?'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe':'chromium');
try{
    const render=spawnSync('php',[join(root,'tests/admin_dashboard_visual_fixture.php')],{encoding:'utf8'});
    if(render.status!==0)throw Error('Dashboard renderer failed: '+render.stderr);
    const dashboard=render.stdout.replace('href="/assets/style.css"','href="style.css"');
    writeFileSync(join(temp,'dashboard.html'),dashboard);
    copyFileSync(join(root,'public/assets/style.css'),join(temp,'style.css'));
    writeFileSync(join(temp,'index.html'),'<!doctype html><html><body><output id="result">NOT RUN</output>'
        +'<iframe title="mobile" width="390" height="1100" src="dashboard.html"></iframe>'
        +'<iframe title="desktop" width="1280" height="1100" src="dashboard.html"></iframe>'
        +'<script src="assert.js"></script></body></html>');
    writeFileSync(join(temp,'assert.js'),`
window.addEventListener('load',()=>{
 const output=document.querySelector('#result');
 try{let checks=0;const check=(v,l)=>{if(!v)throw Error(l);checks++;};
 for(const frame of document.querySelectorAll('iframe')){
  const doc=frame.contentDocument,w=frame.contentWindow,label=frame.title;
  check(doc.querySelectorAll('main#main-content').length===1,label+' main landmark');
  check(doc.querySelectorAll('[data-admin-setup-guide] .setup-guide-step').length===5,label+' five guide steps');
  check(doc.querySelector('[role=progressbar]').getAttribute('aria-valuenow')==='40',label+' persisted progress');
  check(['START HERE','WEBSITE','PEOPLE & ACCESS','SAFETY','OPERATIONS'].every(group=>[...doc.querySelectorAll('.admin-nav-group')].some(node=>node.textContent.trim()===group)),label+' grouped nav');
  check([...doc.querySelectorAll('.admin-nav-link[aria-describedby]')].every(link=>doc.getElementById(link.getAttribute('aria-describedby'))),label+' described nav links');
  check(doc.documentElement.scrollWidth<=w.innerWidth+1,label+' no horizontal overflow');
  const main=doc.querySelector('main').getBoundingClientRect();check(main.left>=-1&&main.right<=w.innerWidth+1,label+' main fits');
 }output.textContent='ADMIN_DASHBOARD_VISUAL_PASS '+checks;
 }catch(error){output.textContent='ADMIN_DASHBOARD_VISUAL_FAIL '+error.message;}
});`);
    const common=['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--allow-file-access-from-files'];
    const run=spawnSync(browser,[...common,'--dump-dom','--virtual-time-budget=10000','--user-data-dir='+join(temp,'profile-check'),'file:///'+join(temp,'index.html').replaceAll('\\','/')],
        {encoding:'utf8',timeout:60000,maxBuffer:8*1024*1024});
    const result=run.stdout?.match(/<output id="result">(.*?)<\/output>/)?.[1];
    if(run.error||run.status!==0||!result?.startsWith('ADMIN_DASHBOARD_VISUAL_PASS '))throw Error(result||String(run.error||run.stderr));
    if(process.env.AC_ADMIN_SCREENSHOT_DIR){
        mkdirSync(process.env.AC_ADMIN_SCREENSHOT_DIR,{recursive:true});
        const output=join(process.env.AC_ADMIN_SCREENSHOT_DIR,'adult-core-admin-guided-dashboard.png');
        const shot=spawnSync(browser,[...common,'--hide-scrollbars','--window-size=1440,1200','--user-data-dir='+join(temp,'profile-shot'),
            '--screenshot='+output,'file:///'+join(temp,'dashboard.html').replaceAll('\\','/')],{encoding:'utf8',timeout:60000});
        if(shot.error||shot.status!==0||!existsSync(output))throw Error(String(shot.error||shot.stderr||'Screenshot missing'));
    }
    console.log(result+' across mobile and desktop renderings');
}finally{rmSync(temp,{recursive:true,force:true});}
