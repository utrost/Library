import { execFileSync } from 'node:child_process'
import { readFileSync, writeFileSync } from 'node:fs'
import { expect, test, type Page } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

const fixturePath = process.env.PW_SUBJECT_FIXTURE
test.skip(!fixturePath, 'Requires the disposable subject upgrade fixture')

function fixture() {
  return JSON.parse(readFileSync(fixturePath!, 'utf8'))
}

function advance(...args: string[]) {
  const instance = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
  expect(execFileSync('docker', ['inspect', '--format', '{{index .Config.Labels "library.disposable"}}', instance], { encoding: 'utf8' }).trim()).toBe('personal-lists')
  return execFileSync('docker', ['exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', instance,
    'php', '/tmp/library-subject-discovery.php', ...args], { encoding: 'utf8', timeout: 120_000 })
}

test('keyboard subject suggestions respect the shared catalogue', { tag: '@dedicated-fixture' }, async ({ page }) => {
  const { grant, second, hidden: privateBook } = fixture()
  await login(page, 'library-subject-recipient', 'Disposable-subject-recipient-2026')
  await page.goto('/apps/library/?share=' + grant)
  const input = page.locator('#library-subject-search')
  const options = page.locator('#library-subject-suggestions').getByRole('option')
  const hidden = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname.endsWith('/subject-suggestions') && url.searchParams.get('subjectSearch') === 'Outside'
  })
  await input.fill('Outside')
  const response = await hidden
  expect(response.ok()).toBe(true)
  expect(new URL(response.url()).searchParams.get('share')).toBe(String(grant))
  expect((await response.json()).subjects).toEqual([])
  await input.fill('Chemi')
  await expect(options).toHaveText(['Chemistry', 'Photographic chemistry'])
  await input.press('ArrowDown')
  await expect(options.nth(1)).toHaveAttribute('aria-selected', 'true')
  await input.press('ArrowUp')
  await expect(options.first()).toHaveAttribute('aria-selected', 'true')
  await input.press('Enter')
  await expect(page).toHaveURL(url => url.searchParams.get('subject') === 'Chemistry' && url.searchParams.get('share') === String(grant))
  const bookIds = () => page.locator('.library-cover-title-button').evaluateAll(links =>
    links.map(link => new URL((link as HTMLAnchorElement).href).searchParams.get('details')))
  await expect.poll(bookIds).toContain(String(second))
  expect(await bookIds()).not.toContain(String(privateBook))
})

test('multiline subject links preserve exact owned and shared results', { tag: '@dedicated-fixture' }, async ({ page, browser }) => {
  const { first, hidden, grant, multilineSubject } = fixture()
  const label = multilineSubject.replace(/\s+/g, ' ')
  const directory = (view: Page) => view.locator('.library-subject-directory')
  async function expectBooks(view: Page, ids: number[]) {
    const titles = view.locator('.library-cover-card .library-cover-title-button')
    await expect(titles).toHaveCount(ids.length)
    expect(await titles.evaluateAll(links => links.map(link =>
      Number(new URL((link as HTMLAnchorElement).href).searchParams.get('details'))))).toEqual(ids)
  }

  await login(page)
  await page.goto('/apps/library/?subjects=1')
  await directory(page).getByRole('link', { name: label, exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('subject') === multilineSubject)
  await expectBooks(page, [first, hidden])

  await page.goto('/apps/library/?subjects=1')
  const row = directory(page).locator('.subject-list li').filter({
    has: page.getByRole('link', { name: label, exact: true }),
  })
  await row.getByRole('button', { name: /^Toggle subject filter / }).click()
  await directory(page).getByRole('button', { name: 'Toggle subject filter Photography', exact: true }).click()
  await directory(page).getByRole('link', { name: 'Show publications', exact: true }).first().click()
  await expectBooks(page, [first])

  const viewer = await browser.newPage()
  try {
    await login(viewer, 'library-subject-recipient', 'Disposable-subject-recipient-2026')
    await viewer.goto('/apps/library/?subjects=1&share=' + grant)
    await directory(viewer).getByRole('link', { name: label, exact: true }).click()
    await expect(viewer).toHaveURL(url => url.searchParams.get('subject') === multilineSubject
      && url.searchParams.get('share') === String(grant))
    await expectBooks(viewer, [first])
  } finally { await viewer.close() }
})

test('existing subjects, combined filters and broader topics follow the catalogue and share permissions', { tag: '@dedicated-fixture' }, async ({ page, browser }) => {
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder }))
  await page.getByRole('link', { name: 'Subjects', exact: true }).click()
  const directory = page.locator('.library-subject-directory')
  await expect(directory.getByRole('link', { name: 'Photography', exact: true })).toBeVisible()
  await expect(directory.getByRole('link', { name: 'Outside-shelf subject', exact: true })).toHaveCount(0)
  await directory.getByRole('button', { name: 'Toggle subject filter Photography' }).click()
  await directory.getByRole('button', { name: 'Toggle subject filter Chemistry' }).click()
  await directory.getByRole('link', { name: 'Show publications', exact: true }).first().click()
  await expect(page.locator('.library-cover-card')).toHaveCount(2)
  await page.getByRole('link', { name: 'Remove filter: Chemistry' }).first().click()
  await expect(page.locator('.library-cover-card')).toHaveCount(4)

  await page.goto('/apps/library/?genres=1')
  await expect(directory.getByRole('link', { name: 'Open curation archives' })).toBeVisible()
  await page.goto('/apps/library/?genreId=' + data.genre)
  await expect(page.locator('.library-cover-card')).toHaveCount(1)
  await expect(page.getByText('Original source genre', { exact: true })).toHaveCount(0)
  await page.goto('/apps/library/?subjects=1&topic=Photographic+chemistry')
  await expect(directory.getByRole('button', { name: 'Photography', exact: true })).toBeVisible()
  await expect(directory.getByRole('button', { name: 'Chemistry', exact: true })).toBeVisible()
  await directory.getByRole('button', { name: 'Manage broader topics' }).click()
  await directory.getByLabel('Narrower subject', { exact: true }).fill('Science')
  await directory.getByLabel('Broader subject', { exact: true }).fill('Photographic chemistry')
  await directory.getByRole('button', { name: 'Add relationship' }).click()
  await expect(directory.getByRole('alert')).toHaveText('This broader topic would create a cycle.')

  const viewer = await browser.newPage()
  try {
    await login(viewer, 'library-subject-recipient', 'Disposable-subject-recipient-2026')
    await viewer.goto('/apps/library/?genres=1&share=' + data.grant)
    const received = viewer.locator('.library-subject-directory')
    await expect(received.getByRole('link', { name: 'Photography', exact: true })).toBeVisible()
    await expect(received.getByText('Private taxonomy marker', { exact: true })).toHaveCount(0)
    await expect(received.getByText('Outside-shelf subject', { exact: true })).toHaveCount(0)
    await expect(received.getByRole('button', { name: 'Manage broader topics' })).toHaveCount(0)
    await expect(received.getByRole('button', { name: /^(Rename subject|Remove recorded subject)/ })).toHaveCount(0)
    await received.getByRole('button', { name: 'Toggle subject filter Photography' }).click()
    await received.getByRole('button', { name: 'Toggle subject filter Chemistry' }).click()
    await received.getByRole('link', { name: 'Show publications', exact: true }).first().click()
    await expect(viewer.locator('.library-cover-card')).toHaveCount(1)
    await expect(viewer.getByRole('button', { name: 'Result actions' })).toHaveCount(0)
    await viewer.locator('.library-cover-card').getByRole('checkbox', { name: /^Select publication:/ }).check()
    await expect(viewer.getByRole('button', { name: 'Selection actions' })).toHaveCount(0)
    await viewer.getByRole('button', { name: 'Add to list…' }).click()
    await viewer.getByRole('combobox', { name: 'Choose a list' }).selectOption('new')
    await viewer.getByRole('textbox', { name: 'List name' }).fill('Shared reading list')
    await viewer.getByRole('button', { name: 'Create list and add 1 publication' }).click()
    await expect(viewer.getByRole('status').filter({ hasText: 'Created Shared reading list' })).toBeVisible()
  } finally { await viewer.close() }
})

test('All publications can filter immediately and reports exact counts and subject pages', { tag: '@dedicated-fixture' }, async ({ page }) => {
  await login(page)
  const hydration = /\/apps\/library\/catalogue\?hydrate=1(?:&|$)/
  const blocked = []
  await page.route(hydration, async route => {
    blocked.push(route.request().url())
    await route.abort()
  })
  await page.goto('/apps/library/')
  const sidebar = page.locator('.library-sidebar-filters')
  const format = sidebar.locator('select[name="format"]')
  const shelf = sidebar.locator('[data-library-filter-group="location"] select')
  await expect(format.locator('option[value="pdf"]')).toHaveCount(1)
  await expect(shelf.locator('option[value="Subject discovery fixture"]')).toHaveCount(1)
  await format.selectOption('pdf')
  await expect(page.locator('.library-filter-result-summary')).toContainText('of 206 catalogue items')
  expect(blocked).toEqual([])

  await page.goto('/apps/library/?subject=Photography&limit=2')
  await expect(page.locator('.library-cover-card')).toHaveCount(2)
  await expect(page.locator('.library-filter-result-summary')).toContainText('of 4 catalogue items')
  const data = fixture()
  const cards = page.locator('.library-cover-card')
  const bookLink = (id: number) => cards.locator(`a.library-cover-title-button[href*="?details=${id}&"]`)
  await expect(bookLink(data.first)).toHaveCount(1)
  await expect(bookLink(data.third)).toHaveCount(1)
  const paging = page.locator('.library-pagination--top')
  await paging.getByRole('link', { name: 'Next', exact: true }).click()
  await expect(cards).toHaveCount(2)
  await expect(bookLink(data.fifth)).toHaveCount(1)
  await expect(bookLink(data.first)).toHaveCount(0)
  await expect(bookLink(data.third)).toHaveCount(0)
})

async function prepareEdit(page: Page) {
  const request = page.waitForResponse(response => response.url().includes('/catalogue/subjects/add') && response.request().method() === 'POST')
  await page.getByRole('button', { name: 'Prepare review' }).click()
  const response = await request
  expect(response.status(), await response.text()).toBe(200)
  const job = await response.json()
  advance('advance', job.id, 'review')
  await expect(page.getByRole('heading', { name: /Ready for review/ })).toBeVisible({ timeout: 12_000 })
  return job
}

async function applyOrUndo(page: Page, id: string, label: string, status: 'complete' | 'undone') {
  await page.getByRole('button', { name: label, exact: true }).click()
  const request = page.waitForResponse(response => response.url().includes('/control') && response.request().method() === 'POST')
  await page.getByRole('dialog').getByRole('button', { name: label, exact: true }).click()
  expect((await request).status()).toBe(200)
  advance('advance', id, status)
  await expect(page.getByRole('heading', { name: new RegExp(status, 'i') })).toBeVisible({ timeout: 12_000 })
}

test('Subjects directory reviews an exact rename and a scoped file write', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  const filters = new URLSearchParams({ subjects: '1', folder: data.folder })
  await page.goto('/apps/library/?' + filters)
  await page.getByRole('button', { name: 'Rename subject Photography', exact: true }).click()
  await expect(page.getByRole('list', { name: 'Active filters' })).toContainText('Foto und Labor')
  await page.getByRole('textbox', { name: 'Replacement subject' }).fill('Chemistry')
  const rename = await prepareEdit(page)
  expect(rename.count).toBe(2)
  await applyOrUndo(page, rename.id, 'Apply reviewed changes', 'complete')
  expect(advance('verify-edit', rename.id, 'complete')).toContain('source bytes verified')
  await expect(page.getByRole('button', { name: 'Review subject changes in files' })).toBeVisible()
  await applyOrUndo(page, rename.id, 'Undo', 'undone')
  expect(advance('verify-edit', rename.id, 'undone')).toContain('source bytes verified')
  await page.getByRole('button', { name: 'Back to Subjects' }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('folder') === data.folder && url.searchParams.get('subjects') === '1')
  await expect(page.getByRole('button', { name: 'Remove recorded subject Science', exact: true })).toHaveCount(0)
  await page.getByRole('button', { name: 'Remove recorded subject ' + data.multilineSubject.replace(/\s+/g, ' '), exact: true }).click()
  const removal = await prepareEdit(page)
  expect(removal.count).toBe(1)
  await applyOrUndo(page, removal.id, 'Apply reviewed changes', 'complete')
  const previewResponse = page.waitForResponse(response => response.url().endsWith('/api/file-sync')
    && response.request().postDataJSON()?.action === 'previewSubjectEdits')
  await page.getByRole('button', { name: 'Review subject changes in files' }).click()
  const preview = await previewResponse
  expect(preview.status(), await preview.text()).toBe(200)
  const { id } = await preview.json()
  const review = JSON.parse(advance('advance-file-review', id))
  expect(review.phase).toBe('review')
  expect(review.rows.map(row => row.item)).toEqual([data.first])
  expect(review.rows[0].destinations[0].after).toEqual({ subjects: ['Darkroom photography', 'Photography'] })
  const fileReview = page.locator('.library-naming')
  const approve = fileReview.getByRole('button', { name: 'Approve writing original files', exact: true })
  await expect(approve).toBeVisible({ timeout: 12_000 })
  const file = review.rows[0].destinations[0]
  await fileReview.getByText(file.name, { exact: true }).last().click()
  await expect(fileReview.getByRole('row', { name: /Subjects.*Darkroom photography/ })).toBeVisible()
  if (review.rows[0].status === 'conflict') {
    await fileReview.getByRole('checkbox', { name: 'Approve changes to ' + file.name }).check()
  }
  async function fileAction(action: string, label: string) {
    const waiting = page.waitForResponse(response => response.url().endsWith('/api/file-sync') && response.request().postDataJSON()?.action === action)
    await fileReview.getByRole('button', { name: label, exact: true }).click()
    expect((await waiting).status()).toBe(200)
    return JSON.parse(advance('advance-file-review', id))
  }
  expect((await fileAction('approve', 'Approve writing original files')).counts.applied).toBe(1)
  const restore = fileReview.getByRole('button', { name: 'Restore original files', exact: true })
  await expect(restore).toBeVisible({ timeout: 12_000 })
  expect((await fileAction('restore', 'Restore original files')).counts.restored).toBe(1)
})

test('replacing one subject on checked publications merges a duplicate and supports Undo', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, q: 'Foto und Labor', limit: '2' }))
  for (const id of [data.first, data.second, data.third]) {
    const card = page.locator('.library-cover-card').filter({ has: page.locator(`[id="library-card-title-${id}"]`) })
    if (!(await card.count())) {
      await page.locator('.library-pagination--top').getByRole('link', { name: 'Next', exact: true }).click()
      await expect(card).toBeVisible()
    }
    await card.getByRole('checkbox', { name: /^Select publication:/ }).check()
  }
  await page.getByRole('button', { name: 'Selection actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.locator('.library-action-scope')).toContainText('3 publications selected')
  const change = page.getByRole('combobox', { name: 'Change', exact: true })
  await expect(change).toHaveValue('add')
  await change.selectOption('replace')
  const replace = page.getByRole('combobox', { name: 'Subject to replace' })
  await replace.fill('Photography')
  await page.getByRole('option', { name: 'Photography', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Prepare review' })).toBeDisabled()
  await page.getByRole('combobox', { name: 'Replacement subject' }).fill('Chemistry')
  await page.getByRole('option', { name: 'Chemistry', exact: true }).click()

  const job = await prepareEdit(page)
  expect(job.count).toBe(3)
  await expect(page.getByText('Ready: 2', { exact: true })).toBeVisible()
  await expect(page.getByText('Unchanged: 1', { exact: true })).toBeVisible()
  const third = page.getByRole('row').filter({ has: page.locator(`a[href*="details=${data.third}"]`) })
  await expect(third).toContainText('Chemistry; Photographic chemistry; Photography')
  await expect(third).toContainText('Chemistry; Photographic chemistry')
  await applyOrUndo(page, job.id, 'Apply reviewed changes', 'complete')
  expect(advance('verify-edit', job.id, 'complete')).toContain('subjects, other metadata, and source bytes verified')
  await applyOrUndo(page, job.id, 'Undo', 'undone')
  expect(advance('verify-edit', job.id, 'undone')).toContain('subjects, other metadata, and source bytes verified')
})

test('removing a recorded subject from matching results leaves aliases and narrower subjects alone', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, subject: 'Photography', limit: '2' }))
  await expect(page.locator('.library-cover-card')).toHaveCount(2)
  await page.getByRole('button', { name: 'Result actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.locator('.library-action-scope')).toContainText('All matching publications')
  await page.getByRole('combobox', { name: 'Change', exact: true }).selectOption('remove')
  await page.getByRole('combobox', { name: 'Subjects to remove' }).fill('Photography')
  await page.getByRole('option', { name: 'Photography', exact: true }).click()

  const job = await prepareEdit(page)
  expect(job.count).toBe(4)
  await expect(page.getByText('Ready: 2', { exact: true })).toBeVisible()
  await expect(page.getByText('Unchanged: 2', { exact: true })).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: 'Fotografie' })).toContainText('Unchanged')
  const first = page.getByRole('row').filter({ has: page.locator(`a[href*="details=${data.first}"]`) })
  await first.getByRole('button', { name: 'Skip', exact: true }).click()
  await expect(first).toContainText('Skipped')
  await applyOrUndo(page, job.id, 'Apply reviewed changes', 'complete')
  expect(advance('verify-edit', job.id, 'complete')).toContain('subjects, other metadata, and source bytes verified')
  await applyOrUndo(page, job.id, 'Undo', 'undone')
  expect(advance('verify-edit', job.id, 'undone')).toContain('subjects, other metadata, and source bytes verified')
})

test('bulk add subjects applies the reviewed results across pages and supports conditional Undo', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(240_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, q: 'Foto und Labor', limit: '50' }))
  await expect(page.locator('.library-cover-card')).toHaveCount(50)
  await page.getByRole('button', { name: 'Result actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.locator('.library-action-scope')).toContainText('All matching publications')
  await expect(page.getByRole('list', { name: 'Active filters' })).toContainText('Foto und Labor')
  await page.getByRole('combobox', { name: 'Search subjects' }).fill('Darkroom photography')
  await page.getByRole('option', { name: 'Darkroom photography', exact: true }).click()
  const creating = page.waitForResponse(response => response.url().includes('/catalogue/subjects/add') && response.request().method() === 'POST')
  await page.getByRole('button', { name: 'Prepare review' }).click()
  const created = await creating
  expect(created.status(), await created.text()).toBe(200)
  const job = await created.json()
  expect(job.count).toBe(205)
  advance('advance', job.id, 'review')
  await expect(page.getByText('Already has these subjects: 1', { exact: true })).toBeVisible({ timeout: 12_000 })
  await expect(page.getByText('Ready: 204', { exact: true })).toBeVisible()
  advance('late-match')
  await page.getByRole('button', { name: 'Apply reviewed changes', exact: true }).click()
  const applying = page.waitForResponse(response => response.url().includes('/control') && response.request().method() === 'POST')
  await page.getByRole('dialog').getByRole('button', { name: 'Apply reviewed changes', exact: true }).click()
  expect((await applying).status()).toBe(200)
  advance('advance', job.id, 'complete')
  await expect(page.getByText('Books changed: 204', { exact: false })).toBeVisible({ timeout: 12_000 })
  const verification = advance('verify-bulk', job.id)
  expect(verification).toContain('conditional Undo verified')
  writeFileSync(fixturePath! + '.verified', verification)
})

test('checked books across pages keep the same actions at phone width and can create a list or prepare subjects', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, q: 'Foto und Labor', limit: '2' }))
  const results = page.getByRole('button', { name: 'Result actions', exact: true })
  await results.focus()
  await results.press('Enter')
  await expect(page.getByRole('menuitem', { name: 'Edit subjects…', exact: true })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(results).toBeFocused()

  const ids = []
  async function check(card) {
    const link = await card.locator('.library-cover-title-button').getAttribute('href')
    ids.push(Number(new URL(link, page.url()).searchParams.get('details')))
    await card.getByRole('checkbox', { name: /^Select publication:/ }).check()
  }
  const cards = page.locator('.library-cover-card')
  await check(cards.first())
  await check(cards.nth(1))
  await page.locator('.library-pagination--top').getByRole('link', { name: 'Next', exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('page') === '2')
  await check(cards.first())
  const actions = page.getByRole('button', { name: 'Selection actions', exact: true })
  await actions.click()
  await expect(page.getByRole('menuitem', { name: 'Find book details', exact: true })).toBeVisible()
  const labels = await page.getByRole('menuitem').allTextContents()
  await page.keyboard.press('Escape')
  await expect(actions).toBeFocused()
  await page.setViewportSize({ width: 390, height: 844 })
  await actions.click()
  await expect(page.getByRole('menuitem')).toHaveText(labels)
  await page.keyboard.press('Escape')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)

  await actions.click()
  await page.getByRole('menuitem', { name: 'PDF OCR', exact: true }).click()
  const ocrRequest = page.waitForResponse(response => response.url().endsWith('/api/ocr-selection'))
  await page.getByRole('button', { name: 'Review selection', exact: true }).click()
  const ocrPreview = await ocrRequest
  expect(ocrPreview.request().postDataJSON()).toEqual({ itemIds: ids })
  expect((await ocrPreview.json()).ids.sort()).toEqual([...ids].sort())
  await expect(page.getByText('Eligible PDFs · 3', { exact: true })).toBeVisible()
  await page.locator('.library-ocr').getByRole('button', { name: 'Close', exact: true }).click()

  await page.getByRole('button', { name: 'Add to list…' }).click()
  const picker = page.locator('#library-selection-list-picker')
  await picker.getByRole('combobox', { name: 'Choose a list' }).selectOption('new')
  await picker.getByRole('textbox', { name: 'List name' }).fill('Across pages')
  const created = page.waitForResponse(response => response.url().endsWith('/api/lists') && response.request().method() === 'POST')
  await picker.getByRole('button', { name: 'Create list and add 3 publications' }).click()
  const listResponse = await created
  expect(listResponse.ok()).toBe(true)
  expect(listResponse.request().postDataJSON().itemIds).toEqual(ids)
  await expect(picker.getByRole('status')).toContainText('Created Across pages and added 3 publications.')
  await picker.getByRole('button', { name: 'Close', exact: true }).click()

  await actions.click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.locator('.library-action-scope')).toContainText('3 publications selected')
  await expect(page.getByRole('combobox', { name: 'Change', exact: true })).toHaveValue('add')
  await page.getByRole('combobox', { name: 'Search subjects' }).fill('Cross-page subject')
  await page.getByRole('button', { name: 'Create subject “Cross-page subject”', exact: true }).click()
  const creating = page.waitForRequest(request => request.url().includes('/catalogue/subjects/add') && request.method() === 'POST')
  const job = await prepareEdit(page)
  expect(job.count).toBe(3)
  expect((await creating).postDataJSON()).toMatchObject({ scope: 'selected', ids, mode: 'add' })
  await expect(page.getByText('Ready: 3', { exact: true })).toBeVisible()
  await page.getByRole('button', { name: 'Back to Library' }).click()
  await expect(actions).toBeFocused()
  await expect(page.getByRole('region', { name: 'Selection', exact: true })).toContainText('3 publications selected')

  await page.goto('/apps/library/?shelves=1')
  const shelfActions = page.getByRole('button', { name: 'Shelf actions for Subject discovery fixture' })
  await shelfActions.click()
  const shelfPreview = page.waitForResponse(response => response.url().endsWith('/api/ocr-selection'))
  await page.getByRole('menuitem', { name: 'Send shelf PDFs needing OCR' }).click()
  const shelfResponse = await shelfPreview
  expect(shelfResponse.ok()).toBe(true)
  expect(shelfResponse.request().postDataJSON()).toMatchObject({ ocrRootId: data.root, ocrQuality: 'needs_ocr' })
  await expect(page.locator('.library-action-scope')).toContainText('Entire shelf · Subject discovery fixture')
  await page.locator('.library-ocr').getByRole('button', { name: 'Close', exact: true }).click()
  await expect(shelfActions).toBeFocused()
})
