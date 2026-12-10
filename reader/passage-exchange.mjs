/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {button,node,json} from './reading-tools.mjs?v=5'
const tr=s=>globalThis.t?.('library',s)??s
const digest=s=>typeof s==='string' && /^[a-f0-9]{64}$/.test(s)
export function validEdition(e) {
    return !!e && digest(e.sha256) && digest(e.revision) && digest(e.binding)
        && typeof e.file==='string' && /^[1-9]\d{0,18}$/.test(e.file)
        && Number.isSafeInteger(e.bytes) && e.bytes>0 && e.bytes<=2147483648
}
export function sameEdition(a,b) {
    return validEdition(a) && validEdition(b) && ['bytes','file','sha256','binding','revision'].every(k=>a[k]===b[k])
}
// Match across renderer-specific paragraph breaks and UTF-8/UTF-16 offsets.
export function excerpt(text,start) {
    const line=Array.from(text.slice(start,start+512).trimStart().split(/\r?\n/,1)[0].replace(/\s+/gu,' ').trim()).slice(0,96).join('').trimEnd()
    if(line && locate(text,line)) return line
    return Array.from(text.slice(start,start+512).replace(/\s+/gu,' ').trim()).slice(0,96).join('').trimEnd()
}
export function locate(text,quote) {
    if(typeof quote!=='string' || !quote.trim() || Array.from(quote).length>96) return null
    const literal=s=>s.replace(/[.*+?^\$\{\}()|[\]\\]/g,'\\$&')
    const re=new RegExp(quote.trim().split(/\s+/u).map(literal).join('\\s+'),'gu')
    const first=re.exec(text)
    if(!first || text.indexOf(first[0],first.index+1)!==-1) return null
    re.lastIndex=first.index+(text.codePointAt(first.index)>65535?2:1)
    if(re.exec(text)) return null
    return {start:first.index,end:first.index+first[0].length}
}
export function saveFile(blob,name) {
    const link=document.createElement('a'), url=URL.createObjectURL(blob)
    link.href=url;link.download=name;link.click();setTimeout(()=>URL.revokeObjectURL(url),30000)
}
export function exchange(config,reader,section,panel) {
    if(Number(config.grant)!==0) return
    const area=section(tr('Exchange reading place')),status=node('output'),picker=node('input')
    status.setAttribute('aria-live','polite');picker.type='file';picker.accept='.json'
    picker.setAttribute('aria-label',tr('Reading place file'))
    const url=new URL(config.tools,location.href)
    url.pathname=url.pathname.replace(/\/marks$/,'/edition');url.searchParams.set('revision',config.revision)
    const identity=()=>json(url,{})
    const make=button(tr('Save reading place'),async()=>{
        make.disabled=true
        try {
            const point=await reader.portable.export()
            status.textContent=tr('Verifying this edition…')
            const edition=await identity()
            saveFile(new Blob([JSON.stringify({protocol:'library-passage',version:1,edition,point})],{type:'application/json'}),'reading-place.json')
            status.textContent=tr('Reading place exported.')
        } catch {status.textContent=tr('This passage could not be exported.')}
        finally {make.disabled=false}
    })
    let token=0,candidate=null
    const open=button(tr('Go to imported place'),async()=>{
        if(!candidate) return
        try {open.disabled=true;await reader.portable.apply(candidate);panel.close()} catch {status.textContent=tr('The passage is missing or ambiguous.')}
        finally {open.disabled=!candidate}
    })
    open.disabled=true
    picker.onchange=async()=>{
        const turn=++token,file=picker.files[0]
        open.disabled=true;candidate=null;status.textContent=''
        if(!file) return
        try {
            if(file.size>8192) throw Error()
            const data=JSON.parse(await file.text())
            if(data.protocol!=='library-passage'||data.version!==1||!validEdition(data.edition)) throw Error()
            status.textContent=tr('Verifying this edition…')
            if(!sameEdition(data.edition,await identity())) throw Error()
            const verified=await reader.portable.resolve(data.point)
            if(turn!==token) return
            candidate=verified;open.disabled=false
            status.textContent=(config.epub?tr('Section'):tr('Page'))+' '+(verified.section+1)+(data.point.quote?' · '+data.point.quote:'')
        } catch {if(turn===token) status.textContent=tr('This place belongs to another edition or cannot be matched uniquely.')}
    }
    area.append(make,picker,open,status)
}
