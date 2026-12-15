import { expect, test } from '@playwright/test'
import { login, requiredPositiveIntegerEnvironment } from '../fixtures/nextcloud'

for (const edition of [2, 3]) {
  test('read EPUB ' + edition + ' and resume on a phone @reader', async ({ browser, page, baseURL }) => {
    test.skip(!process.env.PW_READER_EPUB2_ID || !process.env.PW_READER_EPUB3_ID, 'Requires the synthetic reader fixtures')
    test.setTimeout(90000)
    const id = requiredPositiveIntegerEnvironment('PW_READER_EPUB' + edition + '_ID')
    await login(page)
    await page.goto('/apps/library/?details=' + id)
    const opened = page.waitForEvent('popup')
    await page.getByRole('link', {name: /^(Open|Resume reading)$/}).first().click()
    const reader = await opened
    await expect(reader).toHaveURL(new RegExp('/items/' + id + '/read'))
    await reader.getByText('Contents', {exact: true}).click()
    await reader.getByRole('link', {name: 'Opening', exact: true}).click()
    const illustration = reader.getByAltText('River illustration')
    await expect(illustration).toBeVisible()
    await expect.poll(() => illustration.evaluate((img: HTMLImageElement) => img.naturalWidth)).toBe(256)
    await reader.getByRole('link', {name: 'Cross the bridge'}).click()
    await expect(reader).toHaveURL(/chapter=1#ep-/)
    await expect(reader.getByRole('heading', {name: 'Bridge', exact: true})).toBeVisible()
    await reader.getByText('Reading appearance', {exact: true}).click()
    await reader.getByRole('button', {name: 'Larger text'}).click()
    await reader.keyboard.press('Escape')
    // The earlier jump to Bridge can still have a chapter-start checkpoint in flight.
    const saved = reader.waitForResponse(response => response.url().endsWith('/read/position') && response.ok()
      && Number(new URLSearchParams(response.request().postData() ?? '').get('block')) >= 50)
    await reader.getByText(/^Passage 50\./).evaluate(el => el.scrollIntoView({block: 'start'}))
    await saved
    await expect.poll(() => reader.locator('.lr-status').isVisible()).toBe(false)
    await reader.close()
    const phone = await browser.newContext({baseURL, storageState: await page.context().storageState(),
      viewport: {width: 390, height: 844}, isMobile: true, hasTouch: true})
    try {
      const mobile = await phone.newPage()
      await mobile.goto('/apps/library/items/' + id + '/open')
      await expect(mobile.locator('.lr-scroll')).toHaveAttribute('data-chapter', '1')
      const passage = mobile.getByText(/^Passage 50\./)
      await expect.poll(() => passage.evaluate(el => Math.abs(el.getBoundingClientRect().top -
        document.querySelector('.lr-scroll')!.getBoundingClientRect().top))).toBeLessThan(12)
      await mobile.locator('.lr-scroll').focus()
      await mobile.keyboard.press('ArrowLeft')
      await expect(mobile.getByAltText('River illustration')).toBeVisible()
      await mobile.getByText('Contents', {exact: true}).click()
      await mobile.getByRole('link', {name: 'The river', exact: true}).click()
      await expect(mobile.getByRole('heading', {name: 'The river'})).toBeVisible()
    } finally { await phone.close() }
  })
}

test('reading resources recheck the account and reject stale positions @reader', async ({page, browser, baseURL}) => {
  test.skip(!process.env.PW_READER_EPUB2_ID || !process.env.PW_READER_OTHER_USER || !process.env.PW_READER_OTHER_PASSWORD, 'Requires a second disposable account')
  const id = requiredPositiveIntegerEnvironment('PW_READER_EPUB2_ID')
  const path = '/apps/library/items/' + id + '/read'
  await login(page)
  await page.goto(path)
  const status = await page.locator('.lr-scroll').evaluate(async (el: HTMLElement) => {
    const {revision, position, chapter} = el.dataset
    const response = await fetch(position!, {method: 'POST', headers: {requesttoken: document.head.dataset.requesttoken!},
      body: new URLSearchParams({revision: revision!, chapter: chapter!, version: 'outdated', block: '0', fraction: '0'})})
    return response.status
  })
  expect(status).toBe(409)
  expect((await page.request.get(path + '/image?resource=Book%2Fpackage.opf')).status()).toBe(404)
  const separate = await browser.newContext({baseURL})
  try {
    const visitor = await separate.newPage()
    await login(visitor, process.env.PW_READER_OTHER_USER!, process.env.PW_READER_OTHER_PASSWORD!)
    expect((await visitor.goto(path))?.status()).toBe(404)
    await expect(visitor.getByText('This EPUB is unavailable. Check your access in Files.')).toBeVisible()
    expect((await visitor.request.get(path + '/image?resource=Book%2FArt%2Fcover.png')).status()).toBe(404)
    expect((await visitor.request.get(path + '/history')).status()).toBe(404)
    const result = await visitor.evaluate(async path => (await fetch(path + '/position', {
      method: 'POST', headers: {requesttoken: document.head.dataset.requesttoken!},
      body: new URLSearchParams({revision:'fixture', version:'fixture', chapter:'0', block:'0', fraction:'0'}),
    })).status, path)
    expect(result).toBe(404)
  } finally { await separate.close() }
})

test('reading checkpoints survive reflow, retry and an older open tab @reader', async ({page, browser, baseURL}) => {
  test.skip(!process.env.PW_READER_EPUB3_ID, 'Requires the synthetic reader fixtures')
  const id = requiredPositiveIntegerEnvironment('PW_READER_EPUB3_ID')
  const path = '/apps/library/items/' + id + '/read'
  await login(page)
  await page.goto(path + '?chapter=1')
  const view = page.locator('.lr-scroll')
  await expect(view).toHaveAttribute('data-ready', '')
  const stale = await view.getAttribute('data-version')
  const saved = page.waitForResponse(r => r.url().endsWith('/read/position') && r.ok())
  await page.getByText(/^Long passage\./).evaluate(el => {
    const node = el.firstChild!
    const index = node.textContent!.indexOf('Stone 95 ')
    const range = document.createRange()
    range.setStart(node, index)
    range.setEnd(node, index + 1)
    const area = el.closest('.lr-scroll')!
    area.scrollTop += range.getBoundingClientRect().top - area.getBoundingClientRect().top - 2
  })
  const response = await saved
  const body = response.request().postData()!
  const fields = new URLSearchParams(body)
  expect(fields.get('pageToken')).toMatch(/^[a-f0-9]{128}$/)
  expect(Number(fields.get('character'))).toBeGreaterThan(100)
  const generation = (await response.json()).version
  expect(generation).not.toBe(stale)
  const outcomes = await view.evaluate(async (el: HTMLElement, body) => {
    const send = async (data: URLSearchParams) => {
      const r = await fetch(el.dataset.position!, {method:'POST',
        headers:{requesttoken:document.head.dataset.requesttoken!}, body:data})
      return [r.status, (await r.json()).version]
    }
    const original = new URLSearchParams(body)
    const replay = await send(original)
    original.set('event', '11111111111111111111111111111111')
    return [replay, await send(original)]
  }, body)
  expect(outcomes[0]).toEqual([200, generation])
  expect(outcomes[1][0]).toBe(409)
  const context = await browser.newContext({baseURL, storageState:await page.context().storageState(),
    viewport:{width:360,height:720}, isMobile:true})
  try {
    await context.addInitScript(() => localStorage.setItem('library-reader-size', '30'))
    const phone = await context.newPage()
    await phone.goto(path)
    const area = phone.locator('.lr-scroll')
    await expect(area).toHaveAttribute('data-ready', '')
    const position = await phone.getByText(/^Long passage\./).evaluate((paragraph, offset) => {
      const range = document.createRange()
      range.setStart(paragraph.firstChild!, offset)
      range.setEnd(paragraph.firstChild!, offset + 1)
      return Math.abs(range.getBoundingClientRect().top - paragraph.closest('.lr-scroll')!.getBoundingClientRect().top)
        / parseFloat(getComputedStyle(paragraph).lineHeight)
    }, Number(fields.get('character')))
    expect(position).toBeLessThan(1)
    const backward = phone.waitForResponse(r => r.url().endsWith('/read/position') && r.ok())
    await area.evaluate(el => { el.scrollTop = 0 })
    await backward
    await phone.reload()
    await expect(area).toHaveAttribute('data-block', '0')
    await expect(area).toHaveAttribute('data-fraction', '0')
  } finally { await context.close() }
})

test('continue reading and recover a previous checkpoint from book details @reader', async ({page}) => {
  test.skip(!process.env.PW_READER_EPUB3_ID, 'Requires the synthetic reader fixtures')
  const id = requiredPositiveIntegerEnvironment('PW_READER_EPUB3_ID')
  const path = '/apps/library/items/' + id + '/read'
  await login(page)
  await page.goto(path + '?chapter=1')
  await expect(page.locator('.lr-scroll')).toHaveAttribute('data-ready', '')
  for (const number of [10, 40]) {
    const saved = page.waitForResponse(r => r.url().endsWith('/read/position') && r.ok())
    await page.getByText(new RegExp('^Passage ' + number + '\\.')).evaluate(el => el.scrollIntoView())
    await saved
  }
  const widget = await page.request.get('/ocs/v2.php/apps/dashboard/api/v1/widget-items?format=json&widgets[]=library&limit=7',
    {headers:{'OCS-APIRequest':'true'}})
  expect(widget.ok()).toBeTruthy()
  expect((await widget.json()).ocs.data.library.some((row: {link:string}) => new URL(row.link).pathname.endsWith(path))).toBeTruthy()
  await page.goto('/apps/library/?home=1')
  const card = page.locator('.library-home-card').filter({has:page.locator('a[href$="/items/' + id + '/read"]')})
  await expect(card.getByRole('link', {name:'Resume in Library'})).toBeVisible()
  await expect(card.getByText(/Section 2 of/)).toBeVisible()
  await card.locator('.library-cover-title-button').click()
  const activity = page.locator('.library-reading-activity')
  await expect(activity).toBeVisible()
  await activity.getByText('Reading history', {exact:true}).focus()
  await page.keyboard.press('Enter')
  const older = activity.getByRole('button', {name:'Restore this place'}).first()
  await expect(older).toBeVisible()
  await older.click()
  await expect(activity.getByRole('status')).toContainText('Place restored')
  await page.goto(path)
  await expect(page.locator('.lr-scroll')).toHaveAttribute('data-ready', '')
  const distance = await page.getByText(/^Passage 10\./).evaluate(el =>
    Math.abs(el.getBoundingClientRect().top - el.closest('.lr-scroll')!.getBoundingClientRect().top))
  expect(distance).toBeLessThan(35)
})

test('a linked note reopens the quoted paragraph in another EPUB section @reader', async ({page}) => {
  test.skip(!process.env.PW_READER_EPUB2_ID, 'Requires the synthetic reader fixture')
  const id = requiredPositiveIntegerEnvironment('PW_READER_EPUB2_ID')
  await login(page)
  await page.goto('/apps/library/items/' + id + '/read?chapter=1')
  const link = await page.locator('.lr-scroll').evaluate(async el => {
    const {tools, revision, resource, read} = (el as HTMLElement).dataset
    const url = new URL(tools!, location.href)
    url.pathname = url.pathname.replace(/\/marks$/, '/edition')
    url.searchParams.set('revision', revision!)
    const response = await fetch(url, {method: 'POST', headers: {
      requesttoken: document.head.dataset.requesttoken!, 'Content-Type': 'application/json',
    }, body: '{}'})
    if (!response.ok) throw Error('Could not identify the fixture edition')
    const edition = await response.json()
    const target = new URL(read!, location.href)
    target.searchParams.set('chapter', '0')
    target.hash = 'library-place=' + encodeURIComponent(JSON.stringify({
      protocol: 'library-passage', version: 1, edition,
      point: {kind: 'epub', section: 1, resource, quote: 'Passage 17. The river turned beneath the old stone bridge.'},
    }))
    return target.href
  })
  await page.goto(link)
  const view = page.locator('.lr-scroll')
  await expect(view).toHaveAttribute('data-chapter', '1')
  const quoted = view.getByText(/^Passage 17\./)
  await expect(quoted).toBeInViewport()
  await page.setViewportSize({width: 860, height: 620})
  await expect(quoted).toBeInViewport()
})
