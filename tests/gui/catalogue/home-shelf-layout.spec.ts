import { expect, test, type Locator } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

async function firstRowCount(cards: Locator) {
  return cards.evaluateAll(elements => {
    const top = elements[0].getBoundingClientRect().top
    return elements.filter(el => Math.abs(el.getBoundingClientRect().top - top) < 1).length
  })
}

test('Home shelves reflow with the window and navigation', async ({ page }) => {
  await page.setViewportSize({ width: 3334, height: 1100 })
  await login(page)
  await page.goto('/apps/library/?home=1')
  const recent = page.locator('.personal-home section').filter({ has: page.getByRole('heading', { name: 'Recently added', exact: true }) })
  const cards = recent.locator('article:visible')
  await expect(cards.first()).toBeVisible()
  await expect.poll(() => firstRowCount(cards)).toBeGreaterThan(8)
  const openedAt = await page.evaluate(() => performance.timeOrigin)
  await page.setViewportSize({ width: 1900, height: 1000 })
  const withNavigation = await firstRowCount(cards)
  await page.getByRole('button', { name: 'Close navigation', exact: true }).click()
  await expect.poll(() => firstRowCount(cards)).toBeGreaterThan(withNavigation)
  await page.getByRole('button', { name: 'Open navigation', exact: true }).click()
  await expect.poll(() => firstRowCount(cards)).toBe(withNavigation)

  // A 1280px desktop window at 200% zoom has a 640 CSS-pixel layout viewport.
  for (const width of [640, 390, 320]) {
    await page.setViewportSize({ width, height: 844 })
    await expect(cards).toHaveCount(8)
    const link = cards.first().getByRole('link').first()
    await link.evaluate(title => { title.textContent = 'Averylongunbrokentitle'.repeat(8) })
    await expect(link).toBeInViewport()
    expect(await recent.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true)
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true)
    expect(await link.evaluate(el => el.clientHeight > parseFloat(getComputedStyle(el).lineHeight))).toBe(true)
  }
  expect(await page.evaluate(() => performance.timeOrigin)).toBe(openedAt)
  const cover = cards.first().getByRole('button', { name: /^Enlarge cover for / })
  await cover.click()
  const preview = page.getByRole('dialog')
  await expect(preview).toBeVisible()
  await preview.getByRole('button', { name: 'Close', exact: true }).click()
  await expect(cover).toBeFocused()
  await cards.first().getByRole('link').first().click()
  await expect(page).toHaveURL(/[?&]details=|\/items\/\d+/)
})
