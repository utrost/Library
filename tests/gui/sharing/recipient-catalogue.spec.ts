import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

const fixture = process.env.PW_SHARE_WORKSPACE
  ? JSON.parse(readFileSync(process.env.PW_SHARE_WORKSPACE, 'utf8'))
  : null
test.skip(!fixture, 'Requires the disposable shared catalogue fixture')

const title = 'Zeta tabletop exact title'
const query = '/apps/library/catalogue'
const detail = (grant: number, item: number) => `/apps/library/shares/${grant}/books/${item}/details`

test('finds authorized books and keeps recipient actions private', async ({ page, browser }) => {
  test.setTimeout(90_000)
  const { first, second, other, target, epub, private: privateId } = fixture
  const get = async (path: string) => {
    const response = await page.request.get(path)
    expect(response.status(), path).toBe(200)
    return response.json()
  }
  await login(page, requiredEnvironment('PW_RECIPIENT_USER'), requiredEnvironment('PW_RECIPIENT_PASSWORD'))
  await page.goto('/apps/library/?home=1')
  await expect(page.getByRole('link', { name: /Second shared shelf/ }).first()).toBeVisible()
  await page.goto('/apps/library/?shelves=1')
  await expect(page.getByRole('link', { name: /Second shared shelf/ }).first()).toBeVisible()
  const shelf = page.getByRole('link', { name: /Lifecycle fixture/ }).first()
  await expect(shelf).toContainText('Shared read-only by library-smoke')
  await page.getByRole('button', { name: 'Expand Lifecycle fixture' }).click()
  await expect(page.getByRole('link', { name: /Campaigns/ }).first()).toHaveAttribute('href', /sharedFolder=Campaigns/)
  await shelf.click()
  await expect(page.getByRole('heading', { name: 'Lifecycle fixture' })).toBeVisible()
  await expect(page.getByRole('button', { name: /(?:Folder|Shelf|Catalogue) actions/ })).toHaveCount(0)

  const matches = await get(`${query}?q=${encodeURIComponent(title)}&share=${first}`)
  expect(matches.items.map((row: { id: number }) => row.id)).toEqual([target])
  expect(matches.cataloguePagination.total).toBe(1)
  expect((await get(`${query}?share=${first}&q=Missing+publication+name`)).cataloguePagination).toMatchObject({ total: 0, nextUrl: '' })
  expect((await get(`${query}?q=Planescape`)).items[0].id).toBe(target)
  expect((await get(`${query}?share=${second}&q=Planescape`)).items).toEqual([])
  expect((await get(`${query}?q=Zeta+owner+private`)).items).toEqual([])
  expect((await get(`${query}?share=${first}&sharedFolder=Campaigns&limit=2`)).items).toHaveLength(2)
  const firstPage = await get(`${query}?share=${first}&q=Campaign&limit=2`)
  const next = new URL(firstPage.cataloguePagination.nextUrl, page.url())
  const nextPage = await get(query + next.search)
  expect(nextPage.items.map((row: { id: number }) => row.id)).not.toContain(firstPage.items[0].id)
  const previous = new URL(nextPage.cataloguePagination.previousUrl, page.url())
  expect((await get(query + previous.search)).items.map((row: { id: number }) => row.id)).toEqual(firstPage.items.map((row: { id: number }) => row.id))

  const unified = await page.request.get('/ocs/v2.php/search/providers/library-books/search?term=Planescape&format=json', { headers: { 'OCS-APIRequest': 'true' } })
  expect(unified.status()).toBe(200)
  expect((await unified.json()).ocs.data.entries[0].resourceUrl).toContain(`grant=${first}`)
  expect((await page.request.get(detail(second, target))).status()).toBe(404)
  expect((await page.request.get(detail(first, privateId))).status()).toBe(404)

  const titleSuggestions = async (grant: number) => {
    const { titles } = await get(`${query}/title-suggestions?titleSearch=Zeta&share=${grant}`)
    return titles.map((row: { id: number }) => row.id)
  }
  expect(await titleSuggestions(first)).toContain(target)
  expect(await titleSuggestions(first)).not.toContain(privateId)
  expect(await titleSuggestions(second)).not.toContain(target)

  const suggestCorrection = async (term: string, grant: number) => {
    const params = new URLSearchParams({ titleSearch: term, correction: '1', share: String(grant) })
    return (await get(`${query}/title-suggestions?${params}`)).correction
  }
  expect(await suggestCorrection('Zeta tabletop exct title', first)).toBe(title)
  expect(await suggestCorrection('Zeta tabletop exct title', second)).toBe('')
  expect(await suggestCorrection('Zeta owner privte', first)).toBe('')
  const excerpt = (await get(`${query}?q=Planescape&share=${first}`)).items[0].searchExcerpt
  expect(excerpt).toContainEqual({ text: 'Planescape', match: true })
  const filename = (await get(`${query}?q=late-match.pdf&share=${first}`)).items.find((book: { id: number }) => book.id === target)
  expect(filename?.searchExcerpt ?? []).toEqual([])

  await page.goto('/apps/library/?' + new URLSearchParams({ q: 'Planescape', share: String(first) }))
  await page.getByRole('button', { name: `Quick view: ${title}` }).click()
  const drawer = page.locator('#app-sidebar-vue')
  const location = drawer.locator('.library-drawer-location')
  await expect(location.getByRole('link')).toContainText('/Campaigns/late-match.pdf')
  await expect(drawer.getByRole('button', { name: 'Metadata', exact: true })).toHaveCount(0)
  await expect(drawer.getByRole('button', { name: 'Find book details', exact: true })).toHaveCount(0)
  await page.keyboard.press('Escape')

  const search = page.getByRole('combobox', { name: 'Search books' })
  await search.fill(title)
  await page.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(page.getByRole('link', { name: title, exact: true })).toBeVisible()
  await page.getByRole('link', { name: title, exact: true }).click()
  await expect(page.getByRole('heading', { name: title })).toBeVisible()
  await expect(page.getByText('A rare Planescape sourcebook used to verify shared search.')).toBeVisible()
  await expect(page.getByRole('link', { name: 'Back to results' })).toHaveAttribute('href', new RegExp(`share=${first}`))
  await expect(page.getByRole('button', { name: 'Edit details' })).toHaveCount(0)
  const favorite = page.getByRole('button', { name: 'Favorite' })
  if ((await favorite.getAttribute('aria-pressed')) !== 'true') await favorite.click()
  await expect(page.getByRole('button', { name: 'Favorite' })).toHaveAttribute('aria-pressed', 'true')
  await page.getByRole('combobox', { name: 'Reading status' }).selectOption('reading')
  await expect.poll(async () => (await get(detail(first, target))).item.workflowStatus).toBe('reading')

  const token = await page.evaluate(() => (window as any).OC.requestToken as string)
  expect(token).toBeTruthy()
  const post = (url: string, data: object) => page.request.post(url, {
    headers: { requesttoken: token!, Accept: 'application/json' }, data, maxRedirects: 0,
  })
  const notesUrl = `/apps/library/api/curation/books/${target}/notes`
  const before = (await (await post(notesUrl, { grant: first })).json()).notes.length
  const note = await post(notesUrl, { action: 'create', grant: first })
  expect(note.status()).toBe(200)
  expect((await note.json()).notes).toHaveLength(before + 1)
  const personalList = await post('/apps/library/api/lists', { name: `My shared reading ${Date.now()}` })
  expect(personalList.status()).toBe(200)
  const created = (await personalList.json()).list
  const entry = await post(`/apps/library/api/lists/${created.id}/actions`, { action: 'add', revision: created.revision, itemIds: [target] })
  expect(entry.status()).toBe(200)
  const listed = await get(`/apps/library/api/lists/${created.id}`)
  expect(listed.entries[0].book.detailsUrl).toContain(`grant=${first}`)
  expect((await post(`/apps/library/shares/${second}/books/${target}/preference`, { starred: '1' })).status()).toBe(404)
  const open = await page.request.get(`/apps/library/shares/${first}/books/${target}/open`, { maxRedirects: 0 })
  expect([302, 303]).toContain(open.status())
  expect(open.headers().location).toContain(`grant=${first}`)
  const source = await page.request.get(`/apps/library/shares/${first}/books/${target}/content`, { headers: { Range: 'bytes=0-63' } })
  expect(source.status()).toBe(206)
  expect((await source.body()).subarray(0, 5).toString()).toBe('%PDF-')
  const originalCovers = new Map<number, Buffer>()
  for (const [grant, id] of [[first, target], [second, epub]]) {
    const cover = await page.request.get(`/apps/library/shares/${grant}/books/${id}/cover`)
    expect(cover.status()).toBe(200)
    expect(cover.headers()['content-type'], `shared cover for publication ${id}`).toMatch(/^image\/(jpeg|png|webp)/)
    expect(cover.headers()['cache-control']).toContain('no-store')
    originalCovers.set(id, await cover.body())
  }

  const otherContext = await browser.newContext({ baseURL: new URL(page.url()).origin })
  try {
    const otherPage = await otherContext.newPage()
    await login(otherPage, requiredEnvironment('PW_OTHER_USER'), requiredEnvironment('PW_OTHER_PASSWORD'))
    const independent = await otherPage.request.get(detail(other, target))
    expect(independent.status()).toBe(200)
    expect((await independent.json()).item).toMatchObject({ starred: false, workflowStatus: '' })
    expect((await otherPage.request.get(detail(first, target))).status()).toBe(404)
    const otherToken = await otherPage.evaluate(() => (window as any).OC.requestToken as string)
    const saved = await otherPage.request.post(`/apps/library/shares/${other}/books/${target}/preference`, {
      headers: { requesttoken: otherToken }, data: { workflowStatus: 'finished' },
    })
    expect(saved.status()).toBe(200)
    expect((await (await otherPage.request.get(detail(other, target))).json()).item.workflowStatus).toBe('finished')
    expect((await get(detail(first, target))).item.workflowStatus).toBe('reading')
    const ownerContext = await browser.newContext({ baseURL: new URL(page.url()).origin })
    try {
      const ownerPage = await ownerContext.newPage()
      await login(ownerPage)
      await ownerPage.goto(`/apps/library/?details=${target}`)
      await expect(ownerPage.getByRole('button', { name: 'Edit details' })).toBeVisible()
      const ownerResponse = await ownerPage.request.get(`/apps/library/items/${target}/sidebar`)
      expect(ownerResponse.status()).toBe(200)
      const ownerBook = (await ownerResponse.json()).item
      const attemptedEdit = await post(`/apps/library/items/${target}`, {
        title: 'Forbidden change', metadataAutosave: '1', metadataRevision: ownerBook.metadataRevision,
      })
      expect(attemptedEdit.ok()).toBe(false)
      const attemptedDeletion = await post(`/apps/library/items/${target}/deletion`, { token: 'unavailable' })
      expect([403, 404, 409]).toContain(attemptedDeletion.status())
      for (const id of [target, epub]) {
        const ownerCover = await ownerPage.request.get(`/apps/library/items/${id}/cover`)
        expect(await ownerCover.body()).toEqual(originalCovers.get(id))
      }
      const attemptedCover = await page.request.post(`/apps/library/items/${target}/cover/override`, {
        headers: { requesttoken: token! },
        multipart: { coverOverrideFile: { name: 'replacement.jpg', mimeType: 'image/jpeg', buffer: originalCovers.get(target)! } },
        maxRedirects: 0,
      })
      expect([302, 303, 403, 404]).toContain(attemptedCover.status())
      const unchanged = (await (await ownerPage.request.get(`/apps/library/items/${target}/sidebar`)).json()).item
      expect(unchanged).toMatchObject({ title, metadataRevision: ownerBook.metadataRevision, hasManualCover: false })
      const ownerToken = await ownerPage.evaluate(() => (window as any).OC.requestToken as string)
      const revoked = await ownerPage.request.post(`/apps/library/shares/${other}/revoke`, {
        form: { requesttoken: ownerToken }, maxRedirects: 0,
      })
      expect([302, 303]).toContain(revoked.status())
      for (const suffix of ['details', 'cover', 'content']) {
        const denied = await otherPage.request.get(`/apps/library/shares/${other}/books/${target}/${suffix}`)
        expect(denied.status()).toBe(404)
      }
      expect((await otherPage.request.get(`${query}?q=Planescape`)).status()).toBe(200)
      expect((await (await otherPage.request.get(`${query}?q=Planescape`)).json()).items).toEqual([])
      expect((await get(detail(first, target))).item.starred).toBe(true)
    } finally { await ownerContext.close() }
  } finally { await otherContext.close() }
})

test('keeps the standard shared action bar usable at phone width @mobile', async ({ page }) => {
  await login(page, requiredEnvironment('PW_RECIPIENT_USER'), requiredEnvironment('PW_RECIPIENT_PASSWORD'))
  await page.goto(`/apps/library/?details=${fixture.target}&grant=${fixture.first}`)
  const actions = page.locator('.library-full-details-actions')
  await expect(actions.getByRole('button', { name: 'Find book details' })).toHaveCount(0)
  await expect(page.locator('.library-metadata-lookup')).toHaveCount(0)
  await expect(actions.getByRole('link', { name: 'Download source' })).toBeVisible()
  for (const action of await actions.getByRole('link').all()) {
    await action.click({ trial: true })
    await action.focus()
    await expect(action).toBeFocused()
  }
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)
})

test('combines owned and shared books and keeps editing scoped to owned selections', async ({ page }) => {
  test.skip(process.env.PW_SHARE_WORKSPACE_MIXED !== '1', 'Run after adding an owned shelf to the recipient')
  await login(page, requiredEnvironment('PW_RECIPIENT_USER'), requiredEnvironment('PW_RECIPIENT_PASSWORD'))
  const mixed = await page.request.get(`${query}?sort=recent&limit=10`)
  expect(mixed.status()).toBe(200)
  const items = (await mixed.json()).items
  expect(items.some((item: { shared?: boolean }) => item.shared)).toBe(true)
  expect(items.some((item: { shared?: boolean }) => !item.shared)).toBe(true)
  const ownedItem = items.find((item: { shared?: boolean }) => !item.shared)
  await page.goto('/apps/library/?sort=recent&limit=10')
  const owned = page.locator('.library-cover-card').filter({ has: page.locator(`a[href*="details=${ownedItem.id}"]`) })
  await expect(owned).toBeVisible()
  await owned.getByRole('checkbox').check()
  const shared = page.locator('.library-cover-card').filter({ hasText: title })
  await expect(shared).toBeVisible()
  await shared.getByRole('checkbox').check()
  await expect(page.getByText('Remove shared books from the selection to edit your own publications.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Organise selected books' })).toHaveCount(0)
})

test('offers a second Files shelf after the recipient accepts it', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-chromium' || process.env.PW_SHARE_WORKSPACE_MIXED === '1')
  const container = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
  const change = (stage: string) => JSON.parse(execFileSync('docker', [
    'exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', container,
    'php', '/tmp/library-sharing-lifecycle-fixture.php', 'eligibility-' + stage,
  ], { encoding: 'utf8' }))
  const { first, second } = change('seed')
  await login(page)
  await page.goto('/apps/library/shares')
  const shelf = page.getByRole('combobox', { name: 'Shelf', exact: true })
  const review = page.getByRole('button', { name: 'Review sharing' })
  await expect(shelf).toBeDisabled()
  await page.getByRole('combobox', { name: 'Nextcloud user' }).fill('library-recipient')
  await page.getByRole('option', { name: /library-recipient/ }).click()
  await expect(shelf).toHaveValue(String(first))
  await expect(shelf.locator(`option[value="${second}"]`)).toHaveJSProperty('disabled', true)
  await expect(page.getByText('Share this folder with the user in Nextcloud Files using Can view, then ask them to accept it.', { exact: false }).last()).toBeVisible()
  expect(change('invite').status[second]).toBe('files_acceptance_pending')
  await page.getByRole('button', { name: 'Recheck Files access' }).click()
  await expect(page.getByText('Ask the recipient to accept the pending folder invitation', { exact: false }).last()).toBeVisible()
  expect(change('accept').status[second]).toBe('eligible')
  await page.getByRole('button', { name: 'Recheck Files access' }).click()
  await expect(shelf.locator(`option[value="${second}"]`)).toHaveJSProperty('disabled', false)
  await shelf.selectOption(String(second))
  await review.click()
  await expect(page.getByRole('heading', { name: 'Review read-only sharing' })).toBeVisible()
  expect(change('write').status[second]).toBe('recipient_has_writable_access')
})
