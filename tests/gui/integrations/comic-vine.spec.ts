import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test('Compare an owned comic with a selected Comic Vine run', async ({ page }) => {
  const id = process.env.PW_COMIC_VINE_ITEM
  test.skip(!id, 'Requires the disposable Comic Vine fixture')
  await login(page)
  let calls = 0
  page.on('request', request => {
    if (new URL(request.url()).pathname.endsWith('/comic-vine')) calls++
  })
  await page.goto('/apps/library/?details=' + id)
  const panel = page.locator('.comic-vine')
  const toggle = panel.getByRole('button', { name: 'Look up on Comic Vine' })
  await toggle.click()
  await expect(panel.getByLabel('Series', { exact: true })).toHaveValue('Meridian')
  await expect(panel.getByLabel('Issue number')).toHaveValue('1/2')
  await panel.getByLabel('Series', { exact: true }).fill('Meridian')
  expect(calls).toBe(0)
  await panel.getByRole('button', { name: 'Find series' }).click()
  await expect(panel.getByRole('button', { name: /Meridian · 2020/ })).toBeVisible()
  await panel.getByRole('button', { name: 'Next', exact: true }).click()
  await expect(panel.getByRole('button', { name: /Meridian · 2024/ })).toBeVisible()
  await panel.getByRole('button', { name: 'Previous', exact: true }).click()
  await panel.getByRole('button', { name: /Meridian · 1970/ }).click()
  await expect(panel.getByText('Choose an issue to compare.')).toBeVisible()
  await panel.getByRole('button', { name: /Unnamed issue/ }).click()
  const table = panel.getByRole('table')
  await expect(table.getByRole('row', { name: /Title/ })).toHaveText(/Local issue.*Unnamed issue/)
  await expect(table.getByRole('row', { name: /Issue number/ })).toHaveText(/1\/2.*1\/2/)
  await expect(table.getByRole('row', { name: /Publisher/ })).toHaveText(/Local Press.*Reference Press/)
  await expect(table.getByRole('row', { name: /Cover date/ })).toContainText('1971-11')
  await expect(table.getByRole('row', { name: /In-store date/ })).toContainText('1971-08-08')
  await expect(table.getByRole('link')).toHaveAttribute('href', 'https://comicvine.gamespot.com/meridian/4000-61/')
  await expect(panel.getByRole('link', { name: /Meridian · 1970/ })).toHaveAttribute('href', 'https://comicvine.gamespot.com/meridian/4050-1970/')
  await expect(panel.getByRole('button', { name: /Apply|Save/ })).toHaveCount(0)
  await toggle.click()
  await expect(table).toHaveCount(0)
  expect(calls).toBe(4)
})

test('Manage a personal key and reject lookup of another account’s comic', async ({ page }) => {
  const id = process.env.PW_COMIC_VINE_ITEM
  test.skip(!id, 'Requires the disposable Comic Vine fixture')
  await login(page, 'library-comicvine-other', 'Disposable-comicvine-fixture')
  await page.goto('/settings/user/library')
  const panel = page.locator('#library-comicvine-key')
  const field = panel.getByLabel('Personal Comic Vine key')
  for (const action of ['Store key', 'Replace key']) {
    await field.fill(action === 'Store key' ? 'synthetic-personal-a' : 'synthetic-personal-b')
    await panel.getByRole('button', { name: action }).click()
    await expect(panel.getByRole('button', { name: 'Remove key' })).toBeVisible()
    await expect(field).toHaveValue('')
  }
  const google = page.locator('#library-googlebooks-key')
  const googleField = google.getByLabel('Google Books API key')
  for (const action of ['Store key', 'Replace key']) {
    await googleField.fill(action === 'Store key' ? 'synthetic-google-a' : 'synthetic-google-b')
    await google.getByRole('button', { name: action }).click()
    await expect(google.getByRole('button', { name: 'Remove key' })).toBeVisible()
    await expect(googleField).toHaveValue('')
  }
  await google.getByRole('button', { name: 'Remove key' }).click()
  await expect(google.getByRole('button', { name: 'Store key' })).toBeVisible()
  const status = await page.evaluate(async (id) => {
    const response = await fetch('/apps/library/items/' + id + '/comic-vine', {
      method: 'POST', headers: {requesttoken: document.head.dataset.requesttoken || '', 'Content-Type': 'application/json'},
      body: JSON.stringify({series:'Meridian'}),
    })
    return response.status
  }, id)
  expect(status).toBe(404)
  await panel.getByRole('button', { name: 'Remove key' }).click()
  await expect(panel.getByRole('button', { name: 'Store key' })).toBeVisible()
  await expect(panel.getByRole('button', { name: 'Remove key' })).toHaveCount(0)
})
