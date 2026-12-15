/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {button,node,json,checkbox} from './reading-tools.mjs?v=11'
import {saveFile} from './passage-exchange.mjs?v=11'
import {collect} from './dictionary.mjs?v=7'
const tr=s=>globalThis.t?.('library',s)??s
const MiB=1024*1024
async function saved(key,value) {
    return new Promise((resolve,reject)=>{
        const req=indexedDB.open('library-offline-books',1)
        req.onupgradeneeded=()=>req.result.createObjectStore('books')
        req.onerror=()=>reject(req.error)
        req.onsuccess=()=>{
            const db=req.result,tx=db.transaction('books',value===undefined?'readonly':'readwrite'),store=tx.objectStore('books')
            const op=value===undefined?store.get(key):value===null?store.delete(key):store.put(value,key)
            tx.onabort=()=>{db.close();reject(tx.error)}
            tx.oncomplete=()=>{db.close();resolve(op.result)}
        }
    })
}
function standalone() {
    const data=JSON.parse(document.querySelector('#data').textContent), $=id=>document.getElementById(id)
    const key='library-offline:'+data.edition.binding
    let index=0,restored=null
    try {restored=JSON.parse(localStorage.getItem(key))} catch {}
    function render(scroll=0){
        const p=data.pages[index],article=$('book')
        article.replaceChildren()
        let offset=0
        for(const img of p.images){
            article.append(document.createTextNode(p.text.slice(offset,img.at)));offset=img.at
            const allowed=['image/png','image/jpeg','image/webp','image/gif']
            const mime=allowed.find(t=>img.data.startsWith('data:'+t+';base64,'))
            if(!mime)continue
            const binary=atob(img.data.slice(img.data.indexOf(',')+1))
            const bytes=Uint8Array.from(binary,ch=>ch.charCodeAt(0))
            const image=document.createElement('img'),url=URL.createObjectURL(new Blob([bytes],{type:mime}))
            image.alt=String(img.alt||'');image.onload=image.onerror=()=>URL.revokeObjectURL(url)
            image.src=url;article.append(image)
        }
        article.append(document.createTextNode(p.text.slice(offset)))
        $('page').textContent=String(p.section+1)+' / '+data.total
        $('prev').disabled=index===0;$('next').disabled=index+1===data.pages.length
        article.scrollTop=scroll
    }
    function remember(){try{localStorage.setItem(key,JSON.stringify({section:data.pages[index].section,scroll:$('book').scrollTop}))}catch{}}
    if(restored) index=Math.max(0,data.pages.findIndex(p=>p.section===restored.section))
    render(restored?.scroll||0)
    $('prev').onclick=()=>{index--;render();remember()}
    $('next').onclick=()=>{index++;render();remember()}
    window.addEventListener('pagehide',remember)
    $('book').addEventListener('scroll',remember,{passive:true})
    $('place').onclick=()=>{
        const p=data.pages[index]
        let point={kind:'page',page:p.section+1}
        if(data.epub) {
            const article=$('book'),rect=article.getBoundingClientRect()
            const x=rect.left+6,y=rect.top+9
            const caret=document.caretPositionFromPoint?.(x,y),range=document.caretRangeFromPoint?.(x,y)
            const target=caret?.offsetNode||range?.startContainer
            let start=0
            if(target?.nodeType===3 && article.contains(target)){
                for(const n of article.childNodes){if(n===target)break;if(n.nodeType===3)start+=n.length}
                start+=caret?.offset??range?.startOffset??0
            }
            const quote=Array.from(p.text.slice(start,start+512).replace(/\s+/gu,' ').trim()).slice(0,96).join('').trimEnd()
            if(!quote){$('msg').textContent=data.labels.noPassage;return}
            point={kind:'epub',section:p.section,resource:p.resource,quote}
        }
        const url=URL.createObjectURL(new Blob([JSON.stringify({protocol:'library-passage',version:1,edition:data.edition,point})],{type:'application/json'}))
        const a=document.createElement('a');a.href=url;a.download='reading-place.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),30000)
    }
    for(const [id,label] of Object.entries(data.labels)) if($(id)) $(id).textContent=label
    document.title=data.title;$('title').textContent=data.title
}
export function offlineFile(data) {
    const safe=JSON.stringify(data).replace(/</g,'\\u003c')
    // Book text is inert JSON. Only this fixed reader script runs in the downloaded file.
    return new Blob(['<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src blob:; style-src \'unsafe-inline\'; script-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'"><style>body{margin:auto;max-width:52rem;padding:0 1rem;font:1.15rem/1.6 system-ui;color-scheme:light dark}header{display:flex;align-items:center;gap:.5em;flex-wrap:wrap}h1{font-size:1.1em}main{overflow:auto;height:78vh;white-space:pre-wrap;overflow-wrap:anywhere}img{display:block;max-width:100%;height:auto}button{font:inherit}</style><header><h1 id="title"></h1><button id="prev"></button><output id="page"></output><button id="next"></button><button id="place"></button></header><main id="book" tabindex="0"></main><output id="msg"></output><script type="application/json" id="data">',safe,'</script><script>(',standalone.toString(),')()</script>'],{type:'text/html;charset=utf-8'})
}
const dataUrl=blob=>new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(reader.result);reader.onerror=()=>reject(reader.error);reader.readAsDataURL(blob)})
export function offline(config,reader,section) {
    if(Number(config.grant)!==0 || !config.download || !reader.offline) return
    const area=section(tr('Offline reading')),status=node('output'),stored=node('p')
    status.setAttribute('aria-live','polite')
    area.append(node('p',tr('Download the offline reader to keep this book after sign-out. Nextcloud may clear browser storage. Downloaded files remain readable after access is revoked.')))
    const trusted=checkbox(area,tr('This is my trusted device'))
    const total=Number(reader.offline.count),first=node('input'),last=node('input')
    for(const [field,label,value] of [[first,tr('First section or page'),1],[last,tr('Last section or page'),total]]){
        field.type='number';field.min='1';field.max=String(total);field.value=String(value)
        const l=node('label',label+' ');l.append(field);area.append(l)
    }
    const key=[config.userKey,String(config.item)],size=n=>(n/MiB).toFixed(1)+' MiB'
    let controller
    async function refresh(){
        try{
            const value=await saved(key),usage=await navigator.storage?.estimate?.()
            stored.textContent=tr('Source size')+' '+size(Number(config.size))+' · '+tr('Saved on this device')+' '+size(value?.blob?.size||0)
            if(usage?.quota) stored.textContent+=' · '+tr('Available storage')+' '+size(Math.max(0,usage.quota-usage.usage))
            download.disabled=!value || value.revision!==config.revision;remove.disabled=!value
        } catch {stored.textContent=tr('Local storage is unavailable.')}
    }
    const download=button(tr('Download offline reader'),async()=>{
        try{const item=await saved(key);if(item?.revision===config.revision)saveFile(item.blob,'library-offline-'+config.item+'.html')}catch{status.textContent=tr('Local storage is unavailable.')}
    })
    const remove=button(tr('Remove saved copy'),async()=>{try{await saved(key,null);await refresh()}catch{status.textContent=tr('Local storage is unavailable.')}})
    const cancel=button(tr('Cancel'),()=>controller?.abort())
    const make=button(tr('Prepare offline copy'),async()=>{
        const from=first.valueAsNumber,to=last.valueAsNumber
        if(!trusted.checked || controller)return
        if(!Number.isInteger(from)||!Number.isInteger(to)||from<1||to>total||to<from||to-from>=512){status.textContent=tr('Choose up to 512 consecutive sections or pages.');return}
        controller=new AbortController()
        const signal=controller.signal
        cancel.disabled=false;make.disabled=true
        try {
            // The original Files download endpoint enforces the current download policy.
            const check=await fetch(config.download,{headers:{Range:'bytes=0-0'},signal,cache:'no-store',redirect:'error'})
            await check.body?.cancel()
            if(!check.ok) throw Error()
            const url=new URL(config.tools,location.href);url.pathname=url.pathname.replace(/\/marks$/,'/edition');url.searchParams.set('revision',config.revision)
            const {previousBinding,...edition}=await json(url,{},signal),pages=[]
            const storage=await navigator.storage?.estimate?.()
            const budget=Math.min(128*MiB,storage?.quota?Math.max(0,storage.quota-storage.usage):128*MiB)
            let used=0
            for(let n=from-1;n<to;n++){
                signal.throwIfAborted()
                status.textContent=(n-from+2)+' / '+(to-from+1)+' · '+size(used)
                const p=await reader.offline.page(n,signal)
                used+=new Blob([p.text]).size
                const images=[]
                for(const img of p.images){
                    signal.throwIfAborted()
                    let blob=img.blob
                    if(!blob){
                        const url=new URL(img.src,location.href)
                        if(url.origin!==location.origin) throw Error()
                        const response=await fetch(url,{signal,redirect:'error'})
                        const mime=response.headers.get('Content-Type')?.split(';')[0]
                        if(!response.ok || !['image/png','image/jpeg','image/webp','image/gif'].includes(mime))throw Error()
                        blob=new Blob([await collect(response.body,Math.min(16*MiB,Math.max(0,budget-used)))],{type:mime})
                    }
                    used+=Math.ceil(blob.size/3)*4
                    if(used>budget)throw new RangeError()
                    images.push({data:await dataUrl(blob),at:img.at,alt:img.alt})
                }
                if(used>budget)throw new RangeError()
                pages.push({text:p.text,resource:p.resource,images,section:n})
            }
            await json(url,{},signal) // Recheck the live edition before publishing the local copy.
            const blob=offlineFile({edition,pages,total,epub:!!config.epub,title:reader.offline.title,labels:{
                prev:tr('Previous'),next:tr('Next'),place:tr('Save reading place'),noPassage:tr('This passage could not be exported.')}})
            if(blob.size>budget) throw new RangeError()
            signal.throwIfAborted();await saved(key,{revision:config.revision,blob})
            status.textContent=tr('Ready to download and open offline.')
        } catch(e){status.textContent=signal.aborted?tr('Cancelled'):e instanceof RangeError?tr('Choose a smaller offline range.'):tr('The offline copy could not be saved.')}
        finally{controller=null;cancel.disabled=true;make.disabled=!trusted.checked;await refresh()}
    })
    window.addEventListener('pagehide',()=>controller?.abort(),{once:true})
    trusted.onchange=()=>{if(!trusted.checked)controller?.abort();make.disabled=!trusted.checked||!!controller}
    download.disabled=remove.disabled=cancel.disabled=make.disabled=true
    area.append(stored,make,cancel,download,remove,status)
    area.ontoggle=()=>{if(area.open)void refresh()}
}
