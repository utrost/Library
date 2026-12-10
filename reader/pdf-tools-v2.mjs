import {patternFor} from './reading-tools.mjs?v=5'
import {post, request} from './fixed-v2.mjs?v=5'

const el = id => document.getElementById(id)
function button(label, action) {
    const node = document.createElement('button')
    node.type = 'button'
    node.textContent = label
    node.onclick = action
    return node
}
export function pdfTools({config, source, mounted, go, restore, state, feedback, tr}) {
    const recognized=new Map()
    const doc = source.doc
    let marks = [], markVersion, selected = [], matches = [], active = -1, generation = 0, lastQuery = ''
    let thumbnails, saving = false, reveal = false
    const status = text => { el('find-status').textContent = text }
    const error = () => feedback('This operation could not be completed. Try again.')
    function box(host, rect, type) {
        const [x1, y1, x2, y2] = rect
        const part = document.createElement('div')
        part.className = 'fixed-overlay ' + type
        Object.assign(part.style, {left: Math.min(x1,x2) + 'px', top: Math.min(y1,y2) + 'px',
            width: Math.abs(x2-x1) + 'px', height: Math.abs(y2-y1) + 'px'})
        host.append(part)
    }
    function textRange(layer, start, end) {
        let offset = 0, range
        for (let i = 0; i < layer.textContentItemsStr.length; i++) {
            const length = layer.textContentItemsStr[i].length, text = layer.textDivs[i]?.firstChild
            if (text?.nodeType === Node.TEXT_NODE && offset < end && offset + length > start) {
                if (!range) { range = document.createRange(); range.setStart(text, Math.max(0, start - offset)) }
                range.setEnd(text, Math.min(length, end - offset))
            }
            offset += length + 1
            if (offset >= end) break
        }
        return range
    }
    function paint(number) {
        const entry = mounted.get(number)
        if (!entry?.pdf) return
        const {host, pdf} = entry
        for (const old of host.querySelectorAll('.fixed-overlay')) old.remove()
        for (const mark of marks.filter(m => m.page === number)) {
            for (const rect of mark.rects) box(host, [...pdf.viewport.convertToViewportPoint(rect[0],rect[1]), ...pdf.viewport.convertToViewportPoint(rect[2],rect[3])], 'fixed-highlight')
        }
        const origin = host.getBoundingClientRect()
        for (const part of matches[active] || []) {
            if (part.page !== number) continue
            const range = textRange(pdf.layer, part.start, part.end)
            for (const r of range?.getClientRects() || []) box(host,
                [r.left-origin.left,r.top-origin.top,r.right-origin.left,r.bottom-origin.top], 'fixed-match')
        }
    }
    function revealMatch(number) {
        if (!reveal || number !== matches[active]?.[0].page) return
        const rect = mounted.get(number)?.host.querySelector('.fixed-match')
        if (rect) {
            reveal = false
            requestAnimationFrame(() => rect.scrollIntoView({block:'nearest',inline:'nearest'}))
        }
    }
    const repaint = () => { for (const n of mounted.keys()) paint(n) }
    function selectHit(delta) {
        if (!matches.length) return
        active = (active + delta + matches.length) % matches.length
        reveal = true
        go(matches[active][0].page)
        repaint()
        revealMatch(matches[active][0].page)
        status((active + 1) + ' / ' + matches.length)
        el('next-hit').disabled = el('prior-hit').disabled = false
    }
    async function search() {
        const query = el('query').value.trim().replace(/\s+/g,' ')
        if (!query) return
        if (query === lastQuery && matches.length) { selectHit(1); return }
        const id = ++generation
        lastQuery = query
        const pattern = patternFor(query,el('find-case').checked,el('find-word').checked)
        const first=el('find-local').checked ? state.page : 1
        const last=el('find-local').checked ? state.page : doc.numPages
        const origin={page:state.page,x:state.x,y:state.y,offset:state.offset}
        el('return-find').disabled=false
        el('return-find').onclick=()=>{generation++;toggle('find');restore(origin)}
        let carry = '', segments = [], offset = 0, hasText = false
        matches = []; active = -1
        el('prior-hit').disabled = el('next-hit').disabled = true
        repaint()
        try {
            for (let page = first; page <= last && matches.length < 1000; page++) {
                if (id !== generation) return
                status(tr('Searching page') + ' ' + page + ' / ' + doc.numPages)
                const proxy = await doc.getPage(page)
                const content = await proxy.getTextContent()
                if (id !== generation) return
                const native = content.items.filter(i => typeof i.str === 'string').map(i => i.str).join(' ')
                const value=native.trim()?native:(recognized.get(page)||'')
                if (!mounted.has(page)) proxy.cleanup()
                if (value.trim()) hasText = true
                const base = offset - carry.length
                const haystack = carry + value
                segments.push({page, start: offset, end: offset + value.length})
                pattern.lastIndex = 0
                for (const hit of haystack.matchAll(pattern)) {
                    const begin = base + hit.index, end = begin + hit[0].length
                    if (end <= offset) continue
                    const pieces = segments.filter(s => s.start < end && s.end > begin).map(s =>
                        ({page: s.page, start: Math.max(s.start, begin)-s.start, end: Math.min(s.end, end)-s.start}))
                    if (pieces.length) matches.push(pieces)
                    if (matches.length >= 1000) break
                }
                // Keep a bounded overlap for phrases crossing a page boundary.
                carry = (haystack + ' ').slice(-Math.max(256, query.length * 4))
                offset += value.length + 1
                segments = segments.filter(s => s.end > offset - carry.length)
                if (active < 0 && matches.length) selectHit(1)
            }
            if (id !== generation) return
            status(matches.length ? (active + 1) + ' / ' + matches.length + (matches.length === 1000 ? '+' : '') :
                tr(hasText ? 'No matches.' : 'No selectable text. OCR is needed to search this document.'))
        } catch { if (id === generation) error() }
    }
    el('find-panel').onsubmit = event => { event.preventDefault(); void search() }
    el('query').oninput = () => { generation++; lastQuery = ''; active = -1; matches = []; repaint(); status(''); el('prior-hit').disabled = el('next-hit').disabled = true }
    for (const id of ['find-case','find-word','find-local']) el(id).onchange=el('query').oninput
    el('cancel-find').onclick=()=>{generation++;lastQuery='';status(tr('Search stopped.'))}
    el('query').onkeydown = event => { if (event.key === 'Enter' && event.shiftKey) { event.preventDefault(); selectHit(-1) } }
    el('prior-hit').onclick = () => selectHit(-1)
    el('next-hit').onclick = () => selectHit(1)

    function capture() {
        const selection = getSelection()
        if (!selection?.rangeCount || selection.isCollapsed) return
        const original = selection.getRangeAt(0)
        if (!original.commonAncestorContainer.parentElement?.closest('#sheets')) return
        const result = []
        for (const [page, entry] of mounted) {
            if (!entry.pdf || !original.intersectsNode(entry.pdf.container)) continue
            const range = document.createRange()
            range.selectNodeContents(entry.pdf.container)
            if (original.compareBoundaryPoints(Range.START_TO_START, range) > 0) range.setStart(original.startContainer, original.startOffset)
            if (original.compareBoundaryPoints(Range.END_TO_END, range) < 0) range.setEnd(original.endContainer, original.endOffset)
            const origin = entry.host.getBoundingClientRect(), rects = []
            for (const r of range.getClientRects()) {
                const left = Math.max(origin.left, r.left), top = Math.max(origin.top, r.top)
                const right = Math.min(origin.right, r.right), bottom = Math.min(origin.bottom, r.bottom)
                if (right <= left || bottom <= top) continue
                const vp = entry.pdf.viewport
                const rect = [...vp.convertToPdfPoint(left-origin.left,top-origin.top),
                    ...vp.convertToPdfPoint(right-origin.left,bottom-origin.top)]
                if (!rects.some(prev => prev.every((v,i) => Math.abs(v-rect[i]) < 0.1))) rects.push(rect)
                if (rects.length === 64) break
            }
            const text = range.toString().trim().slice(0,2000)
            if (rects.length && text) result.push({page, text, rects})
        }
        if (!result.length) return
        selected = result
        el('mark').disabled = !selected.length
    }
    document.addEventListener('selectionchange', capture)
    el('notes').addEventListener('pointerdown', capture)
    function listMarks() {
        const list = el('marks')
        list.replaceChildren()
        marks.forEach((m, i) => {
            const li = document.createElement('li')
            li.append(button(tr('Page') + ' ' + m.page + ' · ' + (m.note || m.text), () => go(m.page)),
                button(tr('Remove highlight'), () => void store(marks.filter((_, n) => n !== i))))
            list.append(li)
        })
        repaint()
    }
    async function loadMarks() {
        const response = await (await request(config.marks)).json()
        marks = response.marks
        markVersion = response.version
        listMarks()
    }
    async function store(next) {
        if (saving || !markVersion) return
        saving = true
        try {
            const result = await post(config.saveMarks,{marks: next, version: markVersion})
            marks = next; markVersion = result.version; listMarks()
            selected = []; el('mark').disabled = true; el('note').value = ''
        } catch (e) {
            if (e.status === 409) { await loadMarks(); feedback('Annotations changed elsewhere. Review them and try again.') }
            else error()
        } finally { saving = false }
    }
    el('mark').disabled = true
    el('mark').onclick = () => { if (selected.length) void store([...marks, ...selected.map(m => ({...m, note: el('note').value}))]) }
    void loadMarks().catch(error)

    let outlineLoaded = false
    async function contents() {
        thumbnails?.abort()
        const abort = thumbnails = new AbortController()
        if (!outlineLoaded) {
            const tree = await doc.getOutline() || []
            if (abort.signal.aborted) return
            const outline = el('outline')
            outline.replaceChildren()
            const stack = [...tree].reverse()
            while (stack.length) {
                const node = stack.pop()
                if (node.dest) outline.append(button(node.title, async () => {
                    try {
                        const dest = typeof node.dest === 'string' ? await doc.getDestination(node.dest) : node.dest
                        if (dest) go(1 + (Number.isInteger(dest[0]) ? dest[0] : await doc.getPageIndex(dest[0])))
                    } catch { error() }
                }))
                for (let i = node.items.length-1; i >= 0; i--) stack.push(node.items[i])
            }
            if (!outline.childElementCount) outline.textContent = tr('No document outline.')
            outlineLoaded = true
        }
        el('thumbs').replaceChildren()
        for (let page = Math.max(1,state.page-1); page <= Math.min(doc.numPages,state.page+1); page++) {
            if (abort.signal.aborted) return
            const target = page
            const jump = button(tr('Page') + ' ' + page, () => go(target))
            const host = document.createElement('div')
            host.className = 'fixed-sheet'
            jump.prepend(host)
            el('thumbs').append(jump)
            await source.draw(page,host,{rotation:0,fit:'page',width:65,height:80},abort.signal,true)
        }
    }
    function toggle(id) {
        const open = el(id + '-panel').hidden
        for (const key of ['contents','find','notes']) {
            el(key + '-panel').hidden = !(key === id && open)
            el(key).setAttribute('aria-expanded', String(key === id && open))
        }
        if (id !== 'find' || !open) { generation++; lastQuery = ''; active = -1; matches = []; repaint() }
        thumbnails?.abort()
        if (id === 'contents' && open) void contents().catch(e => { if (e.name !== 'AbortError' && e.name !== 'RenderingCancelledException') error() })
        if (id === 'find' && open) el('query').focus()
    }
    for (const id of ['contents','find','notes']) el(id).onclick = () => toggle(id)
    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'f') {
            event.preventDefault(); if (el('find-panel').hidden) toggle('find'); el('query').focus()
        }
        if (event.key === 'Escape') for (const id of ['contents','find','notes']) {
            if (!el(id + '-panel').hidden) { toggle(id); el(id).focus(); break }
        }
        if (event.key === 'F3' && matches.length) { event.preventDefault(); selectHit(event.shiftKey ? -1 : 1) }
    })
    return {async pageText(n,signal){
            const proxy=await doc.getPage(n)
            try{
                signal.throwIfAborted()
                const content=await proxy.getTextContent()
                signal.throwIfAborted()
                return content.items.filter(i=>typeof i.str==='string').map(i=>i.str).join(' ').trim()||recognized.get(n)||''
            }finally{if(!mounted.has(n))proxy.cleanup()}
        },jumpRange(mark){
            matches=[[{page:mark.section+1,start:mark.start,end:mark.end}]];active=-1;selectHit(1)
        },speakText:()=>mounted.get(state.page)?.pdf?.text||recognized.get(state.page)||'',
        speakRange(start,end){
            const pdf=mounted.get(state.page)?.pdf
            if(!pdf?.layer)return
            const range=textRange(pdf.layer,start,end)
            if(range && globalThis.CSS?.highlights)CSS.highlights.set('reading-match',new Highlight(range))
        },recognized(n,value){if(recognized.size>=32 && !recognized.has(n)) recognized.delete(recognized.keys().next().value);recognized.set(n,value);lastQuery=''},selection(){capture();return selected[0]}, refresh:loadMarks, paint(number) { paint(number); revealMatch(number) }, capture,
        clearSelection() { selected = []; el('mark').disabled = true }}

}
