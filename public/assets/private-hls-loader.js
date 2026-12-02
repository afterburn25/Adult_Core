/* Experimental local HLS loader. Not loaded by production member pages. */
(function(root) {
    'use strict';
    const master = /^\/video\/([1-9][0-9]{0,17})\/master\.m3u8$/;
    const part = /^\/video\/([1-9][0-9]{0,17})\/(master\.m3u8|(?:low|high)\/(?:index\.m3u8|seg-000(?:[0-5][0-9]|6[0-3])\.ts))$/;
    function createLoader(origin, masterPath, fetcher = root.fetch.bind(root)) {
        const id = master.exec(masterPath)?.[1];
        if (!id || new URL(origin).origin !== origin || !/^https?:\/\//.test(origin)) {
            throw new Error('Invalid private playback origin');
        }
        function resolve(input) {
            // hls.js supplies absolute URLs. Do not normalize traversal, query,
            // fragments, escaped paths, credentials or alternative origins.
            if (typeof input !== 'string' || !input.startsWith(origin + '/')) throw new Error('Foreign video request');
            const path = input.slice(origin.length);
            if (part.exec(path)?.[1] !== id) throw new Error('Invalid private video path');
            return {url: input, segment: path.endsWith('.ts')};
        }
        return class PrivateLoader {
            constructor() {
                this.stats = {aborted:false,loaded:0,retry:0,total:0,chunkCount:0,bwEstimate:0,
                    loading:{start:0,first:0,end:0},parsing:{start:0,end:0},buffering:{start:0,first:0,end:0}};
                this.context = null; this.controller = null; this.timer = null; this.done = false;
            }
            load(context, config, callbacks) {
                if (this.context !== null || this.done) throw new Error('Loader is single-use');
                this.context = context;
                this.stats.loading.start = performance.now();
                let route;
                try {
                    route = resolve(context.url);
                    // HLS.js 1.7.4 initializes non-ranged fragments to 0/0.
                    if ((context.rangeStart != null && context.rangeStart !== 0) ||
                        (context.rangeEnd != null && context.rangeEnd !== 0)) throw new Error('Ranges unavailable');
                    if (context.responseType !== (route.segment ? 'arraybuffer' : 'text')) throw new Error('Wrong response type');
                } catch (_) {
                    this.done = true;
                    callbacks.onError({code:0,text:'Invalid private media request'}, context, null, this.stats);
                    return;
                }
                this.controller = new AbortController();
                const timeout = Math.min(15000, Math.max(1000, Number(config.timeout) || 10000));
                this.timer = setTimeout(() => {
                    if (this.done) return;
                    this.done = true; this.controller.abort();
                    callbacks.onTimeout(this.stats, context, null);
                }, timeout);
                this.read(route, context, callbacks);
            }
            async read(route, context, callbacks) {
                try {
                    const response = await fetcher(route.url, {method:'GET',credentials:'same-origin',
                        redirect:'error',cache:'no-store',referrerPolicy:'no-referrer',signal:this.controller.signal});
                    if (this.done) return;
                    this.stats.loading.first = performance.now();
                    const cap = route.segment ? 8388608 : 16384;
                    const mime = (response.headers.get('content-type') || '').split(';')[0].trim().toLowerCase();
                    const expected = route.segment ? 'video/mp2t' : 'application/vnd.apple.mpegurl';
                    if ([401,403,404].includes(response.status)){
                        this.done=true;clearTimeout(this.timer);this.controller.abort();
                        if(typeof root.dispatchEvent==='function'&&typeof root.CustomEvent==='function')
                            root.dispatchEvent(new root.CustomEvent('adultcore-private-video-denied',{detail:{assetId:id}}));
                        callbacks.onError({code:response.status,text:'Private media unavailable'},context,null,this.stats);
                        return;
                    }
                    if (response.status !== 200 || response.url !== route.url || response.redirected || mime !== expected || !response.body)
                        throw new Error('Private video unavailable');
                    const length = response.headers.get('content-length');
                    if (length !== null && (!/^[0-9]+$/.test(length) || Number(length)>cap || Number(length)<1))
                        throw new Error('Private media exceeds budget');
                    const reader = response.body.getReader();
                    const chunks = []; let total=0;
                    try {
                        while(true) {
                            const {done,value} = await reader.read();
                            if (this.done) return;
                            if (done) break;
                            total += value.byteLength;
                            if(total>cap) throw new Error('Private media exceeds budget');
                            chunks.push(value);
                        }
                    } finally {
                        reader.releaseLock();
                    }
                    if(!total || (length!==null && total!==Number(length))) throw new Error('Incomplete private media');
                    const bytes = new Uint8Array(total);
                    let offset=0;
                    for(const chunk of chunks) {bytes.set(chunk,offset);offset+=chunk.byteLength;}
                    const data = route.segment ? bytes.buffer : new TextDecoder('utf-8',{fatal:true}).decode(bytes);
                    this.stats.loaded=total;this.stats.total=total;this.stats.chunkCount=0;
                    this.stats.loading.end=performance.now();
                    this.stats.bwEstimate=total*8000/Math.max(1,this.stats.loading.end-this.stats.loading.start);
                    if(this.done) return;
                    this.done=true;clearTimeout(this.timer);
                    // The runtime consumes the fragment through its progress callback.
                    // Emit only complete, validated segment bytes (never partial data).
                    if(route.segment && callbacks.onProgress) callbacks.onProgress(this.stats,context,data,response);
                    callbacks.onSuccess({url:route.url,data,code:200},this.stats,context,null);
                } catch (_) {
                    if(this.done) return;
                    this.done=true;clearTimeout(this.timer);this.controller.abort();
                    callbacks.onError({code:0,text:'Private media unavailable'},context,null,this.stats);
                }
            }
            abort() {
                if(this.done)return;
                this.stats.aborted=true;this.done=true;clearTimeout(this.timer);
                if(this.controller) this.controller.abort();
            }
            destroy() {this.abort();this.context=null;}
            getCacheAge() {return null;}
        };
    }
    root.AdultCorePrivateHls = Object.freeze({createLoader});
})(globalThis);
