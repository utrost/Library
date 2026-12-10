import * as engine from './pdfjs/pdf.mjs'

const asset = path => new URL('./pdfjs/' + path, import.meta.url).href
engine.GlobalWorkerOptions.workerSrc = asset('pdf.worker.mjs')

export async function openPdf(config, ui) {
    const controller = new AbortController()
    async function bytes(begin, end) {
        const response = await fetch(config.bytes, {signal: controller.signal, headers: {Range: 'bytes=' + begin + '-' + (end - 1)}})
        if (response.status !== 206 || response.headers.get('Content-Range') !== 'bytes ' + begin + '-' + (end - 1) + '/' + config.size) {
            const error = await response.json().catch(() => ({}))
            throw Error(error.error || 'range')
        }
        const data = new Uint8Array(await response.arrayBuffer())
        if (data.length !== end - begin) throw Error('range')
        return data
    }
    const chunk = 65536
    const initial = await bytes(0, Math.min(config.size, chunk))
    let loading
    let failure
    const failed = new Promise((_, reject) => { failure = reject })
    class Transport extends engine.PDFDataRangeTransport {
        async requestDataRange(begin, end) {
            try {
                // PDF.js expects one response for each requested interval. Cap its allocation too.
                if (end - begin > 32 * 1024 * 1024) throw Error('range-budget')
                const result = new Uint8Array(end - begin)
                for (let offset = begin; offset < end; offset += 524288) {
                    result.set(await bytes(offset, Math.min(end, offset + 524288)), offset - begin)
                }
                if (!controller.signal.aborted) this.onDataRange(begin, result)
            } catch (error) {
                if (controller.signal.aborted) return
                ui.error(error)
                failure(error)
                await loading.destroy()
            }
        }
        abort() { controller.abort() }
    }
    loading = engine.getDocument({range: new Transport(config.size, initial, true), rangeChunkSize: chunk,
        disableAutoFetch: true, disableStream: true, isEvalSupported: false, enableXfa: false,
        wasmUrl: asset('wasm/'), cMapUrl: asset('cmaps/'), cMapPacked: true, standardFontDataUrl: asset('standard_fonts/'),
        iccUrl: asset('iccs/'), maxImageSize: 40000000, canvasMaxAreaInBytes: 32 << 20})
    loading.onPassword = ui.password
    let doc
    try { doc = await Promise.race([loading.promise, failed]) }
    catch (error) {
        await loading.destroy()
        if (/array buffer allocation|invalid typed array length|out of memory/i.test(error.message)) throw Error('pdf-memory')
        throw error
    }
    async function draw(number, host, options, signal, thumbnail = false) {
        const page = await doc.getPage(number)
        signal.throwIfAborted()
        const rotation = (page.rotate + options.rotation) % 360
        const base = page.getViewport({scale: 1, rotation})
        const fit = options.fit === 'width' ? options.width / base.width
            : Math.min(options.width / base.width, options.height / base.height)
        const scale = options.fit === 'custom' ? options.zoom : fit
        const viewport = page.getViewport({scale, rotation})
        const ratio = Math.min(window.devicePixelRatio || 1, 2, Math.sqrt(8000000 / (viewport.width * viewport.height)))
        const canvas = document.createElement('canvas')
        canvas.width = Math.max(1, Math.floor(viewport.width * ratio))
        canvas.height = Math.max(1, Math.floor(viewport.height * ratio))
        host.style.width = viewport.width + 'px'
        host.style.height = viewport.height + 'px'
        host.style.setProperty('--total-scale-factor', scale * page.userUnit)
        host.append(canvas)
        const task = page.render({canvas, viewport, transform: [ratio, 0, 0, ratio, 0, 0],
            annotationMode: engine.AnnotationMode.DISABLE})
        let layer
        signal.addEventListener('abort', () => { task.cancel(); layer?.cancel(); page.cleanup(); canvas.width = canvas.height = 0 }, {once: true})
        await task.promise
        if (thumbnail) return
        const content = await page.getTextContent()
        signal.throwIfAborted()
        const container = document.createElement('div')
        container.className = 'textLayer'
        host.append(container)
        layer = new engine.TextLayer({textContentSource: content, container, viewport})
        await layer.render()
        return {viewport, layer, container, text: layer.textContentItemsStr.join(' ').trim()}
    }
    return {doc, draw, count: doc.numPages, close: () => loading.destroy()}
}
