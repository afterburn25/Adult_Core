import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
if(!globalThis.crypto)Object.defineProperty(globalThis,'crypto',{value:webcrypto});
const events=new EventTarget();
globalThis.addEventListener=events.addEventListener.bind(events);
globalThis.location={origin:'https://fixture.test'};
let pending,requests=0;
globalThis.AdultCorePrivateDownload={assemble:(origin,path,options)=>{
    requests++;
    assert.equal(origin,location.origin);
    assert.equal(path,'/downloads/42/video.mp4');
    options.onProgress(4,12);
    return new Promise((resolve,reject)=>{pending={resolve,reject,signal:options.signal};});
}};
import '../public/assets/private-mp4-controls.js';
const doc={activeElement:null,body:{appendChild(){}},createElement(){
    return {click(){saved.push([this.href,this.download]);},remove(){}};
}};
const saved=[];
class Control extends EventTarget{
    disabled=true;value=0;max=100;hidden=true;textContent='';
    click(){if(!this.disabled)this.dispatchEvent(new Event('click'));}
    focus(){doc.activeElement=this;}
    removeAttribute(name){if(name==='value')this.value=undefined;}
}
const prepare=new Control(),save=new Control(),cancel=new Control(),progress=new Control(),status=new Control();
const map={'[data-download-prepare]':prepare,'[data-download-save]':save,
    '[data-download-cancel]':cancel,progress,'[role="status"]':status};
const panel={dataset:{privateDownload:'/downloads/42/video.mp4'},querySelector:s=>map[s]};
const tick=()=>new Promise(resolve=>setImmediate(resolve));
AdultCoreDownloadControls.mount(panel,doc);
assert.equal(requests,0);
assert.ok(!prepare.disabled&&save.disabled&&cancel.disabled);
prepare.focus();prepare.click();
assert.equal(requests,1);
assert.equal(progress.value,4);
assert.ok(prepare.disabled&&save.disabled&&!cancel.disabled);
const old=pending;
cancel.click();
assert.ok(old.signal.aborted);
old.resolve(new Blob(['stale'],{type:'video/mp4'}));
await tick();
assert.ok(save.disabled&&!prepare.disabled);
assert.deepEqual(saved,[]);
prepare.click();pending.reject(new Error('revoked'));await tick();
assert.ok(save.disabled&&!prepare.disabled);
assert.match(status.textContent,/No file was saved/);
prepare.click();pending.resolve(new Blob(['verified'],{type:'video/mp4'}));await tick();
assert.ok(!save.disabled&&prepare.disabled);
assert.deepEqual(saved,[]);
save.click();
assert.equal(saved.length,1);
assert.equal(saved[0][1],'protected-video.mp4');
assert.match(saved[0][0],/^blob:/);
events.dispatchEvent(new Event('pagehide'));
assert.ok(save.disabled&&!prepare.disabled);
prepare.click();const inflight=pending;
events.dispatchEvent(Object.assign(new Event('adultcore-private-video-denied'),{detail:{assetId:'42'}}));
assert.ok(inflight.signal.aborted&&save.disabled);
inflight.resolve(new Blob(['late']));await tick();
assert.equal(saved.length,1);
console.log('Passed private MP4 control lifecycle: explicit prepare/save, progress, cancellation, denial and cleanup.');
