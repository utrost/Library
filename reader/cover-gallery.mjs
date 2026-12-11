/* Successful server previews use the original image request. PDF.js loads only on a visible miss. */
export const gallery = (() => {
    const jobs = new Map(),
        ready = new Set()
    let running = false
    const tr = message => typeof t === 'function' ? t('library', message) : message
    const pdfCoverReasons = {
        password: 'A password is required to generate this PDF cover.',
        'remote-pdf': 'This storage cannot supply bounded reads for a PDF of this size.',
        'page-extraction': 'The server could not extract page one within its PDF cover limits.',
        'range-budget': 'Page one exceeds the browser cover transfer limit.',
        'time-budget': 'Page one exceeded the browser rendering time limit.',
        disabled: 'Browser PDF covers or thumbnail caching are disabled.',
        unavailable: 'PDF previews are unavailable for this file or mount.',
        edition: 'The PDF changed. Reopen this book to try again.',
        busy: 'The preview service is busy. Reopen the book to retry.',
        'cache-unavailable': 'The thumbnail cache could not retain this cover.',
        damaged: 'The browser could not render the first page of this PDF.',
    }

    function report(img, message) {
        const panel = img.closest('form[data-library-pdf-test]')
        if (panel) {
            panel.querySelector('output').textContent = message;
            return
        }
        const detail = img.closest('.library-full-details-cover-frame, .library-detail-cover-frame, .library-book-cover, .library-detail-cover, .library-detail-cover-wrap')
        if (!detail) {
            img.title = message;
            return
        }
        let note = detail.parentElement.querySelector('[data-pdf-cover-reason]')
        if (!note) {
            note = document.createElement('p');
            note.dataset.pdfCoverReason = '';
            note.setAttribute('role', 'status');
            detail.after(note)
        }
        note.textContent = message
    }

    function stop(img) {
        const job = jobs.get(img)
        job?.active?.abort()
        jobs.delete(img);
        ready.delete(img);
        observer.unobserve(img)
        if (!jobs.size) changes.disconnect()
    }
    const observer = new IntersectionObserver(entries => {
        for (const e of entries) {
            const job = jobs.get(e.target)
            if (!job) continue
            if (e.isIntersecting) ready.add(e.target)
            else {
                ready.delete(e.target);
                job.active?.abort()
            }
        }
        void drain()
    })
    const changes = new MutationObserver(() => {
        for (const [img, job] of jobs)
            if (!img.isConnected || img.src !== job.src) stop(img)
    })

    function register(img) {
        if (!(img instanceof HTMLImageElement) || !img.src) return
        const url = new URL(img.src)
        if (url.origin !== location.origin || url.searchParams.get('portable') !== '1' || url.searchParams.has('cachedOnly') ||
            !/\/items\/\d+\/cover$/.test(url.pathname)) return
        if (jobs.get(img)?.src === img.src) return
        if (jobs.has(img)) stop(img)
        jobs.set(img, {
            src: img.src,
            url
        })
        changes.observe(document.documentElement, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['src']
        })
        observer.observe(img)
    }

    function plain(job) {
        const url = new URL(job.url)
        url.searchParams.delete('portable');
        url.searchParams.delete('refresh')
        return url
    }
    async function post(url, body, signal) {
        const r = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            signal,
            headers: {
                'Content-Type': 'application/json',
                requesttoken: document.head.dataset.requesttoken || window.OC?.requestToken || ''
            },
            body: JSON.stringify(body)
        })
        const data = await r.json()
        if (!r.ok) throw Error(data.error || 'unavailable')
        return data
    }
    async function run(img, job, signal) {
        const endpoint = job.url.pathname + '/browser'
        let info
        for (let attempt = 0; attempt < 3; attempt++) {
            signal.throwIfAborted()
            try {
                info = await post(endpoint, {}, signal);
                break
            } catch (e) {
                if (!['retry-cover', 'busy'].includes(e.message) || attempt === 2) throw e
                await new Promise(resolve => setTimeout(resolve, 1000 * (attempt + 1)))
                signal.throwIfAborted()
                const retry = await fetch(job.src, {
                    signal,
                    cache: 'reload'
                })
                await retry.body?.cancel()
            }
        }
        if (!info.ready) {
            const {
                firstPage
            } = await import(info.module)
            signal.throwIfAborted()
            const image = await firstPage(info, signal)
            if (image) await post(endpoint, {
                image,
                revision: info.revision
            }, signal)
        }
        signal.throwIfAborted()
        const url = plain(job)
        url.searchParams.set('derived', info.revision || 'cached')
        stop(img);
        img.src = url.href
        img.hidden = false
        if (img.closest('form[data-library-pdf-test]')) report(img, tr('PDF cover is ready.'))
        else img.closest('.library-full-details-cover-frame')?.parentElement.querySelector('[data-pdf-cover-reason]')?.remove()
    }
    async function drain() {
        if (running) return
        running = true
        try {
            while (ready.size) {
                const img = ready.values().next().value
                ready.delete(img)
                const job = jobs.get(img)
                if (!job || !img.isConnected) continue
                const active = new AbortController();
                job.active = active
                try {
                    await run(img, job, active.signal)
                } catch (e) {
                    if (active.signal.aborted) continue
                    stop(img)
                    const placeholder = plain(job)
                    placeholder.searchParams.set('cachedOnly', '1')
                    img.src = placeholder.href
                    report(img, tr(pdfCoverReasons[e.message] || pdfCoverReasons.damaged))
                } finally {
                    job.active = null
                }
            }
        } finally {
            running = false
        }
    }
    window.addEventListener('pagehide', () => {
        for (const img of jobs.keys()) stop(img)
    })

    function test(form) {
        form?.addEventListener('submit', async event => {
            event.preventDefault()
            const img = form.querySelector('img'),
                output = form.querySelector('output'),
                button = form.querySelector('button')
            const url = new URL(form.dataset.libraryPdfTest, location.href)
            url.pathname = url.pathname.replace('/123456789/', '/' + Number(form.elements.book.value) + '/')
            url.searchParams.set('refresh', '1')
            stop(img);
            img.hidden = true;
            button.disabled = true;
            output.textContent = tr('Testing PDF cover…')
            try {
                const response = await fetch(url, {
                    cache: 'no-store'
                })
                await response.body?.cancel()
                const reason = response.headers.get('X-Library-Cover-Reason')
                if (reason === 'manual-cover-upload') {
                    output.textContent = tr('This book has a manual cover. Choose another PDF.');
                    return
                }
                if (response.ok && response.headers.get('X-Library-Cover-Status') === 'preview') {
                    url.searchParams.delete('refresh');
                    img.src = url.href;
                    img.hidden = false
                    output.textContent = reason === 'browser-pdf-first-page' ? tr('PDF cover is ready.') : tr('The server rendered a PDF cover.');
                    return
                }
                if (form.dataset.browserEnabled !== '1') {
                    output.textContent = tr(pdfCoverReasons.disabled);
                    return
                }
                if (['file-not-found', 'item-not-found', 'not-authenticated'].includes(reason)) {
                    output.textContent = tr(pdfCoverReasons.unavailable);
                    return
                }
                // Run the same visible-card negotiation even if a cached placeholder is a valid SVG.
                url.searchParams.delete('refresh');
                url.searchParams.set('portable', '1')
                img.hidden = false;
                img.src = url.href
                output.textContent = tr('Testing the browser fallback…')
                register(img)
            } catch {
                output.textContent = tr(pdfCoverReasons.unavailable)
            } finally {
                button.disabled = false
            }
        })
    }
    return {
        register,
        test
    }
})()
