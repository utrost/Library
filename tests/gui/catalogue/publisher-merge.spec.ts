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
  // Group a spelling for browsing, then remove it through the saved mapping.
  await page.getByLabel('Source value').fill(sources[0])
  await page.getByLabel('Preferred label').fill('Browsing label')
  await page.getByRole('button', { name: 'Preview affected books' }).click()
  const mapping = page.locator('.library-maintenance-preview')
  await expect(mapping).toContainText('1 book uses this source value.')
  await expect(mapping).toContainText(sources[0])
  await mapping.getByRole('button', { name: 'Save mapping' }).click()
  const saved = page.locator('.library-maintenance-mapping-row').filter({ hasText: 'Browsing label' })
  await saved.getByRole('button', { name: 'Remove mapping' }).click()
  await expect(page.getByRole('status')).toContainText('Mapping removed.')
  await expect(saved).toHaveCount(0)

  await page.getByRole('link', { name: 'Merge publishers', exact: true }).click()
  const preview = page.getByRole('button', { name: 'Review change' })
  const choose = async (label: string, value: string) => {
    await page.getByRole('combobox', { name: label, exact: true }).fill('Fiction')
    await page.getByRole('option', { name: value, exact: true }).click()
  }
  await expect(preview).toBeDisabled()
  await choose('Publishers to merge', sources[0])
  await choose('Publisher to keep', sources[1])
  await preview.click()
  await expect(page.getByRole('alert')).toContainText('mapped to another name')
  await page.getByRole('button', { name: 'Remove ' + sources[1], exact: true }).click()
  await choose('Publisher to keep', target)
  await choose('Publishers to merge', sources[1])
  await choose('Publishers to merge', sources[2])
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
  await expect(page.getByText('Publisher to keep · ' + target, { exact: true })).toBeVisible()
  await expect(page.getByText('Publishers to merge ·', { exact: false })).toContainText(sources[2])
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
  await page.goto('/apps/library/value-mappings?field=publisher&merge=1')
  await page.getByRole('link', { name: 'Recent changes' }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('curationTab') === 'jobs')
})
