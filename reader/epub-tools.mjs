/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {readingTools,node,button,checkbox,json,storage,patternFor} from './reading-tools.mjs?v=12'
import {excerpt,locate} from './passage-exchange.mjs?v=11'
const tr = message => globalThis.t?.('library',message) ?? message
const blocks = new Set('article section div p h1 h2 h3 h4 h5 h6 ul ol li dl dt dd blockquote pre figure figcaption tr td th br hr'.split(' '))

// DOM offsets and JavaScript regex offsets both count UTF-16 code units.
export function chapterMap(article) {
    const spans=[], parts=[]
    let length=0
    function add(value) { parts.push(value); length+=value.length }
    function visit(el) {
        if (el.nodeType===3) {
            spans.push({node:el,offset:length})
            add(el.data)
        } else {
            const boundary=blocks.has(el.localName)
            if (boundary) add('\n')
            for (const child of el.childNodes) visit(child)
            if (boundary) add('\n')
        }
    }
    visit(article)
    function range(start,end) {
        const first=spans.find(s=>s.offset+s.node.length>start && s.offset<end)
        if (!first) return null
        const last=spans.findLast(s=>s.offset<end && s.node.length) || first
        const result=document.createRange()
        result.setStart(first.node,Math.max(0,start-first.offset))
        result.setEnd(last.node,Math.min(last.node.length,end-last.offset))
        return result
    }
    function position(point) {
        // Find boundary elements too, e.g. a selection covering two paragraphs.
        let first=0,last=spans.length
        while (first<last) {
            const i=(first+last)>>>1, s=spans[i]
            if (point.comparePoint(s.node,s.node.length)<0) first=i+1
            else last=i
        }
        const span=spans[first]
        if (!span) return length
        return span.offset+(point.startContainer===span.node ? point.startOffset : point.comparePoint(span.node,0)>0 ? 0 : span.node.length)
    }
    return {text:parts.join(''),range,position}
}

export function start(config,article,view,flush,visible,rememberPosition,scrollToRange,progress) {
    let map
    const text=()=>map??=chapterMap(article)
    const section=Number(view.dataset.chapter)
    const empty=(start=0)=>({section,start,end:start,quote:''})
    function current() {
        const r=visible()
        return r ? empty(text().position(r)) : empty()
    }
    let previousSelection=null
    function selection() {
        const s=getSelection()
        if (!s?.rangeCount || s.isCollapsed) return previousSelection
        const r=s.getRangeAt(0)
        if (!article.contains(r.commonAncestorContainer)) return previousSelection
        const first=r.cloneRange(),last=r.cloneRange()
        first.collapse(true); last.collapse(false)
        const start=text().position(first),end=text().position(last)
        previousSelection={section,start,end,quote:s.toString().slice(0,4000)}
        return previousSelection
    }
    document.addEventListener('selectionchange',()=>{
        if (getSelection()?.isCollapsed && document.activeElement===view) previousSelection=null
        else selection()
    })
    const key='library-find:'+config.userKey
    const scope=config.item+':'+config.revision
    const readSearch=()=>{
        const state=storage(key,null)
        return state?.scope===scope && Date.now()-state.time<600000 ? state : {}
    }
    const saveSearch=value=>storage(key,null,{...value,scope,time:Date.now()})
    const chapterUrl=dest=>{ const u=new URL(config.read,location.href); u.searchParams.set('chapter',dest); return u }
    function reveal(point) {
        const r=text().range(point.start,Math.max(point.end,point.start+1))
        if (r) {
            if (globalThis.CSS?.highlights) CSS.highlights.set('reading-match',new Highlight(r))
        }
        scrollToRange(r)
        rememberPosition?.()
    }
    async function jump(point) {
        if (point.section===section) { reveal(point);return }
        saveSearch({...readSearch(),destination:point})
        await flush()
        location.assign(chapterUrl(point.section))
    }
    const incoming=readSearch()
    if (incoming.destination) {
        const point=incoming.destination
        delete incoming.destination
        saveSearch(incoming)
        if (point.section===section) requestAnimationFrame(()=>reveal(point))
    }
    function find(details,panel) {
        const form=node('form'), query=node('input')
        query.type='search';query.required=true;query.maxLength=160;query.setAttribute('aria-label',tr('Find'))
        form.append(query)
        const local=checkbox(form,tr('Current section only')), exact=checkbox(form,tr('Match case')), word=checkbox(form,tr('Whole words'))
        const submit=node('button',tr('Search')), output=node('output'), list=node('ol')
        output.setAttribute('aria-live','polite')
        let abort
        const stop=()=>abort?.abort()
        const back=button(tr('Return to passage'),()=>{
            const point=readSearch().origin
            if (point) { panel.close(); void jump(point) }
        })
        function row(hit) {
            const li=node('li')
            li.append(button((hit.section+1)+' · '+hit.label,()=>{panel.close();void jump(hit)}))
            list.append(li)
        }
        const old=readSearch()
        query.value=old.query||''
        exact.checked=!!old.exact;word.checked=!!old.word;local.checked=!!old.local
        for (const hit of old.hits||[]) row(hit)
        back.disabled=!old.origin
        const cancel=button(tr('Cancel'),stop)
        cancel.disabled=true
        form.append(submit,cancel,back,output,list)
        details.append(form)
        form.onsubmit=async event=>{
            event.preventDefault()
            const term=query.value.trim()
            if (!term) return
            stop()
            const controller=abort=new AbortController()
            const signal=controller.signal
            const pattern=patternFor(term,exact.checked,word.checked)
            list.replaceChildren(); cancel.disabled=false;back.disabled=false
            const hits=[], settings={origin:current(),query:term,exact:exact.checked,word:word.checked,local:local.checked,hits}
            saveSearch(settings)
            let previous='', priorSection=-1, skipped=0
            try {
                for (let n=local.checked?section:0;n<(local.checked?section+1:config.total) && hits.length<100;n++) {
                    signal.throwIfAborted()
                    let value
                    if (n===section) value=text().text
                    else {
                        const url=new URL(config.textUrl,location.href)
                        url.searchParams.set('revision',config.revision);url.searchParams.set('chapter',n)
                        value=(await json(url,undefined,signal)).text
                    }
                    if (value===null) { skipped++;previous='';continue }
                    // Search just one boundary plus the active chapter. Retain at most 2 KiB of overlap.
                    const tail=previous.slice(-2048), prefix=tail ? tail+' ' : ''
                    const hay=prefix+value
                    for (const match of hay.matchAll(pattern)) {
                        const i=match.index,end=i+match[0].length
                        if (end<=prefix.length || (i===0 && previous.length>2048)) continue
                        const cross=i<prefix.length
                        const hit={section:cross?priorSection:n,start:cross?previous.length-tail.length+i:i-prefix.length,
                            end:cross?previous.length:end-prefix.length,label:hay.slice(Math.max(0,i-24),Math.min(end+32,i+120)).replace(/\s+/g,' ').trim()}
                        hits.push(hit);row(hit)
                        if (hits.length===100) break
                    }
                    saveSearch(settings)
                    output.textContent=(n+1)+' / '+config.total+' · '+tr('Matches')+' '+hits.length+(hits.length===100?'+':'')
                    previous=value;priorSection=n
                    await new Promise(resolve=>setTimeout(resolve,0))
                }
                if (!hits.length) output.textContent=tr('No matches.')
                if (skipped) output.textContent+=' · '+tr('Unavailable sections')+' '+skipped
            } catch (e) {
                if (controller===abort) output.textContent=signal.aborted?tr('Search stopped.'):tr('Search could not finish.')
            } finally { if (controller===abort) cancel.disabled=true }
        }
        return {stop,open(){details.open=true;query.focus()}}
    }
    const reader={selectionContains:node=>article.contains(node),selection,point:current,progress:()=>({index:section,total:Number(config.total),fraction:progress()}),jump,leave:flush,find,async rangeText(n,signal){
        if(n===section)return text().text
        const url=new URL(config.textUrl,location.href);url.searchParams.set('chapter',n);url.searchParams.set('revision',config.revision)
        return (await json(url,undefined,signal)).text
    },offline:{
        title:document.querySelector('h1')?.textContent||document.title,count:config.total,
        async page(n,signal){
            const url=new URL(config.textUrl,location.href)
            url.searchParams.set('chapter',n);url.searchParams.set('revision',config.revision);url.searchParams.set('illustrations','1')
            const page=await json(url,undefined,signal)
            if(typeof page.text!=='string') throw Error()
            return page
        }
    },portable:{
        linkPoint:()=>({kind:'epub-offset',section,resource:config.resource,offset:current().start}),
        resolveLink(point){
            if(point?.kind!=='epub-offset') return reader.portable.resolve(point)
            if(point.section!==section || point.resource!==config.resource ||
                !Number.isInteger(point.offset) || point.offset<0 || point.offset>text().text.length) throw Error()
            return empty(point.offset)
        },
        export(){
            const quote=excerpt(text().text,(selection()||current()).start)
            if(!quote || !locate(text().text,quote)) throw Error()
            return {kind:'epub',section,resource:config.resource,quote}
        },
        async resolve(point){
            if(point?.kind!=='epub' || !Number.isInteger(point.section) || point.section<0 || point.section>=Number(config.total)) throw Error()
            let page={resource:config.resource,text:text().text}
            if(point.section!==section){
                const url=new URL(config.textUrl,location.href)
                url.searchParams.set('chapter',point.section);url.searchParams.set('revision',config.revision)
                page=await json(url)
            }
            if(point.resource!==page.resource || typeof page.text!=='string') throw Error()
            const found=locate(page.text,point.quote)
            if(!found) throw Error()
            return {...found,section:point.section}
        },
        apply:jump
    },speech:{
        text:()=>text().text,lang:article.lang||document.documentElement.lang||'en',
        highlight:(start,end)=>reveal({start,end})
    },paint(entries){
        if (!globalThis.CSS?.highlights) return
        const ranges=entries.filter(m=>m.section===section && m.kind==='highlight').map(m=>text().range(m.start,m.end)).filter(Boolean)
        CSS.highlights.set('reading-marks',new Highlight(...ranges))
    }}
    const tools=readingTools(config,reader)
    document.addEventListener('keydown',e=>{
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase()==='f') {e.preventDefault();tools.openFind()}
    })
}
