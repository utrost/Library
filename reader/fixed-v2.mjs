const el = id => document.getElementById(id)
const tr = message => globalThis.t?.('library', message) ?? message
const clamp = (number, low, high) => Math.min(high, Math.max(low, number))
const fixedReaderErrors = {
    'pdf-memory': 'This browser could not allocate memory for the PDF. Try another browser or download the source.',
    'remote-pdf': 'This storage cannot seek efficiently in a large PDF. Download the original to read it.',
    'range-budget': 'This PDF requires an unusually large range. Download the original to read it.',
    'solid-block': 'This page needs a solid archive block larger than 32 MiB. You can try another page.',
    'page-size': 'This page exceeds the reader’s 10 MiB image limit. You can try another page.',
    'archive-size': 'The archive exceeds the size limit for this storage.',
    'archive-budget': 'The archive exceeds the reader’s archive limits.',
    'damaged-page': 'This image is damaged or exceeds the pixel limit. You can try another page.',
    'decoder-unavailable': 'The required comic decoder is unavailable on this server.',
    'empty': 'This comic contains no supported pages.',
    'edition': 'The source has changed. Reopen this book.',
}
export async function request(url, options = {}) {
    const response = await fetch(url, options)
    if (!response.ok) {
        const problem = await response.json().catch(() => ({}))
        throw Object.assign(Error(problem.error || 'unavailable'), {status: response.status})
    }
    return response
}
export async function post(url, data) {
    return (await request(url, {method: 'POST', headers: {'Content-Type': 'application/json',
        requesttoken: globalThis.OC?.requestToken ?? document.documentElement.dataset.requesttoken}, body: JSON.stringify(data)})).json()
}

async function openComic(config) {
    const index = await (await request(config.index)).json()
    async function draw(number, host, options, signal) {
        const url = new URL(config.page, location.href)
        url.searchParams.set('page', number)
        const blob = await (await request(url, {signal})).blob()
        signal.throwIfAborted()
        const src = URL.createObjectURL(blob)
        signal.addEventListener('abort', () => URL.revokeObjectURL(src), {once: true})
        const image = new Image()
        image.alt = tr('Page') + ' ' + number
        image.src = src
        await image.decode()
        signal.throwIfAborted()
        const turned = options.rotation % 180 !== 0
        const split = options.split && image.naturalWidth >= image.naturalHeight * 1.25
        const partWidth = image.naturalWidth / (split ? 2 : 1)
        const width = turned ? image.naturalHeight : partWidth
        const height = turned ? partWidth : image.naturalHeight
        const scale = options.fit === 'custom' ? options.zoom : options.fit === 'width'
            ? options.width / width : Math.min(options.width / width, options.height / height)
        host.style.width = width * scale + 'px'
        host.style.height = height * scale + 'px'
        image.style.width = image.naturalWidth * scale + 'px'
        image.style.height = image.naturalHeight * scale + 'px'
        let shift = 0
        if (split) {
            host.classList.add('comic-split')
            const right = options.direction === 'rtl' ? !options.half : !!options.half
            shift = (right ? -1 : 1) * partWidth * scale / 2
            image.alt += ' · ' + (right ? tr('Right half') : tr('Left half'))
        }
        image.style.transform = 'translate(-50%, -50%) rotate(' + options.rotation + 'deg) translateX(' + shift + 'px)'
        host.append(image)
        return {split}

    }
    return {count: index.count, draw}
}

export async function start(config) {
    const viewport = el('viewport'), sheets = el('sheets')
    function feedback(message) { el('feedback').textContent = tr(message) }
    const error = cause => feedback(fixedReaderErrors[cause.message] || (config.pdf
        ? 'The PDF could not be read. It may be damaged or unavailable.' : 'The comic could not be read.'))
    let source
    try {
        source = config.pdf ? await (await import('./pdf-reader.mjs?v=12')).openPdf(config, {error, followDestination, linkLabel:tr('Go to linked passage'),
            password: (unlock, reason) => {
                const form = el('unlock-panel'), input = el('pdf-password')
                form.hidden = false
                feedback(reason === 2 ? 'Incorrect PDF password.' : 'Enter a password to read this PDF.')
                input.focus()
                form.onsubmit = event => {
                    event.preventDefault()
                    const password = input.value
                    input.value = ''
                    form.hidden = true
                    feedback('')
                    unlock(password)
                }
            }}) : await openComic(config)
    } catch (cause) { error(cause); return }
    const count = source.count
    const state = Object.assign({page: 1, total: count, layout: 'single', direction: 'ltr', fit: 'page',
        zoom: 1, rotation: 0, x: 0, y: 0, offset: 0}, config.state)
    state.page = clamp(state.page, 1, count)
    state.total = count
    el('total').textContent = '/ ' + count
    el('page').max = count
    el('layout').value = state.layout
    el('direction').value = state.direction
    el('fit').value = state.fit === 'custom' ? state.zoom : state.fit

    const displayKey = 'library-fixed-display:' + config.userKey + ':' + config.item
    const display = {}
    try { Object.assign(display,JSON.parse(localStorage.getItem(displayKey))) } catch {}
    const displayOptions = config.pdf ? ['pdf-crop','pdf-reflow'] : ['comic-crop','comic-cover']
    for (const id of displayOptions) el(id).checked = display[id] ?? id === 'comic-cover'
    const splitPages = () => !config.pdf && el('comic-crop').checked
    const reflow = () => config.pdf && el('pdf-reflow').checked
    const standaloneCover = () => config.pdf || el('comic-cover').checked
    const layout = () => reflow() || splitPages() ? 'single' : state.layout
    let half = splitPages() && state.half === 1 ? 1 : 0
    const mounted = new Map()
    let tools, version = config.version, busy = false, pending, saveTimer, conflict = false
    async function flush() {
        if (busy || conflict || !pending) return
        busy = true
        const next = pending
        pending = null
        try { version = (await post(config.position, {...next, version})).version }
        catch (cause) {
            conflict = cause.status === 409
            feedback(conflict ? 'Reading position changed elsewhere. Reopen to resume saving.' : 'Reading position could not be saved.')
        } finally { busy = false; if (pending) void flush() }
    }
    function save() {
        pending = {...state,half:splitPages() ? half : 0}
        clearTimeout(saveTimer)
        saveTimer = setTimeout(flush, 170)
    }
    async function leave() {
        clearTimeout(saveTimer)
        while (busy) await new Promise(resolve=>setTimeout(resolve,10))
        await flush()
    }
    let previousSize = '', step = 1, ignoreScroll = false, scrollFrame = 0
    const spread = () => {
        if (standaloneCover()) return state.page === 1 ? 1 : state.page - state.page % 2
        return state.page - (state.page - 1) % 2
    }
    const pair = () => layout() === 'facing' && (!standaloneCover() || state.page > 1)
    function wanted() {
        if (pair()) return [spread(), spread() + 1].filter(n => n <= count)
        if (layout() === 'continuous') return [state.page - 1, state.page, state.page + 1].filter(n => n >= 1 && n <= count)
        return [state.page]
    }
    function controls() {
        if (document.activeElement !== el('page')) el('page').value = state.page
        const entry = mounted.get(state.page)
        const split = !!entry?.split
        const loading = splitPages() && entry?.row.dataset.ready !== 'true'
        el('prev').disabled = loading || (state.page === 1 && !(split && half))
        el('next').disabled = loading || (pair() ? spread() + 1 >= count : state.page >= count && !(split && !half))
        el('layout').disabled = splitPages() || reflow()
        el('fit').disabled = reflow()
        el('rotate').disabled = reflow()
        if (config.pdf) el('pdf-crop').disabled = reflow()
        if (!config.pdf) {
            el('comic-cover').disabled = splitPages() || state.layout !== 'facing'
            const link=el('next-issue')
            if(link) link.hidden=loading || (pair() ? spread()+1<count : state.page<count) || (split && !half)
        }
    }
    function dispose(number) {
        const entry = mounted.get(number)
        entry.abort.abort()
        entry.row.remove()
        mounted.delete(number)
    }
    const continuous = () => layout() === 'continuous'
    function mount(number, width, height) {
        const row = document.createElement('section'), host = document.createElement('div')
        row.className = 'fixed-row'
        row.dataset.page = number
        row.setAttribute('aria-label', tr('Page') + ' ' + number)
        host.className = 'fixed-sheet'
        let cropBox
        if (config.pdf && el('pdf-crop').checked && !reflow()) {
            cropBox = document.createElement('div')
            cropBox.className = 'fixed-clip'
            cropBox.append(host)
        }
        row.append(cropBox || host)
        if (continuous()) {
            row.style.top = (number - 1) * step + 'px'
            row.style.minHeight = step + 'px'
        }
        const abort = new AbortController()
        const entry = {host, row, abort}
        mounted.set(number, entry)
        sheets.append(row)
        entry.ready = source.draw(number, host, {...state, width, height, cropBox, reflow:reflow(), split:splitPages(), half}, abort.signal).then(result => {
            if (abort.signal.aborted) return
            if (config.pdf) entry.pdf = result
            else entry.split = result.split
            row.dataset.ready = 'true'
            controls()
            if (config.pdf && !result.text) {
                const note = document.createElement('small')
                note.textContent = tr('This page has no selectable text.')
                row.append(note)
            }
            tools?.paint(number)
        }).catch(cause => {
            if (abort.signal.aborted) return
            row.classList.add('fixed-skipped')
            row.dataset.ready = 'true'
            cropBox?.replaceWith(host)
            controls()
            row.style.maxWidth = width + 'px'
            host.textContent = tr(fixedReaderErrors[cause.message] || 'This page could not be read. You can try another page.')
        })
    }
    function render(rebuild = false, restore = true) {
        const pages = wanted()
        for (const number of [...mounted.keys()]) if (rebuild || !pages.includes(number)) dispose(number)
        const w = Math.max(50, viewport.clientWidth - 20)
        const h = Math.max(50, viewport.clientHeight - 14)
        // Continuous rows have stable offsets. An independently scrollable row accommodates magnified pages.
        step = Math.max(1, viewport.clientHeight)
        sheets.dataset.layout = layout()
        sheets.style.flexDirection = state.direction === 'rtl' ? 'row-reverse' : 'row'
        sheets.style.height = continuous() ? step * count + 'px' : ''
        for (const n of pages) if (!mounted.has(n)) mount(n, pages.length === 2 && pair() ? (w - 8) / 2 : w, h)
        controls()
        if (restore) {
            ignoreScroll = true
            const currentEntry = mounted.get(state.page)
            const position = () => {
                const target = continuous() ? currentEntry.row : viewport
                if (continuous()) viewport.scrollTop = (state.page - 1 + state.offset) * step
                target.scrollLeft = state.x * Math.max(0, target.scrollWidth - target.clientWidth)
                target.scrollTop = state.y * Math.max(0, target.scrollHeight - target.clientHeight)
            }
            position()
            const restoredTop=viewport.scrollTop
            currentEntry.ready.finally(() => {
                if (mounted.get(state.page) !== currentEntry) return
                // A user can scroll a continuous document while the new image is decoding.
                if (!continuous() || Math.abs(viewport.scrollTop-restoredTop)<1) position()
                ignoreScroll = false
                if (continuous() && Math.abs(viewport.scrollTop-restoredTop)>=1) scroll({target:viewport})
            })
        }
    }
    function go(number, persist = true, part = 0) {
        if (!Number.isFinite(number)) return
        const dest = clamp(Math.floor(number), 1, count)
        if (dest === state.page && part === half) { controls(); return }
        const samePage = dest === state.page
        half = part
        state.page = dest
        el('page').value = dest
        state.x = state.y = state.offset = 0
        render(samePage)
        if (persist) save()
    }
    let linkOrigin
    async function followDestination(destination) {
        try {
            const dest = typeof destination==='string' ? await source.doc.getDestination(destination) : destination
            if (!Array.isArray(dest)) throw Error()
            const page = 1 + (Number.isInteger(dest[0]) ? dest[0] : await source.doc.getPageIndex(dest[0]))
            if (page<1 || page>count) throw Error()
            linkOrigin = {...state}
            go(page)
            const entry = mounted.get(page)
            await entry.ready
            if (entry.pdf && mounted.get(page)===entry && ['XYZ','FitH','FitBH'].includes(dest[1]?.name)) {
                const pdfViewport=entry.pdf.viewport
                const top=dest[1].name==='XYZ' ? dest[3] : dest[2]
                if (Number.isFinite(top)) {
                    const [x,y]=pdfViewport.convertToViewportPoint(dest[1].name==='XYZ' && Number.isFinite(dest[2]) ? dest[2] : pdfViewport.viewBox[0],top)
                    const target=continuous()?entry.row:viewport
                    target.scrollLeft+=entry.host.getBoundingClientRect().left-target.getBoundingClientRect().left+x
                    target.scrollTop+=entry.host.getBoundingClientRect().top-target.getBoundingClientRect().top+y
                }
            }
            el('return-link').hidden=false
            viewport.focus({preventScroll:true})
        } catch { feedback('The passage is missing or ambiguous.') }
    }
    const back=el('return-link')
    if (back) back.onclick=()=>{
        if (!linkOrigin) return
        Object.assign(state,linkOrigin)
        linkOrigin=null; back.hidden=true
        render(); save(); viewport.focus({preventScroll:true})
    }
    function move(delta) {
        if (splitPages()) {
            const entry = mounted.get(state.page)
            if (entry?.row.dataset.ready !== 'true') return
            if (entry.split && (delta>0 ? half===0 : half===1)) go(state.page,true,delta>0?1:0)
            else if (state.page+delta>=1 && state.page+delta<=count) go(state.page+delta,true,delta<0?1:0)
        } else if (layout() === 'facing') {
            if (standaloneCover() && state.page === 1) go(delta > 0 ? 2 : 1)
            else go(spread() + delta * 2)
        } else go(state.page + delta)
    }
    el('prev').onclick = () => move(-1)
    el('next').onclick = () => move(1)
    el('page').onchange = event => go(event.target.valueAsNumber)
    el('page').onkeydown = event => { if (event.key === 'Enter') { go(event.target.valueAsNumber); viewport.focus() } }
    for (const key of ['layout', 'direction', 'fit']) {
        el(key).onchange = event => {
            const value = event.target.value
            if (key === 'fit' && Number.isFinite(Number(value))) { state.fit = 'custom'; state.zoom = Number(value) }
            else state[key] = value
            render(true)
            save()
        }
    }
    function changeDisplay(id) {
        display[id]=el(id).checked
        try { localStorage.setItem(displayKey,JSON.stringify(display)) } catch {}
        half=0
        render(true)
    }
    for (const id of displayOptions) el(id).onchange = () => changeDisplay(id)
    el('next-issue')?.addEventListener('click',async event=>{
        event.preventDefault()
        await leave()
        if (window===window.top) { location.assign(config.nextIssue.url); return }
        window.parent.postMessage({type:'library-switch-book',item:config.nextIssue.id,grant:0,reader:'fixed'},location.origin)
    })
    el('rotate').onclick = () => { state.rotation = (state.rotation + 90) % 360; render(true); save() }
    function scroll(event) {
        if (ignoreScroll || !mounted.size) return
        const target = event.target
        if (target !== viewport && !(continuous() && target === mounted.get(state.page)?.row)) return
        cancelAnimationFrame(scrollFrame)
        scrollFrame = requestAnimationFrame(() => {
            if (ignoreScroll) return
            if (continuous() && target === viewport) {
                const page = clamp(1 + Math.floor((viewport.scrollTop + step / 2) / step), 1, count)
                const offset=clamp(viewport.scrollTop / step - (page - 1), -0.5, 0.5)
                if (page===state.page && Math.abs(offset-state.offset)*step<1) return
                state.offset=offset
                if (page !== state.page) { state.page = page; state.x = state.y = 0; render(false, false) }
                save()
                return
            }
            const x=target.scrollLeft / Math.max(1, target.scrollWidth - target.clientWidth)
            const y=target.scrollTop / Math.max(1, target.scrollHeight - target.clientHeight)
            if (Math.abs(x-state.x)<0.00001 && Math.abs(y-state.y)<0.00001) return
            state.x=x;state.y=y
            save()
        })
    }
    viewport.addEventListener('scroll', scroll, true)
    const horizontal = sign => move(state.direction === 'rtl' ? -sign : sign)
    viewport.addEventListener('keydown', event => {
        if (event.shiftKey || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey ||
            event.target.closest('input,textarea,select,button,a,[contenteditable=true]')) return
        const keys = {ArrowRight: () => horizontal(1), ArrowLeft: () => horizontal(-1), PageDown: () => move(1),
            PageUp: () => move(-1), Home: () => go(1), End: () => go(count)}
        if (keys[event.key]) { event.preventDefault(); keys[event.key]() }
    })
    // Pinch zoom changes the visual viewport of the enclosing page. The reader
    // iframe's own visualViewport still reports scale 1.
    let browserView = window.visualViewport
    try { browserView = window.top.visualViewport ?? browserView } catch { /* Cross-origin embed. */ }
    const browserZoomed = () => (browserView?.scale ?? 1) > 1.01
    if (config.pdf && browserView) {
        const allowPinchPan = () => {
            viewport.style.overscrollBehavior = browserZoomed() ? 'auto' : ''
        }
        allowPinchPan()
        browserView.addEventListener('resize', allowPinchPan)
        window.addEventListener('pagehide', () => browserView.removeEventListener('resize', allowPinchPan), {once: true})
    }
    function canSwipePage() {
        return !continuous() && !browserZoomed() && viewport.scrollWidth <= viewport.clientWidth + 2
            && !(state.fit === 'custom' && viewport.scrollHeight > viewport.clientHeight + 2)
    }
    let startTouch, lastWheel = 0
    viewport.addEventListener('touchstart', event => {
        startTouch = event.touches.length === 1 && canSwipePage() ? event.touches[0] : null
    }, {passive: true})
    viewport.addEventListener('touchcancel', () => { startTouch = null }, {passive: true})
    viewport.addEventListener('touchend', event => {
        const start = startTouch
        startTouch = null
        if (!start || event.touches.length || !canSwipePage() || getSelection()?.toString()) return
        const point = event.changedTouches[0], dx = point.clientX - start.clientX
        if (Math.abs(dx) > 55 && Math.abs(dx) > 2 * Math.abs(point.clientY - start.clientY)) horizontal(dx < 0 ? 1 : -1)
    }, {passive: true})
    viewport.addEventListener('wheel', event => {
        if (continuous() || event.ctrlKey || Math.abs(event.deltaY) < 12 || Math.abs(event.deltaX) > Math.abs(event.deltaY)) return
        if (event.deltaY > 0 ? viewport.scrollTop + viewport.clientHeight < viewport.scrollHeight - 2 : viewport.scrollTop > 2) return
        event.preventDefault()
        if (Date.now() - lastWheel > 350) move(Math.sign(event.deltaY))
        lastWheel = Date.now()
    }, {passive: false})
    if (config.pdf) tools = (await import('./pdf-tools-v2.mjs?v=14')).pdfTools({config, source, mounted, go, state, feedback, tr,
        restore(point) { Object.assign(state,point);render();save() },
        viewMatch() {
            if (!reflow()) return
            el('pdf-reflow').checked=false
            changeDisplay('pdf-reflow')
        }})
    const point = () => ({section:state.page-1,start:0,end:0,quote:''})
    const {readingTools}=await import('./reading-tools.mjs?v=13')
    readingTools(config,{selectionContains:node=>!!node.closest('.textLayer'),selection:()=>{
        const parts=tools?.selectionParts() || []
        if (!parts.length) return null
        return parts.length===1 ? parts[0] : {...parts[0],quote:parts.map(part=>part.quote).join('\n'),parts}
    },point,progress:()=>({index:state.page-1,total:count,fraction:0}),rangeText:config.pdf?(n,signal)=>tools.pageText(n+1,signal):null,speech:config.pdf?{text:()=>tools.speakText(),lang:document.documentElement.lang||'en',highlight:(start,end)=>tools.speakRange(start,end)}:null,offline:{count,title:config.title||document.title,
        async page(n,signal){
            const ac=new AbortController(),cancel=()=>ac.abort()
            signal.throwIfAborted();signal.addEventListener('abort',cancel,{once:true})
            const host=document.createElement('div')
            try {
                await source.draw(n+1,host,{rotation:0,fit:'page',width:1200,height:1600},ac.signal,true)
                let canvas=host.querySelector('canvas')
                if(!canvas){
                    const img=host.querySelector('img')
                    const scale=Math.min(1,1600/Math.max(img.naturalWidth,img.naturalHeight))
                    canvas=document.createElement('canvas');canvas.width=Math.max(1,Math.round(img.naturalWidth*scale));canvas.height=Math.max(1,Math.round(img.naturalHeight*scale))
                    canvas.getContext('2d').drawImage(img,0,0,canvas.width,canvas.height)
                }
                const blob=await new Promise(r=>canvas.toBlob(r,'image/png'))
                if(!blob) throw Error()
                return {text:'',images:[{at:0,alt:tr('Page')+' '+(n+1),blob}]}
            } finally {ac.abort();signal.removeEventListener('abort',cancel)}
        }
    },portable:{
        export:()=>({kind:'page',page:state.page}),
        resolve(p){
            if(p?.kind!=='page'||!Number.isInteger(p.page)||p.page<1||p.page>count) throw Error()
            return {section:p.page-1}
        },
        apply:p=>go(p.section+1)
    },paint:entries=>tools?.showMarks(entries),
        jump(mark) {
            if (mark.rects && tools) tools.jumpMark(mark)
            else if (mark.label && tools) tools.jumpRange(mark)
            else go(mark.section+1)
        },leave})
    for (const id of ['page','direction','contents','find','pdf-reflow','comic-crop']) {
        if (el(id)) el(id).disabled=false
    }
    render(true)
    previousSize = viewport.clientWidth + '/' + viewport.clientHeight
    new ResizeObserver(() => {
        const size = viewport.clientWidth + '/' + viewport.clientHeight
        if (size !== previousSize) { previousSize = size; render(true) }
    }).observe(viewport)
    window.addEventListener('pagehide', () => { if (pending) void flush(); for (const n of [...mounted.keys()]) dispose(n); source.close?.() }, {once: true})
}
