/* SPDX-License-Identifier: AGPL-3.0-or-later */
// A slow user-supplied expression can be stopped by terminating this worker.
self.onmessage=event=>{
    // Dedicated worker messages normally carry an empty origin.
    if(event.origin!=='' && event.origin!==self.location.origin)return
    const data=event.data
    try {
        let term=data.query,flags='gu'+(data.exact?'':'i')
        if(term.length>160 || data.text.length>4*1024*1024)throw Error()
        if(data.regex){
            const inline=term.match(/^\(\?([ims]+)\)/)
            if(inline){flags=[...new Set(flags+inline[1])].join('');term=term.slice(inline[0].length)}
            if(/\\[1-9]|\(\?[=!<]/u.test(term))throw Error()
        }else term=term.replace(/[.*+?^\$\{\}()|[\]\\]/g,'\\$&').replace(/\s+/gu,'\\s+')
        const pattern=new RegExp(term,flags),hits=[]
        const word=/[\p{L}\p{N}\p{M}_]/u
        for(const m of data.text.matchAll(pattern)){
            if(!m[0].length)continue
            const start=m.index,end=start+m[0].length
            if(data.word && (word.test(data.text.slice(Math.max(0,start-1),start))||word.test(data.text.slice(end,end+1))))continue
            hits.push({start,end,label:data.text.slice(Math.max(0,start-24),end+48).slice(0,128).trim()})
            if(hits.length===100)break
        }
        self.postMessage({hits})
    }catch{self.postMessage({error:true})}
}
