import { createHash } from 'node:crypto'
import { test, expect, type Page } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

const fixture = JSON.parse(process.env.PW_READER_ACCESS || '{}')
const path = (id: number) => '/apps/library/items/' + id + '/read'
test.skip(!fixture.selectedGrant, 'Requires the disposable read-only reader and sharing fixture')

async function asRecipient(page: Page, name: string) {
  await page.goto('/login')
  await page.locator('#user').fill(name)
  await page.locator('#password').fill('Disposable-reader-fixture')
  await Promise.all([page.waitForURL(u => !u.pathname.endsWith('/login')), page.locator('button[type="submit"]').click()])
}

test('return from a read-only book to its filtered catalogue and selected row @reader', async ({page}, testInfo) => {
  await login(page)
  const id = fixture['Reader-3']
  const open = '/apps/library/items/' + id + '/open'
  // Other generated copies sort ahead of the read-only copy. Exercise a genuine later page.
  const row = page.locator('.library-catalogue-list-row').filter({has:page.locator('a[href*="/items/' + id + '/open"]')})
  let currentPage=2
  for (; currentPage<=7; currentPage++) {
    await page.goto('/apps/library/?q=Reader&view=list&limit=1&page='+currentPage)
    await page.locator('.library-catalogue-list-row').first().waitFor()
    if (await row.count()) break
  }
  expect(currentPage).toBeLessThanOrEqual(7)
  const first = page.waitForEvent('popup')
  await row.getByRole('link',{name:'Open',exact:true}).click()
  const reader = await first
  await reader.getByText('Contents',{exact:true}).click()
  await reader.getByRole('link',{name:'Opening',exact:true}).click()
  await expect(reader.getByAltText('River illustration')).toBeVisible()
  await reader.screenshot({path:testInfo.outputPath('read-only-desktop.png')})
  await reader.getByRole('link',{name:'Next section',exact:true}).first().click()
  await expect(reader.locator('p[dir="rtl"][lang="ar"]')).toHaveText('النهر تحت الجسر')
  await reader.getByRole('link',{name:'Back to results'}).click()
  await expect(reader).toHaveURL(url => url.searchParams.get('q')==='Reader' && url.searchParams.get('view')==='list' && url.searchParams.get('page')===String(currentPage) && url.hash==='#library-result-'+id)
  const selected = reader.locator('.library-catalogue-list-row').filter({has:reader.locator('a[href*="'+open+'"]')})
  await expect(selected.locator('.library-cover-title-button')).toBeFocused()
  await selected.locator('.library-cover-title-button').click()
  const second=reader.waitForEvent('popup')
  await reader.getByRole('link',{name:/^(Open|Resume reading)$/}).first().click()
  const detailsReader=await second
  await detailsReader.getByRole('link',{name:'Back to results'}).click()
  await expect(detailsReader).toHaveURL(url => url.searchParams.get('q')==='Reader' && url.searchParams.get('page')===String(currentPage) && url.hash==='#library-result-'+id)
})

test('fixed, damaged and protected books preserve the current reading history @reader', async ({page}) => {
  await login(page)
  for (const [file, text, status] of [
    ['Fixed','This EPUB uses fixed pages',422],['Damaged','This section could not be read',422],
    ['Protected','This section is encrypted',200],
  ] as const) {
    const url=path(fixture[file])
    const history=await (await page.request.get(url+'/history')).json()
    expect((await page.goto(url))?.status()).toBe(status)
    await expect(page.getByText(text,{exact:false})).toBeVisible()
    await expect(page.getByRole('link',{name:'Open in Files'})).toBeVisible()
    expect((await page.request.get(await page.getByRole('link',{name:'Download source'}).getAttribute('href') || '')).status()).toBe(200)
    expect(await (await page.request.get(url+'/history')).json()).toEqual(history)
  }
})

for (const selected of [true,false]) {
  const grant=selected ? fixture.selectedGrant : fixture.filesGrant
  const item=selected ? fixture.selectedBook : fixture.filesBook
  test((selected?'Selected publication':'Files share')+' checks all reader resources after revocation @reader',async ({page},testInfo) => {
    await asRecipient(page, selected?'reader-visitor':'reader-files')
    const url=path(item), scope='?grant='+grant
    if (process.env.PW_READER_REVOKED) {
      expect((await page.goto(url+scope))?.status()).toBe(404)
      expect((await page.request.get(url+'/image'+scope+'&resource=Book%2FArt%2Fcover.png')).status()).toBe(404)
      expect((await page.request.get(url+'/history'+scope)).status()).toBe(404)
      expect((await page.request.get(url+'/history'+scope+'&adapter=koreader')).status()).toBe(404)
      const denied=await page.evaluate(async ({url,scope}) => (await fetch(url+'/position'+scope,{method:'POST',
        headers:{requesttoken:document.head.dataset.requesttoken!},
        body:new URLSearchParams({chapter:'0',block:'0',fraction:'0',revision:'x',version:'x'})})).status,{url,scope})
      expect(denied).toBe(404)
      await page.goto('/apps/library/?home=1')
      await expect(page.locator('.library-home-card a[href*="/shares/'+grant+'/books/'+item+'"]')).toHaveCount(0)
      return
    }
    await page.setViewportSize({width:360,height:720})
    await page.goto('/apps/library/shares/'+grant+'/books/'+item+'?search=Reader')
    await page.getByRole('link',{name:'Read in Library'}).click()
    await expect(page.locator('.lr-scroll')).toHaveAttribute('data-ready','')
    await expect(page.getByRole('link',{name:'Open in Files'})).toHaveCount(selected?0:1)
    const download=await page.getByRole('link',{name:selected?'Download shared file':'Download source'}).getAttribute('href')
    expect((await page.request.get(download!)).status()).toBe(200)
    await page.getByText('Contents',{exact:true}).click()
    await page.getByRole('link',{name:'Opening',exact:true}).click()
    const img=page.getByAltText('River illustration')
    await expect.poll(() => img.evaluate((el:HTMLImageElement)=>el.naturalWidth)).toBe(256)
    expect((await page.request.get(url+'/history'+scope)).status()).toBe(200)
    await page.screenshot({path:testInfo.outputPath('shared-reader-phone.png')})
    const saved=page.waitForResponse(r=>r.url().includes('/read/position?grant=') && r.ok())
    await page.getByRole('link',{name:'Cross the bridge'}).click()
    await page.getByText(/^Passage 50\./).evaluate(el=>el.scrollIntoView({block:'start'}))
    await saved
    if (selected) expect((await page.request.get(path(fixture.excludedBook)+scope)).status()).toBe(404)
    await page.getByRole('link',{name:'Back to results'}).click()
    await expect(page).toHaveURL(url=>url.pathname.endsWith('/shares/'+grant) && url.searchParams.get('search')==='Reader')
    await page.goto('/apps/library/?home=1')
    const card=page.locator('.library-home-card').filter({has:page.locator('a[href*="/shares/'+grant+'/books/'+item+'"]')})
    await expect(card.getByRole('link',{name:'Resume reading'})).toHaveAttribute('href',new RegExp('grant='+grant))
    await card.locator('.library-cover-title-button').click()
    const activity=page.locator('.library-reading-activity')
    await expect(activity).toContainText('Library reader')
    await activity.getByText('Reading history',{exact:true}).press('Enter')
    await expect(activity.getByRole('listitem').first()).toContainText('Current place')
    const widget=await page.request.get('/ocs/v2.php/apps/dashboard/api/v1/widget-items?format=json&widgets[]=library&limit=7',{headers:{'OCS-APIRequest':'true'}})
    expect((await widget.json()).ocs.data.library.some((row:{link:string}) => new URL(row.link).searchParams.get('grant')===String(grant))).toBe(true)

  })
}

test('selected shared book shows only the recipient’s external progress @reader', async ({page,request}) => {
  test.skip(Boolean(process.env.PW_READER_REVOKED), 'Exercise the active selected grant')
  await asRecipient(page,'reader-visitor')
  const item=fixture.selectedBook, grant=fixture.selectedGrant
  const base='/apps/library/items/'+item+'/read'
  await page.goto('/settings/user/library')
  const panel=page.locator('#library-reading-apps')
  const server=await panel.getByLabel('Custom sync server').inputValue()
  const token=await page.evaluate(()=>document.head.dataset.requesttoken!)
  const options={headers:{requesttoken:token}}
  const create=(await panel.locator('[data-ko-create]').getAttribute('action'))!
  const bind=(await panel.locator('[data-bind]').getAttribute('action'))!
  const revoke=(await panel.locator('[data-revoke-url]').getAttribute('data-revoke-url'))!
  const device=await page.request.post(create,{...options,form:{adapter:'koreader',label:'Recipient fixture'}})
  expect(device.status()).toBe(201)
  const {login:username,password}=await device.json()
  const headers={'X-Auth-User':username,'X-Auth-Key':createHash('md5').update(password).digest('hex')}
  try {
    const pair=await page.request.post(bind,{...options,form:{itemId:item,grant}})
    expect(pair.ok()).toBeTruthy()
    const {document}=await pair.json()
    const point={document,progress:'/body/DocFragment[1]/body/p[2].2',percentage:0.37,device:'Recipient device',device_id:'fixture'}
    expect((await request.put(server+'/syncs/progress',{headers,data:point})).status()).toBe(200)
    expect((await page.request.get(base+'/history?adapter=koreader')).status()).toBe(404)
    await page.goto('/apps/library/shares/'+grant+'/books/'+item)
    const activity=page.locator('.library-reading-activity').filter({hasText:'KOReader'})
    await expect(activity).toContainText('37% read')
    await activity.getByText('Reading history',{exact:true}).press('Enter')
    await expect(activity.getByRole('listitem').first()).toContainText('Recipient device')
    const owner=await page.context().browser()!.newContext({baseURL:process.env.PW_BASE_URL})
    try {
      const owned=await owner.newPage()
      await login(owned)
      await owned.goto('/apps/library/?details='+item)
      await expect(owned.locator('.library-full-details-summary')).toBeVisible()
      await expect(owned.locator('.library-reading-activity').filter({hasText:'Recipient device'})).toHaveCount(0)
      expect((await owned.request.get(base+'/history?adapter=koreader')).status()).toBe(404)
    } finally { await owner.close() }
  } finally { await page.request.post(revoke,{...options,form:{login:username}}) }
})
