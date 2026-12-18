// Run against the synthetic read-only shelf prepared with tests/gui/fixtures/fixed-pages.py.
const {chromium, firefox} = require('playwright')
const assert = require('node:assert/strict')
const {readFileSync} = require('node:fs')
const {performance} = require('node:perf_hooks')
const {execFileSync} = require('node:child_process')
const baseURL = process.env.PW_BASE_URL
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(baseURL)) throw Error('A loopback fixture is required')
const ids = JSON.parse(readFileSync(process.argv[2])).ids
async function run() {
    const browser = await (process.env.LIBRARY_BENCH_BROWSER === 'firefox' ? firefox : chromium).launch()
    try {
        const ctx = await browser.newContext({baseURL, viewport: {width:1024,height:768}})
        const page = await ctx.newPage()
        page.setDefaultTimeout(12000)
        page.on('pageerror', e => console.error('Browser error:', e.message))
        const sources = []
        page.on('response', r => {
            if (/\/fixed\/(bytes|page|index)\?/.test(r.url())) sources.push({kind:r.url().match(/\/fixed\/(\w+)/)[1],
                status:r.status(), size:Number(r.headers()['content-length'] || 0), page:new URL(r.url()).searchParams.get('page')})
        })
        await page.goto('/login')
        await page.locator('#user').fill(process.env.PW_USER)
        await page.locator('#password').fill(process.env.PW_PASSWORD)
        await page.locator('button[type=submit]').click()
        await page.waitForURL(u => !u.pathname.endsWith('/login'))
        const frame = page.frameLocator('#fixed-reader-shell iframe')
        const find = id => frame.locator('#' + id)
        async function open(name) {
            sources.length = 0
            await page.goto('/index.php/apps/library/items/' + ids[name][0] + '/open')
        }
        const ready = async n => {
            try { await frame.locator('.fixed-row[data-page="' + n + '"][data-ready]').waitFor({timeout:book ? 60000 : 12000}) }
            catch (e) { console.error('visible reader',await frame.locator('#fixed-reader').innerText(),await find('page').inputValue()); throw e }
        }
        async function jump(n) { await find('page').fill(String(n)); await find('page').press('Enter') }
        const save = () => page.waitForResponse(r => r.url().includes('/fixed/position?') && r.status() === 200)
        const book = process.argv[3]
        if (book) {
            const start = performance.now()
            await open(book)
            await ready(1)
            const opened = performance.now()
            await jump(231); await ready(231)
            console.log(JSON.stringify({book, openMs:Math.round(opened-start), jumpMs:Math.round(performance.now()-opened), requests:sources.length, bytes:sources.reduce((sum,r)=>sum+r.size,0)}))
            return
        }
        await open('Atlas.pdf')
        await ready(1)
        assert(sources.some(r => r.kind === 'bytes' && r.status === 206))
        await find('contents').click()
        await frame.getByRole('button',{name:'Second chapter'}).click()
        await ready(2)
        await frame.locator('#thumbs canvas').first().waitFor()
        await find('contents').click()
        await find('find').click()
        await find('query').fill('Northern Lights')
        await find('query').press('Enter')
        await frame.locator('#find-status').filter({hasText:'1 / 1'}).waitFor()
        await ready(1)
        await frame.locator('.fixed-match').first().waitFor()
        await find('query').fill('passage')
        await find('query').press('Enter')
        await frame.locator('#find-status').filter({hasText:'1 / 2'}).waitFor()
        await find('query').press('F3'); await ready(2)
        await find('query').press('Shift+Enter'); await ready(1)
        await find('query').press('Escape')
        await find('viewport').evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
        await ready(1)
        await frame.locator('.textLayer span').first().evaluate(span => {
            const range = document.createRange()
            range.setStart(span.firstChild,0); range.setEnd(span.firstChild,5)
            getSelection().removeAllRanges(); getSelection().addRange(range)
        })
        const highlight = frame.locator('.library-selection-actions').getByRole('button',{name:'Highlight',exact:true})
        const [savedMark] = await Promise.all([page.waitForResponse(r => r.url().includes('/tools/marks') && r.request().method()==='POST'), highlight.click()])
        assert.equal(savedMark.status(),200)
        await frame.locator('.fixed-highlight').first().waitFor()
        await find('rotate').click()
        await find('fit').selectOption('2')
        await ready(1)
        await frame.locator('.fixed-highlight').first().waitFor()
        const overlap = await frame.locator('.fixed-highlight').first().evaluate(mark => {
            const range = document.createRange(), span = document.querySelector('.textLayer span')
            range.setStart(span.firstChild,0); range.setEnd(span.firstChild,5)
            const a = range.getBoundingClientRect(), b = mark.getBoundingClientRect()
            return Math.max(Math.abs(a.x-b.x),Math.abs(a.y-b.y),Math.abs(a.width-b.width),Math.abs(a.height-b.height))
        })
        assert(overlap < 3, 'Rotated highlight displacement: ' + overlap)
        await Promise.all([save(),jump(3)])
        await ready(3)
        await frame.getByText('No selectable text on this page.', {exact:false}).waitFor()
        await page.reload(); await ready(3)
        assert.equal(await find('fit').inputValue(),'2')
        await find('notes').click()
        await frame.getByRole('button',{name:/Page 1 · First/}).click(); await ready(1)
        await find('notes').click()
        await frame.getByRole('button',{name:'Remove',exact:true}).first().click()
        await open('Locked.pdf')
        await find('pdf-password').fill('wrong')
        await find('pdf-password').press('Enter')
        await find('feedback').filter({hasText:'Incorrect PDF password'}).waitFor()
        await find('pdf-password').fill('fixture-reader')
        await find('pdf-password').press('Enter')
        await ready(1)
        await open('Damaged.pdf')
        await find('feedback').filter({hasText:'could not be read'}).waitFor()
        if (ids['Solid.cb7']) {
            await open('Solid.cb7'); await frame.getByText(/solid archive block/).waitFor()
        }
        for (const name of ['Four.cbz','Five.cbr','Seven.cbr']) {
            await open(name); await ready(1)
            assert(await frame.locator('.fixed-sheet img').first().evaluate(img => img.naturalWidth > 0))
        }
        const start = performance.now()
        await open('Panels.cbz')
        await ready(1)
        const opened = performance.now()
        await jump(501); await ready(501)
        console.log(JSON.stringify({fixture:'Panels.cbz',openMs:Math.round(opened-start),jumpMs:Math.round(performance.now()-opened),sources}))
        assert.equal(sources.filter(r=>r.kind==='page').length,2)
        await jump(502)
        await frame.getByText(/10 MiB image limit/).waitFor()
        await jump(3)
        await frame.getByText(/damaged or exceeds/).waitFor()
        await find('next').click(); await ready(4)
        await find('layout').selectOption('facing')
        await ready(4); await ready(5)
        await find('direction').selectOption('rtl')
        await find('viewport').focus()
        await find('viewport').press('ArrowLeft'); await ready(6)
        await find('viewport').press('Home'); await ready(1)
        assert.equal(await frame.locator('.fixed-row').count(),1)
        // A leftward swipe in a right-to-left spread goes back, and the wheel turns at the fitted edge.
        await find('viewport').focus()
        await find('viewport').press('ArrowLeft'); await ready(2)
        await find('viewport').evaluate(v => {
            const touch = x => new Touch({identifier:1,target:v,clientX:x,clientY:100})
            v.dispatchEvent(new TouchEvent('touchstart',{touches:[touch(220)],bubbles:true}))
            v.dispatchEvent(new TouchEvent('touchend',{changedTouches:[touch(50)],bubbles:true}))
        })
        await ready(1)
        await find('viewport').hover()
        await page.mouse.wheel(0,160)
        await ready(2)
        await find('layout').selectOption('continuous')
        await jump(350); await ready(350)
        await page.setViewportSize({width:390,height:720})
        await ready(350)
        assert.equal(await find('page').inputValue(),'350')
        await find('viewport').evaluate(v => { v.scrollTop += v.clientHeight * 4 })
        await ready(354)
        assert(await frame.locator('.fixed-row').count() <= 3)
        await Promise.all([save(),jump(450)])
        await page.reload(); await ready(450)
        assert.equal(await find('layout').inputValue(),'continuous')
        assert.equal(await find('direction').inputValue(),'rtl')
        if (process.env.LIBRARY_LISTS_CONTAINER) {
            const container = process.env.LIBRARY_LISTS_CONTAINER
            const docker = (...args) => execFileSync('docker',args,{encoding:'utf8'}).trim()
            assert.equal(docker('inspect','--format','{{index .Config.Labels "library.disposable"}}',container),'personal-lists')
            const site = (...args) => docker('exec','-u','www-data','-e','LIBRARY_DISPOSABLE_FIXTURE=1',container,'php','/tmp/fixed-reader-site.php',...args)
            // Keep a real owner-only mark in the PDF while a second account opens it.
            await open('Atlas.pdf')
            const privateMark = await find('fixed-reader').evaluate(async root => {
                const c = JSON.parse(root.dataset.config)
                const state = await (await fetch(c.marks)).json()
                const data = {version:state.version, marks:[{page:1,text:'First',note:'Owner only',rects:[[15,495,42,512]]}]}
                return (await fetch(c.saveMarks,{method:'POST',headers:{'Content-Type':'application/json',
                    requesttoken:globalThis.OC?.requestToken ?? document.documentElement.dataset.requesttoken},body:JSON.stringify(data)})).status
            })
            assert.equal(privateMark,200)
            const {grant} = JSON.parse(site('grant'))
            {
                const guest = await browser.newContext({baseURL})
                const tab = await guest.newPage()
                await tab.goto('/login')
                await tab.locator('#user').fill('fixed-reader-guest')
                await tab.locator('#password').fill('Disposable-fixed-fixture')
                await tab.locator('button[type=submit]').click()
                await tab.waitForURL(u=>!u.pathname.endsWith('/login'))
                const routes = []
                for (const [file, endpoint] of [['Atlas.pdf','bytes'],['Panels.cbz','page']]) {
                    const path = '/index.php/apps/library/items/' + ids[file][0] + '/fixed'
                    assert.equal((await guest.request.get(path)).status(),404)
                    await tab.goto(path + '?grant=' + grant)
                    const child = tab.frameLocator('#fixed-reader-shell iframe')
                    await child.locator('.fixed-row[data-ready]').first().waitFor()
                    const config = await child.locator('#fixed-reader').evaluate(root=>JSON.parse(root.dataset.config))
                    routes.push([config[endpoint], endpoint==='bytes' ? {headers:{Range:'bytes=0-63'}} : {}])
                    if (endpoint==='bytes') {
                        assert.deepEqual((await (await guest.request.get(config.marks)).json()).marks, [])
                        assert.equal((await guest.request.get(config.bytes,{headers:{Range:'bytes=0-524288'}})).status(),416)
                        const batch = new URL(config.bytes, baseURL)
                        batch.searchParams.set('ranges','0-15,32-47')
                        const combined = await guest.request.get(batch.href)
                        assert.equal(combined.status(),200)
                        assert.equal(combined.headers()['x-library-pdf-ranges'], 'bytes 0-15,32-47/' + config.size)
                        const separate = await Promise.all(['0-15','32-47'].map(async range => {
                            const part = await guest.request.get(config.bytes,{headers:{Range:'bytes='+range}})
                            assert.equal(part.status(),206)
                            return part.body()
                        }))
                        assert.deepEqual(await combined.body(),Buffer.concat(separate))
                        routes.push([batch.href,{}])
                        batch.searchParams.set('ranges','0-15,8-23')
                        assert.equal((await guest.request.get(batch.href)).status(),416)
                        batch.searchParams.set('ranges','0-0,1-1,2-2,3-3,4-4,5-5,6-6,7-7,8-8')
                        assert.equal((await guest.request.get(batch.href)).status(),416)
                        routes.push([config.marks,{}])
                    } else routes.push([config.index,{}])
                }
                site('revoke',String(grant))
                for (const [route, opts] of routes) assert.equal((await guest.request.get(route,opts)).status(),404)
                await guest.close()
            }
        }
        await find('reader-more').click()
        await find('reading-tools').click()
        await frame.getByText('Reading workspace',{exact:true}).click()
        const other=frame.locator('dialog a[href*="/items/'+ids['Panels.cbz'][0]+'/fixed"]')
        await other.click()
        await page.waitForURL(u=>u.pathname.endsWith('/items/'+ids['Panels.cbz'][0]+'/fixed'))
        await ready(450)
        assert.equal(await find('layout').inputValue(),'continuous')
        console.log('Fixed-page reader journeys passed; rotated highlight displacement ' + overlap.toFixed(2) + ' CSS px.')
    } finally { await browser.close() }
}
run().catch(error => { console.error(error); process.exitCode = 1 })
