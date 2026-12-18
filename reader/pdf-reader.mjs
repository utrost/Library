import * as engine from './pdfjs/pdf.mjs'
import {inkBounds,reflowLines} from './pdf-display.mjs?v=1'

const asset = path => new URL('./pdfjs/' + path, import.meta.url).href
engine.GlobalWorkerOptions.workerSrc = asset('pdf.worker.mjs')

const rangeLimit = 524288
const batchLimit = 8
const parallelBatches = 4

// PDF.js asks for many separate page-tree objects during startup. Combine
// requests already made by the worker without guessing which bytes it needs.
function batchPdfRanges(config, signal, readSingle) {
    const pending = []
    let timer
    let active = 0

    async function readBatch(batch, size) {
        if (batch.length === 1) return [await readSingle(batch[0].begin, batch[0].end)]
        const ranges = batch.map(({begin, end}) => begin + '-' + (end - 1)).join(',')
        const url = new URL(config.bytes, document.baseURI)
        url.searchParams.set('ranges', ranges)
        const response = await fetch(url, {signal})
        if (response.status !== 200 || response.headers.get('X-Library-Pdf-Ranges') !== 'bytes ' + ranges + '/' + config.size
            || Number(response.headers.get('Content-Length')) !== size) {
            if (!response.ok && response.headers.get('Content-Type')?.includes('application/json')) {
                const error = await response.json().catch(() => ({}))
                throw Error(error.error || 'range')
            }
            await response.body?.cancel()
            throw Error('range')
        }
        const data = new Uint8Array(await response.arrayBuffer())
        if (data.length !== size) throw Error('range')
        let offset = 0
        return batch.map(({begin, end}) => {
            const start = offset
            offset += end - begin
            return data.subarray(start, offset)
        })
    }

    function flush() {
        timer = undefined
        pending.sort((a, b) => a.begin - b.begin)
        while (active < parallelBatches && pending.length) {
            const batch = [pending.shift()]
            let size = batch[0].end - batch[0].begin
            while (batch.length < batchLimit && pending.length) {
                const next = pending[0]
                if (next.begin < batch.at(-1).end || size + next.end - next.begin > rangeLimit) break
                size += next.end - next.begin
                batch.push(pending.shift())
            }
            active++
            void readBatch(batch, size).then(
                pieces => batch.forEach((request, index) => request.resolve(pieces[index])),
                error => batch.forEach(request => request.reject(error)),
            ).finally(() => {
                active--
                if (pending.length && timer === undefined) flush()
            })
        }
    }

    signal.addEventListener('abort', () => {
        clearTimeout(timer)
        for (const request of pending.splice(0)) request.reject(signal.reason)
    }, {once:true})
    return (begin, end) => new Promise((resolve, reject) => {
        signal.throwIfAborted()
        pending.push({begin, end, resolve, reject})
        if (timer === undefined && active < parallelBatches) timer = setTimeout(flush, 8)
    })
}

export async function openPdf(config, ui, options = {}) {
    const controller = new AbortController()
    let remaining = options.byteBudget ?? Infinity
    options.signal?.throwIfAborted()
    const cancel = () => controller.abort()
    options.signal?.addEventListener('abort', cancel, {once:true})
    async function bytes(begin, end) {
        if (end - begin > remaining) throw Error('range-budget')
        remaining -= end - begin
        const response = await fetch(config.bytes, {signal: controller.signal, headers: {Range: 'bytes=' + begin + '-' + (end - 1)}})
        if (response.status !== 206 || response.headers.get('Content-Range') !== 'bytes ' + begin + '-' + (end - 1) + '/' + config.size) {
            // Cancel an unexpected full response before consuming its body.
            if (response.ok || (options.byteBudget && !response.headers.get('Content-Type')?.includes('application/json'))) {
                await response.body?.cancel()
                throw Error('range')
            }
            const error = await response.json().catch(() => ({}))
            throw Error(error.error || 'range')
        }
        if (options.byteBudget && Number(response.headers.get('Content-Length')) !== end - begin) {
            await response.body?.cancel()
            throw Error('range')
        }
        const data = new Uint8Array(await response.arrayBuffer())
        if (data.length !== end - begin) throw Error('range')
        return data
    }
    const chunk = 65536
    const readRange = config.batchPdfRanges && options.byteBudget === undefined
        ? batchPdfRanges(config, controller.signal, bytes) : bytes
    let initial
    try { if (!options.data) initial = await bytes(0, Math.min(config.size, chunk)) }
    catch (error) { options.signal?.removeEventListener('abort',cancel); throw error }
    let loading
    let failure
    const failed = new Promise((_, reject) => { failure = reject })
    class Transport extends engine.PDFDataRangeTransport {
        async requestDataRange(begin, end) {
            try {
                // PDF.js expects one response for each requested interval. Cap its allocation too.
                if (end - begin > remaining || end - begin > 32 * 1024 * 1024) throw Error('range-budget')
                const result = new Uint8Array(end - begin)
                for (let offset = begin; offset < end; offset += rangeLimit) {
                    result.set(await readRange(offset, Math.min(end, offset + rangeLimit)), offset - begin)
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
    const input = options.data ? {data: options.data} : {range: new Transport(config.size, initial, true)}
    loading = engine.getDocument({...input, rangeChunkSize: chunk,
        disableAutoFetch: true, disableStream: true, isEvalSupported: false, enableXfa: false,
        wasmUrl: asset('wasm/'), cMapUrl: asset('cmaps/'), cMapPacked: true, standardFontDataUrl: asset('standard_fonts/'),
        iccUrl: asset('iccs/'), maxImageSize: 40000000, canvasMaxAreaInBytes: 32 << 20})
    const interrupt = () => { failure(Error('cancelled')); void loading.destroy() }
    options.signal?.addEventListener('abort', interrupt, {once:true})
    loading.onPassword = ui.password
    let doc
    try { doc = await Promise.race([loading.promise, failed]) }
    catch (error) {
        options.signal?.removeEventListener('abort', interrupt)
        options.signal?.removeEventListener('abort', cancel)
        await loading.destroy()
        if (/array buffer allocation|invalid typed array length|out of memory/i.test(error.message)) throw Error('pdf-memory')
        throw error
    }
    const crops = new Map()
    async function bounds(page, number, rotation, base, signal) {
        const key=number+'/'+rotation
        if(crops.has(key)) return crops.get(key)
        const viewport=page.getViewport({scale:192/Math.max(base.width,base.height),rotation})
        const sample=document.createElement('canvas')
        sample.width=Math.max(1,Math.ceil(viewport.width));sample.height=Math.max(1,Math.ceil(viewport.height))
        const context=sample.getContext('2d',{willReadFrequently:true})
        const task=page.render({canvasContext:context,viewport,annotationMode:engine.AnnotationMode.DISABLE})
        const cancel=()=>task.cancel()
        signal.addEventListener('abort',cancel,{once:true})
        try {
            await task.promise
            signal.throwIfAborted()
            const rect=inkBounds(context.getImageData(0,0,sample.width,sample.height))
            if(crops.size>=96) crops.delete(crops.keys().next().value)
            crops.set(key,rect)
            return rect
        } finally {
            signal.removeEventListener('abort',cancel)
            sample.width=sample.height=0
        }
    }
    async function draw(number, host, options, signal, thumbnail = false) {
        const page = await doc.getPage(number)
        signal.throwIfAborted()
        const rotation = (page.rotate + options.rotation) % 360
        const base = page.getViewport({scale: 1, rotation})
        let content
        if(options.reflow) {
            content=await page.getTextContent()
            signal.throwIfAborted()
            const lines=reflowLines(content,page.view)
            if(lines.length) {
                host.classList.add('fixed-reflow')
                host.dir='auto'
                for(const line of lines) {
                    const p=document.createElement('p')
                    p.textContent=line
                    host.append(p)
                }
                page.cleanup()
                return {text:lines.join(' ')}
            }
        }
        const crop=options.cropBox && await bounds(page,number,rotation,base,signal)
        const [left,top,width,height]=crop || [0,0,1,1]
        const fit = options.fit === 'width' ? options.width / (base.width*width)
            : Math.min(options.width / (base.width*width), options.height / (base.height*height))
        const scale = options.fit === 'custom' ? options.zoom : Math.min(fit,4096/Math.max(base.width,base.height))
        const viewport = page.getViewport({scale, rotation})
        const ratio = Math.min(window.devicePixelRatio || 1, 2, Math.sqrt(8000000 / (viewport.width * viewport.height)))
        const canvas = document.createElement('canvas')
        canvas.width = Math.max(1, Math.floor(viewport.width * ratio))
        canvas.height = Math.max(1, Math.floor(viewport.height * ratio))
        host.style.width = viewport.width + 'px'
        host.style.height = viewport.height + 'px'
        if(options.cropBox) {
            options.cropBox.style.width=viewport.width*width+'px'
            options.cropBox.style.height=viewport.height*height+'px'
            host.style.left=-viewport.width*left+'px'
            host.style.top=-viewport.height*top+'px'
        }
        host.style.setProperty('--total-scale-factor', scale * page.userUnit)
        host.append(canvas)
        const task = page.render({canvas, viewport, transform: [ratio, 0, 0, ratio, 0, 0],
            annotationMode: engine.AnnotationMode.DISABLE})
        let layer
        signal.addEventListener('abort', () => { task.cancel(); layer?.cancel(); page.cleanup(); canvas.width = canvas.height = 0 }, {once: true})
        await task.promise
        if (thumbnail) return
        content ??= await page.getTextContent()
        signal.throwIfAborted()
        const container = document.createElement('div')
        container.className = 'textLayer'
        host.append(container)
        layer = new engine.TextLayer({textContentSource: content, container, viewport})
        await layer.render()
        const annotations = await page.getAnnotations({intent:'display'})
        signal.throwIfAborted()
        for (const annotation of annotations) {
            if (annotation.subtype !== 'Link' || !Array.isArray(annotation.rect)) continue
            const link = document.createElement('a')
            if (annotation.dest) {
                link.href = '#pdf-destination'
                link.onclick = event => { event.preventDefault(); void ui.followDestination(annotation.dest) }
            } else {
                let url
                try { url = new URL(annotation.url) } catch { continue }
                if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) continue
                link.href = url.href
                link.onclick = event => {
                    event.preventDefault()
                    window.parent.postMessage({type:'library-review-web-link',url:url.href},location.origin)
                }
            }
            const [left,bottom,right,top] = annotation.rect
            const [x1,y1] = viewport.convertToViewportPoint(left,bottom)
            const [x2,y2] = viewport.convertToViewportPoint(right,top)
            if (![x1,y1,x2,y2].every(Number.isFinite)) continue
            link.className = 'fixed-pdf-link'
            Object.assign(link.style, {left:Math.min(x1,x2)+'px',top:Math.min(y1,y2)+'px',
                width:Math.abs(x2-x1)+'px',height:Math.abs(y2-y1)+'px'})
            link.setAttribute('aria-label', annotation.contentsObj?.str || (annotation.dest ? ui.linkLabel : link.href))
            host.append(link)
        }
        return {viewport, layer, container, text: layer.textContentItemsStr.join(' ').trim()}
    }
    return {doc, draw, count: doc.numPages, close: () => {
        options.signal?.removeEventListener('abort', interrupt)
        options.signal?.removeEventListener('abort', cancel)
        return loading.destroy()
    }}
}
