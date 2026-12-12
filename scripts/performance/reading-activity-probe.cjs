// Run after reader-profile.py and reading-activity-fixture.php on a labelled disposable instance.
const {chromium, expect} = require('@playwright/test')
const {execFileSync} = require('node:child_process')
const fs = require('node:fs/promises')
const path = require('node:path')
const [container, output, label, item = '1'] = process.argv.slice(2)
const baseURL = process.env.PW_BASE_URL
if (!container || !output || !/^[a-z0-9-]+$/.test(label) || !/^[1-9]\d*$/.test(item)
    || !/^http:\/\/127\.0\.0\.1:\d+$/.test(baseURL)) throw Error('Expected labelled fixture, private output, run label and optional item id')
const docker = (...args) => execFileSync('docker',args,{encoding:'utf8'}).trim()
if (docker('inspect','--format','{{index .Config.Labels "library.disposable"}}',container)!=='personal-lists') throw Error('Expected disposable fixture')
const routes = {
    home:'/apps/library/?home=1',
    detail:'/apps/library/?details='+item,
    sidebar:'/apps/library/items/'+item+'/sidebar',
    history:'/apps/library/items/'+item+'/read/history?adapter=koreader',
    widget:'/ocs/v2.php/apps/dashboard/api/v1/widget-items?format=json&widgets[]=library&limit=7',
}
const quantile = (list,p) => list.slice().sort((a,b)=>a-b)[Math.ceil(list.length*p)-1]
;(async()=>{
    const key=(await fs.readFile(path.join(output,'profiler-key'),'utf8')).trim()
    const browser=await chromium.launch()
    try {
        const ctx=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true})
        const page=await ctx.newPage()
        await page.goto('/login')
        await page.locator('#user').fill(process.env.PW_USER)
        await page.locator('#password').fill(process.env.PW_PASSWORD)
        await Promise.all([page.waitForURL(u=>!u.pathname.endsWith('/login')),page.locator('button[type=submit]').click()])
        const samples=[]
        for (let n=0;n<12;n++) {
            for (const [view,url] of Object.entries(routes)) {
                const id=label+'-'+view+'-'+n
                const headers={'X-Library-Benchmark':key,'X-Library-Benchmark-Id':id}
                let ms
                if (view==='home'||view==='detail') {
                    await page.setExtraHTTPHeaders(headers)
                    const response=await page.goto(url,{waitUntil:'domcontentloaded'})
                    if (!response.ok()) throw Error(view+' returned '+response.status())
                    const card=view==='home' ? page.locator('.library-home-card').filter({hasText:/Library reader|KOReader/}).first()
                        : page.locator('.library-reading-activity').filter({hasText:'KOReader'})
                    await expect(card).toBeVisible()
                    ms=await page.evaluate(()=>performance.now())
                } else {
                    const start=performance.now()
                    const response=await ctx.request.get(url,{headers:{...headers,'OCS-APIRequest':'true'}})
                    const json=await response.json()
                    if (!response.ok()) throw Error(view+' returned '+response.status())
                    if (view==='sidebar' && json.item.readingActivities.length!==2) throw Error('Missing adapter')
                    if (view==='widget' && !json.ocs.data.library.length) throw Error('Empty widget')
                    if (view==='history' && !json.checkpoints.length) throw Error('Empty history')
                    ms=performance.now()-start
                }
                samples.push({view,id,ms})
            }
        }
        const raw=docker('exec',container,'grep','-F','"id":"'+label+'-','/tmp/library-performance-http.jsonl')
        const requests=raw.split('\n').map(l=>JSON.parse(l))
        await fs.writeFile(path.join(output,label+'.json'),JSON.stringify({samples,requests}))
        for (const view of Object.keys(routes)) {
            const rows=samples.filter(r=>r.view===view)
            const durations=rows.map(r=>r.ms)
            const queries=rows.map(r=>requests.filter(x=>x.id===r.id).reduce((sum,x)=>sum+x.sql.count,0))
            console.log(view,'p50/p95/max ms',...[.5,.95,1].map(q=>Math.round(quantile(durations,q))),
                'profiled SQL per sample min/max',Math.min(...queries),Math.max(...queries))
        }
        await ctx.close()
    } finally { await browser.close() }
})().catch(err=>{console.error(err.message);process.exitCode=1})
