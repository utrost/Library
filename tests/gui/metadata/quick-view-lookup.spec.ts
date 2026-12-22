import { test, expect } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { login } from '../fixtures/nextcloud'

test.skip(!process.env.PW_EDITOR_FIXTURE, 'Requires the disposable one-book lookup and cover fixture')

test('reviews and saves provider details and a cover in Quick View', async ({ page }) => {
  const fixture = JSON.parse(readFileSync(process.env.PW_EDITOR_FIXTURE!, 'utf8'))
  const base = `/apps/library/items/${fixture.itemId}`
  const errors: string[] = []
  page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const before = (await (await page.request.get(`${base}/sidebar`)).json()).item
  const getCover = async () => (await page.request.get(`${base}/cover?refresh=1`)).body()
  const originalCover = await getCover()
  let searches = 0
  await page.route(`**${base}/metadata-lookup`, route => {
    searches++
    expect(route.request().postData()).toMatch(/name="provider"\r\n\r\nopenlibrary\r\n/)
    return route.fulfill({ json: { results: [{ editionId: 'OL1M', title: 'Example edition', url: fixture.edition.url }] } })
  })
  await page.route(`**${base}/metadata-lookup/edition`, route => route.fulfill({ json: fixture.edition }))
  await page.route(`**/api/metadata-batches/${fixture.job.id}/books/${fixture.itemId}/cover-preview`, route => route.fulfill({ json: fixture.job }))

  await page.goto(`/apps/library/?q=${encodeURIComponent(before.title)}`)
  await page.getByRole('button', { name: `Quick view: ${before.title}`, exact: true }).click()
  const sidebar = page.locator('.library-native-item-sidebar')
  const trigger = sidebar.getByRole('button', { name: 'Find book details', exact: true })
  const catalogueUrl = page.url()
  await trigger.press('Enter')
  const lookup = sidebar.getByRole('region', { name: 'Find book details', exact: true })
  await expect(lookup.getByRole('heading', { name: 'Find book details' })).toBeFocused()
  expect(searches).toBe(0)
  await page.keyboard.press('Escape')
  await expect(lookup).toHaveCount(0)
  await expect(trigger).toBeFocused()
  await page.setViewportSize({ width: 390, height: 844 })
  await trigger.click()

  await lookup.getByRole('combobox', { name: 'Provider', exact: true }).selectOption('openlibrary')
  await expect(lookup.getByRole('textbox', { name: 'Search title' })).toHaveValue(before.title)
  await lookup.getByRole('button', { name: 'Search Open Library' }).click()
  await lookup.getByRole('button', { name: /Compare edition OL1M/ }).click()
  await lookup.getByRole('checkbox', { name: 'Language', exact: true }).uncheck()
  await lookup.getByRole('checkbox', { name: 'Publisher', exact: true }).check()
  await lookup.getByRole('button', { name: 'Preview cover from Open Library' }).click()
  await expect.poll(() => lookup.getByRole('img', { name: 'Suggested cover' })
    .evaluate((image: HTMLImageElement) => image.complete && image.naturalWidth > 0)).toBe(true)
  await lookup.getByRole('checkbox', { name: 'Use this cover, replacing the current cover if present', exact: true }).check()
  await expect.poll(() => lookup.evaluate(element => element.scrollWidth <= element.clientWidth + 2)).toBe(true)
  expect(await getCover()).toEqual(originalCover)
  await expect(lookup.getByRole('button', { name: /^Add \d+ fields? to draft$/ })).toHaveCount(0)

  await lookup.getByRole('button', { name: 'Save selected details' }).click()
  await expect(sidebar.getByRole('status').filter({ hasText: 'Book details saved' })).toBeVisible()
  await expect(page).toHaveURL(catalogueUrl)
  await lookup.getByRole('button', { name: 'Close', exact: true }).click()
  await expect(trigger).toBeFocused()
  await expect(sidebar.getByRole('link', { name: 'Cover Press', exact: true })).toBeVisible()
  const saved = (await (await page.request.get(`${base}/sidebar`)).json()).item
  expect(saved.fieldSources.publisher).toBe('provider:openlibrary')
  expect(saved.language).toEqual(before.language)
  expect(saved.title).toBe(before.title)
  expect(await getCover()).not.toEqual(originalCover)
  expect(errors).toEqual([])
})
