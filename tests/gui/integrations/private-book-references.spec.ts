import { execFileSync } from 'node:child_process'
import { expect, test, type Page } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

function fixtureContainer() {
  const name = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
  expect(execFileSync('docker', ['inspect', '--format', '{{index .Config.Labels "library.disposable"}}', name], { encoding: 'utf8' }).trim()).toBe('personal-lists')
  return name
}

async function resolve(page: Page, reference: string) {
  const token = await page.locator('head').getAttribute('data-requesttoken') ?? ''
  const response = await page.request.post('/ocs/v2.php/references/resolve?format=json', {
    headers: { 'OCS-APIRequest': 'true', requesttoken: token },
    data: { references: [reference], limit: 1 },
  })
  expect(response.ok()).toBeTruthy()
  return (await response.json()).ocs.data.references?.[reference]
}

test('inserts a book from Text and checks account and source access after a cached preview', { tag: '@dedicated-fixture' }, async ({ page, browser }) => {
  test.skip(process.env.PW_REFERENCE_FIXTURE !== '1', 'Requires an isolated two-account reference fixture')
  const container = fixtureContainer()
  await login(page)
  const title = requiredEnvironment('PW_REFERENCE_TITLE')
  await page.goto('/apps/files/')
  // The Files workspace mounts the real Nextcloud Text editor for Readme.md.
  const editor = page.locator('.tiptap[contenteditable=true]')
  await expect(editor).toBeVisible()
  await editor.press('Control+Home')
  await editor.press('Enter')
  await page.keyboard.type('/')
  await page.getByText('Library books', { exact: true }).last().click()
  const results = page.waitForResponse(response => response.url().includes('/search/providers/library-books/search'))
  await page.getByPlaceholder('Search', { exact: true }).fill(title)
  const result = await results
  expect(result.ok()).toBeTruthy()
  const entries = (await result.json()).ocs.data.entries as { title: string; resourceUrl: string }[]
  expect(entries.length).toBeGreaterThan(0)
  expect(entries.length).toBeLessThanOrEqual(20)
  const reference = entries[0].resourceUrl
  await page.getByRole('dialog').getByRole('option').filter({ hasText: title }).first().click()
  const preview = editor.locator('[data-text-el="preview"]').filter({ has: page.locator('.widget-default--name', { hasText: title }) }).last()
  await expect(preview).toBeVisible()
  await expect(preview.locator('a.widget-default')).toHaveAttribute('href', reference)
  const image = await preview.locator('img').getAttribute('src')
  expect(image).toContain('/cover')
  const cover = new URL(image!, reference).pathname
  const ownerCover = await page.request.get(cover)
  expect(ownerCover.ok()).toBeTruthy()

  // Resolve twice using Nextcloud's shared cache, then use an independent account.
  const approved = await resolve(page, reference)
  expect(approved.openGraphObject.name).toBe(title)
  expect(await resolve(page, reference)).toEqual(approved)
  const outsider = await browser.newContext()
  try {
    const other = await outsider.newPage()
    await login(other, requiredEnvironment('PW_REFERENCE_OTHER_USER'), requiredEnvironment('PW_REFERENCE_OTHER_PASSWORD'))
    await other.goto('/apps/library/')
    expect(await resolve(other, reference)).toBeFalsy()
    const deniedCover = await other.request.get(cover)
    expect(deniedCover.headers()['x-library-cover-status']).toBe('placeholder')
    expect(deniedCover.headers()['cache-control']).toContain('private')
  } finally { await outsider.close() }

  execFileSync('docker', ['exec', '-u', 'www-data', container, 'php', 'occ', 'app:disable', 'text'])
  try {
    expect((await page.goto(reference))?.ok()).toBeTruthy()
    await expect(page.getByRole('heading', { name: title, exact: true }).first()).toBeVisible()
  } finally {
    execFileSync('docker', ['exec', '-u', 'www-data', container, 'php', 'occ', 'app:enable', 'text'])
  }

  // Move the real fixture file into the trash without rewriting its catalogue row.
  const id = Number(new URL(reference).searchParams.get('details'))
  expect(Number.isSafeInteger(id) && id > 0).toBeTruthy()
  execFileSync('docker', ['exec', '-u', 'www-data', container, 'php', '/tmp/library-reference-fixture.php', 'remove', String(id)])
  expect(await resolve(page, reference)).toBeFalsy()
  expect((await page.request.get(cover)).headers()['x-library-cover-status']).toBe('placeholder')
})
