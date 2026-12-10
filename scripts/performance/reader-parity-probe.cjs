/* Disposable illustrated EPUB, Atlas PDF and comic fixtures only. */
const assert=require('node:assert/strict')
const fs=require('node:fs/promises')
const os=require('node:os')
const path=require('node:path')
const {pathToFileURL}=require('node:url')
const {chromium}=require('playwright')
async function run(){
    const baseURL=process.env.PW_BASE_URL,uid=process.env.PW_USER
    if(!/^http:\/\/127\.0\.0\.1:\d+$/.test(baseURL)||uid!=='library-smoke')throw Error('Use a disposable local shelf')
    const {ids}=JSON.parse(await fs.readFile(process.argv[2]))
    const dir=process.env.PARITY_ARTIFACTS||await fs.mkdtemp(path.join(os.tmpdir(),'reader-parity-'))
    const browser=await chromium.launch()
    try{
        const ctx=await browser.newContext({baseURL,acceptDownloads:true})
        const page=await ctx.newPage();page.setDefaultTimeout(12000)
        page.on('pageerror',e=>console.error('Browser error:',e.message))
        page.on('response',r=>{if(r.status()>=400 && r.url().includes('/apps/library/'))console.error(r.status(),new URL(r.url()).pathname)})
        async function signIn(){
            await page.goto('/login');await page.locator('#user').fill(uid);await page.locator('#password').fill(process.env.PW_PASSWORD)
            await Promise.all([page.waitForURL(u=>!u.pathname.endsWith('/login')),page.locator('button[type=submit]').click()])
        }
        await signIn()
        const url=(book,route)=>'/index.php/apps/library/items/'+ids[book][0]+'/'+route
        const group=async(root,name)=>{
            const box=root.locator('dialog details').filter({has:page.getByText(name,{exact:true})})
            if(!await box.evaluate(el=>el.open))await box.locator('summary').click()
            return box
        }
        const press=(box,name)=>box.getByRole('button',{name,exact:true}).click()
        const download=async(box,label,file)=>{
            const [dl]=await Promise.all([page.waitForEvent('download',{timeout:15000}),press(box,label)])
            await dl.saveAs(path.join(dir,file))
        }
        const receive=async(box,file)=>{
            await box.getByLabel('Reading place file').setInputFiles(file)
            await box.getByRole('button',{name:'Go to imported place'}).click()
        }
        await page.goto(url('Reader-2.epub','read')+'?chapter=0')
        await page.locator('#reading-tools').click()
        let box=await group(page,'Search or extract a range')
        await box.getByLabel('Find',{exact:true}).fill('Passage [0-9]+')
        await box.getByLabel('Regular expression').check()
        await box.getByLabel('First section or page').fill('2')
        await press(box,'Search');await box.locator('ol li').first().waitFor()
        await press(box,'Save search');assert.equal(await box.getByLabel('Saved searches').locator('option').count()>=2,true)
        await press(box,'Preview text range');await page.waitForFunction(()=>Array.from(document.querySelectorAll('dialog textarea')).some(el=>el.value.includes('old stone bridge')))
        assert.match(await box.getByLabel('Preview',{exact:true}).inputValue(),/old stone bridge/)
        box=await group(page,'Offline dictionary')
        await box.getByLabel('Choose a local dictionary').setInputFiles({name:'fixture.tsv',mimeType:'text/plain',buffer:Buffer.from('Brücke\tBridge across water\n')})
        await box.getByText('fixture.tsv',{exact:true}).waitFor()
        await box.getByLabel('Word',{exact:true}).fill('Brücke');await press(box,'Look up');await box.getByText('Bridge across water').waitFor()
        box=await group(page,'Exchange reading place')
        await download(box,'Save reading place','epub.json')
        await press(box,'Check synced places');await press(box,'Publish current place')
        await box.getByText('Reading place published.').waitFor()
        const edition=JSON.parse(await fs.readFile(path.join(dir,'epub.json')))
        assert.equal(edition.point.kind,'epub');assert.equal(edition.edition.sha256.length,64)
        const wrong=structuredClone(edition);wrong.edition.revision='0'.repeat(64)
        await box.getByLabel('Reading place file').setInputFiles({name:'changed.json',mimeType:'application/json',buffer:Buffer.from(JSON.stringify(wrong))})
        await box.getByText(/belongs to another edition/).waitFor()
        assert.equal(await box.getByRole('button',{name:'Go to imported place'}).isDisabled(),true)
        box=await group(page,'Offline reading');await box.getByRole('checkbox').check()
        await press(box,'Prepare offline copy');await box.getByText('Ready to download and open offline.').waitFor()
        await download(box,'Download offline reader','offline.html')
        const logout=await page.evaluate(()=>OC.generateUrl('/logout')+'?requesttoken='+encodeURIComponent(OC.requestToken))
        await page.goto(logout)
        await page.locator('#user').waitFor()
        const offline=await browser.newContext({offline:true})
        try{
            const saved=await offline.newPage()
            let network=0;saved.on('request',r=>{if(/^https?:/.test(r.url()))network++})
            await saved.goto(pathToFileURL(path.join(dir,'offline.html')).href)
            assert.ok((await saved.locator('#book').innerText()).trim())
            await saved.getByRole('button',{name:'Next',exact:true}).click()
            assert.match(await saved.locator('#page').innerText(),/2 \/ /)
            const [dl]=await Promise.all([saved.waitForEvent('download'),saved.getByRole('button',{name:'Save reading place'}).click()])
            await dl.saveAs(path.join(dir,'offline-place.json'));assert.equal(network,0)
        }finally{await offline.close()}
        await signIn()
        await page.goto(url('Reader-2.epub','read')+'?chapter=0')
        await page.locator('#reading-tools').click()
        box=await group(page,'Exchange reading place')
        await receive(box,path.join(dir,'offline-place.json'));await page.waitForURL(/chapter=1/)
        await page.locator('#reading-tools').click()
        box=await group(page,'Offline reading');await press(box,'Remove saved copy')
        await box.getByText(/Saved on this device 0.0 MiB/).waitFor()
        await page.goto(url('Atlas.pdf','fixed'))
        const frame=page.frameLocator('iframe');await frame.locator('.fixed-sheet canvas').first().waitFor();await frame.locator('#page').fill('1');await frame.locator('#page').press('Enter');await frame.locator('#reading-tools').click()
        const fixedGroup=async name=>{
            const b=frame.locator('dialog details').filter({hasText:name}).first()
            await b.locator('summary').first().click();return b
        }
        box=await fixedGroup('Exchange reading place');await download(box,'Save reading place','pdf.json')
        assert.equal(JSON.parse(await fs.readFile(path.join(dir,'pdf.json'))).point.page,1)
        if(process.env.PARITY_RETURN){
            await receive(box,path.join(process.env.PARITY_RETURN,'native-pdf.json'))
            const target=JSON.parse(await fs.readFile(path.join(process.env.PARITY_RETURN,'native-pdf.json')))
            assert.equal(await frame.locator('#page').inputValue(),String(target.point.page))
            await frame.locator('#reading-tools').click()
        }
        let notes=await fixedGroup('Bookmarks and notes')
        await notes.getByLabel('Note',{exact:true}).fill('Synthetic parity note')
        await press(notes,'Add note');await notes.getByText(/Synthetic parity note/).first().waitFor()
        box=await fixedGroup('Capture a figure')
        await box.getByLabel('Width (%)',{exact:true}).fill('50');await box.getByLabel('Caption').fill('Synthetic figure')
        await press(box,'Preview figure');await download(box,'Save PNG','figure.png')
        const figure=await fs.readFile(path.join(dir,'figure.png'));assert.equal(figure.subarray(1,4).toString(),'PNG')
        box=await fixedGroup('Page research');await press(box,'Recognize selected pages')
        await box.getByText('Recognition complete.',{exact:true}).waitFor()
        assert.match(await box.getByLabel('Recognized text').inputValue(),/eng.*ms.*MiB/)
        await download(box,'Save annotated PDF copy','annotated.pdf')
        if(process.env.PARITY_RETURN){
            await page.goto(url('Reader-2.epub','read')+'?chapter=0')
            await page.locator('#reading-tools').click()
            box=await group(page,'Exchange reading place')
            await receive(box,path.join(process.env.PARITY_RETURN,'native-epub.json'));await page.waitForURL(/chapter=1/)
            await page.locator('#reading-tools').click()
            await receive(await group(page,'Exchange reading place'),path.join(dir,'epub.json'));await page.waitForURL(/chapter=0/)
        }
        if(process.env.PARITY_ANDROID){
            await page.goto(url('Reader-2.epub','read')+'?chapter=0')
            await page.locator('#reading-tools').click()
            await receive(await group(page,'Exchange reading place'),process.env.PARITY_ANDROID)
            await page.waitForURL(/chapter=1/)
        }
        await page.goto(url('Reader-2.epub','read')+'?chapter=1')
        const view=page.locator('.lr-scroll')
        await page.locator('.lr-appearance summary').click()
        await page.getByLabel('Page navigation').selectOption('screen')
        await page.getByLabel('Typeface').selectOption('sans')
        await page.getByLabel('Line width').selectOption('narrow')
        await page.locator('.lr-appearance select[name=theme]').selectOption('contrast')
        await page.keyboard.press('Escape')
        await view.evaluate(el=>el.scrollTop=0);await page.getByRole('button',{name:'Next screen'}).click()
        assert.ok(await view.evaluate(el=>el.scrollTop>100))
        await view.focus();await page.keyboard.press('PageUp')
        assert.ok(await view.evaluate(el=>el.scrollTop<3))
        await page.reload()
        assert.equal(await page.locator('#library-reader').getAttribute('data-turns'),'screen')
        const tts=await browser.newContext({baseURL,storageState:await ctx.storageState()})
        try{
            await tts.addInitScript(()=>{
                const engine=new EventTarget()
                engine.getVoices=()=>[{voiceURI:'local',name:'Fixture',lang:'en',localService:true},{voiceURI:'external',name:'External',lang:'en',localService:false}]
                engine.speak=u=>{window.lastVoice={name:u.voice.name,text:u.text,rate:u.rate};u.onstart()}
                engine.cancel=()=>{window.stopped=true}
                Object.defineProperty(window,'speechSynthesis',{value:engine})
                Object.defineProperty(window,'SpeechSynthesisUtterance',{value:class{constructor(text){this.text=text}}})
            })
            const speech=await tts.newPage();speech.on('pageerror',e=>console.error('Voice fixture:',e.message));await speech.goto(url('Reader-2.epub','read')+'?chapter=1')
            await speech.locator('#reading-tools').click()
            const voice=speech.locator('dialog details').filter({has:speech.getByText('Read aloud',{exact:true})})
            await voice.locator('summary').click();await voice.getByLabel('Installed voice').locator('option[value=local]').waitFor({state:'attached'});assert.equal(await voice.getByLabel('Installed voice').locator('option').count(),1)
            await voice.getByLabel('Reading speed').selectOption('1.5')
            await press(voice,'Read from passage');await speech.waitForFunction(()=>window.lastVoice?.rate===1.5)
            await speech.keyboard.press('Alt+Shift+r');await speech.waitForFunction(()=>window.stopped===true)
            await speech.keyboard.press('Alt+Shift+r');assert.ok(await speech.evaluate(()=>CSS.highlights.has('reading-match')))
        }finally{await tts.close()}
        console.log('Verified edition rejection, offline dictionary and EPUB return, PDF passage, figure and annotated exports, OCR, range search, screen turns and local-voice controls.')
    }finally{await browser.close()}
}
run().catch(e=>{console.error(e);process.exitCode=1})
