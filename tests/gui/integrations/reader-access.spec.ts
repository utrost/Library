import { test, expect, type Page } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

const fixture = JSON.parse(process.env.PW_READER_ACCESS || '{}')
const path = (id: number) => '/apps/library/items/' + id + '/read'
test.skip(!fixture.selectedGrant, 'Requires the disposable read-only reader and sharing fixture')

async function asRecipient(page: Page, name: string) {
  await login(page, name, 'Disposable-reader-fixture')
}

test('return from a read-only book to its filtered catalogue and selected row @reader', async ({page}, testInfo) => {
  await login(page)
  const id = fixture['Reader-3']
  const open = '/apps/library/items/' + id + '/open'
  // Other generated copies sort ahead of the read-only copy. Exercise a genuine later page.
  const row = page.locator('.library-catalogue-list-row').filter({has:page.locator('a[href*="/items/' + id + '/open"]')})
  const results = await page.request.get('/apps/library/catalogue?q=Reader&limit=100')
  expect(results.ok()).toBe(true)
  const {items} = await results.json()
  const currentPage = items.findIndex((book: {id: number}) => Number(book.id) === id) + 1
  expect(currentPage).toBeGreaterThan(1)
  await page.goto('/apps/library/?q=Reader&view=list&limit=1&page=' + currentPage)
  await expect(row).toBeVisible()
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

test('image-only opening pages expose their illustration and turn by keyboard @reader', async ({page}) => {
  await login(page)
  await page.setViewportSize({width: 360, height: 720})
  for (const edition of [2, 3]) {
    const url = path(fixture['Illustration-' + edition])
    await page.goto(url)
    const article = page.locator('.lr-scroll article')
    await expect(article).toHaveText('')
    await expect.poll(() => article.locator('img').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBe(256)
    await expect(article.getByRole('img', {name: 'River illustration'})).toBeVisible()
    await page.locator('.lr-scroll').focus()
    await page.keyboard.press('ArrowRight')
    await expect(page.getByRole('heading', {name: 'The river', exact: true})).toBeVisible()
    await page.getByRole('link', {name: 'Previous section', exact: true}).click()
    await expect(article.getByRole('img', {name: 'River illustration'})).toBeVisible()
  }
})

test('fixed, damaged and protected books preserve the current reading history @reader', async ({page}) => {
  await login(page)
  for (const [file, text, status] of [
    ['Fixed','This EPUB uses fixed pages',422],['Mixed','This EPUB uses fixed pages',422],
    ['Damaged','This section could not be read',422],
    ['Protected','This section is encrypted',200],
  ] as const) {
    const url=path(fixture[file])
    const history=await (await page.request.get(url+'/history')).json()
    expect((await page.goto(file === 'Mixed' ? url + '?chapter=1' : url))?.status()).toBe(status)
    await expect(page.getByText(text,{exact:false})).toBeVisible()
    await expect(page.getByRole('link',{name:'Open in Files'})).toBeVisible()
    expect((await page.request.get(await page.getByRole('link',{name:'Download source'}).getAttribute('href') || '')).status()).toBe(200)
    expect(await (await page.request.get(url+'/history')).json()).toEqual(history)
    if (file === 'Mixed') {
      await page.getByRole('link',{name:'Previous section',exact:true}).click()
      await expect(page.getByRole('heading',{name:'Opening',exact:true})).toBeVisible()
    }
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
      await expect(page.locator('.library-home-card a.library-cover-read[href*="/items/'+item+'/read"][href*="grant='+grant+'"]')).toHaveCount(0)
      return
    }
    await page.setViewportSize({width:360,height:720})
    await page.goto('/apps/library/shares/'+grant+'/books/'+item+'?search=Reader')
    await page.getByRole('link',{name:'Read in Library'}).click()
    await expect(page.locator('.lr-scroll')).toHaveAttribute('data-ready','')
    await page.getByRole('button',{name:'More',exact:true}).click()
    await expect(page.getByRole('link',{name:'Open in Files'})).toHaveCount(selected?0:1)
    const download=await page.getByRole('link',{name:selected?'Download shared file':'Download source'}).getAttribute('href')
    expect((await page.request.get(download!)).status()).toBe(200)
    await page.getByText('Contents',{exact:true}).click()
    await page.getByRole('link',{name:'Opening',exact:true}).click()
    const img=page.getByAltText('River illustration')
    await expect.poll(() => img.evaluate((el:HTMLImageElement)=>el.naturalWidth)).toBe(256)
    expect((await page.request.get(url+'/history'+scope)).status()).toBe(200)
    await page.screenshot({path:testInfo.outputPath('shared-reader-phone.png')})
    const saved=page.waitForResponse(r=>r.url().includes('/read/position?grant=') && r.ok()
      && Number(new URLSearchParams(r.request().postData() ?? '').get('block')) >= 50)
    await page.getByRole('link',{name:'Cross the bridge'}).click()
    await page.getByText(/^Passage 50\./).evaluate(el=>el.scrollIntoView({block:'start'}))
    await saved
    if (selected) expect((await page.request.get(path(fixture.excludedBook)+scope)).status()).toBe(404)
    await page.getByRole('link',{name:'Back to results'}).click()
    await expect(page).toHaveURL(url=>url.pathname.endsWith('/shares/'+grant) && url.searchParams.get('search')==='Reader')
    await page.goto('/apps/library/?home=1')
    const card=page.locator('.library-home-card').filter({has:page.locator('a.library-cover-read[href*="/items/'+item+'/read"][href*="grant='+grant+'"]')})
    await expect(card.getByRole('link',{name:'Resume in Library'})).toHaveAttribute('href',new RegExp('grant='+grant))
    await card.locator('.library-cover-title-button').click()
    const activity=page.locator('.library-reading-activity').filter({hasText:'Library reader'})
    await expect(activity).toContainText('Library reader')
    await activity.getByText('Reading history',{exact:true}).press('Enter')
    await expect(activity.getByRole('listitem').first()).toContainText('Current place')
    const widget=await page.request.get('/ocs/v2.php/apps/dashboard/api/v1/widget-items?format=json&widgets[]=library&limit=7',{headers:{'OCS-APIRequest':'true'}})
    expect((await widget.json()).ocs.data.library.some((row:{link:string}) => new URL(row.link).searchParams.get('grant')===String(grant))).toBe(true)

  })
}

test('selected shared book shows only the recipient’s external progress @reader', async ({page}) => {
  test.skip(Boolean(process.env.PW_READER_REVOKED), 'Exercise the active selected grant')
  await asRecipient(page,'reader-visitor')
  const item=fixture.selectedBook, grant=fixture.selectedGrant
  const base='/apps/library/items/'+item+'/read'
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
})

for (const suffix of ['', ' @mobile']) test('fixed raster pages fit, zoom and resume across orientations @reader' + suffix, async ({page}) => {
  await login(page)
  const id = fixture['Raster-pages']
  expect(id).toBeGreaterThan(0)
  const url = path(id)
  await page.goto(url + '?chapter=0')
  const view = page.locator('.lr-scroll')
  const portrait = view.getByRole('img', {name:'Portrait illustration'})
  await expect(portrait).toBeVisible()
  const appearance = page.locator('.lr-appearance summary')
  const more = page.getByRole('button', {name:'More',exact:true})
  if (await more.isVisible()) await more.click()
  if (suffix) await appearance.tap()
  else await appearance.click()
  await expect(page.getByRole('combobox', {name:'Theme', exact:true})).toBeVisible()
  await expect(page.getByRole('group', {name:'Text size'})).toHaveCount(0)
  if (suffix) await appearance.tap()
  else await page.keyboard.press('Escape')
  const portraitBox = await portrait.boundingBox()
  expect(portraitBox!.height).toBeGreaterThan(portraitBox!.width)

  await page.getByRole('link', {name:'Next section', exact:true}).click()
  const spread = view.getByRole('img', {name:'Illustrated river spread'})
  await expect(spread).toBeVisible()
  const fit = await spread.boundingBox()
  expect(fit!.width).toBeGreaterThan(fit!.height)
  if (await more.isVisible() && await more.getAttribute('aria-expanded') === 'false') await more.click()
  await page.getByLabel('Page zoom').selectOption('2')
  await expect.poll(async () => (await spread.boundingBox())!.width).toBeGreaterThan(fit!.width * 1.8)
  await expect(view).toHaveAttribute('data-chapter','1')
  await page.getByLabel('Page zoom').selectOption('1')

  const current = page.viewportSize()!
  await page.setViewportSize({width: current.height, height: current.width})
  await expect(spread).toBeVisible()
  await expect(view).toHaveAttribute('data-chapter','1')
  await expect.poll(async () => {
    const response = await page.request.get(url + '/history')
    const data = await response.json()
    return data.checkpoints?.[0]?.section === 2
  }).toBeTruthy()
  await page.goto('/apps/library/')
  await page.goto(url)
  await expect(view).toHaveAttribute('data-chapter','1')
  await expect(spread).toBeVisible()
})

test('mixed EPUB preserves table and footnote semantics before its fixed spread @reader', async ({page}) => {
  await login(page)
  await page.goto(path(fixture['Mixed-pages']) + '?chapter=0')
  await expect(page.getByRole('table', {name:'River distances'})).toBeVisible()
  await expect(page.getByRole('columnheader', {name:'Distance'})).toBeVisible()
  const note = page.locator('[role="doc-noteref"]')
  await expect(note).toBeVisible()
  await note.click()
  await expect(page.locator('[role="doc-footnote"]')).toContainText('A dated map note.')
  await expect(page).toHaveURL(/#ep-/)
  await page.getByRole('link', {name:'Next section', exact:true}).click()
  await expect(page.getByRole('img', {name:'Illustrated river spread'})).toBeVisible()
  await expect(page.getByLabel('Page zoom')).toBeVisible()
})
