import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { expect, test, type Page } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

const fixturePath = process.env.PW_PUBLISHER_FIXTURE
test.skip(!fixturePath, 'Requires the disposable publisher merge fixture')
const password = 'Publisher-merge-fixture-2026'

function fixtureCommand(...args: string[]) {
  const instance = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
  expect(execFileSync('docker', ['inspect', '--format', '{{index .Config.Labels "library.disposable"}}', instance], { encoding: 'utf8' }).trim()).toBe('personal-lists')
  return execFileSync('docker', ['exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', instance,
    'php', '/tmp/library-publisher-merge.php', ...args], { encoding: 'utf8', timeout: 45_000 })
}

async function control(page: Page, name: string) {
  await page.getByRole('button', { name, exact: true }).click()
  const pending = page.waitForResponse(response => response.url().endsWith('/control'))
  await page.getByRole('dialog').getByRole('button', { name, exact: true }).click()
  return pending
}

test('reviews exact publisher credits and conditionally undoes an account-wide merge', { tag: '@dedicated-fixture' }, async ({ page, browser }) => {
  test.setTimeout(120_000)
  const { target, sources, books } = JSON.parse(readFileSync(fixturePath!, 'utf8'))
  await login(page, 'library-publisher-owner', password)
  await page.goto('/apps/library/?' + new URLSearchParams({ publisher: sources[0] }))
  await expect(page.locator('.library-cover-card')).toHaveCount(1)
  const save = page.locator('.library-save-search')
  await save.locator('summary').click()
  await save.getByRole('textbox', { name: 'Search name' }).fill('Original publisher filter')
  await save.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('publisher') === sources[0])
  await page.goto('/apps/library/?lists=1&savedSearches=1')
  await expect(page.getByRole('link', { name: 'Original publisher filter', exact: true })).toHaveAttribute('href', /publisher=/)
  await page.goto('/apps/library/value-mappings?field=publisher')
  await expect(page.getByRole('heading', { name: 'Saved mappings' })).toBeVisible()
  await page.getByRole('link', { name: 'Merge publishers', exact: true }).click()
  const search = page.getByRole('searchbox', { name: 'Search values (at least three characters)' })
  await search.fill('Fiction Long')
  await page.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(page.getByText(sources[2], { exact: true })).toBeVisible()
  await page.getByRole('link', { name: 'Use as source', exact: true }).click()
  const retired = page.getByRole('textbox', { name: 'Publishers to merge (one exact name per line)' })
  const survivor = page.getByLabel('Publisher to keep')
  await expect(retired).toHaveValue(sources[2])
  const preview = page.getByRole('button', { name: 'Preview publisher merge' })
  await retired.fill([sources[0], sources[0]].join('\n'))
  await survivor.fill(target)
  await preview.click()
  await expect(page.getByRole('alert')).toContainText('different source names')
  await retired.fill(sources[0])
  await survivor.fill(sources[1])
  await preview.click()
  await expect(page.getByRole('alert')).toContainText('mapped to another name')
  await retired.fill(sources.join('\n'))
  await survivor.fill(target)
  const creating = page.waitForResponse(response => response.url().endsWith('/value-mappings/publisher-merge'))
  await preview.click()
  const created = await creating
  expect(created.status()).toBe(303)
  await expect(page).toHaveURL(url => Boolean(url.searchParams.get('curationJob')))
  const job = new URL(page.url()).searchParams.get('curationJob')!
  const form = Object.fromEntries(new URLSearchParams(created.request().postData()!))
  const retry = await page.request.post(created.url(), { form, maxRedirects: 0 })
  expect(new URL(retry.headers().location, page.url()).searchParams.get('curationJob')).toBe(job)
  const review = JSON.parse(fixtureCommand('advance', job, 'review'))
  expect(review.count).toBe(3)
  await expect(page.getByRole('heading', { name: 'Publisher · Ready for review' })).toBeVisible()
  await expect(page.getByText('Ready: 3')).toBeVisible()
  const first = page.getByRole('row').filter({ has: page.locator(`a[href*="details=${books[0]}"]`) })
  await expect(first).toContainText(sources[0])
  await expect(first).toContainText(target)

  const viewer = await browser.newPage()
  try {
    await login(viewer, 'library-publisher-other', password)
    await viewer.goto('/apps/library/')
    const token = await viewer.evaluate(() => (window as any).OC.requestToken)
    const show = await viewer.request.post('/apps/library/api/curation/jobs/' + job, { headers: { requesttoken: token }, data: {} })
    expect(show.status()).toBe(404)
  } finally { await viewer.close() }

  fixtureCommand('drift')
  expect((await control(page, 'Apply reviewed changes')).status()).toBe(409)
  await expect(page.getByRole('alert')).toContainText('The recorded values or matching books changed')
  fixtureCommand('reset')
  expect((await control(page, 'Apply reviewed changes')).status()).toBe(200)
  fixtureCommand('advance', job, 'complete')
  await expect(page.getByText('Books changed: 3')).toBeVisible()
  expect(fixtureCommand('verify', 'complete')).toContain('managed source files verified')
  fixtureCommand('later-edit')
  expect((await control(page, 'Undo')).status()).toBe(200)
  fixtureCommand('advance', job, 'undone')
  await expect(page.getByText('Undo blocked by later changes: 1')).toBeVisible()
  expect(fixtureCommand('verify', 'undone')).toContain('managed source files verified')
})
