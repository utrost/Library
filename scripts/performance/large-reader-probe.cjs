// Compare the native EPUB reader and the installed PDF viewer through real catalogue links.
const { chromium, firefox } = require('playwright')
const { execFileSync } = require('node:child_process')
const fs = require('node:fs')
const [container, output, label, name, mode = 'jump', link = 'local', count = '3'] = process.argv.slice(2)
const baseURL = process.env.PW_BASE_URL
const engine = process.env.LIBRARY_BENCH_BROWSER || 'chromium'
const docker = (...args) => execFileSync('docker', args, { encoding:'utf8' }).trim()
if (!/^https?:\/\/127\.0\.0\.1:\d+$/.test(baseURL) ||
    docker('inspect','--format','{{index .Config.Labels "library.disposable"}}',container) !== 'personal-lists') throw Error('Use a labelled loopback fixture')
if (!/^[a-z0-9-]+$/.test(label) || !/^(?:(?:Atlas|Text|Scanned)-(?:200|512|1024|2048)|Text-(?:2000MB|2GiBminus1))$/.test(name) ||
    !['jump','art','find'].includes(mode) || !['local','limited'].includes(link) || !/^[1-9]$/.test(count)) throw Error('Invalid benchmark case')

const epub = name.startsWith('Atlas')
const scan = name.startsWith('Scanned')
if (!['chromium','firefox'].includes(engine) || (engine==='firefox' && (epub || link!=='local'))) {
    throw Error('Firefox control measures PDFs on the local link')
}
const demand = process.env.LIBRARY_BENCH_PDF_DEMAND === '1'
if (demand && (epub || !label.startsWith('rangeab-'))) throw Error('On-demand PDF control requires the fixture range header')
const file = name + (epub ? '.epub' : '.pdf')
const waitOptions = {timeout:60000}
const clearCache = () => docker('exec','-u','www-data',container,'sh','-c',
    'for slot in /tmp/library-render-*/[0-9]*; do test ! -f "$slot" || truncate -s 0 "$slot"; done')

async function login(browser) {
    const ctx = await browser.newContext({baseURL})
    try {
        const p = await ctx.newPage()
        await p.goto('/login')
        await p.locator('#user').fill(process.env.PW_USER)
        await p.locator('#password').fill(process.env.PW_PASSWORD)
        await p.locator('button[type=submit]').click()
        await p.waitForURL(u => !u.pathname.endsWith('/login'))
        return await ctx.storageState()
    } finally { await ctx.close() }
}

function network(session) {
    const requests = new Map()
    session.on('Network.requestWillBeSent', e => {
        requests.set(e.requestId,{url:e.request.url,range:e.request.headers.Range || e.request.headers.range,bytes:0,method:e.request.method})
    })
    session.on('Network.responseReceived', e => {
        const req = requests.get(e.requestId)
        if (req) Object.assign(req,{status:e.response.status, mime:e.response.mimeType})
    })
    session.on('Network.dataReceived', e => {
        const req = requests.get(e.requestId)
        if (req) req.bytes += e.encodedDataLength
    })
    session.on('Network.loadingFinished', e => {
        const req = requests.get(e.requestId)
        if (req) req.bytes = Math.max(req.bytes,e.encodedDataLength)
    })
    return () => {
        let wire = 0, docBytes = 0, ranges = 0, whole = 0
        for (const req of requests.values()) {
            wire += req.bytes
            if (req.method !== 'GET' || !req.url.includes('/remote.php/dav/') || !req.url.includes(file)) continue
            docBytes += req.bytes
            if (req.status === 206) ranges++
            if (req.status === 200) whole++
        }
        return {wire,docBytes,ranges,whole}
    }
}

async function visibleEPUB(page, n) {
    await page.locator('.lr-scroll[data-ready], .lr-error').first().waitFor(waitOptions)
    if (await page.locator('.lr-error').count()) {
        const reason = await page.locator('.lr-error p').innerText()
        if (!reason.includes('size limit')) throw Error(reason)
        return 'size-limit'
    }
    await page.getByRole('heading',{name:'Section '+n,exact:true}).waitFor(waitOptions)
    await page.locator('.lr-scroll img').first().evaluate(async img => {
        await img.decode()
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))
    })
    return 'readable'
}

async function visiblePDF(page, n) {
    const frame = page.frameLocator('iframe[src*="files_pdfviewer"]')
    await frame.locator('#pageNumber').waitFor(waitOptions)
    const view = page.frames().find(f=>f.url().includes('/apps/files_pdfviewer/'))
    await view.waitForFunction(pageNumber => {
        const viewer = globalThis.PDFViewerApplication?.pdfViewer
        const part = viewer?.getPageView(pageNumber-1)
        return viewer?.currentPageNumber === pageNumber && part?.renderingState === 3 && part.div.querySelector('canvas')
    },n,waitOptions)
    await view.evaluate(() => new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))))
    return 'readable'
}

async function rendererSampler(browser) {
    const devtools = await browser.newBrowserCDPSession()
    let peak = 0, pending = null
    function sample() {
        if (pending) return pending
        pending = devtools.send('SystemInfo.getProcessInfo').then(({processInfo})=>{
            for (const {id,type} of processInfo) {
                if (type !== 'renderer') continue
                try {
                    const status = fs.readFileSync('/proc/'+id+'/status','utf8')
                    const rss = Number(status.match(/^VmRSS:\s+(\d+)/m)?.[1]) * 1024
                    if (rss > peak) peak = rss
                } catch { /* A renderer may exit between enumeration and sampling. */ }
            }
        }).finally(()=>{pending=null})
        return pending
    }
    await sample()
    const timer=setInterval(()=>sample().catch(()=>{}),250)
    return async () => {
        clearInterval(timer)
        try { await sample() } finally { await devtools.detach() }
        return peak
    }
}

async function trial(browser, state, iteration) {
    const ctx = await browser.newContext({baseURL,storageState:state,viewport:{width:1100,height:850}})
    try {
        // Each revisit starts at the same first page, while retaining the browser resource cache.
        await ctx.addInitScript(()=>{try{localStorage.removeItem('pdfjs.history')}catch{}})
        if (demand) {
            await ctx.addInitScript(() => document.addEventListener('webviewerloaded', event => {
                event.detail.source.PDFViewerApplicationOptions.setAll({disableStream:true,disableAutoFetch:true})
            }))
        }
        if (epub) clearCache()
        for (const cache of ['cold','warm']) {
            const tag = [label,name.toLowerCase(),mode,link,iteration,cache].join('-')
            const page = await ctx.newPage()
            let success = true
            try {
                const session = engine==='chromium' ? await ctx.newCDPSession(page) : null
                if (session) await session.send('Network.enable')
                const snapshot = session ? network(session) : () => ({})
                // Keep synthetic navigation from updating the starting chapter between trials.
                if (epub) await session.send('Network.setBlockedURLs',{urls:['*/read/position*']})
                await ctx.setExtraHTTPHeaders({'X-Library-Large-Probe':tag})
                await page.goto('/apps/library/?view=list&q='+name,{waitUntil:'domcontentloaded'})
                const ids = await page.request.get('/apps/library/catalogue?q='+name+'&limit=10')
                const body = await ids.json()
                const book = body.items.find(x=>x.title.replaceAll(' ', '-')===name)
                if (!book) throw Error('Fixture missing from catalogue')
                const a = page.locator('.library-catalogue-list-row a[href*="/items/'+book.id+'/open"]').first()
                await a.waitFor()
                // Preserve the actual href and click handler. Reuse this tab to capture the first redirect.
                await a.evaluate(el=>el.target='_self')
                if (link==='limited') await session.send('Network.emulateNetworkConditions',{
                    offline:false,latency:40,downloadThroughput:2500000,uploadThroughput:2500000})
                const diagnostics = []
                let viewerFailure
                function failViewer(reason) {
                    if (viewerFailure) viewerFailure(Error(reason))
                }
                page.on('pageerror', e => diagnostics.push(e.message.slice(0,200)))
                page.on('crash', () => {diagnostics.push('renderer crashed'); failViewer('Renderer crashed')})
                page.on('console', m => {
                    if (m.type()!=='error') return
                    if (/pdf|array|memory|fetch|length/i.test(m.text())) diagnostics.push(m.text().slice(0,200))
                    if (!epub && m.text().includes('An error occurred while loading the PDF')) failViewer('PDF viewer rejected the document')
                })
                const measure = async (op, action) => {
                    let timer
                    const stopMemory=engine==='chromium' ? await rendererSampler(browser) : async()=>null
                    const start=Date.now(), before=snapshot()
                    let status
                    try {
                        status = await Promise.race([new Promise((_,reject)=>{viewerFailure=reject}),action(),new Promise((_,reject)=>{
                            timer=setTimeout(()=>reject(Error('60s budget')),60000)
                        })])
                    } catch (e) {
                        status=e.message==='PDF viewer rejected the document'?'viewer-error':Date.now()-start>=59500?'timeout':'error'
                        if(status==='error') console.error(tag,op,e.message.slice(0,320))
                    } finally { clearTimeout(timer); viewerFailure=null }
                    const end=Date.now(), after=snapshot()
                    const delta=Object.fromEntries(Object.keys(after).map(k=>[k,after[k]-before[k]]))
                    const rendererPeak=await stopMemory()
                    const row={tag,engine,version:browser.version(),file,mode,link,iteration,cache,op,status,start,end,ms:end-start,...delta,rendererPeak,diagnostics:diagnostics.slice(-4)}
                    fs.appendFileSync(output,JSON.stringify(row)+'\n')
                    console.log(tag,op,status,row.ms,row.wire,row.ranges)
                    if (status==='error') throw Error('Benchmark failed at '+tag+' '+op)
                    return status
                }
                const opening = await measure('open',async()=>{
                    await a.click({noWaitAfter:true})
                    return epub ? visibleEPUB(page,1) : visiblePDF(page,1)
                })
                if (opening==='size-limit') continue
                if (opening!=='readable') break
                if (demand) {
                    const viewer = page.frames().find(f=>f.url().includes('/apps/files_pdfviewer/'))
                    const configured = await viewer.evaluate(()=>['disableStream','disableAutoFetch'].every(k=>PDFViewerApplicationOptions.get(k)===true))
                    if (!configured) throw Error('PDF.js experimental settings were not applied')
                }
                const outcome=await measure(mode,async()=>{
                    if(epub && mode==='find') {
                        if (await page.evaluate(()=>window.find('Cobaltneedle'))) throw Error('Late word found on the opening chapter')
                        return 'chapter-only'
                    }
                    if(epub) {
                        await page.locator('.lr-contents summary').click()
                        const target = mode === 'art' ? 230 : 231
                        await page.getByRole('link',{name:'Section '+target,exact:true}).click({noWaitAfter:true})
                        const visible = await visibleEPUB(page,target)
                        if (target===231 && !(await page.evaluate(()=>window.find('Cobaltneedle')))) throw Error('Late chapter text missing')
                        return visible
                    }
                    const frame=page.frameLocator('iframe[src*="files_pdfviewer"]')
                    if(mode==='jump'){
                        await frame.locator('#pageNumber').fill('231')
                        await frame.locator('#pageNumber').press('Enter')
                        return visiblePDF(page,231)
                    }
                    await frame.locator('#viewFindButton').click()
                    await frame.locator('#findInput').fill('Cobaltneedle')
                    if(scan){
                        await frame.locator('#findInput[data-status="notFound"]').waitFor(waitOptions)
                        return 'no-text'
                    }
                    await frame.locator('.page[data-page-number="231"] .highlight.selected').first().waitFor(waitOptions)
                    return 'highlighted'
                })
                success=outcome!=='error' && outcome!=='timeout'
            } finally { await page.close().catch(()=>{}) }
            if (!success) break
        }
    } finally { await ctx.close() }
}
;(async()=>{
    const browser = await (engine==='firefox' ? firefox : chromium).launch()
    try {
        const state = await login(browser)
        for(let i=1;i<=Number(count);i++) await trial(browser,state,i)
    } finally { await browser.close() }
})().catch(err=>{console.error(err.message);process.exitCode=1})
