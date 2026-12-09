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
    await page.getByRole('link', {name: 'Open', exact: true}).first().click()
    const reader = await opened
    await expect(reader).toHaveURL(new RegExp('/items/' + id + '/read'))
    await reader.getByText('Contents', {exact: true}).click()
    await reader.getByRole('link', {name: 'Opening', exact: true}).click()
    const illustration = reader.getByAltText('River illustration')
    await expect(illustration).toBeVisible()
    await expect.poll(() => illustration.evaluate((img: HTMLImageElement) => img.naturalWidth)).toBe(1)
    await reader.getByRole('link', {name: 'Cross the bridge'}).click()
    await expect(reader).toHaveURL(/chapter=1#ep-/)
    await expect(reader.getByRole('heading', {name: 'Bridge', exact: true})).toBeVisible()
    await reader.getByText('Reading appearance', {exact: true}).click()
    await reader.getByRole('button', {name: 'Larger text'}).click()
    await reader.keyboard.press('Escape')
    const saved = reader.waitForResponse(r => r.url().endsWith('/read/position') && r.ok())
    await reader.getByText(/^Passage 50\./).evaluate(el => el.scrollIntoView({block: 'start'}))
    await saved
    await expect.poll(() => reader.locator('.lr-status').isVisible()).toBe(false)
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
    await visitor.goto('/login')
    await visitor.locator('#user').fill(process.env.PW_READER_OTHER_USER!)
    await visitor.locator('#password').fill(process.env.PW_READER_OTHER_PASSWORD!)
    await Promise.all([visitor.waitForURL(url => !url.pathname.endsWith('/login')), visitor.locator('button[type="submit"]').click()])
    expect((await visitor.goto(path))?.status()).toBe(404)
    await expect(visitor.getByText('This EPUB is unavailable. Check your access in Files.')).toBeVisible()
    expect((await visitor.request.get(path + '/image?resource=Book%2FArt%2Fcover.png')).status()).toBe(404)
    const result = await visitor.evaluate(async path => (await fetch(path + '/position', {
      method: 'POST', headers: {requesttoken: document.head.dataset.requesttoken!},
      body: new URLSearchParams({revision:'fixture', version:'fixture', chapter:'0', block:'0', fraction:'0'}),
    })).status, path)
    expect(result).toBe(404)
  } finally { await separate.close() }
})
