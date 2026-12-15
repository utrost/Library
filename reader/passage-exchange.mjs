/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {button,node,json} from './reading-tools.mjs?v=11'
const tr=s=>globalThis.t?.('library',s)??s
const prefix='#library-place='

export function placeLink(read, base, edition, point) {
    const dest=new URL(read,base)
    if(dest.origin!==new URL(base).origin || !validEdition(edition)) throw Error()
    if(point.kind==='epub' || point.kind==='epub-offset') dest.searchParams.set('chapter',point.section)
    dest.hash=prefix+encodeURIComponent(JSON.stringify({protocol:'library-passage',version:1,edition,point}))
    if(dest.hash.length>8192) throw Error()
    return dest.href
}

const digest=s=>typeof s==='string' && /^[a-f0-9]{64}$/.test(s)
export function validEdition(e) {
    return !!e && digest(e.sha256) && digest(e.revision) && digest(e.binding)
        && typeof e.file==='string' && /^[1-9]\d{0,18}$/.test(e.file)
        && Number.isSafeInteger(e.bytes) && e.bytes>0 && e.bytes<=2147483648
}
export function sameEdition(a,b) {
    return validEdition(a) && validEdition(b) && (a.binding===b.binding || a.binding===b.previousBinding)
        && ['bytes','file','sha256','revision'].every(k=>a[k]===b[k])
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
    let incoming=0
    async function followCitation() {
        const token=++incoming
        if (!location.hash.startsWith(prefix)) return
        try {
            if (location.hash.length>8192) throw Error()
            const p=JSON.parse(decodeURIComponent(location.hash.slice(prefix.length)))
            if (p.protocol!=='library-passage'||p.version!==1||!sameEdition(p.edition,await identity())) throw Error()
            const destination=await (reader.portable.resolveLink ?? reader.portable.resolve)(p.point)
            if(token===incoming) await reader.portable.apply(destination)
        } catch {
            if(token!==incoming) return
            status.textContent=tr('This place belongs to another edition or cannot be matched uniquely.')
            area.open=true
            if (!panel.open) panel.showModal()
        }
    }
    void followCitation()
    window.addEventListener('hashchange',followCitation)
    const linkField=node('input')
    linkField.type='url';linkField.readOnly=true;linkField.hidden=true
    linkField.setAttribute('aria-label',tr('Reading place link'))
    const linkStatus=node('output')
    linkStatus.setAttribute('role','status')
    const linkDialog=node('dialog')
    linkDialog.className='reader-tools-dialog'
    linkDialog.setAttribute('aria-label',tr('Copy reading place link'))
    linkDialog.append(linkStatus,linkField,button(tr('Close'),()=>linkDialog.close()))
    const copy=button(tr('Copy reading place link'),async()=>{
        copy.disabled=true
        announce.textContent=tr('Verifying this edition…')
        linkField.hidden=true
        linkField.value=''
        try {
            const point=await (reader.portable.linkPoint ?? reader.portable.export)()
            const {previousBinding,...edition}=await identity()
            const href=placeLink(config.read,location.href,edition,point)
            try {
                await navigator.clipboard.writeText(href)
                announce.textContent=tr('Reading place link copied.')
            } catch {
                announce.textContent=''
                linkStatus.textContent=tr('Copy the selected link.')
                linkField.value=href;linkField.hidden=false
                linkDialog.showModal()
                linkField.focus();linkField.select()
            }
        } catch {
            announce.textContent=''
            linkStatus.textContent=tr('This passage could not be exported.')
            if(!linkDialog.open) linkDialog.showModal()
        } finally {copy.disabled=false}
    })
    copy.className='reader-handoff'
    const announce=node('output')
    announce.setAttribute('role','status')
    announce.className='reader-announcement'
    document.getElementById('reading-tools').after(copy,linkDialog,announce)
    const make=button(tr('Save reading place'),async()=>{
        make.disabled=true
        try {
            const point=await reader.portable.export()
            status.textContent=tr('Verifying this edition…')
            const {previousBinding,...edition}=await identity()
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
    const cloud=new URL(url)
    cloud.pathname=cloud.pathname.replace(/\/edition$/,'/places')
    let generation='', history=[]
    const choices=node('select')
    choices.setAttribute('aria-label',tr('Synced reading places'))
    const check=button(tr('Check synced places'),async()=>{
        generation='';publish.disabled=use.disabled=true
        try{
            const data=await json(cloud)
            if(data.protocol!=='library-passage'||data.version!==1)throw Error()
            generation=data.generation;history=data.places
            choices.replaceChildren(...history.map((entry,i)=>{
                const p=entry.passage.point
                return new Option(new Date(entry.time*1000).toLocaleString()+' · '+(p.kind==='epub'?tr('Section')+' '+(p.section+1)+' · '+p.quote:tr('Page')+' '+p.page),i)
            }))
            publish.disabled=false;use.disabled=!history.length
            status.textContent=history.length?tr('Choose a saved place or publish the current one.'):tr('No published place yet.')
        }catch{status.textContent=tr('The synced places could not be loaded.')}
    })
    const publish=button(tr('Publish current place'),async()=>{
        if(!generation)return
        publish.disabled=true;check.disabled=true
        try{
            const point=await reader.portable.export()
            const {previousBinding,...edition}=await identity()
            const result=await json(cloud,{generation,passage:{protocol:'library-passage',version:1,edition,point}})
            generation=result.generation
            status.textContent=tr('Reading place published.')
        }catch(e){if(e.status===409)generation='';status.textContent=e.status===409?tr('Another device published a place. Check synced places before choosing which to keep.'):tr('This passage could not be exported.')}
        finally{publish.disabled=!generation;check.disabled=false}
    })
    const use=button(tr('Go to synced place'),async()=>{
        try{
            const p=history[Number(choices.value)].passage
            if(!sameEdition(p.edition,await identity()))throw Error()
            const found=await reader.portable.resolve(p.point)
            await reader.portable.apply(found);panel.close()
        }catch{status.textContent=tr('The passage is missing or ambiguous.')}
    })
    const feedback=node('output'), options=node('div')
    feedback.setAttribute('aria-live','polite')
    area.append(options,feedback)
    const describe=p=>p.kind==='page'?tr('Page')+' '+p.page:tr('Section')+' '+(p.section+1)+' · '+p.quote
    const same=(a,b)=>a?.kind===b?.kind && (a?.kind==='page'?a.page===b.page:
        a?.section===b?.section && a?.resource===b?.resource && a?.quote===b?.quote)
    function explain(text) {
        area.open=true
        feedback.textContent=text
        if (!panel.open) panel.showModal()
    }
    const lastKey='library-handoff:'+config.userKey+':'+config.item+':'+config.revision
    function remembered() { try {return sessionStorage.getItem(lastKey)} catch {return null} }
    function remember(value) { try {sessionStorage.setItem(lastKey,value)} catch {} }
    async function handoff(direction,expected='',confirmed=false) {
        options.replaceChildren()
        try {
            const latest=await json(cloud)
            if (expected && expected!==latest.generation) {
                explain(tr('Another device published a place. Check synced places before choosing which to keep.'))
                return
            }
            if (direction==='send' && !latest.registered) {
                explain(tr('Connect RustReader in Reading apps, then import this edition’s reading place once.'))
                const setup=node('a',tr('Reading apps'));setup.href=latest.setupUrl
                options.append(setup)
                return
            }
            let point
            try { point=await reader.portable.export() }
            catch (error) { if (direction==='send') throw error }
            const remote=latest.places[0]
            const prior=latest.places.find(row=>row.reader==='library')
            if (direction==='receive' && remote?.reader!=='rustreader') {
                explain(tr('No published RustReader place for this edition.'))
                return
            }
            if (!confirmed && remote && remote.reader==='rustreader' && remembered()!==latest.generation &&
                (!point || (!same(point,remote.passage.point) && !same(point,prior?.passage.point)))) {
                explain(tr('Choose which reading place to use.'))
                options.append(node('p',tr('Library reader')+' · '+(point?describe(point):tr('The passage is missing or ambiguous.'))),
                    node('p','RustReader · '+describe(remote.passage.point)),
                    button(tr('Use Library place'),()=>direction==='send'?handoff('send',latest.generation,true):panel.close()),
                    button(tr('Use RustReader place'),()=>handoff('receive',latest.generation,true)))
                return
            }
            const {previousBinding,...edition}=await identity()
            if (direction==='receive') {
                if (!sameEdition(remote.passage.edition,{...edition,previousBinding})) throw Error()
                const resolved=await reader.portable.resolve(remote.passage.point)
                await reader.portable.apply(resolved)
                remember(latest.generation)
                if(panel.open) panel.close()
                return
            }
            if (location.protocol!=='https:') {
                explain(tr('Direct sync requires HTTPS. Use Save reading place for offline exchange.'))
                return
            }
            const result=await json(cloud,{generation:latest.generation,passage:{protocol:'library-passage',version:1,edition,point}})
            remember(result.generation)
            const path=new URL(config.nativeFile,location.origin)
            if(path.origin!==location.origin || !digest(result.generation)) throw Error()
            const link=node('a',tr('Continue in RustReader'))
            link.href='rustreader://'+path.host+path.pathname+'#resume='+result.generation
            explain(tr('Place published. Open the paired edition in RustReader.'))
            options.append(link)
            if (window===window.top) link.click()
            else {
                const launch=()=>window.parent.postMessage({type:'library-native-handoff',file:edition.file,generation:result.generation},location.origin)
                link.onclick=e=>{e.preventDefault();launch()}
                launch()
            }
        } catch(e) {
            explain(e.status===409?tr('Another device published a place. Check synced places before choosing which to keep.'):
                tr('This place belongs to another edition or cannot be matched uniquely.'))
        }
    }
    const send=button(tr('Continue in RustReader'),async()=>{
        send.disabled=true
        try {await handoff('send')} finally {send.disabled=false}
    })
    send.className='reader-handoff'
    document.getElementById('reading-tools').after(send)
    const resume=location.hash.match(/^#rustreader-resume=([a-f0-9]{64})$/)
    if(resume) void handoff('receive',resume[1])
    publish.disabled=use.disabled=true
    area.append(check,choices,use,publish,make,picker,open,status)
}
