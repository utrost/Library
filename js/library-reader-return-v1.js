/* SPDX-License-Identifier: AGPL-3.0-or-later */
(() => {
    'use strict'
    // Keep filters and the selected result in this tab, including when Open launches a new tab.
    function catalogueUrl(raw, path) {
        try {
            const url = new URL(raw, location.origin)
            if (url.origin !== location.origin || url.pathname.replace(/\/$/, '') !== path.replace(/\/$/, '') || url.href.length > 4096
                || url.username || url.password || ['details','returnTo','item'].some(key => url.searchParams.has(key))) return null
            return url
        } catch { return null }
    }

    function catalogue() {
        function decorate(event) {
            const link = event.target.closest?.('a[href]')
            if (!link || link.origin !== location.origin) return
            const match = link.pathname.match(/^(.*\/apps\/library)\/items\/([1-9]\d*)\/(?:open|read)$/)
            if (!match || location.pathname.replace(/\/$/, '') !== match[1]) return
            const current = new URL(location.href)
            current.searchParams.delete('item')
            const raw = current.searchParams.has('details') ? current.searchParams.get('returnTo') : current.href
            if (!raw) return
            const source = catalogueUrl(raw, location.pathname)
            if (!source) return
            source.hash = 'library-result-' + match[2]
            const url = new URL(link.href)
            url.searchParams.set('readerReturnTo', source.pathname + source.search + source.hash)
            link.href = url.href
        }
        for (const type of ['focusin','pointerdown','click','contextmenu']) document.addEventListener(type,decorate,true)
        const id = /^#library-result-([1-9]\d*)$/.exec(location.hash)?.[1]
        if (!id) return
        function focusResult() {
            for (const link of document.querySelectorAll('a.library-cover-title-button[href]')) {
                if (new URL(link.href).searchParams.get('details') !== id) continue
                link.focus({preventScroll:true})
                link.scrollIntoView({block:'center'})
                return true
            }
            return false
        }
        if (focusResult()) return
        const observer = new MutationObserver(() => { if (focusResult()) observer.disconnect() })
        observer.observe(document.getElementById('content') || document.body, {subtree:true,childList:true})
        setTimeout(() => observer.disconnect(),15000)
    }

    function start() {
        const shell = document.getElementById('library-reader')
        if (!shell) { catalogue(); return }
        const back = shell.querySelector('.lr-back')
        const details = shell.querySelector('.lr-details')
        const current = new URL(location.href)
        const key = 'library-reader-return:' + current.pathname + ':' + (current.searchParams.get('grant') || '')
        let raw = current.searchParams.get('readerReturnTo')
        try {
            if (raw || (!current.searchParams.has('chapter') && !document.referrer.startsWith(location.origin + current.pathname))) {
                sessionStorage.removeItem(key)
            } else raw = sessionStorage.getItem(key)
        } catch {}
        if (!raw) return
        const grant = current.searchParams.get('grant')
        const root = current.pathname.replace(/\/items\/[1-9]\d*\/read$/, '')
        const source = catalogueUrl(raw,back.pathname) || (/^[1-9]\d*$/.test(grant || '') && catalogueUrl(raw,root + '/shares/' + grant))
        current.searchParams.delete('readerReturnTo')
        history.replaceState(history.state,'',current)
        if (!source) return
        const relative = source.pathname + source.search + source.hash
        try { sessionStorage.setItem(key,relative) } catch {}
        back.href = relative
        const book = new URL(details.href)
        if (book.searchParams.has('details')) {
            book.searchParams.set('returnTo',relative)
            details.href = book.href
        }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',start,{once:true})
    else start()
})()
