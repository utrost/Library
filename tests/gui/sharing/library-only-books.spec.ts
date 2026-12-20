import { expect, test, type Browser, type Locator, type Page, type TestInfo } from '@playwright/test'
import { attachCheckpoint, requiredEnvironment } from '../fixtures/nextcloud'

test.skip(!process.env.PW_OTHER_USER || !process.env.PW_SHARE_EXCLUDED_ITEM_ID,
  'Requires the disposable Library-only sharing fixture')

// These are full Nextcloud page transitions. Server-rendered links can be ready
// before the shell finishes its lazy imports, especially in Firefox.
async function clickNavigation(page: Page, link: Locator): Promise<void> {
  await page.waitForLoadState('networkidle')
  await link.click()
}

async function login(page: Page, user: string, password: string): Promise<void> {
  await page.goto('/login')
  await page.locator('#user').fill(user)
  await page.locator('#password').fill(password)
  await page.waitForLoadState('networkidle')
  await Promise.all([
    page.waitForURL(url => !url.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' }),
    page.locator('button[type="submit"]').click({ noWaitAfter: true }),
  ])
  // Let the Nextcloud shell finish its lazy imports before navigating away from login.
  await page.waitForLoadState('networkidle', { timeout: 15_000 })
}

async function selectedBooksJourney(page: Page, browser: Browser, testInfo: TestInfo): Promise<void> {
  test.setTimeout(90_000)
  const pageErrors: string[] = []
  page.on('pageerror', error => pageErrors.push(error.message))
  const otherUser = requiredEnvironment('PW_OTHER_USER')
  const escapedOtherUser = otherUser.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
  const removeAccess = new RegExp(`Remove access for.*${escapedOtherUser}.*Lifecycle fixture`)
  await login(page, requiredEnvironment('PW_USER'), requiredEnvironment('PW_PASSWORD'))
  await page.goto('/apps/library/shares')
  await page.getByRole('combobox', { name: 'Shelf', exact: true }).selectOption({ label: 'Lifecycle fixture' })
  const previous = page.getByRole('button', { name: removeAccess })
  if (await previous.count()) await clickNavigation(page, previous)
  await page.goto('/apps/library/?lists=1')
  await page.getByRole('link', { name: /One selected fixture book/ }).first().click()
  await page.getByRole('link', { name: 'Share books from this list' }).click()
  await expect(page.getByRole('combobox', { name: 'Access' })).toHaveValue('library_only')
  await expect(page.getByRole('combobox', { name: 'Books to share' }).locator('option:checked')).toHaveText('One selected fixture book (1)')
  await expect(page.getByRole('combobox', { name: 'Shelf', exact: true }).locator('option:checked')).toHaveText('Lifecycle fixture')
  const picker = page.getByRole('combobox', { name: 'Nextcloud user' })
  await picker.fill(otherUser)
  await page.getByRole('option', { name: new RegExp(escapedOtherUser) }).click()
  await clickNavigation(page, page.getByRole('button', { name: 'Review sharing' }))
  await expect(page.getByText('Selected books only, without a Nextcloud Files share')).toBeVisible()
  await expect(page.getByText('One selected fixture book')).toBeVisible()
  await expect(page.getByText('Adding books to the list or shelf later', { exact: false })).toBeVisible()
  await expect(page.getByText('Revoking this grant ends access', { exact: false })).toBeVisible()
  await page.getByText('Review selected books', { exact: true }).click()
  await expect(page.locator('details').filter({ has: page.getByText('Review selected books', { exact: true }) })).toContainText('/LibraryLifecycle/example.pdf')
  await attachCheckpoint(page, testInfo, 'library-only-confirm')
  expect(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)).toBe(false)
  await clickNavigation(page, page.getByRole('button', { name: 'Share read-only' }))
  await expect(page.getByRole('status')).toContainText('Library access was shared')

  const recipientContext = await browser.newContext({ baseURL: new URL(page.url()).origin,
    viewport: page.viewportSize() ?? undefined })
  const outsiderContext = await browser.newContext({ baseURL: new URL(page.url()).origin })
  try {
    const recipient = await recipientContext.newPage()
    recipient.on('pageerror', error => pageErrors.push(error.message))
    await login(recipient, requiredEnvironment('PW_OTHER_USER'), requiredEnvironment('PW_OTHER_PASSWORD'))
    await recipient.goto('/apps/library/shares')
    const shelf = recipient.getByRole('link', { name: 'Lifecycle fixture' })
    await expect(shelf).toBeVisible()
    const grant = new URL((await shelf.getAttribute('href'))!, recipient.url()).searchParams.get('share')
    expect(grant).toMatch(/^\d+$/)
    const standardShelf = await recipient.request.get(`/apps/library/catalogue?share=${grant}&view=list`)
    expect(standardShelf.status()).toBe(200)
    const catalogue = await standardShelf.json()
    expect(catalogue.activeShare).toMatchObject({ hasChildren: false })
    expect(catalogue.items).toHaveLength(1)
    expect(String(catalogue.items[0].id)).not.toBe(requiredEnvironment('PW_SHARE_EXCLUDED_ITEM_ID'))
    await recipient.goto(`/apps/library/shares/${grant}`)
    const book = recipient.locator('.library-shared-book-row a')
    await expect(book).toHaveCount(1)
    const coverUrl = await book.locator('img').getAttribute('src')
    expect((await recipient.request.get(coverUrl!)).status()).toBe(200)
    const shelfUrl = recipient.url()
    await clickNavigation(recipient, book)
    const pairing = recipient.getByRole('link', { name: 'KOReader progress sync' })
    const pairingUrl = (await pairing.getAttribute('href'))!
    await clickNavigation(recipient, pairing)
    await clickNavigation(recipient, recipient.getByRole('button', { name: 'Enable progress sync for this book' }))
    await expect(recipient.getByRole('status')).toContainText('Paired.')
    await clickNavigation(recipient, recipient.getByRole('link', { name: 'Book details' }))
    const download = recipient.getByRole('link', { name: 'Download source' })
    await expect(download).toBeVisible()
    const contentUrl = await download.getAttribute('href')
    const itemId = new URL(pairingUrl, recipient.url()).pathname.split('/').pop()
    const requesttoken = await recipient.locator('head').getAttribute('data-requesttoken')
    expect(requesttoken).toBeTruthy()
    for (const [action, form] of [
      ['rating', { personalRating: '4', metadataRevision: '0'.repeat(64) }],
      ['mark-for-deletion', { marked: '0' }],
    ] as const) {
      const result = await recipient.request.post('/apps/library/items/' + itemId + '/' + action, {
        headers: { requesttoken: requesttoken! }, form,
      })
      expect(result.status()).toBe(404)
    }
    await expect(recipient.getByText('Find book details', { exact: true })).toHaveCount(0)
    for (const [url, data] of [
      [`/apps/library/items/${itemId}/metadata-lookup`, { provider: 'openlibrary', isbn: 'invalid' }],
      [`/apps/library/items/${itemId}/metadata-lookup/receipts`, {}],
      ['/apps/library/api/metadata-batches/create', { ids: [Number(itemId)], provider: 'openlibrary', fields: ['publisher'], policy: 'missing' }],
    ] as const) {
      const denied = await recipient.request.post(url, { headers: { requesttoken: requesttoken! }, data })
      expect(denied.status(), url).toBe(404)
      expect(denied.headers()['cache-control']).toContain('no-store')
      expect(await denied.json()).toMatchObject({ error: 'not_found' })
    }
    expect(contentUrl).toMatch(/\/content$/)
    const response = await recipient.request.get(contentUrl!)
    expect(response.status()).toBe(200)
    expect(response.headers()['content-disposition']).toContain('attachment')
    expect(response.headers()['cache-control']).toContain('no-store')
    expect((await response.body()).subarray(0, 4).toString()).toBe('%PDF')
    // Range and conditional requests must authorize before exposing any source bytes.
    const ranged = await recipient.request.get(contentUrl!, { headers: { Range: 'bytes=0-3' } })
    expect(ranged.status()).toBe(206)
    expect(ranged.headers()['content-range']).toMatch(/^bytes 0-3\/\d+$/)
    expect((await ranged.body()).toString()).toBe('%PDF')
    const suffix = await recipient.request.get(contentUrl!, { headers: { Range: 'bytes=-4' } })
    expect(suffix.status()).toBe(206)
    expect(await suffix.body()).toEqual((await response.body()).subarray(-4))
    const impossible = await recipient.request.get(contentUrl!, { headers: { Range: 'bytes=9999999999-' } })
    expect(impossible.status()).toBe(416)
    expect(impossible.headers()['content-range']).toMatch(/^bytes \*\/\d+$/)
    const staleRange = await recipient.request.get(contentUrl!, { headers: { Range: 'bytes=0-3', 'If-Range': '"stale-fixture"' } })
    expect(staleRange.status()).toBe(200)
    expect(await staleRange.body()).toEqual(await response.body())
    const etag = response.headers().etag
    expect(etag).toBeTruthy()
    const conditional = await recipient.request.get(contentUrl!, { headers: { 'If-None-Match': etag } })
    expect(conditional.status()).toBe(304)
    const excluded = `${shelfUrl.replace(/\?.*$/, '')}/books/${requiredEnvironment('PW_SHARE_EXCLUDED_ITEM_ID')}`
    for (const deniedUrl of [excluded, `${excluded}/content`, `${excluded}/cover`]) {
      expect((await recipient.request.get(deniedUrl)).status()).toBe(404)
    }
    const overflow = await recipient.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)
    expect(overflow).toBe(false)
    await attachCheckpoint(recipient, testInfo, 'library-only-book')

    const outsider = await outsiderContext.newPage()
    outsider.on('pageerror', error => pageErrors.push(error.message))
    await login(outsider, requiredEnvironment('PW_OUTSIDER_USER'), requiredEnvironment('PW_OUTSIDER_PASSWORD'))
    for (const deniedUrl of [shelfUrl, contentUrl!, coverUrl!, pairingUrl]) {
      expect((await outsider.request.get(deniedUrl)).status()).toBe(404)
    }
    await clickNavigation(page, page.getByRole('button', { name: removeAccess }))
    await expect(page.getByRole('status')).toContainText('Library access was removed')
    expect((await recipient.request.get(contentUrl!, { headers: { Range: 'bytes=0-3' } })).status()).toBe(404)
    expect((await recipient.request.get(contentUrl!, { headers: { 'If-None-Match': etag } })).status()).toBe(404)
    expect((await recipient.request.get(coverUrl!)).status()).toBe(404)
    expect((await recipient.request.get(recipient.url())).status()).toBe(404)
    expect((await recipient.request.get(pairingUrl)).status()).toBe(404)
    await recipient.goto('/settings/user/library')
    const settings = recipient.locator('#library-reading-apps')
    await settings.getByText('Books to sync with KOReader', { exact: true }).click()
    const binding = settings.locator('[data-documents] li').filter({ hasText: 'Library publication number ' + itemId })
    await binding.getByRole('button', { name: 'Stop syncing this book' }).click()
    await expect(binding).toHaveCount(0)
  } finally {
    await recipientContext.close()
    await outsiderContext.close()
  }
  expect(pageErrors).toEqual([])
}

test('owner shares selected books without Files access; recipient can download only those books', async ({ page, browser }, testInfo) => {
  await selectedBooksJourney(page, browser, testInfo)
})

test('selected-book sharing wraps and works on mobile @mobile', async ({ page, browser }, testInfo) => {
  await selectedBooksJourney(page, browser, testInfo)
})

test('Quick View omits the private path of a Library-only book', { tag: '@dedicated-fixture' }, async ({ page }) => {
  const grant = process.env.PW_LIBRARY_ONLY_QUICK_VIEW_GRANT
  test.skip(!grant, 'Requires a Library-only grant provisioned by the sharing fixture')
  await login(page, requiredEnvironment('PW_OTHER_USER'), requiredEnvironment('PW_OTHER_PASSWORD'))
  await page.goto(`/apps/library/?share=${grant}`)
  const quickView = page.getByRole('button', { name: /^Quick view:/ })
  const detail = page.waitForResponse(response => response.url().includes(`/shares/${grant}/books/`) && response.url().endsWith('/details'))
  await quickView.click()
  const response = await detail
  expect(response.status()).toBe(200)
  const { item } = await response.json()
  expect(item.filesUrl).toBe('')
  expect(item).not.toHaveProperty('fileLocation')
  const drawer = page.locator('#app-sidebar-vue')
  await expect(drawer.getByRole('button', { name: 'Overview', exact: true })).toBeVisible()
  await expect(drawer.locator('.library-drawer-location')).toHaveCount(0)
  await expect(drawer.getByRole('link', { name: 'Show in Files', exact: true })).toHaveCount(0)
  await expect(drawer).not.toContainText('/LibraryLifecycle/example.pdf')
  const opened = page.waitForEvent('popup')
  await drawer.getByRole('link', { name: 'Open', exact: true }).click()
  const reader = await opened
  const back = reader.getByRole('link', { name: /Back to results/ })
  await expect(back).toBeVisible()
  const destination = new URL((await back.getAttribute('href'))!, reader.url())
  expect(destination.searchParams.get('share')).toBe(grant)
  expect(destination.hash).toMatch(/^#library-result-\d+$/u)
})
