import assert from 'node:assert/strict';
import {createHash,webcrypto} from 'node:crypto';
if(!globalThis.crypto)Object.defineProperty(globalThis,'crypto',{value:webcrypto});
import '../public/assets/private-mp4-download.js';
const {assemble}=globalThis.AdultCorePrivateDownload;
const origin='https://fixture.test',path='/downloads/42/video.mp4';
const source=new Uint8Array(4194304+19);
for(let i=0;i<source.length;i++)source[i]=i%251;
const digest=createHash('sha256').update(source).digest('hex');
const calls=[];
const fetcher=async(url,opts)=>{
    assert.equal(url,origin+path);
    assert.equal(opts.method,'GET');
    assert.equal(opts.credentials,'same-origin');
    assert.equal(opts.redirect,'error');
    assert.equal(opts.cache,'no-store');
    assert.equal(opts.referrerPolicy,'no-referrer');
    const m=/^bytes=(\d+)-(\d+)$/.exec(opts.headers.Range);
    assert.ok(m);
    const start=Number(m[1]),end=Number(m[2]);
    calls.push([start,end]);
    const bytes=source.slice(start,end+1);
    return {status:206,url,redirected:false,
        headers:new Headers({'content-type':'video/mp4','content-range':'bytes '+start+'-'+end+'/'+source.length,
            'content-length':String(bytes.length),'x-ac-download-sha256':digest}),
        body:new ReadableStream({start(c){c.enqueue(bytes);c.close();}})};
};
const blob=await assemble(origin,path,{fetcher});
assert.equal(blob.type,'video/mp4');
assert.equal(blob.size,source.length);
assert.deepEqual(new Uint8Array(await blob.arrayBuffer()),source);
assert.deepEqual(calls,[[0,0],[1,4194304],[4194305,source.length-1]]);
const before=calls.length;
for(const bad of ['/downloads/0/video.mp4','/downloads/042/video.mp4',path+'?id=1',
    path+'#x',path+'\n','/downloads/42/../42/video.mp4','https://foreign.test'+path]){
    await assert.rejects(assemble(origin,bad,{fetcher}));
}
assert.equal(calls.length,before);
for(const alter of [
    r=>({...r,status:200}),
    r=>({...r,status:404}),
    r=>({...r,redirected:true}),
    r=>({...r,url:'https://foreign.test'+path}),
    r=>{r.headers.set('content-type','text/html');return r;},
    r=>{r.headers.set('content-range','bytes 0-0/67108865');return r;},
    r=>{r.headers.set('content-length','2');return r;},
    r=>{r.headers.delete('content-range');return r;},
    r=>{r.headers.delete('x-ac-download-sha256');return r;},
    r=>{r.headers.set('x-ac-download-sha256','a'.repeat(63));return r;},
    r=>{r.body=new ReadableStream({start(c){c.close();}});return r;},
    r=>{r.body=new ReadableStream({start(c){c.enqueue(new Uint8Array(2));c.close();}});return r;}
]){
    await assert.rejects(assemble(origin,path,{fetcher:async(u,o)=>alter(await fetcher(u,o))}));
}
let requests=0;
await assert.rejects(assemble(origin,path,{fetcher:async(u,o)=>{
    const r=await fetcher(u,o);return ++requests===2?{...r,status:404}:r;
}}));
assert.equal(requests,2,'revocation stops later ranges and releases no Blob');
requests=0;
await assert.rejects(assemble(origin,path,{fetcher:async(u,o)=>{
    const r=await fetcher(u,o);
    if(++requests===2)r.headers.set('content-range','bytes 1-4194304/'+(source.length+1));
    return r;
}}));
assert.equal(requests,2,'changed size stops assembly');
requests=0;
await assert.rejects(assemble(origin,path,{fetcher:async(u,o)=>{
    const r=await fetcher(u,o);
    if(++requests===2)r.headers.set('x-ac-download-sha256','0'.repeat(64));
    return r;
}}));
assert.equal(requests,2,'Same-length replacement identity stops assembly');
requests=0;
await assert.rejects(assemble(origin,path,{fetcher:async(u,o)=>{
    const r=await fetcher(u,o);
    if(++requests===1)r.body=new ReadableStream({start(c){c.enqueue(new Uint8Array([255]));c.close();}});
    return r;
}}));
assert.equal(requests,3,'Whole-object digest detects changed bytes despite matching headers');
const abort=new AbortController();
abort.abort();
await assert.rejects(assemble(origin,path,{signal:abort.signal,fetcher:()=>{throw Error('must not fetch');}}));
const mid=new AbortController();
await assert.rejects(assemble(origin,path,{signal:mid.signal,fetcher:async(u,o)=>{
    const r=await fetcher(u,o);mid.abort();return r;
}}));
console.log('Passed bounded private MP4 client: exact bytes, malformed responses, revocation and cancellation.');
