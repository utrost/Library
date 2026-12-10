/* End-to-end auth, conflict and revocation on the explicitly labeled disposable reader shelf. */
const assert=require('node:assert/strict')
const {readFile}=require('node:fs/promises')
const {execFileSync}=require('node:child_process')
const {chromium,request}=require('playwright')
async function run(){
    const base=process.env.PW_BASE_URL,user=process.env.PW_USER,container=process.env.LIBRARY_LISTS_CONTAINER
    if(!/^http:\/\/127\.0\.0\.1:\d+$/.test(base)||user!=='library-smoke'||!/^library-[a-z0-9-]+$/.test(container))throw Error('Use the disposable reader instance')
    const docker=(...args)=>execFileSync('docker',args,{encoding:'utf8',stdio:['ignore','pipe','pipe']})
    assert.equal(docker('inspect','--format','{{index .Config.Labels "library.disposable"}}',container).trim(),'personal-lists')
    const ids=JSON.parse(await readFile(process.argv[2])).ids
    const token=JSON.parse(await readFile(process.argv[3]))
    assert.equal(token.point.kind,'page')
    const item=ids['Atlas.pdf'][0],prefix='/index.php/apps/library'
    const {createTemporaryAppPassword}=await import('../temporary-app-password.mjs')
    const label='parity-sync-'+Date.now()
    const out=createTemporaryAppPassword(container,user,label)
    const secret=out.match(/app password is:\s*(\S+)/i)?.[1]||out.match(/app password:\s*\n\s*(\S+)/i)?.[1]
    if(!secret)throw Error('Disposable token not issued')
    const device=await request.newContext({baseURL:base,extraHTTPHeaders:{Authorization:'Basic '+Buffer.from(user+':'+secret).toString('base64')}})
    const browser=await chromium.launch()
    try{
        const page=await browser.newPage({baseURL:base})
        await page.goto('/login');await page.locator('#user').fill(user);await page.locator('#password').fill(process.env.PW_PASSWORD)
        await Promise.all([page.waitForURL(u=>!u.pathname.endsWith('/login')),page.locator('button[type=submit]').click()])
        await page.goto(prefix+'/items/'+item+'/fixed')
        const headers={requesttoken:await page.evaluate(()=>document.head.dataset.requesttoken||window.OC.requestToken)}
        const web=page.context().request, route=prefix+'/api/v1/rustreader/'+token.edition.file+'/place?revision='+token.edition.revision
        const local=prefix+'/items/'+item+'/tools/places?revision='+token.edition.revision
        assert.equal((await device.get(route)).status(),401)
        const registration=await web.post(prefix+'/reading-apps/devices',{headers,data:{label,adapter:'rustreader',appPassword:secret}})
        assert.equal(registration.status(),201)
        const login=(await registration.json()).login
        try{
            const before=await device.get(route)
            assert.equal(before.status(),200)
            const generation=(await before.json()).generation
            const first=await web.post(local,{headers,data:{passage:token,generation}})
            assert.equal(first.status(),200)
            const later=structuredClone(token);later.point.page=3
            // A second device cannot silently replace the first device's newer point.
            assert.equal((await device.post(route,{data:{generation,passage:later}})).status(),409)
            const current=await (await device.get(route)).json();assert.deepEqual(current.places[0].passage.point,token.point)
            const push=await device.post(route,{data:{generation:current.generation,passage:later}})
            assert.equal(push.status(),200)
            const back=await device.post(route,{data:{generation:(await push.json()).generation,passage:token}})
            assert.equal(back.status(),200)
            const history=await (await web.get(local,{headers})).json()
            assert.equal(history.places[0].passage.point.page,token.point.page);assert.equal(history.places[1].passage.point.page,3)
            if(process.env.PARITY_NATIVE_REPO){
                const result=require('node:child_process').spawnSync('cargo',['test','--locked','-p','reader-cloud','exchanges_disposable_library_passage','--','--ignored'],{
                    cwd:process.env.PARITY_NATIVE_REPO,env:{...process.env,RR_TEST_DAV_USER:user,RR_TEST_DAV_PASSWORD:secret,RR_TEST_PASSAGE:process.argv[3]},encoding:'utf8',timeout:120000})
                assert.equal(result.status,0,'Native HTTPS passage round trip failed')
            }
            assert.equal((await device.get(route.replace(token.edition.revision,'f'.repeat(64)))).status(),409)
        }finally{
            assert.equal((await web.post(prefix+'/reading-apps/devices/disconnect',{headers,data:{login}})).status(),200)
        }
        assert.equal((await device.get(route)).status(),401)
        console.log('Verified registered device, version negotiation, concurrent writes, backwards sync, history, changed edition and revocation.')
    }finally{
        await browser.close();await device.dispose()
        const rows=JSON.parse(docker('exec','-u','www-data',container,'php','occ','user:auth-tokens:list',user,'--output=json'))
        for(const row of Object.values(rows))if(row.name===label && Number(row.id)>0)docker('exec','-u','www-data',container,'php','occ','user:auth-tokens:delete','--no-interaction',user,String(row.id))
    }
}
run().catch(e=>{console.error(e.message);process.exitCode=1})
