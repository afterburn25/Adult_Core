/* Purchased MP4 client; loaded only by an authorized activated gallery. */
(function(root){
    'use strict';
    const CHUNK=4194304,MAX=67108864;
    const pathPattern=/^\/downloads\/[1-9][0-9]{0,17}\/video\.mp4$/;
    /**
     * Assemble only a complete, bounded, same-origin purchased download.
     * Server independently authenticates every range; never use provider
     * URLs, localStorage, persistent partial data, or automatic retries.
     * Caller must supply a user-initiated action and handle cancellation.
     */
    async function assemble(origin,path,{signal,onProgress,fetcher=root.fetch.bind(root)}={}){
        if(typeof origin!=='string'||new URL(origin).origin!==origin
            ||!/^https?:\/\//.test(origin)
            ||(root.location&&root.location.origin!==origin)
            ||!root.crypto?.subtle
            ||typeof path!=='string'||pathPattern.exec(path)?.[0]!==path)
            throw new Error('Invalid private download request');
        const url=origin+path;
        const controller=new AbortController();
        const abort=()=>controller.abort();
        if(signal?.aborted)abort();
        signal?.addEventListener('abort',abort,{once:true});
        const parts=[];
        let total=null,identity=null;
        async function read(start,end){
            if(controller.signal.aborted)throw new Error('Private download canceled');
            const timer=setTimeout(abort,30000);
            try{
                const response=await fetcher(url,{method:'GET',credentials:'same-origin',
                    redirect:'error',cache:'no-store',referrerPolicy:'no-referrer',
                    headers:{Range:'bytes='+start+'-'+end},signal:controller.signal});
                if(controller.signal.aborted||response.status!==206||response.url!==url
                    ||response.redirected||!response.body
                    ||response.headers.get('content-type')!=='video/mp4')
                    throw new Error('Private download unavailable');
                const value=response.headers.get('content-range')||'';
                const match=/^bytes (0|[1-9][0-9]{0,7})-(0|[1-9][0-9]{0,7})\/([1-9][0-9]{0,7})$/.exec(value);
                if(!match||match[0]!==value||Number(match[1])!==start||Number(match[2])!==end)
                    throw new Error('Invalid private download range');
                const size=Number(match[3]),length=end-start+1;
                if(size<12||size>MAX||end>=size||(total!==null&&size!==total)
                    ||response.headers.get('content-length')!==String(length))
                    throw new Error('Invalid private download length');
                const digest=response.headers.get('x-ac-download-sha256')||'';
                if(!/^[a-f0-9]{64}$/.test(digest)||digest.length!==64||(identity!==null&&digest!==identity))
                    throw new Error('Private download identity changed');
                identity=digest;
                total=size;
                const bytes=new Uint8Array(length);
                const reader=response.body.getReader();
                let used=0;
                try{
                    while(true){
                        const {done,value}=await reader.read();
                        if(controller.signal.aborted)throw new Error('Private download canceled');
                        if(done)break;
                        if(!(value instanceof Uint8Array)||value.byteLength>length-used)
                            throw new Error('Private download exceeds range');
                        bytes.set(value,used);used+=value.byteLength;
                    }
                    if(used!==length)throw new Error('Incomplete private download range');
                }finally{reader.releaseLock();}
                return bytes;
            }finally{clearTimeout(timer);}
        }
        try{
            // The authorized one-byte probe reveals total size only after
            // server checks. All following requests are explicit bounded ranges.
            parts.push(await read(0,0));
            if(typeof onProgress==='function')onProgress(1,total);
            for(let start=1;start<total;start+=CHUNK){
                parts.push(await read(start,Math.min(total-1,start+CHUNK-1)));
                if(typeof onProgress==='function')onProgress(Math.min(total,start+CHUNK),total);
            }
            if(controller.signal.aborted)throw new Error('Private download canceled');
            const blob=new Blob(parts,{type:'video/mp4'});
            if(blob.size!==total)throw new Error('Incomplete private download');
            const digest=await root.crypto.subtle.digest('SHA-256',await blob.arrayBuffer());
            const actual=Array.from(new Uint8Array(digest),v=>v.toString(16).padStart(2,'0')).join('');
            if(controller.signal.aborted||actual!==identity)throw new Error('Private download integrity failed');
            return blob;
        }catch(_){
            abort();
            throw new Error('Private download unavailable or canceled');
        }finally{
            parts.length=0;
            signal?.removeEventListener('abort',abort);
        }
    }
    root.AdultCorePrivateDownload=Object.freeze({assemble});
})(globalThis);
