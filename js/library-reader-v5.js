/* SPDX-License-Identifier: AGPL-3.0-or-later */
(() => {
    'use strict'
    function start() {
        const shell = document.getElementById('library-reader')
        const view = shell?.querySelector('.lr-scroll')
        if (!view) return
        const article = view.querySelector('article')
        if (!article) return
        const fixed = article.classList.contains('lr-fixed-page')
        const zoom = shell.querySelector('.lr-fixed-zoom')
        const state = view.dataset
        const status = shell.querySelector('.lr-status')
        const panels = [...shell.querySelectorAll('.lr-controls details')]
        const blocks = [...article.querySelectorAll('h1,h2,h3,h4,h5,h6,p,li,pre,figure,blockquote,img')]
        if (!blocks.length) blocks.push(article)

        const appearance = shell.querySelector('.lr-appearance')
        const spacing = appearance.querySelector('[name="spacing"]')
        const theme = appearance.querySelector('[name="theme"]')
        const font=appearance.querySelector('[name="font"]'), measure=appearance.querySelector('[name="measure"]'), turns=appearance.querySelector('[name="turns"]')
        const choices=[spacing,theme,font,measure,turns]
        const custom=appearance.querySelector('[name="customFont"]')
        const tail=document.createElement('span')
        tail.className='lr-column-tail'
        tail.setAttribute('aria-hidden','true')
        view.append(tail)
        let paged=false, rtl=false
        const progress=()=>paged ? Math.abs(view.scrollLeft) : view.scrollTop
        const setProgress=value=>{
            if(paged) view.scrollLeft=(rtl?-1:1)*value
            else view.scrollTop=value
        }
        function columns() {
            const previous=paged
            paged=!fixed && turns.value==='columns' && view.clientWidth>=820 && !view.querySelector('.lr-note')
            shell.dataset.turns=paged ? 'columns' : turns.value==='columns' && !fixed ? 'screen' : turns.value
            view.classList.toggle('lr-columns',paged)
            measure.disabled=paged
            if(!paged) {
                if(previous) {view.removeAttribute('dir');view.scrollLeft=0}
                return
            }
            rtl=getComputedStyle(article).direction==='rtl'
            view.dir=rtl?'rtl':'ltr'
            view.style.setProperty('--lr-column-height', view.clientHeight+'px')
            tail.hidden=true
            const width=view.clientWidth
            const last=Math.ceil(Math.max(0,view.scrollWidth-width-2)/width)*width
            tail.style.insetInlineStart=(last+width-1)+'px'
            tail.hidden=false
        }
        function targetPosition(target,offset=0) {
            const rect=target.getClientRects()[0] || target.getBoundingClientRect()
            const edge=view.getBoundingClientRect()
            if(!paged) return view.scrollTop+rect.top-edge.top+offset
            const delta=rtl?edge.right-rect.right:rect.left-edge.left
            const width=view.clientWidth
            return Math.max(0,Math.floor((progress()+delta+2)/width)*width)
        }
        function preference(key) {
            try { return localStorage.getItem('library-reader-' + key) } catch { return null }
        }
        const prefsKey='library-reader-appearance:'+state.userKey
        function bookPrefs() {
            try { return JSON.parse(localStorage.getItem(prefsKey)) || {} } catch { return {} }
        }
        function setting(key) { return bookPrefs()[shell.dataset.item]?.[key] ?? preference(key) }
        let size = Math.max(14, Math.min(34, Number(setting('size')) || 20))
        function selectStored(select) {
            const value = setting(select.name)
            if ([...select.options].some(option => option.value === value)) select.value = value
        }
        function applyAppearance() {
            shell.dataset.theme = theme.value
            const fallback={serif:"Georgia, serif",sans:"system-ui, sans-serif",mono:"ui-monospace, monospace"}[font.value]
            const name=custom.value.trim()
            article.style.fontFamily=name && !/[\u0000-\u001f\u007f]/.test(name) ? CSS.escape(name)+', '+fallback : fallback
            if (!fixed) article.style.maxWidth={narrow:"48ch",standard:"68ch",wide:"90ch"}[measure.value]
            article.style.setProperty('--lr-size', size + 'px')
            article.style.setProperty('--lr-spacing', {compact: 1.35, standard: 1.62, relaxed: 1.95}[spacing.value])
            appearance.querySelector('output').value = size + ' px'
            appearance.querySelector('[data-size="-1"]').disabled = size <= 14
            appearance.querySelector('[data-size="1"]').disabled = size >= 34
        }
        choices.forEach(selectStored)
        custom.value=String(setting('customFont')??'').slice(0,80)
        applyAppearance()
        columns()
        appearance.hidden = false
        if (fixed && zoom) {
            const scale = zoom.querySelector('select')
            const pageWidth = Number(article.dataset.pageWidth)
            const pageHeight = Number(article.dataset.pageHeight)
            const ratio = pageWidth/pageHeight
            const canvas = article.querySelector('.lr-fixed-canvas')
            if (canvas) {
                canvas.style.width=pageWidth+'px'
                canvas.style.height=pageHeight+'px'
            }
            scale.name = 'fixedZoom'
            selectStored(scale)
            function fit() {
                const width = Math.max(1, Math.min(view.clientWidth - 24, (view.clientHeight - 24) * ratio))
                const zoomed=width*Number(scale.value)
                article.style.width=zoomed+'px'
                if (canvas) {
                    article.style.height=zoomed/ratio+'px'
                    canvas.style.transform='scale('+zoomed/pageWidth+')'
                }
            }
            scale.addEventListener('change', () => {
                const oldHeight = article.offsetHeight
                const top = view.scrollTop
                changeAppearance('fixedZoom', scale.value)
                fit()
                if (oldHeight) view.scrollTop = top * article.offsetHeight / oldHeight
            })
            if (typeof ResizeObserver === 'function') new ResizeObserver(fit).observe(view)
            fit()
            zoom.hidden = false
            for (const control of [spacing, font, custom, measure, turns]) control.closest('label').hidden = true
            appearance.querySelector('.lr-size').hidden = true
        }

        function beforeEdge(el, edge) {
            if(!paged) return el.getBoundingClientRect().bottom<=edge.top+2
            const rects=el.getClientRects(), last=rects[rects.length-1]
            return !last || (rtl ? last.left>=edge.right-2 : last.right<=edge.left+2)
        }

        function place() {
            if (progress() <= 1) return [0, 0]
            const edge = view.getBoundingClientRect()
            const top = edge.top + 2
            if(paged) {
                const index=blocks.findIndex(block=>!beforeEdge(block,edge))
                return [Math.max(0,index),0]
            }
            let lo = 0, hi = blocks.length
            while (lo + 1 < hi) {
                const mid = Math.floor((lo + hi) / 2)
                if (blocks[mid].getBoundingClientRect().top <= top) lo = mid
                else hi = mid
            }
            const rect = blocks[lo].getBoundingClientRect()
            return [lo, Math.max(0, Math.min(1000, Math.round(1000 * (top - rect.top) / Math.max(1, rect.height))))]
        }

        // Locate the first visible character, even halfway through a long reflowed paragraph.
        function captureAnchor() {
            if (progress() <= 1) return null
            const [index, fraction] = place()
            const edge = view.getBoundingClientRect()
            let textBlock = index
            if (beforeEdge(blocks[index],edge) && blocks[index + 1]) textBlock++
            const element = blocks[textBlock]
            let priorLength = 0
            const range = document.createRange()
            const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                if (!node.length) continue
                range.selectNodeContents(node)
                if (beforeEdge(range,edge)) {
                    priorLength += node.length
                    continue
                }
                let low = 0, high = node.length - 1
                while (low < high) {
                    const mid = Math.floor((low + high) / 2)
                    range.setStart(node, mid)
                    range.setEnd(node, mid + 1)
                    if (beforeEdge(range,edge)) low = mid + 1
                    else high = mid
                }
                range.setStart(node, low)
                range.setEnd(node, low + 1)
                const rect = range.getBoundingClientRect()
                if (rect.height) return {index, fraction, range, offset: paged ? 0 : rect.top - edge.top - 2, textBlock, character: priorLength + low}
                priorLength += node.length
            }
            return {index, fraction}
        }
        function restoreBlock(index, fraction) {
            const rect = blocks[index].getBoundingClientRect()
            setProgress(targetPosition(blocks[index],rect.height*fraction/1000))
        }
        function restoreAnchor(anchor) {
            if (!anchor) setProgress(0)
            else if (anchor.range) setProgress(targetPosition(anchor.range,-2-anchor.offset))
            else restoreBlock(anchor.index, anchor.fraction)
        }

        function restoreText() {
            if (!state.character || !blocks[state.textBlock]) return false
            const walker = document.createTreeWalker(blocks[state.textBlock], NodeFilter.SHOW_TEXT)
            let remaining = Number(state.character)
            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                if (remaining < node.length) {
                    const range = document.createRange()
                    range.setStart(node, remaining)
                    range.setEnd(node, remaining + 1)
                    const rect = range.getBoundingClientRect()
                    if (!rect.height) return false
                    restoreAnchor({range, offset: rect.height * Number(state.inset) / 1000})
                    return true
                }
                remaining -= node.length
            }
            return false
        }

        const fragment = location.hash ? document.getElementById(location.hash.slice(1)) : null
        if (fragment && article.contains(fragment)) setProgress(targetPosition(fragment))
        else if (!restoreText() && (Number(state.block) || Number(state.fraction))) {
            restoreBlock(Math.min(blocks.length - 1, Number(state.block)), Number(state.fraction))
        }

        view.dataset.ready = ''
        let anchor = captureAnchor()
        let knownTop = progress()
        let width = view.clientWidth, height = view.clientHeight
        function rememberLayout() {
            width = view.clientWidth
            height = view.clientHeight
            knownTop = progress()
        }
        function restoreLayout() {
            columns()
            restoreAnchor(anchor)
            rememberLayout()
        }
        function changeAppearance(key, value) {
            // A scroll event may still be queued when the reader activates a control.
            recordScroll()
            applyAppearance()
            restoreLayout()
            try {
                const prefs=bookPrefs()
                const recent=Object.entries(prefs).filter(([id])=>id!==shell.dataset.item).sort((a,b)=>b[1].time-a[1].time).slice(0,23)
                localStorage.setItem(prefsKey,JSON.stringify({...Object.fromEntries(recent),[shell.dataset.item]:{
                    ...prefs[shell.dataset.item],[key]:String(value),time:Date.now()}}))
            } catch {}
        }
        for (const button of appearance.querySelectorAll('[data-size]')) {
            button.addEventListener('click', () => {
                size = Math.max(14, Math.min(34, size + Number(button.dataset.size) * 2))
                changeAppearance('size', size)
            })
        }
        for (const select of choices) {
            select.addEventListener('change', () => changeAppearance(select.name, select.value))
        }
        custom.addEventListener('change',()=>changeAppearance('customFont',custom.value.trim()))
        view.addEventListener('load',event=>{
            if(paged && event.target instanceof HTMLImageElement) restoreLayout()
        },true)
        new ResizeObserver(() => {
            if (view.clientWidth !== width || view.clientHeight !== height) restoreLayout()
        }).observe(view)
        let stopped = false, inFlight = null, timer = null
        function id() {
            return Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
        }
        let device = preference('device')
        if (!/^[0-9a-f]{32}$/.test(device)) {
            device = id()
            try { localStorage.setItem('library-reader-device', device) } catch {}
        }
        function locationFields() {
            const fields = {block: anchor?.index ?? 0, fraction: anchor?.fraction ?? 0}
            if (anchor?.range) {
                const relative = Math.round(anchor.offset * 1000 / anchor.range.getBoundingClientRect().height)
                if (Math.abs(relative) <= 1000) Object.assign(fields, {textBlock: anchor.textBlock, character: anchor.character, inset: relative})
            }
            return fields
        }
        function checkpoint() {
            const fields = locationFields()
            return {key: JSON.stringify(fields), fields, event: id(), clientTime: Math.floor(Date.now() / 1000)}
        }
        // Only a chapter turn originating in this tab is a reading action. A direct link is an open.
        let turned = false
        try {
            turned = state.explicit === '1' && sessionStorage.getItem('library-reader-turn') === location.href
            sessionStorage.removeItem('library-reader-turn')
        } catch {}
        let pending = turned ? checkpoint() : null
        let last = pending ? '' : JSON.stringify(locationFields())
        async function flush() {
            clearTimeout(timer)
            while (inFlight) await inFlight
            const write = pending
            if (!write || stopped || write.key === last) return
            const body = new URLSearchParams({...write.fields, revision: state.revision, version: state.version,
                chapter: state.chapter, resource: state.resource, total: state.total, pageToken: state.pageToken,
                device, event: write.event, clientTime: write.clientTime})
            const persist = async () => {
                try {
                    const response = await fetch(state.position, {
                        method: 'POST', credentials: 'same-origin', keepalive: true,
                        headers: {requesttoken: document.head.dataset.requesttoken || window.OC?.requestToken || ''}, body,
                    })
                    if (response.status === 409) stopped = true
                    if (!response.ok) throw Error()
                    state.version = (await response.json()).version
                    last = write.key
                    if (pending === write) pending = null
                    status.hidden = true
                } catch {
                    status.textContent = stopped ? state.conflict : state.unsaved
                    status.hidden = false
                }
            }
            inFlight = persist()
            await inFlight
            inFlight = null
        }
        function schedule() {
            clearTimeout(timer)
            timer = setTimeout(flush, 550)
        }
        function recordScroll() {
            if (view.clientWidth !== width || view.clientHeight !== height) {
                restoreLayout()
            } else if (progress() !== knownTop) {
                knownTop = progress()
                anchor = captureAnchor()
                pending = checkpoint()
                schedule()
            }
        }
        view.addEventListener('scroll', recordScroll, {passive: true})
        if (turned) schedule()
        document.addEventListener('visibilitychange', () => { if (document.hidden) flush() })

        shell.addEventListener('click', async event => {
            const link = event.target.closest('a[href]')
            if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return
            event.preventDefault()
            await flush()
            const target = new URL(link.href)
            if (target.origin === location.origin && target.pathname === location.pathname && target.searchParams.has('chapter')) {
                try { sessionStorage.setItem('library-reader-turn', link.href) } catch {}
            }
            location.assign(link.href)
        })
        if (state.toolsModule) import(state.toolsModule).then(module=>module.start({...state,item:shell.dataset.item,epub:true},
            article,view,()=>{recordScroll();return flush()},()=>captureAnchor()?.range,()=>{
                // A late resize must restore the revealed passage, even before its scroll event.
                rememberLayout()
                anchor=captureAnchor()
                pending=checkpoint()
                schedule()
            },range=>setProgress(range ? targetPosition(range,-2) : 0),()=>{
                const maximum=paged ? view.scrollWidth-view.clientWidth : view.scrollHeight-view.clientHeight
                return maximum>0 ? Math.max(0,Math.min(1,progress()/maximum)) : 0
            })).catch(()=>{})
        for (const panel of panels) panel.addEventListener('toggle', () => {
            if (panel.open) for (const other of panels) if(other!==panel) other.open=false
        })
        function turn(direction){
            const max=paged ? view.scrollWidth-view.clientWidth : view.scrollHeight-view.clientHeight
            const line=parseFloat(getComputedStyle(article).lineHeight)||28
            const step=paged ? view.clientWidth : Math.max(line,view.clientHeight-line)
            const dest=Math.max(0,Math.min(max,progress()+direction*step))
            if(Math.abs(dest-progress())>1){setProgress(dest);return}
            const link=shell.querySelector('.lr-turn a[rel='+(direction>0?'next':'prev')+']')
            if(link){
                if(direction<0)try{sessionStorage.setItem('library-previous-screen',JSON.stringify([state.userKey,shell.dataset.item,state.revision,Number(state.chapter)-1]))}catch{}
                link.click()
            }
        }
        try{
            const last=sessionStorage.getItem('library-previous-screen')
            sessionStorage.removeItem('library-previous-screen')
            if(last===JSON.stringify([state.userKey,shell.dataset.item,state.revision,Number(state.chapter)]))setProgress(paged ? view.scrollWidth : view.scrollHeight)
        }catch{}
        for(const button of shell.querySelectorAll('[data-turn]'))button.addEventListener('click',()=>turn(Number(button.dataset.turn)))
        let touch
        view.addEventListener('touchstart',event=>{
            const p=event.touches[0]
            touch=shell.dataset.turns!=='scroll' && event.touches.length===1?[p.clientX,p.clientY]:null
        },{passive:true})
        view.addEventListener('touchend',event=>{
            if(!touch || event.touches.length || !getSelection()?.isCollapsed)return
            const p=event.changedTouches[0], dx=p.clientX-touch[0],dy=p.clientY-touch[1]
            touch=null
            if(Math.abs(dx)>70 && Math.abs(dx)>2*Math.abs(dy))turn((dx<0?1:-1)*(paged&&rtl?-1:1))
        },{passive:true})
        document.addEventListener('keydown', event => {
            const opened = panels.find(panel=>panel.open)
            if (event.key === 'Escape' && opened) {
                event.preventDefault()
                opened.open = false
                opened.querySelector('summary').focus()
                return
            }
            if (document.querySelector('.reader-tools-dialog[open]')) return
            if(shell.dataset.turns!=='scroll' && !opened && !event.altKey && !event.ctrlKey && !event.metaKey &&
                !event.target.closest('button,a,input,select,textarea,summary,[contenteditable=true]')){
                const dir={PageDown:1,PageUp:-1,ArrowRight:paged&&rtl?-1:1,ArrowLeft:paged&&rtl?1:-1,' ':event.shiftKey?-1:1}[event.key]
                if(dir){event.preventDefault();turn(dir);return}
            }
            if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || opened
                || !shell.contains(document.activeElement) && document.activeElement !== document.body) return
            if (event.target.closest('input,select,textarea,[contenteditable=true]')) return
            const rel = {ArrowLeft: 'prev', ArrowRight: 'next'}[event.key]
            if (rel && !event.repeat) {
                const link = shell.querySelector('.lr-turn a[rel=' + rel + ']')
                if (link) { event.preventDefault(); link.click() }
            }
        })
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once: true})
    else start()
})()
