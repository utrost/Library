import { expandBookMetadata } from '../fixtures/book-details'
import { test, expect } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { login } from '../fixtures/nextcloud'

test.skip(!process.env.PW_LOC_FIXTURE, 'Requires disposable metadata_batch_integration LOC fixture')
async function journey(page, testInfo) {
  const fixtures = JSON.parse(readFileSync(process.env.PW_LOC_FIXTURE!, 'utf8'))
  const fixture = testInfo.project.name === 'mobile-chromium' ? fixtures.mobile : fixtures.desktop
  const errors: string[] = []; page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const base = `/apps/library/items/${fixture.itemId}`
  const read = async () => (await (await page.request.get(`${base}/sidebar`)).json()).item
  const original = await read()
  let searches = 0
  // Synthetic provider search; the prepared server approval and Save/Undo endpoints are real.
  await page.route(`**${base}/metadata-lookup`, route => {
    expect(route.request().postData()).toMatch(/name="provider"\r\n\r\nloc\r\n/)
    searches++
    return route.fulfill({ json: { provider: 'Library of Congress', results: [{ provider: 'Library of Congress', editionId: '2025000001', title: 'LOC fixture book', url: 'https://lccn.loc.gov/2025000001', authors: ['Example Writer'], isbn: [], languages: ['ger'], match: 'title_author' }] } })
  })
  await page.route(`**${base}/metadata-lookup/edition`, route => route.fulfill({ json: fixture.edition }))
  await page.goto(`/apps/library/?details=${fixture.itemId}`)
  await page.getByRole('button', { name: 'Find book details', exact: true }).click()
  const lookup = page.locator('.library-metadata-lookup')
  await lookup.getByRole('combobox', { name: 'Provider', exact: true }).selectOption('loc')
  expect(searches).toBe(0)
  await lookup.getByRole('button', { name: 'Search Library of Congress', exact: true }).click()
  await lookup.getByRole('button', { name: /Compare edition 2025000001/ }).click()
  await expect(lookup.getByRole('link', { name: 'View source at Library of Congress' })).toHaveAttribute('href', 'https://lccn.loc.gov/2025000001')
  await expect(lookup.getByRole('button', { name: 'Preview cover from Open Library' })).toHaveCount(0)
  await lookup.getByRole('link', { name: 'View source at Library of Congress' }).scrollIntoViewIfNeeded()
  await page.screenshot({ path: testInfo.outputPath('loc-comparison.png') })
  await expect(lookup.getByRole('checkbox', { name: 'Publisher', exact: true })).toBeChecked()
  await expect(lookup.getByRole('button', { name: 'Compare edition 2025000001: LOC fixture book' })).toBeHidden()
  await lookup.getByRole('button', { name: 'Back to results', exact: true }).click()
  const comparisonButton = lookup.getByRole('button', { name: /Compare edition 2025000001/ })
  await expect(comparisonButton).toBeFocused()
  await comparisonButton.click()
  expect(searches).toBe(1)
  await page.getByRole('button', { name: 'Edit details', exact: true }).click()
  await page.getByRole('textbox', { name: 'Title', exact: true }).fill('Unrelated draft title')
  await expect(lookup.getByRole('button', { name: /^(Save to catalogue|Save selected details)$/ })).toHaveCount(0)
  await lookup.getByRole('button', { name: /^Add \d+ fields? to draft$/ }).click()
  await page.getByRole('button', { name: 'Discard changes', exact: true }).click()
  await expect.poll(async () => (await read()).publisher).toBe('')
  await page.getByRole('button', { name: 'View details', exact: true }).click()
  const detailsUrl = page.url()
  await lookup.getByRole('checkbox', { name: 'Publisher', exact: true }).check()
  await lookup.getByRole('checkbox', { name: 'Title', exact: true }).check()
  const writeFile = testInfo.project.name === 'mobile-chromium'
  const response = page.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith(original.updateUrl))
  await lookup.getByLabel('Also write approved metadata to eligible files').setChecked(writeFile)
  await lookup.getByRole('button', { name: 'Save metadata', exact: true }).click()
  const saved = await response
  expect(saved.ok()).toBe(true)
  const receipt = await saved.json()
  const request = saved.request()
  const repeated = await page.request.post(request.url(), {
    headers: { 'content-type': request.headers()['content-type'] },
    data: request.postDataBuffer()!,
  })
  expect(repeated.status()).toBe(200)
  expect(await repeated.json()).toEqual(receipt)
  expect(saved.request().postData()).toContain(`name="saveDestination"\r\n\r\n${writeFile ? 'file' : 'catalogue'}\r\n`)
  await expect(lookup.getByRole('status').filter({ hasText: /^Book details saved/ })).toBeFocused()
  await expect(page).toHaveURL(detailsUrl)
  await expect(page.locator('.library-full-details-savebar').getByRole('button', { name: 'Save metadata', exact: true })).toHaveCount(0)
  const after = await read()
  expect(after.fieldSources.publisher).toBe('provider:loc')
  expect(after.title).toBe('LoC reviewed title')
  expect(after.cachedPath).toBe(original.cachedPath)
  if (writeFile) {
    expect((await saved.json()).fileSyncStatus).toBe('queued')
    await expect(lookup.getByText('Book details saved. The file update is queued.', { exact: true })).toBeVisible()
  }
  await expandBookMetadata(page)
  const activity = page.locator('details').filter({ has: page.locator(':scope > summary', { hasText: /^Change history$/ }) })
  await activity.locator(':scope > summary').click()
  const history = activity.locator('details').filter({ has: page.locator(':scope > summary', { hasText: /^Lookup change history$/ }) })
  await history.locator(':scope > summary').click()
  await expect(history.getByRole('link', { name: 'Library of Congress', exact: true }).first()).toHaveAttribute('href', 'https://lccn.loc.gov/2025000001')
  await history.getByRole('link', { name: 'Library of Congress', exact: true }).first().scrollIntoViewIfNeeded()
  await page.screenshot({ path: testInfo.outputPath('loc-receipt.png') })
  await history.getByRole('button', { name: 'Undo catalogue edit', exact: true }).click()
  await expect(history.getByText('Undone', { exact: true }).first()).toBeVisible()
  await expect.poll(async () => (await (await page.request.get(`${base}/sidebar`)).json()).item.publisher).toBe('')
  expect(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1)).toBe(false)
  expect(errors).toEqual([])
}
test('LOC comparison, staged draft, direct save and source-labelled Undo', async ({ page }, testInfo) => journey(page, testInfo))
test('LOC review wraps on mobile @mobile', async ({ page }, testInfo) => journey(page, testInfo))
