/* Synthetic EPUB 2 and EPUB 3 from tests/gui/fixtures/reader-epubs.py on a disposable instance. */
const assert=require('node:assert/strict')
const {chromium}=require('playwright')
const {performance}=require('node:perf_hooks')
const baseURL=process.env.PW_BASE_URL
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(baseURL) || process.env.PW_USER!=='library-smoke') throw Error('Disposable reader fixture required')
const [one,two]=process.argv.slice(2).map(Number)
if (!one || !two) throw Error('Supply the two synthetic item IDs')

async function run() {
    const browser=await chromium.launch({args:['--js-flags=--max-old-space-size=96']})
    try {
        const ctx=await browser.newContext({baseURL,viewport:{width:360,height:740}})
        const page=await ctx.newPage()
        page.setDefaultTimeout(7500)
        page.on('pageerror',e=>console.error(e.message))
        page.on('response',r=>{if(r.status()>=400 && r.url().includes('/apps/library/')) console.log(r.status(),new URL(r.url()).pathname)})
        await page.goto('/login')
        await page.locator('#user').fill(process.env.PW_USER)
        await page.locator('#password').fill(process.env.PW_PASSWORD)
        await Promise.all([page.waitForURL(u=>!u.pathname.endsWith('/login')),page.locator('button[type=submit]').click()])
        const url=id=>'/index.php/apps/library/items/'+id+'/read'
        const open=()=>page.locator('#reading-tools').click()
        const dialog=page.locator('dialog')
        const close=()=>dialog.getByRole('button',{name:'Close',exact:true}).click()
        const group=name=>dialog.locator('details').filter({has:page.locator('summary',{hasText:name})})
        const expand=async name=>{
            const g=group(name)
            if (!await g.evaluate(el=>el.open)) await g.locator('summary').click()
            return g
        }
        await page.goto(url(one)+'?chapter=0')
        assert.equal(await page.locator('.lr-header h1').innerText(),'Reader 2')
        await open()
        const f=await expand('Find')
        const q=f.getByRole('searchbox')
        const search=async term=>{
            await q.fill(term)
            await f.getByRole('button',{name:'Search',exact:true}).click()
            await page.waitForFunction(()=>document.querySelector('dialog form button[type=button][disabled]') &&
                document.querySelector('dialog output')?.textContent.includes('2 / 2'))
        }
        const samples=[]
        const controls=await ctx.newCDPSession(page)
        await controls.send('Emulation.setCPUThrottlingRate',{rate:2})
        const sources=[]
        page.on('request',r=>{if(r.url().includes('/read/text?')) sources.push(r.url())})
        for (let n=0;n<4;n++) {
            const start=performance.now()
            await search('old stone bridge')
            assert.equal(await f.locator('ol li').count(),100)
            samples.push(Math.round(performance.now()-start))
        }
        await f.getByLabel('Current section only').check()
        const before=sources.length
        await q.fill('river')
        await f.getByRole('button',{name:'Search',exact:true}).click()
        await f.locator('output').filter({hasText:'No matches.'}).waitFor()
        assert.equal(sources.length,before)
        await f.getByLabel('Current section only').uncheck()
        // Delay the next chapter so cancellation is deterministic even with a warm server cache.
        await page.route('**/read/text?**',async route=>{
            await new Promise(resolve=>setTimeout(resolve,300))
            await route.continue().catch(()=>{})
        })
        await q.fill('absent')
        await f.getByRole('button',{name:'Search',exact:true}).click()
        await f.getByRole('button',{name:'Cancel'}).click()
        await f.locator('output').filter({hasText:'Search stopped.'}).waitFor()
        await page.unroute('**/read/text?**')
        await search('bridge The river')
        assert.equal(await f.locator('ol li').count(),1)
        await search('old stone bridge')
        await f.locator('ol button').nth(8).click()
        await page.waitForURL(u=>u.searchParams.get('chapter')==='1')
        await page.waitForFunction(()=>CSS.highlights.has('reading-match'))
        await open()
        await (await expand('Find')).getByRole('button',{name:'Return to passage'}).click()
        await page.waitForURL(u=>u.searchParams.get('chapter')==='0')
        await page.goto(url(one)+'?chapter=1')
        await page.locator('#reading-tools').waitFor()
        const selected=await page.evaluate(()=>{
            const a=document.querySelector('#reader-text')
            const paras=a.querySelectorAll('p')
            const r=document.createRange()
            r.setStart(paras[0].firstChild,1);r.setEnd(paras[1].firstChild,10)
            getSelection().removeAllRanges();getSelection().addRange(r)
            return getSelection().toString()
        })
        await open()
        const marks=await expand('Bookmarks and notes')
        const note='Étude · ملاحظة '+Date.now()
        await marks.getByRole('textbox').fill(note)
        await marks.getByRole('button',{name:'Save highlight'}).click()
        await marks.locator('li').filter({hasText:note}).waitFor()
        await marks.getByRole('button',{name:'Edit',exact:true}).last().click()
        await marks.getByRole('textbox').fill(note+' ✓')
        await marks.getByRole('button',{name:'Save changes'}).click()
        await marks.locator('li').filter({hasText:note+' ✓'}).waitFor()
        const ex=await expand('Quotations and export')
        await ex.getByRole('button',{name:'Preview all notes'}).click()
        assert.ok((await ex.locator('textarea').inputValue()).includes('Reader 2'))
        assert.ok((await ex.locator('textarea').inputValue()).includes(selected))
        await ex.locator('select option').first().waitFor({state:'attached'})
        await ex.getByRole('button',{name:'Preview append'}).click()
        const appended=page.waitForResponse(r=>r.url().includes('/tools/append') && r.request().postDataJSON().digest)
        await ex.getByRole('button',{name:'Confirm append'}).click()
        assert.equal((await appended).status(),200)
        await page.waitForFunction(()=>document.querySelector('dialog [role=status]').textContent==='Saved' && document.querySelector('dialog button:last-child')!==null)
        await Promise.all([page.waitForResponse(r=>r.request().method()==='POST' && r.url().includes('/tools/marks') && r.ok()),
            marks.getByRole('button',{name:'Add bookmark'}).click()])
        await page.waitForFunction(()=>document.querySelector('dialog [role=status]').textContent==='Saved')
        // A selected passage supplies the bookmark label. Remove this newest entry.
        const removed=page.waitForResponse(r=>r.request().method()==='POST' && r.url().includes('/tools/marks') && r.ok())
        await marks.locator('li').last().getByRole('button',{name:'Remove'}).click()
        await removed
        await close()
        assert.ok(await page.evaluate(()=>CSS.highlights.get('reading-marks')?.size>0))
        const theme=page.locator('.lr-appearance select[name=theme]')
        await page.locator('.lr-appearance summary').click()
        await theme.selectOption('dark')
        await page.locator('.lr-appearance summary').click()
        await Promise.all([page.waitForResponse(r=>r.request().method()==='POST' && r.url().includes('/read/position') && r.ok()),
            page.locator('.lr-scroll').evaluate(v=>{v.scrollTop=1200})])
        await page.goto(url(two))
        assert.equal(await page.locator('#library-reader').getAttribute('data-theme'),'auto')
        await open()
        const ws=await expand('Reading workspace')
        await ws.getByRole('link',{name:'Reader 2'}).click()
        await page.waitForURL(u=>u.pathname.endsWith('/'+one+'/read'))
        assert.equal(await page.locator('#library-reader').getAttribute('data-theme'),'dark')
        assert.equal(await page.locator('.lr-scroll').getAttribute('data-chapter'),'1')
        assert.ok(await page.locator('.lr-scroll').evaluate(v=>v.scrollTop>1000))
        assert.equal(page.frames().length,1)
        console.log(JSON.stringify({epubSearchMs:samples,progressiveResultCap:100,crossSectionHits:1,
            crossParagraphUnicode:true,workspacePhoneWidth:360,activeFrames:page.frames().length,heapLimitMiB:96,cpuThrottle:2,searchRequests:sources.length}))
    } finally {await browser.close()}
}
run().catch(e=>{console.error(e);process.exitCode=1})
