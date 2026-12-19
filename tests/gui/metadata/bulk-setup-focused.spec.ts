import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test.skip(process.env.PW_LOOKUP_SETUP_FIXTURE !== '1', 'Requires the disposable metadata_batch_integration fixture')

for (const suffix of ['', ' @mobile']) test('selected-book setup shows only supported fields and preserves browsing' + suffix, async ({ page }) => {
  const errors: string[] = []
  page.on('pageerror', error => errors.push(error.message))
  await login(page)
  await page.goto('/apps/library/?q=Lookup&sort=title&limit=20&page=1')
  await expect(page.locator('#library-catalogue')).toHaveAttribute('aria-busy', 'false')
  const selection = page.locator('.library-item-selection input')
  const firstDetails = await page.locator('.library-cover-title-button, .library-catalogue-list-title').first().getAttribute('href')
  const selectedId = Number(new URL(firstDetails!, page.url()).searchParams.get('details'))
  expect(selectedId).toBeGreaterThan(0)
  const submitted: Array<{ ids: number[], provider: string, fields: string[] }> = []
  await page.route('**/apps/library/api/metadata-batches/create', async route => {
    submitted.push(route.request().postDataJSON())
    await route.fulfill({ status: 400, json: { error: 'fixture' } })
  })
  await selection.first().check()
  await selection.nth(1).check()
  await selection.nth(1).uncheck()
  await page.getByRole('button', { name: 'Selection actions', exact: true }).click()
  await page.getByRole('menuitem', { name: 'Find book details', exact: true }).click()
  const setup = page.getByRole('region', { name: 'Find book details', exact: true })
  await expect(setup).toContainText('1 book selected')
  const provider = setup.getByRole('combobox', { name: 'Provider', exact: true })
  await expect(provider).toHaveValue('loc')
  await provider.selectOption('dnb')
  await expect(setup.getByRole('checkbox', { name: 'Cover', exact: true })).toHaveCount(0)
  await expect(setup.getByRole('checkbox', { name: 'GGKEY', exact: true })).toHaveCount(0)
  await provider.selectOption('openlibrary')
  await expect(setup.getByRole('checkbox', { name: 'Cover', exact: true })).not.toBeChecked()
  const findMatches = setup.getByRole('button', { name: 'Find matches', exact: true })
  await expect(findMatches).toBeEnabled()
  await setup.getByRole('checkbox', { name: 'Cover', exact: true }).check()
  expect(submitted).toEqual([])
  await findMatches.click()
  await expect.poll(() => submitted).toEqual([
    expect.objectContaining({ ids: [selectedId], provider: 'openlibrary', fields: expect.arrayContaining(['cover']) }),
  ])
  await setup.getByRole('button', { name: 'Back to browsing', exact: true }).click()
  await expect(setup).toHaveCount(0)
  expect(new URL(page.url()).searchParams.get('q')).toBe('Lookup')
  expect(new URL(page.url()).searchParams.get('sort')).toBe('title')
  expect(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)).toBe(false)
  expect(errors).toEqual([])
})
