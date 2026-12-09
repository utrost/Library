/* SPDX-License-Identifier: AGPL-3.0-or-later */
(() => {
    'use strict'
    function start() {
        const shell = document.getElementById('library-reader')
        const view = shell?.querySelector('.lr-scroll')
        if (!view) return
        const article = view.querySelector('article')
        if (!article) return
        const state = view.dataset
        const status = shell.querySelector('.lr-status')
        const contents = shell.querySelector('details')
        const blocks = [...article.querySelectorAll('h1,h2,h3,h4,h5,h6,p,li,pre,figure,blockquote,img')]
        if (!blocks.length) blocks.push(article)

        const appearance = shell.querySelector('.lr-appearance')
        const spacing = appearance.querySelector('[name="spacing"]')
        const theme = appearance.querySelector('[name="theme"]')
        function preference(key) {
            try { return localStorage.getItem('library-reader-' + key) } catch { return null }
        }
        let size = Math.max(14, Math.min(34, Number(preference('size')) || 20))
        function selectStored(select) {
            const value = preference(select.name)
            if ([...select.options].some(option => option.value === value)) select.value = value
        }
        function applyAppearance() {
            shell.dataset.theme = theme.value
            article.style.setProperty('--lr-size', size + 'px')
            article.style.setProperty('--lr-spacing', {compact: 1.35, standard: 1.62, relaxed: 1.95}[spacing.value])
            appearance.querySelector('output').value = size + ' px'
            appearance.querySelector('[data-size="-1"]').disabled = size <= 14
            appearance.querySelector('[data-size="1"]').disabled = size >= 34
        }
        selectStored(spacing)
        selectStored(theme)
        applyAppearance()
        appearance.hidden = false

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
        // Keep a DOM Range only for the open chapter. Server bookmarks retain their existing format.
        function captureAnchor() {
            if (view.scrollTop <= 1) return null
            const [index, fraction] = place()
            const edge = view.getBoundingClientRect().top + 2
            let element = blocks[index]
            if (element.getBoundingClientRect().bottom <= edge && blocks[index + 1]) element = blocks[index + 1]
            const range = document.createRange()
            const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                if (!node.length) continue
                range.selectNodeContents(node)
                if (range.getBoundingClientRect().bottom <= edge) continue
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
                if (rect.height) return {range, offset: rect.top - edge}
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

        const fragment = location.hash ? document.getElementById(location.hash.slice(1)) : null
        if (fragment && article.contains(fragment)) fragment.scrollIntoView({block: 'start'})
        else if (Number(state.block) || Number(state.fraction)) {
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
            try { localStorage.setItem('library-reader-' + key, String(value)) } catch {}
        }
        for (const button of appearance.querySelectorAll('[data-size]')) {
            button.addEventListener('click', () => {
                size = Math.max(14, Math.min(34, size + Number(button.dataset.size) * 2))
                changeAppearance('size', size)
            })
        }
        for (const select of [theme, spacing]) {
            select.addEventListener('change', () => changeAppearance(select.name, select.value))
        }
        new ResizeObserver(() => {
            if (view.clientWidth !== width || view.clientHeight !== height) restoreLayout()
        }).observe(view)
        let stopped = false, inFlight = null, timer = null
        let pending = state.explicit === '1' ? place() : null
        let last = pending ? '' : place().join(':')
        async function flush() {
            clearTimeout(timer)
            while (inFlight) await inFlight
            if (!pending) return
            const [block, fraction] = pending
            const key = block + ':' + fraction
            if (stopped || key === last) return
            const body = new URLSearchParams({revision: state.revision, version: state.version, chapter: state.chapter, block, fraction})
            const persist = async () => {
                try {
                    const response = await fetch(state.position, {
                        method: 'POST', credentials: 'same-origin', keepalive: true,
                        headers: {requesttoken: document.head.dataset.requesttoken || window.OC?.requestToken || ''}, body,
                    })
                    if (response.status === 409) stopped = true
                    if (!response.ok) throw Error()
                    state.version = (await response.json()).version
                    last = key
                    if (pending?.join(':') === key) pending = null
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
                pending = place()
                schedule()
            }
        }
        view.addEventListener('scroll', recordScroll, {passive: true})
        if (state.explicit === '1') schedule()
        document.addEventListener('visibilitychange', () => { if (document.hidden) flush() })

        shell.addEventListener('click', async event => {
            const link = event.target.closest('a[href]')
            if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return
            event.preventDefault()
            await flush()
            location.assign(link.href)
        })
        for (const [panel, other] of [[appearance, contents], [contents, appearance]]) {
            panel.addEventListener('toggle', () => { if (panel.open) other.open = false })
        }
        document.addEventListener('keydown', event => {
            const opened = appearance.open ? appearance : contents.open ? contents : null
            if (event.key === 'Escape' && opened) {
                event.preventDefault()
                opened.open = false
                opened.querySelector('summary').focus()
                return
            }
            if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || opened
                || !shell.contains(document.activeElement) && document.activeElement !== document.body) return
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
