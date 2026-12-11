import {
    openPdf
} from './pdf-reader.mjs'

/** One cover job, no saved reading position, text extraction or document scripts. */
export async function firstPage(config, signal) {
    const stop = new AbortController()
    const cancel = () => stop.abort()
    signal.throwIfAborted()
    signal.addEventListener('abort', cancel, {
        once: true
    })
    let reason, source, task, canvas
    const timeout = setTimeout(() => {
        reason = 'time-budget';
        cancel()
    }, 18000)
    try {
        let data
        const byteBudget = 8 * 1024 * 1024
        if (config.pageUrl) {
            const response = await fetch(config.pageUrl, {
                method: 'POST', signal: stop.signal,
                headers: {'Content-Type': 'application/json', requesttoken: document.head.dataset.requesttoken},
                body: JSON.stringify({page: true, revision: config.revision})
            })
            if (!response.ok) throw Error((await response.json()).error || 'page-extraction')
            if (response.headers.get('Content-Type')?.includes('application/json')) {
                const state = await response.json()
                if (state.ready) return null
                throw Error('page-extraction')
            }
            const length = Number(response.headers.get('Content-Length'))
            if (length < 1 || length > byteBudget) {
                await response.body?.cancel()
                throw Error('range-budget')
            }
            data = new Uint8Array(await response.arrayBuffer())
            if (data.length !== length) throw Error('page-extraction')
        }
        source = await openPdf(config, {
            error: e => {
                reason = e.message;
                cancel()
            },
            password: () => {
                reason = 'password';
                cancel()
            }
        }, {
            signal: stop.signal,
            byteBudget, data
        })
        const page = await source.doc.getPage(1)
        stop.signal.throwIfAborted()
        const bounds = page.getViewport({
            scale: 1
        })
        const scale = Math.min(360 / bounds.width, 520 / bounds.height)
        if (!(scale > 0 && Number.isFinite(scale))) throw Error('damaged')
        const viewport = page.getViewport({
            scale
        })
        canvas = document.createElement('canvas')
        canvas.width = Math.max(1, Math.min(360, Math.floor(viewport.width)))
        canvas.height = Math.max(1, Math.min(520, Math.floor(viewport.height)))
        task = page.render({
            canvas,
            viewport,
            background: 'white',
            annotationMode: 0
        })
        stop.signal.addEventListener('abort', () => task.cancel(), {
            once: true
        })
        await task.promise
        // PDF.js can skip an image beyond its decoder limit. Avoid caching a white rectangle.
        const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data
        if (!pixels.some((value, offset) => offset % 4 !== 3 && value < 248)) throw Error('damaged')
        for (const quality of [.82, .65, .45]) {
            const jpeg = canvas.toDataURL('image/jpeg', quality)
            if (jpeg.startsWith('data:image/jpeg;base64,') && jpeg.length < 136550) return jpeg.split(',')[1]
        }
        throw Error('thumbnail-size')
    } catch (error) {
        throw Error(reason || error.message)
    } finally {
        clearTimeout(timeout)
        signal.removeEventListener('abort', cancel)
        if (canvas) canvas.width = canvas.height = 0
        await source?.close()
    }
}
