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
  const firstPageRun = panel.getByRole('button', { name: /Meridian · 2020/ })
  await expect(firstPageRun).toBeVisible()
  await expect(panel.getByText('Page 1', { exact: true })).toBeVisible()
  await expect(panel.getByRole('link', { name: 'View cover', exact: true })).toHaveAttribute('href', 'https://comicvine.gamespot.com/a/uploads/scale_small/1/1/meridian.jpg')
  await page.route('**/comic-vine', route => route.fulfill({ status: 429, json: { error: 'rate_limited', seconds: 1 } }), { times: 1 })
  const next = panel.getByRole('button', { name: 'Next', exact: true })
  await next.click()
  await expect(panel.getByRole('alert')).toContainText('Try again in 1 seconds.')
  await expect(firstPageRun).toBeVisible()
  await expect(next).toBeEnabled()
  await next.click()
  await expect(panel.getByRole('button', { name: /Meridian · 2024/ })).toBeVisible()
  await expect(panel.getByText('Page 2', { exact: true })).toBeVisible()
  await expect(next).toBeDisabled()
  await panel.getByRole('button', { name: 'Previous', exact: true }).click()
  await panel.getByRole('button', { name: /Meridian · 1970/ }).click()
  await expect(panel.getByText('Choose an issue to compare.')).toBeVisible()
  await expect(panel.getByRole('button', { name: /#1\/2 · Unnamed issue/ })).toBeVisible()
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
  await toggle.click()
  await panel.getByLabel('Series', { exact: true }).fill('Edited series')
  await panel.getByLabel('Issue number').fill('24')
  await toggle.click()
  await toggle.click()
  await expect(panel.getByLabel('Series', { exact: true })).toHaveValue('Edited series')
  await expect(panel.getByLabel('Issue number')).toHaveValue('24')
  expect(calls).toBe(5)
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

test('Provider limits and test results stay in their row', async ({ page }) => {
  test.skip(!process.env.PW_COMIC_VINE_ITEM, 'Requires the disposable provider fixture')
  await login(page)
  await page.goto('/settings/admin/library')
  const rows = page.locator('.library-usage-table tbody tr')
  await expect(rows).toHaveCount(5)
  const google = rows.filter({ has: page.getByRole('rowheader', { name: /Google Books/ }) })
  const comic = rows.filter({ has: page.getByRole('rowheader', { name: /Comic Vine/ }) })
  await expect(google.getByRole('spinbutton')).toHaveValue('1000')
  await expect(comic.getByRole('spinbutton')).toHaveValue('200')
  await expect(comic).toContainText('Per rolling hour')
  const url = page.url()
  await google.getByRole('spinbutton').fill('87')
  await google.getByRole('button').click()
  await expect(google.getByRole('status')).toHaveText('Add your API key in Personal settings → Library.')
  expect(page.url()).toBe(url)
  await expect(google.getByRole('spinbutton')).toHaveValue('87')

  let release = () => {}
  const pending = new Promise<void>(resolve => { release = resolve })
  await page.route('**/admin/providers/test', async route => {
    expect(new URLSearchParams(route.request().postData() || '').get('provider')).toBe('comicvine')
    await pending
    await route.fulfill({ json: { ok: true, message: 'Connection succeeded.', used: 7, month: 11 } })
  })
  await comic.getByRole('button').click()
  await expect(comic.getByRole('button')).toBeDisabled()
  await expect(comic.getByRole('status')).toHaveText('Testing…')
  release()
  await expect(comic.getByRole('status')).toHaveText('Connection succeeded.')
  await expect(comic.locator('[data-used]')).toHaveText('7')
  await expect(comic.locator('[data-month]')).toHaveText('11')
  await expect(comic.getByRole('button')).toBeEnabled()
  await comic.getByRole('spinbutton').fill('0')
  await page.getByRole('button', { name: 'Save provider settings' }).click()
  await expect(page.getByText('Metadata provider settings saved.')).toBeVisible()
  await page.reload()
  await expect(comic.getByRole('spinbutton')).toHaveValue('0')
  await expect(google.getByRole('spinbutton')).toHaveValue('87')
  await comic.getByRole('spinbutton').fill('200')
  await google.getByRole('spinbutton').fill('1000')
  await page.getByRole('button', { name: 'Save provider settings' }).click()
  await expect(google.getByRole('spinbutton')).toHaveValue('1000')
  await page.setViewportSize({ width: 390, height: 844 })
  const fits = await comic.evaluate(row => row.getBoundingClientRect().right <= window.innerWidth)
  expect(fits).toBe(true)
})
