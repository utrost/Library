import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test.skip(process.env.PW_CATALOGUE_PHRASE_FIXTURE !== '1', 'Requires the disposable catalogue search fixture')
const folder = '/Catalogue phrase fixture'

test('quoted search verifies a phrase across searchable fields and ranks exact titles first', { tag: '@dedicated-fixture' }, async ({ page }) => {
  await login(page)
  const params = new URLSearchParams({ q: '"do more art"', folder, limit: '2' })
  await page.goto('/apps/library/?' + params)
  const catalogue = page.locator('#library-catalogue')
  const toolbar = catalogue.getByRole('form', { name: 'Catalogue toolbar' })
  const titles = catalogue.locator('.library-cover-title-button')
  const pagination = catalogue.locator('.library-pagination--top')
  await expect(toolbar.getByRole('combobox', { name: 'Sort' })).toHaveValue('relevance')
  await expect(titles).toHaveText(['Do More Art', 'An Atlas of Do More Art'])
  await expect(catalogue.locator('.library-filter-result-summary')).toContainText('of 4 catalogue items')
  await pagination.getByRole('link', { name: 'Next', exact: true }).click()
  await expect(titles).toHaveText(['A Gallery Guide', 'A Studio Manual'])
  await expect(catalogue.getByText('Matched in description', { exact: true })).toBeVisible()
  await expect(catalogue.getByText('Matched in filename', { exact: true })).toBeVisible()

  await toolbar.getByRole('combobox', { name: 'Sort' }).selectOption('title')
  await expect(page).toHaveURL(url => url.searchParams.get('sort') === 'title')
  await expect(titles.first()).toHaveText('A Gallery Guide')
  await page.reload()
  await expect(toolbar.getByRole('combobox', { name: 'Sort' })).toHaveValue('title')
  await expect(titles.first()).toHaveText('A Gallery Guide')
})

test('broadening a zero-result phrase preserves the catalogue filters', { tag: '@dedicated-fixture' }, async ({ page }) => {
  await login(page)
  const params = new URLSearchParams({ folder, format: 'pdf' })
  await page.goto('/apps/library/?' + params)
  const catalogue = page.locator('#library-catalogue')
  const search = catalogue.getByRole('search')
  await search.getByRole('searchbox').fill('"do art more"')
  await search.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(catalogue.getByRole('heading', { name: 'No items match these filters' })).toBeVisible()
  await catalogue.getByRole('button', { name: 'Broaden search', exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('q') === 'do art more'
    && url.searchParams.get('folder') === folder && url.searchParams.get('format') === 'pdf')
  await expect(catalogue.locator('.library-cover-card')).toHaveCount(6)
  await expect(catalogue.getByRole('form', { name: 'Catalogue toolbar' }).getByRole('combobox', { name: 'Sort' })).toHaveValue('relevance')
})
