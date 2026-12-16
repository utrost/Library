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
    await viewer.goto('/apps/library/?subjects=1&share=' + data.grant)
    const received = viewer.locator('.library-subject-directory')
    await expect(received.getByRole('link', { name: 'Photography', exact: true })).toBeVisible()
    await expect(received.getByText('Private taxonomy marker', { exact: true })).toHaveCount(0)
    await expect(received.getByText('Outside-shelf subject', { exact: true })).toHaveCount(0)
    await expect(received.getByRole('button', { name: 'Manage broader topics' })).toHaveCount(0)
    await received.getByRole('button', { name: 'Toggle subject filter Photography' }).click()
    await received.getByRole('button', { name: 'Toggle subject filter Chemistry' }).click()
    await received.getByRole('link', { name: 'Show publications', exact: true }).first().click()
    await expect(viewer.locator('.library-cover-card')).toHaveCount(1)
    await expect(viewer.getByRole('button', { name: 'Shelf actions' })).toHaveCount(0)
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

test('replacing one subject on checked publications merges a duplicate and supports Undo', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, q: 'Foto und Labor', limit: '50' }))
  for (const id of [data.first, data.second, data.third]) {
    const card = page.locator('.library-cover-card').filter({ has: page.locator(`[id="library-card-title-${id}"]`) })
    await card.getByRole('checkbox', { name: /^Select publication:/ }).check()
  }
  await page.getByRole('button', { name: 'Folder actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.getByRole('radio', { name: '3 books selected' })).toBeChecked()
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
  await page.getByRole('button', { name: 'Folder actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.getByRole('radio', { name: /All matching publications/ })).toBeChecked()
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
  await page.getByRole('button', { name: 'Folder actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.getByRole('radio', { name: /All matching publications/ })).toBeChecked()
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
