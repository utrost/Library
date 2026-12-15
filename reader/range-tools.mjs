/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {button,checkbox,node} from './reading-tools.mjs?v=11'
import {saveFile} from './passage-exchange.mjs?v=11'
const tr=s=>globalThis.t?.('library',s)??s
export function rangeTools(config,reader,section,panel) {
    if(!reader.rangeText)return
    const box=section(tr('Search or extract a range')), count=Number(reader.offline.count)
    function field(label,type,value){
        const el=node('input');el.type=type;el.value=value
        if(type==='number'){el.min='1';el.max=count}
        const l=node('label',label+' ');l.append(el);box.append(l);return el
    }
    const query=field(tr('Find'),'text','');query.maxLength=160
    const from=field(tr('First section or page'),'number',1),to=field(tr('Last section or page'),'number',count)
    const regex=checkbox(box,tr('Regular expression')),exact=checkbox(box,tr('Match case')),word=checkbox(box,tr('Whole words'))
    const saved=node('select');saved.setAttribute('aria-label',tr('Saved searches'))
    const key='library-reader-queries-v1:'+config.userKey
    let list=[]
    function refresh(){
        try{const data=JSON.parse(localStorage.getItem(key));list=Array.isArray(data)?data.filter(v=>typeof v?.q==='string' && v.q.length<=160).slice(0,16):[]}catch{list=[]}
        saved.replaceChildren(new Option(tr('Saved searches'),''),...list.map((v,i)=>new Option(v.q,i)))
    }
    saved.onchange=()=>{if(saved.value!==''){const s=list[Number(saved.value)];query.value=s.q;regex.checked=s.regex;exact.checked=s.exact;word.checked=s.word}}
    const write=()=>{try{localStorage.setItem(key,JSON.stringify(list));refresh()}catch{status.textContent=tr('Local storage is unavailable.')}}
    box.append(saved,button(tr('Save search'),()=>{const q=query.value.trim();if(q){list=[{q,regex:regex.checked,exact:exact.checked,word:word.checked},...list.filter(v=>v.q!==q)].slice(0,16);write()}}),
        button(tr('Remove saved search'),()=>{if(saved.value!==''){list.splice(Number(saved.value),1);write()}}))
    const status=node('output'),results=node('ol'),preview=node('textarea')
    status.setAttribute('aria-live','polite');preview.readOnly=true;preview.hidden=true;preview.setAttribute('aria-label',tr('Preview'))
    let ac,worker
    async function run(extract) {
        if(ac)return
        const first=from.valueAsNumber,last=to.valueAsNumber, term=query.value.trim()
        if(!Number.isInteger(first)||!Number.isInteger(last)||first<1||last>count||last<first||(!extract&&!term))return
        ac=new AbortController()
        const signal=ac.signal
        cancel.disabled=false;search.disabled=copyRange.disabled=true;results.replaceChildren();preview.hidden=true;preview.value='';download.disabled=true
        try{
            let hits=0,bytes=0
            if(!extract)worker=new Worker(new URL('./pattern-worker.mjs?v=7',import.meta.url),{type:'module'})
            for(let n=first-1;n<last;n++){
                signal.throwIfAborted()
                status.textContent=(n+1)+' / '+last
                const text=await reader.rangeText(n,signal)
                if(!text)continue
                if(extract){
                    const value=reader.offline.title+' · '+(config.epub?tr('Section'):tr('Page'))+' '+(n+1)+'\n\n'+text.trim()+'\n\n'
                    bytes+=new Blob([value]).size
                    if(bytes>1024*1024)throw new RangeError()
                    preview.value+=value
                }else{
                    const matches=await new Promise((resolve,reject)=>{
                        const fail=()=>finish(()=>reject(Error())), finish=callback=>{clearTimeout(timer);signal.removeEventListener('abort',fail);callback()}
                        const timer=setTimeout(fail,1500)
                        signal.addEventListener('abort',fail,{once:true})
                        worker.onerror=fail
                        worker.onmessage=e=>finish(()=>e.data.error?reject(Error()):resolve(e.data.hits))
                        worker.postMessage({text,query:term,exact:exact.checked,regex:regex.checked,word:word.checked})
                    })
                    for(const m of matches){
                        const li=node('li');li.append(button((n+1)+' · '+m.label,()=>{panel.close();reader.jump({section:n,...m})}));results.append(li)
                        if(++hits>=100)break
                    }
                    if(hits>=100)break
                }
            }
            if(extract){preview.hidden=false;download.disabled=!preview.value}
            status.textContent=extract?tr('Preview'):hits?String(hits):tr('No matches.')
        }catch(e){status.textContent=signal.aborted?tr('Cancelled'):e instanceof RangeError?tr('Choose a smaller range.'):tr('The search could not finish. Check the pattern or narrow the range.')}
        finally{worker?.terminate();worker=null;ac=null;cancel.disabled=true;search.disabled=copyRange.disabled=false}
    }
    const search=button(tr('Search'),()=>run(false)),copyRange=button(tr('Preview text range'),()=>run(true))
    const cancel=button(tr('Cancel'),()=>ac?.abort()),download=button(tr('Download'),()=>saveFile(new Blob([preview.value],{type:'text/plain;charset=utf-8'}),'reading-excerpt.txt'))
    cancel.disabled=download.disabled=true
    box.append(search,copyRange,cancel,status,results,preview,download)
    box.ontoggle=()=>{if(box.open)refresh();else ac?.abort()}
    panel.addEventListener('close',()=>ac?.abort())
    window.addEventListener('pagehide',()=>{ac?.abort();worker?.terminate()},{once:true})
}
