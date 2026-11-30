import assert from 'node:assert/strict';
import '../public/assets/private-hls-loader.js';
const origin='https://fixture.test',path='/video/42/master.m3u8';
let calls=0;
const bytes=new TextEncoder().encode('#EXTM3U\n');
const fetcher=async(url,options)=>{
    calls++;
    assert.equal(options.credentials,'same-origin');
    assert.equal(options.redirect,'error');
    assert.equal(options.cache,'no-store');
    return {status:200,url,redirected:false,
        headers:new Headers({'content-type':'application/vnd.apple.mpegurl','content-length':String(bytes.length)}),
        body:new ReadableStream({start(c){c.enqueue(bytes);c.close();}})};
};
const Loader=globalThis.AdultCorePrivateHls.createLoader(origin,path,fetcher);
function load(url,extra={},type=Loader){
    return new Promise(resolve=>{
        const instance=new type();
        instance.load({url,responseType:'text',...extra},{timeout:1000},{
            onSuccess:(result,stats)=>resolve({result,stats}),
            onError:(error)=>resolve({error}),
            onTimeout:()=>resolve({timeout:true})
        });
    });
}
const valid=await load(origin+path);
assert.equal(valid.result.data,'#EXTM3U\n');
assert.equal(valid.stats.loaded,bytes.length);
for(const url of ['https://foreign.test'+path,origin+'/video/43/master.m3u8',
    origin+path+'?secret=1',origin+path+'#fragment',origin+'/video/42/../42/master.m3u8',
    origin+'/video/42/%6daster.m3u8',origin+'/video/42/high/seg-00064.ts',origin+'/admin']){
    assert.ok((await load(url)).error);
}
assert.ok((await load(origin+path,{rangeStart:0,rangeEnd:100})).error);
assert.equal(calls,1);
const segment=globalThis.AdultCorePrivateHls.createLoader(origin,path,async(url,options)=>{
    const r=await fetcher(url,options);
    r.headers.set('content-type','video/mp2t');
    return r;
});
const seg=await new Promise(resolve=>{
    const l=new segment();let progressed=false;
    l.load({url:origin+'/video/42/low/seg-00000.ts',responseType:'arraybuffer',rangeStart:0,rangeEnd:0},{timeout:1000},{
        onProgress:(stats,context,data)=>{progressed=data instanceof ArrayBuffer;},
        onSuccess:(result,stats)=>{l.destroy();resolve({progressed,aborted:stats.aborted,data:result.data});},
        onError:error=>resolve({error}),onTimeout:()=>resolve({timeout:true})
    });
});
assert.ok(seg.progressed&&seg.data instanceof ArrayBuffer&&!seg.aborted);
const redirected=globalThis.AdultCorePrivateHls.createLoader(origin,path,async(url,options)=>({...await fetcher(url,options),redirected:true}));
assert.ok((await load(origin+path,{},redirected)).error);
const oversized=globalThis.AdultCorePrivateHls.createLoader(origin,path,async(url,options)=>{
    const r=await fetcher(url,options);r.headers.delete('content-length');
    r.body=new ReadableStream({start(c){c.enqueue(new Uint8Array(16385));c.close();}});return r;
});
assert.ok((await load(origin+path,{},oversized)).error);
const denied=globalThis.AdultCorePrivateHls.createLoader(origin,path,async(url,options)=>({...await fetcher(url,options),status:404}));
assert.ok((await load(origin+path,{},denied)).error);
console.log('Passed private HLS same-origin loader boundaries.');
