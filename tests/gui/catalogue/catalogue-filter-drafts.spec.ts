import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'
import { addRule, ruleValues } from '../fixtures/catalogue-rules'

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

    await (await addRule(form, 'tag')).locator('.rule-value').fill('reading')
    await (await addRule(form, 'classification')).locator('.rule-value').fill('QA')
    await page.route('**/creator-suggestions?*', route => route.fulfill({ json: { creators: ['Fixture Author'] } }))
    const author = (await addRule(form, 'creator')).locator('.rule-value')
    await author.fill('Fixture')
    await expect(form.getByRole('option', { name: 'Fixture Author' })).toBeVisible()
    await author.press('ArrowDown')
    await author.press('Enter')
    await expect(page).toHaveURL(url => ruleValues(url, 'creator', 'exact').includes('Fixture Author') && !ruleValues(url, 'tag', 'exact').length)
    if (mobile && !await form.isVisible()) await page.locator('.library-mobile-filter-trigger').click()
    const firstDraft = form.locator('.catalogue-rule').first()
    await expect(firstDraft.getByRole('combobox', { name: 'Field', exact: true })).toHaveValue('Nextcloud tag')
    await expect(firstDraft.locator('.rule-value')).toHaveValue('reading')

    await page.locator('#library-main-search').fill('history')
    await page.locator('.library-catalogue-search button[type=submit]').click()
    await expect(page).toHaveURL(url => url.searchParams.get('q') === 'history' && !ruleValues(url, 'classification', 'exact').length)
    if (mobile && !await form.isVisible()) await page.locator('.library-mobile-filter-trigger').click()
    await apply.click()
    await expect(page).toHaveURL(url => ruleValues(url, 'tag', 'exact').includes('reading') && ruleValues(url, 'classification', 'exact').includes('QA') && url.searchParams.get('q') === 'history')
    await expect(apply).toHaveCount(0)
    if (mobile && !await form.isVisible()) await page.locator('.library-mobile-filter-trigger').click()
    await form.getByRole('button', { name: /Remove filter.*Nextcloud tag/ }).click()
    await expect(page).toHaveURL(url => !ruleValues(url, 'tag', 'exact').length && ruleValues(url, 'classification', 'exact').includes('QA'))
  })
}
