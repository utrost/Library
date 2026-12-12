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
        const contents = shell.querySelector('details')
        const blocks = [...article.querySelectorAll('h1,h2,h3,h4,h5,h6,p,li,pre,figure,blockquote,img')]
        if (!blocks.length) blocks.push(article)

        const appearance = shell.querySelector('.lr-appearance')
        const spacing = appearance.querySelector('[name="spacing"]')
        const theme = appearance.querySelector('[name="theme"]')
        const font=appearance.querySelector('[name="font"]'), measure=appearance.querySelector('[name="measure"]'), turns=appearance.querySelector('[name="turns"]')
        const choices=[spacing,theme,font,measure,turns]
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
            shell.dataset.turns=turns.value
            article.style.fontFamily={serif:"Georgia, serif",sans:"system-ui, sans-serif",mono:"ui-monospace, monospace"}[font.value]
            if (!fixed) article.style.maxWidth={narrow:"48ch",standard:"68ch",wide:"90ch"}[measure.value]
            article.style.setProperty('--lr-size', size + 'px')
            article.style.setProperty('--lr-spacing', {compact: 1.35, standard: 1.62, relaxed: 1.95}[spacing.value])
            appearance.querySelector('output').value = size + ' px'
            appearance.querySelector('[data-size="-1"]').disabled = size <= 14
            appearance.querySelector('[data-size="1"]').disabled = size >= 34
        }
        choices.forEach(selectStored)
        applyAppearance()
        appearance.hidden = false
        if (fixed && zoom) {
            const scale = zoom.querySelector('select')
            const ratio = Number(article.dataset.pageWidth) / Number(article.dataset.pageHeight)
            scale.name = 'fixedZoom'
            selectStored(scale)
            function fit() {
                const width = Math.max(1, Math.min(view.clientWidth - 24, (view.clientHeight - 24) * ratio))
                article.style.width = width * Number(scale.value) + 'px'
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
            for (const control of [spacing, font, measure, turns]) control.closest('label').hidden = true
            appearance.querySelector('.lr-size').hidden = true
        }

        function place() {
            if (view.scrollTop <= 1) return [0, 0]
            const top = view.getBoundingClientRect().top + 2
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
            if (view.scrollTop <= 1) return null
            const [index, fraction] = place()
            const edge = view.getBoundingClientRect().top + 2
            let textBlock = index
            if (blocks[index].getBoundingClientRect().bottom <= edge && blocks[index + 1]) textBlock++
            const element = blocks[textBlock]
            let priorLength = 0
            const range = document.createRange()
            const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                if (!node.length) continue
                range.selectNodeContents(node)
                if (range.getBoundingClientRect().bottom <= edge) {
                    priorLength += node.length
                    continue
                }
                let low = 0, high = node.length - 1
                while (low < high) {
                    const mid = Math.floor((low + high) / 2)
                    range.setStart(node, mid)
                    range.setEnd(node, mid + 1)
                    if (range.getBoundingClientRect().bottom <= edge) low = mid + 1
                    else high = mid
                }
                range.setStart(node, low)
                range.setEnd(node, low + 1)
                const rect = range.getBoundingClientRect()
                if (rect.height) return {index, fraction, range, offset: rect.top - edge, textBlock, character: priorLength + low}
                priorLength += node.length
            }
            return {index, fraction}
        }
        function restoreBlock(index, fraction) {
            const rect = blocks[index].getBoundingClientRect()
            view.scrollTop += rect.top - view.getBoundingClientRect().top + rect.height * fraction / 1000
        }
        function restoreAnchor(anchor) {
            if (!anchor) view.scrollTop = 0
            else if (anchor.range) {
                view.scrollTop += anchor.range.getBoundingClientRect().top - view.getBoundingClientRect().top - 2 - anchor.offset
            } else restoreBlock(anchor.index, anchor.fraction)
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
        if (fragment && article.contains(fragment)) fragment.scrollIntoView({block: 'start'})
        else if (!restoreText() && (Number(state.block) || Number(state.fraction))) {
            restoreBlock(Math.min(blocks.length - 1, Number(state.block)), Number(state.fraction))
        }

        view.dataset.ready = ''
        let anchor = captureAnchor()
        let knownTop = view.scrollTop
        let width = view.clientWidth, height = view.clientHeight
        function rememberLayout() {
            width = view.clientWidth
            height = view.clientHeight
            knownTop = view.scrollTop
        }
        function restoreLayout() {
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
            } else if (view.scrollTop !== knownTop) {
                knownTop = view.scrollTop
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
            })).catch(()=>{})
        for (const [panel, other] of [[appearance, contents], [contents, appearance]]) {
            panel.addEventListener('toggle', () => { if (panel.open) other.open = false })
        }
        function turn(direction){
            const max=view.scrollHeight-view.clientHeight
            const line=parseFloat(getComputedStyle(article).lineHeight)||28
            const dest=Math.max(0,Math.min(max,view.scrollTop+direction*Math.max(line,view.clientHeight-line)))
            if(Math.abs(dest-view.scrollTop)>1){view.scrollTop=dest;return}
            const link=shell.querySelector('.lr-turn a[rel='+(direction>0?'next':'prev')+']')
            if(link){
                if(direction<0)try{sessionStorage.setItem('library-previous-screen',JSON.stringify([state.userKey,shell.dataset.item,state.revision,Number(state.chapter)-1]))}catch{}
                link.click()
            }
        }
        try{
            const last=sessionStorage.getItem('library-previous-screen')
            sessionStorage.removeItem('library-previous-screen')
            if(last===JSON.stringify([state.userKey,shell.dataset.item,state.revision,Number(state.chapter)]))view.scrollTop=view.scrollHeight
        }catch{}
        for(const button of shell.querySelectorAll('[data-turn]'))button.addEventListener('click',()=>turn(Number(button.dataset.turn)))
        let touch
        view.addEventListener('touchstart',event=>{
            const p=event.touches[0]
            touch=turns.value==='screen' && event.touches.length===1?[p.clientX,p.clientY]:null
        },{passive:true})
        view.addEventListener('touchend',event=>{
            if(!touch || event.touches.length || !getSelection()?.isCollapsed)return
            const p=event.changedTouches[0], dx=p.clientX-touch[0],dy=p.clientY-touch[1]
            touch=null
            if(Math.abs(dx)>70 && Math.abs(dx)>2*Math.abs(dy))turn(dx<0?1:-1)
        },{passive:true})
        document.addEventListener('keydown', event => {
            const opened = appearance.open ? appearance : contents.open ? contents : null
            if (event.key === 'Escape' && opened) {
                event.preventDefault()
                opened.open = false
                opened.querySelector('summary').focus()
                return
            }
            if (document.querySelector('.reader-tools-dialog[open]')) return
            if(turns.value==='screen' && !opened && !event.altKey && !event.ctrlKey && !event.metaKey &&
                !event.target.closest('button,a,input,select,textarea,summary,[contenteditable=true]')){
                const dir={PageDown:1,PageUp:-1,ArrowRight:1,ArrowLeft:-1,' ':event.shiftKey?-1:1}[event.key]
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
