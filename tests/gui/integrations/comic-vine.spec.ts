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
  for (const [section, provider, label] of [
    ['comicvine', 'comic-vine', 'Personal Comic Vine key'],
    ['googlebooks', 'google-books', 'Google Books API key'],
  ]) {
    const panel = page.locator('#library-' + section + '-key')
    const field = panel.getByLabel(label)
    const submit = async (action: string) => {
      const [, response] = await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/' + provider + '/key')),
        panel.getByRole('button', { name: action }).click(),
      ])
      expect([302, 303]).toContain(response.status())
      await expect(page).toHaveURL(url => url.searchParams.get('providerKey') === 'saved' && url.hash === '#library-' + section + '-key')
    }
    const remove = panel.getByRole('button', { name: 'Remove key' })
    if (await remove.count()) await submit('Remove key')
    for (const action of ['Store key', 'Replace key']) {
      await field.fill(action === 'Store key' ? 'synthetic-personal-a' : 'synthetic-personal-b')
      await submit(action)
      await expect(remove).toBeVisible()
      await expect(field).toHaveValue('')
    }
    await submit('Remove key')
    await expect(panel.getByRole('button', { name: 'Store key' })).toBeVisible()
    await expect(remove).toHaveCount(0)
  }
  const status = await page.evaluate(async (id) => {
    const response = await fetch('/apps/library/items/' + id + '/comic-vine', {
      method: 'POST', headers: {requesttoken: document.head.dataset.requesttoken || '', 'Content-Type': 'application/json'},
      body: JSON.stringify({series:'Meridian'}),
    })
    return response.status
  }, id)
  expect(status).toBe(404)
})
