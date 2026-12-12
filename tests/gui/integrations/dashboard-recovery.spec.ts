import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) test('Dashboard retains books on transient failures and clears them after authorization changes' + suffix, { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.skip(process.env.PW_DASHBOARD_FIXTURE !== '1', 'Requires an account with the Library Dashboard widget and a To-read book')
  await login(page)
  const endpoint = '**/ocs/v2.php/apps/dashboard/api/v1/widget-items?*widgets*library*'
  let response = 'live'
  let calls = 0
  await page.route(endpoint, async route => {
    calls++
    if (response === 'live') return route.continue()
    if (response === 'forbidden') return route.fulfill({ status: 403 })
    if (response === 'empty') return route.fulfill({ json: { ocs: { data: { library: [] } } } })
    if (response === 'malformed') return route.fulfill({ json: { ocs: { data: { anotherWidget: [] } } } })
    await route.fulfill({ status: 503 })
  })
  await page.goto('/apps/dashboard/')
  const widget = page.locator('.library-dashboard-books').locator('..')
  const refresh = widget.getByRole('button', { name: 'Refresh' })
  const books = widget.locator('.library-dashboard-books')
  await expect(books.getByRole('link').first()).toBeVisible()
  const href = await books.getByRole('link').first().getAttribute('href')
  const title = await books.getByRole('link').first().innerText()
  await expect(widget.getByRole('link', { name: 'Open Library' })).toBeVisible()

  for (const failed of ['network', 'malformed']) {
    response = failed
    await refresh.press('Enter')
    await expect(widget.getByRole('status')).toHaveText('Could not load books. Use Refresh to try again.')
    await expect(widget.getByRole('status')).toMatchAriaSnapshot('- status: Could not load books. Use Refresh to try again.')

    await expect(refresh).toBeFocused()
    await expect(books.getByRole('link').first()).toHaveAttribute('href', href!)
    await expect(books.getByRole('link').first()).toHaveText(title, { useInnerText: true })
  }

  response = 'forbidden'
  await refresh.press('Enter')
  await expect(books.getByRole('link')).toHaveCount(0)
  await expect(refresh).toBeFocused()

  response = 'live'
  await refresh.press('Enter')
  await expect(books.getByRole('link').first()).toHaveAttribute('href', href!)
  await expect(widget.getByRole('status')).toBeEmpty()

  response = 'empty'
  await refresh.press('Enter')
  await expect(widget.getByRole('status')).toHaveText('No books in this section yet.')
  await expect(books.getByRole('link')).toHaveCount(0)
  expect(calls).toBe(6)
})
