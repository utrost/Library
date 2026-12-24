import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) {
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
    await checkbox.check()
    await search.fill(name)
    await page.getByRole('combobox', { name: 'Sort', exact: true }).selectOption('name_desc')
    const row = page.locator('.series-directory-row').filter({ hasText: name })
    const remove = row.getByRole('button', { name: 'Remove unused series' })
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
