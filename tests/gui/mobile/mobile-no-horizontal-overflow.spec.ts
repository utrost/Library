import { expect, test, type Locator, type Page } from '@playwright/test'
import { assertKnownNextcloudLoginFailuresAndClear, collectBrowserFailures, login, openLibrary, requiredEnvironment } from '../fixtures/nextcloud'

async function expectNoHorizontalOverflow(page: Page, scope: Locator): Promise<void> {
  const overflow = await page.evaluate(() => ({
    clientWidth: document.documentElement.clientWidth,
    scrollWidth: document.documentElement.scrollWidth,
  }))
  expect(overflow.scrollWidth, `document width ${overflow.scrollWidth}px exceeded viewport ${overflow.clientWidth}px`).toBeLessThanOrEqual(overflow.clientWidth + 1)

  const escaped = await scope.locator('button, a[href], input, select, .library-cover-card').evaluateAll((elements) => elements
    .filter((element) => {
      const style = window.getComputedStyle(element)
      const rect = element.getBoundingClientRect()
      return style.visibility !== 'hidden' && style.display !== 'none' && rect.width > 0 && rect.height > 0
    })
    .map((element) => {
      const rect = element.getBoundingClientRect()
      return { tag: element.tagName, text: element.getAttribute('aria-label') || element.textContent?.trim().slice(0, 80) || '', left: rect.left, right: rect.right }
    })
    .filter(({ left, right }) => left < -1 || right > document.documentElement.clientWidth + 1))
  expect(escaped, `visible controls outside viewport: ${JSON.stringify(escaped)}`).toEqual([])
}

test('keeps catalogue controls and filtered results within the phone viewport @mobile @layout @css @regression', async ({ page }) => {
  const browserFailures = collectBrowserFailures(page)
  await login(page)
  assertKnownNextcloudLoginFailuresAndClear(browserFailures)
  await openLibrary(page)

  const title = requiredEnvironment('PW_SEARCH_TITLE')
  const catalogue = page.locator('#library-catalogue')
  await expectNoHorizontalOverflow(page, catalogue)

  const panel = catalogue.locator('details[data-library-control="filter"]')
  await panel.locator('summary.library-mobile-filter-trigger').click()
  const form = panel.getByRole('form', { name: 'Mobile catalogue filters' })
  await expect(form).toBeVisible()
  await expectNoHorizontalOverflow(page, catalogue)

  await page.locator('#library-main-search').fill(title)
  const filteredResponse = page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname.endsWith('/apps/library/catalogue') && url.searchParams.get('q') === title
  })
  await page.locator('.library-catalogue-search button[type=submit]').click()
  expect((await filteredResponse).ok()).toBeTruthy()
  await expect(catalogue).toHaveAttribute('aria-busy', 'false')
  const card = catalogue.locator('.library-cover-card').filter({ hasText: title })
  await expect(card).toHaveCount(1)
  await expectNoHorizontalOverflow(page, catalogue)
  browserFailures.assertNone()
})

test('compact phone cards form two columns and open the cover @mobile @layout @css @regression', async ({ page }) => {
  await login(page)
  await openLibrary(page)
  const catalogue = page.locator('#library-catalogue')
  const query = 'Compact card layout fixture'
  const longTitle = 'A field guide to the illustrated manuscripts of the northern coast and their history'
  // Keep the installed app, real publication links and covers. Control only the four displayed examples.
  await page.route('**/apps/library/catalogue?**', async route => {
    const url = new URL(route.request().url())
    if (url.searchParams.get('q') !== query) return route.continue()
    url.searchParams.delete('q')
    url.searchParams.set('limit', '4')
    const response = await route.fetch({ url: url.href })
    expect(response.ok()).toBe(true)
    const result = await response.json()
    expect(result.items).toHaveLength(4)
    result.items[0].title = longTitle
    result.items[1].coverUrl = '/compact-fixture-missing-cover'
    await route.fulfill({ response, json: result })
  })
  await page.route('**/compact-fixture-missing-cover', route => route.fulfill({ status: 404, body: '' }))
  await page.locator('#library-main-search').fill(query)
  await page.locator('.library-catalogue-search button[type=submit]').click()

  const cards = catalogue.locator('.library-cover-gallery--compact .library-cover-card')
  await expect(cards).toHaveCount(4)
  await expect(cards.first().getByRole('link', { name: longTitle })).toBeVisible()
  for (const index of [0, 1, 2, 3]) {
    const card = cards.nth(index)
    await card.scrollIntoViewIfNeeded()
    if (index === 1) await expect(card.getByText('Cover unavailable')).toBeVisible()
    else await expect(card.locator('.library-cover-image--loaded')).toBeVisible()
  }
  await expectNoHorizontalOverflow(page, catalogue)
  const [a, b, c, d] = await cards.evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().toJSON()))
  for (const [left, right] of [[a, b], [c, d]]) {
    expect(Math.abs(left.top - right.top), 'two cards share each row').toBeLessThanOrEqual(1)
    expect(left.right).toBeLessThanOrEqual(right.left)
  }
  expect(Math.max(a.bottom, b.bottom)).toBeLessThanOrEqual(Math.min(c.top, d.top))
  expect(Math.abs(a.left - c.left)).toBeLessThanOrEqual(1)
  expect(Math.abs(b.left - d.left)).toBeLessThanOrEqual(1)

  await cards.first().getByRole('button', { name: 'Enlarge cover for ' + longTitle }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog).toContainText(longTitle)
  await dialog.getByRole('button', { name: 'Close', exact: true }).click()
  await expect(dialog).toBeHidden()
})
