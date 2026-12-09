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

        let size = 20
        try { size = Number(localStorage.getItem('library-reader-size')) || 20 } catch {}
        function setSize(value) {
            size = Math.max(14, Math.min(34, value))
            article.style.setProperty('--lr-size', size + 'px')
        }
        setSize(size)
        shell.querySelector('.lr-size').hidden = false
        for (const button of shell.querySelectorAll('[data-size]')) {
            button.addEventListener('click', () => {
                setSize(size + Number(button.dataset.size) * 2)
                try { localStorage.setItem('library-reader-size', String(size)) } catch {}
            })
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

        const block = blocks[Math.min(blocks.length - 1, Number(state.block))]
        const fragment = location.hash ? document.getElementById(location.hash.slice(1)) : null
        if (fragment && article.contains(fragment)) fragment.scrollIntoView({block: 'start'})
        else if (Number(state.block) || Number(state.fraction)) {
            const rect = block.getBoundingClientRect()
            view.scrollTop += rect.top - view.getBoundingClientRect().top + rect.height * Number(state.fraction) / 1000
        }

        let stopped = false, inFlight = null, timer = null
        let last = state.explicit === '1' ? '' : place().join(':')
        async function flush() {
            clearTimeout(timer)
            while (inFlight) await inFlight
            const [block, fraction] = place()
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
        view.addEventListener('scroll', schedule, {passive: true})
        if (state.explicit === '1') schedule()
        document.addEventListener('visibilitychange', () => { if (document.hidden) flush() })

        shell.addEventListener('click', async event => {
            const link = event.target.closest('a[href]')
            if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return
            event.preventDefault()
            await flush()
            location.assign(link.href)
        })
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && contents.open) {
                contents.open = false
                contents.querySelector('summary').focus()
                return
            }
            if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || contents.open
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
