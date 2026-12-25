import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) {
  test('explains why a zero-book series is protected' + suffix, async ({ page }) => {
    await login(page)
    await page.route('**/apps/library/api/series?*', async route => {
      if (new URL(route.request().url()).searchParams.get('unused') !== '1') return route.continue()
      await route.fulfill({ json: {
        series: [{ id: 501, display_name: 'Series with a missing file', book_count: 0, linked_book_count: 1, canRemove: false }],
        page: 1, hasNext: false, migration: { pending: 0, failed: 0, conflict: 0 },
      } })
    })
    await page.goto('/apps/library/?series=1&seriesUnused=1')
    const row = page.locator('.series-directory-row').filter({ hasText: 'Series with a missing file' })
    await expect(row.getByText('Linked to 1 unavailable book', { exact: true })).toBeVisible()
    await expect(row.getByRole('button', { name: 'Remove unused series' })).toHaveCount(0)
  })

  test('finds and removes unused series from the directory' + suffix, async ({ page }) => {
    await login(page)
    await page.goto('/apps/library/?series=1')
    const requesttoken = await page.locator('#library-vue-root').getAttribute('data-request-token')
    expect(requesttoken).toBeTruthy()
    const base = '/apps/library/api/series'
    const name = `Unused series cleanup fixture ${Date.now()}`
    const create = await page.request.post(base, { headers: { requesttoken: requesttoken! }, data: { name } })
    expect(create.ok()).toBe(true)
    const { series } = await create.json()
    const checkbox = page.getByRole('checkbox', { name: 'Unused series', exact: true })
    const search = page.getByRole('searchbox', { name: 'Search series' })
    const row = page.locator('.series-directory-row').filter({ hasText: name })
    const remove = row.getByRole('button', { name: 'Remove unused series' })
    await expect(checkbox).not.toBeChecked()
    await search.fill(name)
    await search.press('Enter')
    await expect(page).toHaveURL(url => url.searchParams.get('seriesSearch') === name)
    await expect(page.getByText('No matches found.', { exact: true })).toBeVisible()
    await expect(row).toHaveCount(0)
    await checkbox.check()
    await page.getByRole('combobox', { name: 'Sort', exact: true }).selectOption('name_desc')
    await expect(remove).toBeEnabled()
    await checkbox.uncheck()
    await expect(page).toHaveURL(url => !url.searchParams.has('seriesUnused'))
    await expect(row).toHaveCount(0)
    await checkbox.check()
    await expect(remove).toBeEnabled()
    await expect(page).toHaveURL(url => url.searchParams.get('seriesUnused') === '1' && url.searchParams.get('seriesSearch') === name)
    await page.reload()
    await expect(checkbox).toBeChecked()
    await expect(search).toHaveValue(name)
    await remove.click()
    const dialog = page.getByRole('dialog', { name: 'Remove unused series' })
    await expect(dialog).toContainText(name)
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(remove).toBeFocused()
    await remove.click()
    await dialog.getByRole('button', { name: 'Remove unused series' }).click()
    await expect(row).toHaveCount(0)
    await expect(page.getByText('Unused series removed.', { exact: true })).toBeVisible()
    await expect(checkbox).toBeChecked()
    await expect(search).toHaveValue(name)
    expect((await page.request.get(`${base}/${series.id}`)).status()).toBe(404)
  })
}
