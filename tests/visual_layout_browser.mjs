import {mkdtempSync,writeFileSync,copyFileSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const directory=mkdtempSync(join(tmpdir(),'visual-layout-browser-'));
try {
    copyFileSync(fileURLToPath(new URL('../public/assets/visual-layout-editor.js',import.meta.url)),join(directory,'editor.js'));
    writeFileSync(join(directory,'index.html'),`<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none';script-src 'self';style-src 'self';img-src 'self'"></head><body>
<section data-visual-layout-editor><form>
<input type="hidden" data-layout-json value='{"version":1,"rows":[]}'>
<select data-layout-assets><option value="42">Image 42</option></select>
<select data-section-choice><option value="1" data-section-row='{"columns":[{"width":12,"elements":[{"type":"text","text":"Reusable","size":24,"align":"left"}]}],"gap":16}'>Reusable</option></select>
<button type="button" data-section-insert>Insert section</button>
<button type="button" data-add-columns="2">Add two</button>
<button type="button" data-action="undo">Undo</button><button type="button" data-action="redo">Redo</button>
<button type="button" data-preview-size="phone">Phone</button><button type="button" data-preview-toggle>Preview</button>
<button type="button" data-workspace-toggle>Expand</button><button type="button" draggable="true" data-palette-type="divider">Divider</button>
<div data-layout-canvas></div><p data-layout-status></p><button type="submit" data-layout-save>Save</button>
</form></section><output id="result">NOT RUN</output><script src="editor.js"></script><script src="assertions.js"></script></body></html>`);
    writeFileSync(join(directory,'assertions.js'),`
(() => {
    const q=s=>document.querySelector(s);
    const click=s=>q(s).click();
    const layout=()=>JSON.parse(q('[data-layout-json]').value);
    const check=(condition,message)=>{if(!condition)throw Error(message);};
    const result=q('#result');
    try{
        click('[data-add-columns]');
        check(layout().rows[0].columns.length===2,'add columns');
        const firstAdd=Array.from(q('.visual-column').querySelectorAll('button')).find(b=>b.textContent==='+ Text');
        firstAdd.click();
        const editable=q('.visual-text');
        editable.focus();editable.textContent='Changed text';editable.dispatchEvent(new Event('input',{bubbles:true}));
        check(layout().rows[0].columns[0].elements[0].text==='Changed text','inline text persistence');
        click('[data-action="undo"]');
        check(layout().rows[0].columns[0].elements[0].text==='Edit this text','undo text');
        click('[data-action="redo"]');
        check(layout().rows[0].columns[0].elements[0].text==='Changed text','redo text');
        const destination=q('[aria-label="Move element to another column"]');
        destination.value='0:1';destination.dispatchEvent(new Event('change',{bubbles:true}));
        check(layout().rows[0].columns[1].elements[0].text==='Changed text','move element');
        click('[data-section-insert]');
        check(layout().rows[1].columns[0].elements[0].text==='Reusable','insert reusable section');
        const dataTransfer=new DataTransfer();
        q('[data-palette-type]').dispatchEvent(new DragEvent('dragstart',{bubbles:true,dataTransfer}));
        q('.visual-column').dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer}));
        check(layout().rows[0].columns[0].elements[0].type==='divider','palette insertion');
        click('[data-preview-size="phone"]');click('[data-preview-toggle]');
        check(q('[data-layout-canvas]').dataset.viewport==='phone'&&q('.visual-clean-preview')!==null,'phone clean preview');
        check(q('.visual-preview-text').textContent==='Changed text','preview reflects saved model');
        click('[data-preview-toggle]');
        click('[data-workspace-toggle]');
        check(q('.visual-workspace-expanded')!==null,'expand editor');
        document.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}));
        check(q('.visual-workspace-expanded')===null,'escape expanded mode');
        check(!q('[data-layout-save]').disabled,'valid layout can be saved');
        result.textContent='VISUAL_BROWSER_PASS';
    }catch(error){result.textContent='VISUAL_BROWSER_FAIL: '+error.message;}
})();`);
    const binary=process.env.CHROMIUM_BIN||'chromium';
    const run=spawnSync(binary,['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--allow-file-access-from-files','--dump-dom','--virtual-time-budget=2000','--user-data-dir='+join(directory,'profile'),'file://'+join(directory,'index.html')],{encoding:'utf8',timeout:30000,maxBuffer:4*1024*1024});
    if(run.error||run.status!==0||!run.stdout?.includes('<output id="result">VISUAL_BROWSER_PASS</output>')){
        console.error(run.error||run.stderr||'Chromium failed');
        console.error(run.stdout?.match(/<output id="result">.*?<\/output>/)?.[0]||'Browser result missing');
        process.exitCode=1;
    }else console.log('Visual layout Chromium interaction smoke passed.');
}finally{rmSync(directory,{recursive:true,force:true});}
