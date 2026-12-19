import { expect, test, type Page, type TestInfo } from '@playwright/test'
import { login, openLibrary, attachCheckpoint, requiredEnvironment, collectBrowserFailures, assertKnownNextcloudLoginFailuresAndClear } from '../fixtures/nextcloud'

async function catalogueJourney(page: Page, info: TestInfo) {
  const failures = collectBrowserFailures(page)
  await login(page)
  assertKnownNextcloudLoginFailuresAndClear(failures)
  let largerCoverRequests = 0
  let coverAvailable = true
  await page.route(url => url.pathname.endsWith('/cover') && url.searchParams.get('large') === '1', async route => {
    largerCoverRequests++
    if (!coverAvailable) {
      await route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg"/>' })
      return
    }
    await route.fulfill({
      contentType: 'image/png',
      body: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGOQsMgAAAEkALlX8wrhAAAAAElFTkSuQmCC', 'base64'),
    })
  })
  await openLibrary(page)
  const search = page.locator('.library-catalogue-search')
  await expect(search).toBeVisible()
  expect(await search.locator('input[type=search]').evaluate(el => el.getBoundingClientRect().right <= innerWidth)).toBe(true)
  await search.getByRole('combobox', { name: 'Search books' }).fill(requiredEnvironment('PW_SEARCH_TITLE'))
  await search.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(page).toHaveURL(/q=/)
  await expect(page.locator('#library-catalogue')).toHaveAttribute('aria-busy', 'false')
  const filtered = page.url()
  const card = page.locator('.library-cover-card').first()
  const cover = card.getByRole('button', { name: /^Enlarge cover for / })
  const preview = page.locator('.library-cover-dialog')
  expect(largerCoverRequests).toBe(0)
  await cover.click()
  await expect(preview).toBeVisible()
  await expect(page).toHaveURL(filtered)
  await expect(preview.getByRole('img')).toBeVisible()
  expect(largerCoverRequests).toBe(1)
  await preview.getByRole('button', { name: 'Actual size' }).click()
  await expect(preview.getByRole('button', { name: 'Fit to screen' })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(preview).toBeHidden()
  await expect(cover).toBeFocused()

  await expect(card.locator('.library-cover-title-button')).toHaveAttribute('href', /details=/)
  await card.locator('.library-cover-title-button').click()
  const details = page.locator('.library-full-details')
  await expect(details).toBeVisible()
  await details.getByRole('button', { name: /^Enlarge cover for / }).click()
  await expect(preview.getByRole('img')).toBeVisible()
  await preview.getByRole('button', { name: 'Close', exact: true }).click()
  await expect(preview).toBeHidden()
  await page.locator('.library-full-details-back').click()
  await expect(page).toHaveURL(filtered)
  await card.locator('.library-quick-view').click()
  const sidebar = page.locator('#app-sidebar-vue')
  await expect(sidebar).toBeVisible()
  const sidebarCover = sidebar.getByRole('button', { name: /^Enlarge cover for / })
  coverAvailable = false
  await sidebarCover.click()
  await expect(preview.getByRole('status')).toHaveText('Cover preview unavailable')
  await page.keyboard.press('Escape')
  await expect(preview).toBeHidden()
  await expect(sidebarCover).toBeFocused()
  await expect(sidebar).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(page.locator('#app-sidebar-vue')).toBeHidden()
  await attachCheckpoint(page, info, 'consistent-catalogue-search-and-links')
  await page.goto('/apps/library/?home=1')
  const covers = page.locator('.personal-home article img')
  await expect(covers.first()).toBeVisible()
  await expect(covers.first()).toHaveCSS('opacity', '1')
  await expect.poll(() => covers.first().evaluate(image => (image as HTMLImageElement).naturalWidth)).toBeGreaterThan(0)
  coverAvailable = true
  await covers.first().click()
  await expect(preview.getByRole('img')).toBeVisible()
  await preview.getByRole('button', { name: 'Close', exact: true }).click()
  await attachCheckpoint(page, info, 'home-visible-covers')
  failures.assertNone()
}
test('consistent search, cover links and Home covers @ux @smoke', async ({ page }, info) => catalogueJourney(page, info))
test('consistent catalogue controls on mobile @ux @mobile', async ({ page }, info) => catalogueJourney(page, info))

test('reading-list drafts survive cancelled navigation and discard explicitly @ux @smoke', async ({ page }, info) => {
  await login(page)
  await page.goto('/apps/library/?lists=1')
  const panel = page.locator('.library-personal-lists')
  await panel.getByRole('button', { name: 'New list', exact: true }).click()
  const name = panel.getByRole('textbox', { name: 'List name', exact: true })
  await name.fill('Unsaved UI review draft')
  page.once('dialog', dialog => dialog.dismiss())
  await page.getByRole('link', { name: 'All publications', exact: true }).first().click()
  await expect(name).toHaveValue('Unsaved UI review draft')
  await panel.getByRole('button', { name: 'Discard changes', exact: true }).click()
  await expect(name).toHaveCount(0)
  await attachCheckpoint(page, info, 'list-draft-discarded')
})

test('invalid import retains input in the shared shell without applying @ux @import', async ({ page }, info) => {
  await login(page)
  await page.goto('/settings/user/library')
  const portability = page.locator('.library-settings-section-portability')
  await portability.locator('summary').click()
  await portability.locator('textarea[name=metadataJson]').fill('{ invalid input')
  await portability.getByRole('button', { name: 'Preview metadata import' }).click()
  await expect(page.locator('.library-maintenance-shell')).toBeVisible()
  await expect(page.getByRole('alert')).toContainText('not valid JSON')
  await expect(page.locator('textarea[name=metadataJson]')).toHaveValue('{ invalid input')
  await expect(page.getByRole('button', { name: 'Apply this reviewed import' })).toHaveCount(0)
  await expect(page.locator('.library-maintenance-main h1')).toHaveCSS('font-size', '24px')
  await attachCheckpoint(page, info, 'import-error-recovery')
})

test('maintenance entry points render HTML and return to the catalogue @ux @navigation', async ({ page }, info) => {
  await login(page)
  for (const path of ['languages', 'value-mappings']) {
    const response = await page.goto(`/apps/library/${path}`)
    expect(response?.ok()).toBe(true)
    await expect(page.locator('.library-maintenance-shell')).toBeVisible()
    const nav = page.locator('.library-maintenance-navigation-desktop')
    await expect(nav.getByRole('link', { name: 'Favorites', exact: true })).toBeVisible()
    await attachCheckpoint(page, info, `maintenance-${path}`)
    await nav.getByRole('link', { name: 'All publications', exact: true }).click()
    await expect(page.locator('#library-catalogue')).toBeVisible()
  }
})

test('failed author lookup offers Retry without claiming no matches @ux @details', async ({ page }) => {
  await login(page)
  const itemId = Number(requiredEnvironment('PW_ITEM_ID'))
  await page.goto(`/apps/library/?details=${itemId}`)
  await page.getByRole('button', { name: 'Edit details', exact: true }).click()
  await expect(page.locator('.library-identity-panel')).toBeVisible()
  let attempts = 0
  await page.route('**/apps/library/api/authors?*', async route => {
    if (route.request().method() !== 'GET') return route.continue()
    attempts++
    await route.fulfill({ status: attempts === 1 ? 503 : 200, contentType: 'application/json', body: JSON.stringify(attempts === 1 ? { error: 'temporary' } : { authors: [], hasNext: false }) })
  })
  await page.getByRole('button', { name: 'Add author', exact: true }).click()
  const picker = page.locator('.library-full-details-author-picker').first()
  await picker.getByRole('combobox').fill('Novel author')
  await expect(picker.getByRole('alert')).toBeVisible()
  await expect(picker.getByText('No matching author. You can create a separate author below.')).toHaveCount(0)
  await expect(picker.getByRole('button', { name: 'Create and add author' })).toHaveCount(0)
  await picker.getByRole('button', { name: 'Retry', exact: true }).click()
  await expect(picker.getByRole('alert')).toHaveCount(0)
  await expect(picker.getByRole('button', { name: 'Create and add author' })).toBeVisible()
  await picker.getByRole('button', { name: 'Cancel', exact: true }).click()
})
