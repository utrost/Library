import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) {
  test('rescan one Local folder and distinguish replacement books' + suffix, { tag: '@dedicated-fixture' }, async ({ page }) => {
    const container = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
    expect(execFileSync('docker', ['inspect', '-f', '{{index .Config.Labels "library.disposable"}}', container], { encoding: 'utf8' }).trim()).toBe('personal-lists')
    const run = randomBytes(6).toString('hex')
    const fixture = (action: string, ...args: string[]) => execFileSync(
      'docker', ['exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', container, 'php', '/tmp/library-folder-scan-fixture.php', action, run, ...args], { encoding: 'utf8' },
    )
    const seeded = JSON.parse(fixture('seed'))
    await login(page)
    await page.goto('/apps/library/?' + new URLSearchParams({ folder: seeded.folder }))
    const menu = page.getByRole('button', { name: 'Result actions', exact: true })
    const scan = page.getByRole('button', { name: 'Rescan this folder', exact: true })
    const status = page.locator('.library-folder-scan')
    await expect(menu).toBeVisible()
    await menu.focus()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('menuitem', { name: 'Edit subjects…' })).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(menu).toBeFocused()
    await expect(scan).toBeVisible()

    async function queue() {
      await expect(page.locator('#library-catalogue')).toHaveAttribute('aria-busy', 'false')
      await expect(scan).toBeEnabled()
      const [queued] = await Promise.all([
        page.waitForResponse(r => r.url().endsWith('/scan/folder') && r.request().method() === 'POST'),
        scan.click(),
      ])
      expect(queued.status()).toBe(202)
      return String((await queued.json()).job.id)
    }

    fixture('change')
    const first = await queue()
    await expect(status).toContainText('Queued')
    await page.reload()
    await expect(status).toContainText('Queued')
    const changed = JSON.parse(fixture('run', first))
    expect(changed.job).toMatchObject({ scopePath: seeded.folder, filesAdded: 1, filesMissing: 1, itemRefreshes: 2, status: 'completed' })
    expect(changed.visible.map((row: string[]) => row[1]).sort()).toEqual(['Added.pdf', 'Retained.pdf'])
    expect(changed.missing[0].slice(0, 2)).toEqual([seeded.id, 'Missing.pdf'])
    expect(changed.sibling.map((row: string[]) => row[1])).toEqual(['Sibling.pdf'])
    await expect(status).toContainText('Folder scan complete.')
    await expect(page.getByRole('link', { name: 'Review files missing from disk' })).toBeVisible()
    await expect(page.locator('.library-cover-card')).toHaveCount(2)
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)

    fixture('replace')
    const [requeued] = await Promise.all([
      page.waitForResponse(r => r.url().endsWith('/scan/folder') && r.request().method() === 'POST'),
      scan.click(),
    ])
    expect(requeued.status()).toBe(202)
    const second = String((await requeued.json()).job.id)
    const replaced = JSON.parse(fixture('run', second))
    const replacements = replaced.visible.filter((row: [number, string, string]) => row[1] === 'Missing.pdf')
    expect(replacements).toHaveLength(1)
    expect(replacements[0][0]).not.toBe(seeded.id)
    expect(replaced.missing).toEqual(changed.missing)
    await expect(status).toContainText('Folder scan complete.')
    await expect(page.locator('.library-cover-card')).toHaveCount(3)

    const third = await queue()
    fixture('offline')
    try {
      const unavailable = JSON.parse(fixture('run', third))
      expect(unavailable.job).toMatchObject({ filesMissing: 0, status: 'failed' })
      expect(unavailable.visible).toHaveLength(3)
      await expect(status).toContainText('Scan failed')
    } finally { fixture('online') }
    const token = await page.evaluate(() => (window as any).OC.requestToken)
    const escaped = await page.request.post('/apps/library/scan/folder', {
      headers: { requesttoken: token }, data: { path: seeded.folder + '/../MagazinesNext' },
    })
    expect(escaped.status()).toBe(404)
    await page.goto('/apps/library/?shelves=1')
    const shelf = page.locator('.library-shelf-tools[data-shelf-root-id="' + seeded.rootId + '"]')
    await expect(shelf.getByRole('button', { name: 'Shelf actions for Folder actions fixture' })).toBeVisible()
  })
}

test('wide catalogue and folder covers fill available space', { tag: '@dedicated-fixture' }, async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-chromium')
  const container = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
  expect(execFileSync('docker', ['inspect', '-f', '{{index .Config.Labels "library.disposable"}}', container], { encoding: 'utf8' }).trim()).toBe('personal-lists')
  const run = randomBytes(6).toString('hex')
  const fixture = (action: string) => JSON.parse(execFileSync('docker', [
    'exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', container,
    'php', '/tmp/library-folder-scan-fixture.php', action, run,
  ], { encoding: 'utf8' }))
  fixture('seed')
  const seeded = fixture('wide')
  await page.setViewportSize({ width: 2950, height: 1100 })
  await login(page)
  const cards = page.locator('.library-cover-card')
  const columns = () => cards.evaluateAll(elements => {
    const top = elements[0]?.getBoundingClientRect().top
    return elements.filter(el => Math.abs(el.getBoundingClientRect().top - top) < 1).length
  })
  for (const search of ['', '?' + new URLSearchParams({ folder: seeded.folder })]) {
    await page.goto('/apps/library/' + search)
    await expect.poll(columns).toBeGreaterThan(6)
  }
  await page.setViewportSize({ width: 1700, height: 900 })
  const withNavigation = await columns()
  await page.getByRole('button', { name: 'Close navigation', exact: true }).click()
  await expect.poll(columns).toBeGreaterThan(withNavigation)
  await cards.first().getByRole('button', { name: /Quick view/ }).click()
  await expect(page.locator('#library-catalogue')).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true)
  await page.keyboard.press('Escape')
  const list = page.getByRole('button', { name: 'List', exact: true })
  await list.click()
  await expect(list).toHaveAttribute('aria-pressed', 'true')
  await expect(page.locator('#library-catalogue')).not.toHaveClass(/library-wide-covers/)
  await page.getByRole('button', { name: 'Covers', exact: true }).click()
  await page.setViewportSize({ width: 390, height: 844 })
  await expect.poll(columns).toBeLessThan(4)
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true)
})
