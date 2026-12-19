import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

for (const width of [1440, 390]) {
  test(`applies selected and typed catalogue filters independently at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })
    await login(page)
    await page.goto('/apps/library/')
    const mobile = width === 390
    const form = page.locator(mobile ? '.library-mobile-filter-form' : '.library-sidebar-filters')
    if (mobile) await page.locator('.library-mobile-filter-trigger').click()
    const apply = form.getByRole('button', { name: 'Apply filters', exact: true })
    await expect(apply).toHaveCount(0)

    await form.locator('[name=tagSearch]').fill('reading')
    await form.locator('[name=classificationSearch]').fill('QA')
    await page.route('**/creator-suggestions?*', route => route.fulfill({ json: { creators: ['Fixture Author'] } }))
    const author = form.locator('[name=creatorSearch]')
    await author.fill('Fixture')
    await expect(form.getByRole('option', { name: 'Fixture Author' })).toBeVisible()
    await author.press('Enter')
    await expect(page).toHaveURL(url => url.searchParams.get('creator') === 'Fixture Author' && !url.searchParams.has('tag'))
    await expect(form.locator('[name=tagSearch]')).toHaveValue('reading')

    await page.locator('#library-main-search').fill('history')
    await page.locator('.library-catalogue-search button[type=submit]').click()
    await expect(page).toHaveURL(url => url.searchParams.get('q') === 'history' && !url.searchParams.has('classification'))
    await apply.click()
    await expect(page).toHaveURL(url => url.searchParams.get('tag') === 'reading' && url.searchParams.get('classification') === 'QA' && url.searchParams.get('q') === 'history')
    await expect(apply).toHaveCount(0)
    await form.locator('[name=tagSearch]').fill('')
    await apply.click()
    await expect(page).toHaveURL(url => !url.searchParams.has('tag') && url.searchParams.get('classification') === 'QA')
  })
}
