/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {button,node,json} from './reading-tools.mjs?v=11'
import {saveFile} from './passage-exchange.mjs?v=11'
const tr=s=>globalThis.t?.('library',s)??s
const png=canvas=>new Promise((resolve,reject)=>canvas.toBlob(blob=>blob?resolve(blob):reject(Error()),'image/png'))
const encode=blob=>new Promise((resolve,reject)=>{const r=new FileReader();r.onload=()=>resolve(r.result.split(',')[1]);r.onerror=()=>reject(r.error);r.readAsDataURL(blob)})
export function research(config,reader,section) {
    if(!config.pdf || Number(config.grant)!==0 || !config.download) return
    const page=()=>reader.point().section+1, area=section(tr('Page research')),status=node('output')
    status.setAttribute('aria-live','polite')
    function number(label,min,max,value) {
        const input=node('input');input.type='number';Object.assign(input,{min,max,value})
        const l=node('label',label+' ');l.append(input);area.append(l);return input
    }
    const first=number(tr('First page'),1,reader.offline.count,page()),last=number(tr('Last page'),1,reader.offline.count,page())
    const language=node('select')
    language.setAttribute('aria-label',tr('Recognition language'))
    for(const [code,label] of [['eng',tr('English')],['deu',tr('German')],['eng+deu',tr('English and German')]]) language.add(new Option(label,code))
    const text=node('textarea');text.readOnly=true;text.setAttribute('aria-label',tr('Recognized text'))
    function endpoint(action){const url=new URL(config.tools,location.href);url.pathname=url.pathname.replace(/\/marks$/,'/'+action);url.searchParams.set('revision',config.revision);return url}
    async function bitmap(n,signal){
        const p=await reader.offline.page(n-1,signal)
        return createImageBitmap(p.images[0].blob)
    }
    let job
    const cancel=button(tr('Cancel'),()=>job?.abort())
    const recognize=button(tr('Recognize selected pages'),async()=>{
        const a=first.valueAsNumber,b=last.valueAsNumber
        if(!Number.isInteger(a)||!Number.isInteger(b)||a<1||b<a||b>reader.offline.count||b-a>=16){status.textContent=tr('Choose up to 16 consecutive pages.');return}
        const ac=job=new AbortController();recognize.disabled=true;cancel.disabled=false;text.value=''
        try{
            for(let n=a;n<=b;n++){
                ac.signal.throwIfAborted();status.textContent=tr('Recognizing page')+' '+n
                const image=await bitmap(n,ac.signal)
                const canvas=node('canvas')
                try{
                    const scale=Math.min(1,1800/Math.max(image.width,image.height))
                    canvas.width=Math.max(1,Math.floor(image.width*scale));canvas.height=Math.max(1,Math.floor(image.height*scale))
                    const ctx=canvas.getContext('2d');ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(image,0,0,canvas.width,canvas.height)
                } finally{image.close()}
                const blob=await png(canvas)
                if(blob.size>3*1024*1024)throw Error()
                const result=await json(endpoint('ocr'),{image:await encode(blob),language:language.value},ac.signal)
                reader.recognized(n,result.text)
                text.value+=[tr('Page')+' '+n+' · '+result.language+' · '+result.ms+' ms · '+(result.peakKiB/1024).toFixed(1)+' MiB',result.text||tr('No text recognized.'),''].join('\n')+'\n'
            }
            status.textContent=tr('Recognition complete.')
        }catch{status.textContent=ac.signal.aborted?tr('Cancelled'):tr('Recognition failed. Check the installed languages and page limits.')}
        finally{job=null;recognize.disabled=false;cancel.disabled=true}
    })
    cancel.disabled=true;area.append(language,recognize,cancel,text)
    const capture=section(tr('Capture a figure'))
    const coords={}
    for(const [k,label,value] of [['x',tr('Left edge (%)'),0],['y',tr('Top edge (%)'),0],['w',tr('Width (%)'),100],['h',tr('Height (%)'),100]]){
        const input=node('input');input.type='number';input.min=k==='w'||k==='h'?1:0;input.max='100';input.value=value
        const l=node('label',label+' ');l.append(input);capture.append(l);coords[k]=input
    }
    const caption=node('input');caption.maxLength=120;caption.setAttribute('aria-label',tr('Caption'))
    const preview=node('canvas');preview.hidden=true;preview.style.maxWidth='100%'
    const result=node('output');result.setAttribute('aria-live','polite')
    let captured=null
    const invalidate=()=>{captured=null;download.disabled=copy.disabled=true;preview.hidden=true}
    const grab=button(tr('Preview figure'),async()=>{
        invalidate();grab.disabled=true
        try{
            const n=page(),v=Object.fromEntries(Object.entries(coords).map(([k,input])=>[k,input.valueAsNumber]))
            if(!Object.values(v).every(Number.isFinite)||v.x<0||v.y<0||v.w<1||v.h<1||v.x+v.w>100||v.y+v.h>100)throw Error()
            const img=await bitmap(n,new AbortController().signal)
            try{
                const w=Math.max(1,Math.round(img.width*v.w/100)),h=Math.max(1,Math.round(img.height*v.h/100))
                preview.width=Math.max(320,w);preview.height=h+56
                const ctx=preview.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,preview.width,preview.height)
                ctx.drawImage(img,img.width*v.x/100,img.height*v.y/100,w,h,0,0,w,h)
                ctx.fillStyle='black';ctx.font='16px sans-serif'
                ctx.fillText(caption.value,8,h+20,preview.width-16)
                ctx.fillText(reader.offline.title+' · '+tr('Page')+' '+n,8,h+44,preview.width-16)
            }finally{img.close()}
            captured=await png(preview);preview.hidden=false;download.disabled=false;copy.disabled=!navigator.clipboard?.write||!globalThis.ClipboardItem
            result.textContent=tr('Page')+' '+n
        } catch {result.textContent=tr('The selected region could not be captured.')}
        finally{grab.disabled=false}
    })
    const download=button(tr('Save PNG'),()=>{if(captured)saveFile(captured,'figure.png')})
    const copy=button(tr('Copy figure'),async()=>{try{await navigator.clipboard.write([new ClipboardItem({'image/png':captured})]);result.textContent=tr('Copied')}catch{result.textContent=tr('Save PNG')}})
    for(const el of [...Object.values(coords),caption])el.oninput=invalidate
    invalidate();capture.append(caption,grab,preview,copy,download,result)
    const annotated=button(tr('Save annotated PDF copy'),async()=>{
        annotated.disabled=true
        try{
            const response=await fetch(endpoint('annotated'),{method:'POST',headers:{requesttoken:document.head.dataset.requesttoken||globalThis.OC?.requestToken||document.documentElement.dataset.requesttoken||''}})
            if(!response.ok||!response.headers.get('Content-Type')?.startsWith('application/pdf'))throw Error()
            saveFile(await response.blob(),'annotated-copy.pdf');status.textContent=tr('Annotated copy exported.')
        }catch{status.textContent=tr('Save a note or highlight first. PDF export supports sources up to 64 MiB.')}
        finally{annotated.disabled=false}
    })
    area.append(annotated,status)
    area.ontoggle=()=>{if(area.open&&!job)first.value=last.value=String(page())}
    window.addEventListener('pagehide',()=>job?.abort(),{once:true})
}
