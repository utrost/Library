import { expect, test } from '@playwright/test'
import { assertKnownNextcloudLoginFailuresAndClear, attachCheckpoint, collectBrowserFailures, login, openLibrary, requiredEnvironment, requiredPositiveIntegerEnvironment } from '../fixtures/nextcloud'

test('searches for a deterministic publication and opens and closes its details @catalogue @detail @smoke', async ({ page }, testInfo) => {
  const browserFailures = collectBrowserFailures(page)
  await login(page)
  assertKnownNextcloudLoginFailuresAndClear(browserFailures)
  await openLibrary(page)
  const title = requiredEnvironment('PW_SEARCH_TITLE')
  const expectedCards = requiredPositiveIntegerEnvironment('PW_EXPECTED_CARDS')

  const catalogue = page.locator('#library-catalogue')

  const search = page.locator('.library-catalogue-search')
  await page.locator('#library-main-search').fill(title)
  const catalogueResponse = page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname.endsWith('/apps/library/catalogue') && url.searchParams.get('q') === title
  })
  await search.getByRole('button', { name: 'Search', exact: true }).click()
  expect((await catalogueResponse).ok()).toBeTruthy()

  await expect(page).toHaveURL((url) => url.searchParams.get('q') === title)
  await expect(catalogue.locator('.library-cover-card')).toHaveCount(expectedCards)
  const itemWord = expectedCards === 1 ? 'item' : 'items'
  await expect(catalogue.getByRole('status')).toContainText(`Catalogue updated. ${expectedCards} ${itemWord}.`)
  await expect(catalogue.locator('.library-filter-result-summary')).toContainText(`of ${expectedCards} catalogue items`)

  const card = catalogue.locator('.library-cover-card').filter({ hasText: title })
  await expect(card).toHaveCount(1)
  await attachCheckpoint(page, testInfo, 'catalogue-search-results', '#library-catalogue')
  // Quick view opens the drawer; cover/title navigation is checked separately.
  const desktopViewport = page.viewportSize()!
  await page.setViewportSize({ width: 390, height: desktopViewport.height })
  const opener = card.locator('.library-quick-view')
  const sidebarResponse = page.waitForResponse((response) => /\/apps\/library\/items\/\d+\/sidebar$/.test(new URL(response.url()).pathname))
  await opener.click()
  expect((await sidebarResponse).ok()).toBeTruthy()

  await expect(page).toHaveURL((url) => Boolean(url.searchParams.get('item')))
  const sidebar = page.locator('#app-sidebar-vue')
  await expect(sidebar).toBeVisible()
  await expect(sidebar.locator('.app-sidebar__close')).toBeFocused()
  await page.setViewportSize(desktopViewport)
  await expect(sidebar.locator('#library-detail-drawer-heading')).toBeFocused()
  await expect(sidebar.locator('header').getByRole('heading', { name: title })).toBeVisible()
  await expect(sidebar.getByRole('navigation', { name: 'Publication detail sections' })).toBeVisible()
  await expect(sidebar.getByRole('link', { name: 'Open', exact: true })).toBeVisible()
  await attachCheckpoint(page, testInfo, 'catalogue-sidebar')

  await page.keyboard.press('Escape')
  await expect(sidebar).toBeHidden()
  await expect(page).toHaveURL((url) => !url.searchParams.has('item'))
  await expect(opener).toBeFocused()

  const toolbar = page.getByRole('form', { name: 'Catalogue toolbar' })
  const listResponse = page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname.endsWith('/apps/library/catalogue')
      && url.searchParams.get('q') === title
      && url.searchParams.get('view') === 'list'
  })
  await toolbar.getByRole('button', { name: 'List' }).click()
  expect((await listResponse).ok()).toBeTruthy()
  const list = catalogue.getByRole('table', { name: 'Catalogue list' })
  const row = list.locator('.library-catalogue-list-row').filter({ hasText: title })
  await expect(row).toHaveCount(1)
  for (const heading of ['Title', 'Authors', 'Publication date', 'Series', 'Format', 'Shelf']) {
    await expect(list.getByRole('columnheader', { name: heading, exact: true })).toBeVisible()
  }
  const titleButton = row.getByRole('link', { name: title, exact: true })
  await expect(titleButton).toHaveCSS('display', 'block')
  await expect(titleButton).toHaveCSS('white-space', 'normal')
  const thumbnail = row.locator('.library-catalogue-list-cover')
  await expect(thumbnail).toBeVisible()
  const coverImage = thumbnail.locator('img')
  await expect(coverImage).toBeVisible()
  await expect.poll(() => coverImage.evaluate((image: HTMLImageElement) => image.complete && image.naturalWidth > 0)).toBe(true)
  await attachCheckpoint(page, testInfo, 'catalogue-list-view', '[data-library-catalogue-list-scroll]')
  browserFailures.assertNone()
})

test('opens the exact subject from expanded book details @catalogue @detail', async ({ page }) => {
  const itemId = requiredPositiveIntegerEnvironment('PW_ITEM_ID')
  const subject = 'Art & design + édition #2'
  await login(page)
  await page.route(`**/items/${itemId}/sidebar`, async route => {
    const response = await route.fetch()
    const detail = await response.json()
    detail.item.subjects = ['Architecture', 'Drawing', 'Painting', subject]
    await route.fulfill({ response, json: detail })
  })
  await page.goto(`/apps/library/?details=${itemId}`)
  const subjects = page.locator('.library-full-details-chips')
  await expect(subjects.getByRole('link')).toHaveCount(3)
  await subjects.getByRole('button', { name: 'Show all (4)' }).click()
  const link = subjects.getByRole('link', { name: subject, exact: true })
  await link.focus()
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(url => url.searchParams.get('subject') === subject && !url.searchParams.has('details'))
  await expect(page.locator('#library-subject-search')).toHaveValue(subject)
})


test('browses the containing folder from Book details @catalogue @detail', async ({ page }) => {
  const itemId = requiredPositiveIntegerEnvironment('PW_ITEM_ID')
  await login(page)
  const response = await page.request.get(`/apps/library/items/${itemId}/sidebar`)
  expect(response.ok()).toBe(true)
  const { item } = await response.json() as { item: { title: string; cachedPath: string } }
  const path = item.cachedPath.slice(0, item.cachedPath.lastIndexOf('/')) || '/'
  const name = path.split('/').at(-1) || path
  await page.goto(`/apps/library/?details=${itemId}`)
  const folder = page.locator('.library-full-details-folder').getByRole('link', { name, exact: true })
  await expect(folder).toHaveAttribute('title', path)
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(folder).toBeInViewport()
  await folder.click()

  await expect(page).toHaveURL(url => url.searchParams.get('folder') === path && !url.searchParams.has('details'))
  const trail = page.getByRole('navigation', { name: 'Folder path' })
  await expect(trail.getByRole('link', { name: 'Shelves' })).toHaveAttribute('href', /[?&]shelves=1$/)
  await expect(trail.locator('[aria-current="location"]')).toBeVisible()
  await expect(page.locator('#library-catalogue').getByRole('link', { name: item.title, exact: true })).toBeAttached()

  const ancestors = trail.getByRole('link')
  if (await ancestors.count() > 1) {
    const parent = path.slice(0, path.lastIndexOf('/')) || '/'
    await ancestors.last().click()
    await expect(page).toHaveURL(url => url.searchParams.get('folder') === parent)
  }

  await trail.getByRole('link', { name: 'Shelves' }).click()
  await expect(page.locator('#library-shelves-landing')).toBeVisible()
  await expect(page.locator('.library-shelf-tree-node').first()).toBeVisible()
})
