import { test, expect } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

for (const scope of ['selected', 'matching']) {
  test(`assign a sole author to ${scope} books and undo @dedicated-fixture`, async ({ page }) => {
    test.setTimeout(120000)
    const container = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
    expect(execFileSync('docker', ['inspect', '--format', '{{index .Config.Labels "library.disposable"}}', container], { encoding: 'utf8' }).trim()).toBe('personal-lists')
    const fixture = (action: string) => execFileSync('docker', ['exec', '-i', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', '-e', 'LIBRARY_FIXTURE_ACTION=' + action, container, 'php'], {
      input: readFileSync('tests/php/author_replacement_fixture.php'), encoding: 'utf8',
    })
    const { key, names: [, existing], items, credits } = JSON.parse(fixture('seed'))
    await login(page)
    await page.goto('/apps/library/?q=' + key + (scope === 'matching' ? '&limit=1' : ''))
    const readCredits = async () => Promise.all(items.map(async (id: number) => {
      const response = await page.request.get(`/apps/library/items/${id}/sidebar`)
      expect(response.ok()).toBe(true)
      return ((await response.json()).item.canonicalAuthors || []).map(author => author.name)
    }))
    expect(await readCredits()).toEqual(credits)
    if (scope === 'selected') {
      for (let i = 0; i < 5; i++) await page.getByRole('checkbox', { name: 'Select publication: ' + key + ' ' + i, exact: true }).check()
    }
    await page.getByRole('button', { name: scope === 'selected' ? 'Selection actions' : 'Result actions', exact: true }).click()
    await page.getByRole('menuitem', { name: 'Replace all authors…' }).click()
    await expect(page.getByRole('combobox', { name: 'Author to replace' })).toHaveCount(0)
    const preview = page.getByRole('button', { name: 'Preview credit changes' })
    await expect(preview).toBeDisabled()
    const target = scope === 'selected' ? existing : 'Created ' + key
    await page.getByRole('combobox', { name: 'Replacement author' }).fill(target)
    if (scope === 'selected') await page.getByRole('option', { name: target, exact: true }).click()
    else await page.getByRole('button', { name: 'Create “' + target + '”', exact: true }).click()
    await preview.click()
    const heading = page.getByRole('heading', { name: /Replace all authors ·/ })
    await expect(heading).toBeVisible()
    fixture('advance')
    await expect(heading).toContainText('Ready for review')
    expect(await readCredits()).toEqual(credits)
    if (scope === 'selected') await expect(page.getByRole('row').filter({ hasText: key + ' 4' })).toContainText('Unchanged')
    const skipRow = page.getByRole('row').filter({ hasText: key + ' 3' })
    await skipRow.getByRole('button', { name: 'Skip' }).click()
    await expect(skipRow).toContainText('Skipped')
    const apply = page.getByRole('button', { name: 'Apply reviewed changes', exact: true })
    await apply.click()
    await page.getByRole('dialog').getByRole('button', { name: 'Apply reviewed changes' }).click()
    await expect(heading).toContainText('Applying')
    fixture('advance')
    await expect(heading).toContainText('Complete')
    expect(await readCredits()).toEqual(credits.map((original, i) => i === 3 || (scope === 'selected' && i === 5) ? original : [target]))
    await page.getByRole('button', { name: 'Undo', exact: true }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Undo', exact: true }).click()
    await expect(heading).toContainText('Undoing')
    fixture('advance')
    await expect(heading).toContainText('Undone')
    expect(await readCredits()).toEqual(credits)
  })
}
