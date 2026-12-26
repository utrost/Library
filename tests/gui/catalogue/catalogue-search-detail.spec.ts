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

  const compactCards = catalogue.locator('.library-cover-gallery--compact .library-cover-card')
  const desktopColumns = await compactCards.evaluateAll(cards => {
    const tops = cards.map(card => card.getBoundingClientRect().top)
    return tops.filter(top => Math.abs(top - tops[0]) <= 1).length
  })
  expect(desktopColumns, 'compact desktop gallery uses the available width').toBeGreaterThan(2)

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
  await expect(catalogue.getByRole('status')).toContainText(`Results updated. ${expectedCards} ${itemWord}.`)
  await expect(catalogue.locator('.library-filter-result-summary')).toContainText(`of ${expectedCards} catalogue items`)

  const card = catalogue.locator('.library-cover-card').filter({ hasText: title })
  await expect(card).toHaveCount(1)
  await attachCheckpoint(page, testInfo, 'catalogue-search-results', '#library-catalogue')
  // Quick view opens the drawer; cover/title navigation is checked separately.
  const opener = card.locator('.library-quick-view')
  const sidebarResponse = page.waitForResponse((response) => /\/apps\/library\/items\/\d+\/sidebar$/.test(new URL(response.url()).pathname))
  await opener.click()
  expect((await sidebarResponse).ok()).toBeTruthy()

  await expect(page).toHaveURL((url) => Boolean(url.searchParams.get('item')))
  const sidebar = page.locator('#app-sidebar-vue')
  await expect(sidebar).toBeVisible()
  await expect(sidebar.locator('header').getByRole('heading', { name: title })).toBeVisible()
  await expect(sidebar.getByRole('navigation', { name: 'Publication detail sections' })).toBeVisible()
  await expect(sidebar.getByRole('link', { name: 'Open', exact: true })).toBeVisible()
  await expect(sidebar.getByRole('link', { name: 'Full details', exact: true })).toBeVisible()
  const fileActions = sidebar.getByRole('button', { name: 'File actions' })
  await fileActions.click()
  const menu = page.getByRole('list', { name: 'File actions' })
  await expect(menu.getByRole('link', { name: 'Show in Files', exact: true })).toBeVisible()
  const download = menu.getByRole('link', { name: 'Download', exact: true })
  await expect(download).toBeVisible()
  const publication = await page.request.get((await download.getAttribute('href'))!)
  expect(publication.status()).toBe(200)
  // The deterministic search result is an EPUB ZIP, including its standard mimetype.
  expect((await publication.body()).includes(Buffer.from('application/epub+zip'))).toBe(true)
  await page.keyboard.press('Escape')
  await expect(menu).toBeHidden()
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
  await expect(page.locator('.library-sidebar-filters').getByRole('button', {
    name: 'Subject Includes topic and narrower subjects ' + subject, exact: true,
  })).toBeVisible()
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

test('review queue links select the corresponding catalogue filter @catalogue @regression', async ({ page }) => {
  await login(page)
  await page.goto('/apps/library/?scannerConflicts=1')
  const queues = page.getByRole('navigation', { name: 'Review queues' })
  for (const [label, key, value] of [
    ['Needs details', 'needsMetadata', '1'], ['File problems', 'status', 'metadata_error'],
    ['Cover problems', 'coverReview', 'placeholder'], ['Imported changes', 'unreviewedImports', '1'],
    ['To delete', 'markedForDeletion', '1'], ['Suggested updates', 'scannerConflicts', '1'],
  ]) {
    const link = queues.getByRole('link', { name: new RegExp('^' + label) })
    await link.click()
    await expect(page).toHaveURL(url => url.searchParams.get(key) === value)
    await expect(link).toHaveAttribute('aria-current', 'page')
  }
})
