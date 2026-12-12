// Run against dev-lists-instance.sh with its two original Reader EPUB fixtures.
const { chromium } = require('playwright')
const { execFileSync } = require('node:child_process')
const fs = require('node:fs/promises')
const path = require('node:path')
const [container, output, label, firstItem = '1'] = process.argv.slice(2)
if (!container || !output || !/^[a-z0-9-]+$/.test(label) || !/^[1-9]\d*$/.test(firstItem)) throw Error('Expected container, output directory, run label and optional item ID')
const docker = (...args) => execFileSync('docker',args,{encoding:'utf8'}).trim()
if (docker('inspect','--format','{{index .Config.Labels "library.disposable"}}',container)!=='personal-lists') throw Error('Expected a disposable fixture')
const baseURL = process.env.PW_BASE_URL
if (!/^https?:\/\/127\.0\.0\.1:\d+$/.test(baseURL || '')) throw Error('Use an explicit loopback fixture URL')
const route = '/apps/library/items/' + firstItem + '/read?chapter=0'
const clear = () => docker('exec','-u','www-data',container,'sh','-c','for slot in /tmp/library-render-*/[0-9]*; do test ! -f "$slot" || truncate -s 0 "$slot"; done')
const cacheSize = () => docker('exec','-u','www-data',container,'sh','-c','find /tmp -maxdepth 2 -type f -path "/tmp/library-render-*/*" -printf "%s\\n"').split(/\s+/).filter(Boolean).map(Number)
async function login(browser) {
    const ctx = await browser.newContext({baseURL})
    try {
        const p = await ctx.newPage()
        await p.goto('/login')
        await p.locator('#user').fill(process.env.PW_USER)
        await p.locator('#password').fill(process.env.PW_PASSWORD)
        await Promise.all([p.waitForURL(u=>!u.pathname.endsWith('/login')),p.locator('button[type=submit]').click()])
        return await ctx.storageState()
    } finally { await ctx.close() }
}
;(async()=>{
    const key=(await fs.readFile(path.join(output,'profiler-key'),'utf8')).trim()
    const headers=id=>({'X-Library-Benchmark':key,'X-Library-Benchmark-Id':label+'-'+id})
    const browser=await chromium.launch()
    const rows=[]
    try {
        const principal=await login(browser)
        for(let i=0;i<12;i++){
            const ctx=await browser.newContext({baseURL,storageState:principal,viewport:{width:390,height:844},isMobile:true})
            try {
                const p=await ctx.newPage()
                clear()
                for(const kind of ['cold','warm']){
                    await ctx.setExtraHTTPHeaders(headers(kind+'-'+i+(i===0?'-plan':'')))
                    const response=await p.goto(route,{waitUntil:'domcontentloaded'})
                    if(response.status()!==200)throw Error('Reader status '+response.status())
                    await p.locator('.lr-scroll[data-ready]').waitFor()
                    await p.getByAltText('River illustration').evaluate(img=>img.decode())
                    await p.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))))
                    rows.push(await p.evaluate(kind=>({kind,readyMs:performance.now(),
                        fcp:performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null,
                        navBytes:performance.getEntriesByType('navigation')[0].encodedBodySize,
                        images:performance.getEntriesByType('resource').filter(x=>x.name.includes('/read/image')).length}),kind))
                }
            } finally { await ctx.close() }
        }
        // Independent sessions issue the same cold chapter request simultaneously.
        const readers=[]
        try {
            for(let i=0;i<5;i++) readers.push(await browser.newContext({baseURL,storageState:await login(browser)}))
            clear()
            const responses=await Promise.all(readers.map((ctx,i)=>ctx.request.get(route,{headers:headers('burst-'+i)})))
            if(responses.some(res=>res.status()!==200))throw Error('Concurrent open failed')
        } finally { await Promise.all(readers.map(r=>r.close())) }
        const sizes=cacheSize()
        const text=docker('exec',container,'grep','-F','"id":"'+label+'-','/tmp/library-performance-http.jsonl')
        const requests=text.split('\n').map(s=>JSON.parse(s)).filter(row=>row.id.startsWith(label+'-'))
        const burst=requests.filter(r=>r.id.includes('-burst-') && r.route==='read')
        const warm=requests.filter(r=>r.id.includes('-warm-') && ['read','image'].includes(r.route))
        const cold=requests.filter(r=>r.id.includes('-cold-') && ['read','image'].includes(r.route))
        if (burst.length!==5 || burst.reduce((n,r)=>n+r.sourceStreams,0)!==1)throw Error('Concurrent chapter reads did not coalesce')
        if (warm.length!==24 || warm.some(r=>r.sourceStreams!==0 || r.zipEntryBytes!==0))throw Error('Unexpected warm source read')
        if (cold.length!==24 || cold.some(r=>r.sourceStreams!==1))throw Error('Expected a cold source read per requested resource')
        if (sizes.length>64 || sizes.some(n=>n>524288+80))throw Error('Render cache exceeded its budget')
        await fs.writeFile(path.join(output,label+'.json'),JSON.stringify({rows,sizes,requests}))
        for(const kind of ['cold','warm']){
            const records=rows.filter(r=>r.kind===kind)
            const percentile=(key,p)=>Math.round(records.map(r=>r[key]).sort((a,b)=>a-b)[Math.ceil(records.length*p)-1])
            console.log(kind,'FCP p50/p95',percentile('fcp',0.5),percentile('fcp',0.95),'ready p50/p95',percentile('readyMs',0.5),percentile('readyMs',0.95))
        }
        console.log('Concurrent source opens: 1/5; warm source opens: 0/24; cache slots:',sizes.length)
    }finally{await browser.close()}
})().catch(err=>{console.error(err.message);process.exitCode=1})
