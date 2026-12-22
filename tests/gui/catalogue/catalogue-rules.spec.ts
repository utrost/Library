import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

for (const mobile of [false, true]) {
  test('build, reload and revise a compound catalogue filter' + (mobile ? ' @mobile' : ''), async ({ page }) => {
    await login(page)
    await page.goto('/apps/library/?view=list')
    const panel = page.locator(mobile ? '.library-mobile-filter-form' : '.library-sidebar-filters')
    async function openPanel() {
      if (mobile && !await panel.isVisible()) await page.locator('.library-mobile-filter-trigger').click()
    }
    await openPanel()
    await panel.getByRole('button', { name: 'Add filter', exact:true }).click()
    await expect(panel.getByLabel('Find a field')).toBeFocused()
    await panel.getByLabel('Find a field').fill('subj')
    await panel.getByRole('combobox', {name:'Field', exact:true}).selectOption('subject')
    await panel.getByRole('combobox', {name:'Operator', exact:true}).selectOption('starts')
    await panel.getByRole('combobox', {name:'Value', exact:true}).fill('(BIC %_!')
    await panel.getByRole('combobox', {name:'Value', exact:true}).press('Enter')
    await expect(page).toHaveURL(url => JSON.parse(url.searchParams.get('rules') || '{}').rows?.[0]?.op === 'starts')
    await openPanel()
    await panel.getByRole('button', { name:'Add filter', exact:true }).click()
    await panel.getByRole('combobox', {name:'Field', exact:true}).selectOption('year')
    await panel.getByRole('combobox', {name:'Operator', exact:true}).selectOption('missing')
    await expect(page).toHaveURL(url => JSON.parse(url.searchParams.get('rules') || '{}').rows?.length === 2)
    await openPanel()
    await panel.getByRole('combobox', {name:'Match', exact:true}).selectOption('any')
    await expect(page).toHaveURL(url => JSON.parse(url.searchParams.get('rules') || '{}').match === 'any')
    await page.reload()
    await openPanel()
    await expect(panel.getByRole('combobox', {name:'Match', exact:true})).toHaveValue('any')
    await expect(panel.getByRole('button',{name:/^Subject Starts with/})).toContainText('(BIC %_!')
    await panel.getByRole('button',{name:/Remove filter.*Publication year/}).click()
    await expect(page).toHaveURL(url => JSON.parse(url.searchParams.get('rules') || '{}').rows?.length === 1)
    await page.goBack()
    await openPanel()
    await expect(panel.locator('[data-row]')).toHaveCount(2)
    const result = await page.request.get('/apps/library/catalogue?' + new URL(page.url()).searchParams)
    expect(result.ok()).toBe(true)
    const data = await result.json()
    expect(JSON.parse(data.activeFilters.rules).match).toBe('any')
  })
}
