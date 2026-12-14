import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) {
  test('rescan one Local folder and recover missing books' + suffix, { tag: '@dedicated-fixture' }, async ({ page }) => {
    const container = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
    expect(execFileSync('docker', ['inspect', '-f', '{{index .Config.Labels "library.disposable"}}', container], { encoding: 'utf8' }).trim()).toBe('personal-lists')
    const run = randomBytes(6).toString('hex')
    const fixture = (action: string, ...args: string[]) => execFileSync(
      'docker', ['exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', container, 'php', '/tmp/library-folder-scan-fixture.php', action, run, ...args], { encoding: 'utf8' },
    )
    const seeded = JSON.parse(fixture('seed'))
    await login(page)
    await page.goto('/apps/library/?' + new URLSearchParams({ folder: seeded.folder }))
    const menu = page.getByRole('button', { name: 'Folder actions', exact: true })
    const scan = page.getByRole('menuitem', { name: 'Rescan this folder', exact: true })
    const status = page.locator('.library-folder-scan')
    await expect(menu).toBeVisible()
    await menu.focus()
    await page.keyboard.press('Enter')
    await expect(scan).toBeVisible()
    await page.keyboard.press('ArrowDown')
    await expect(scan).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(menu).toBeFocused()
    await expect(scan).toBeHidden()

    async function queue() {
      await expect(page.locator('#library-catalogue')).toHaveAttribute('aria-busy', 'false')
      if (await menu.getAttribute('aria-expanded') !== 'true') await menu.click()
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

    fixture('restore')
    const second = await queue()
    const recovered = JSON.parse(fixture('run', second))
    expect(recovered.visible).toEqual(expect.arrayContaining([changed.missing[0]]))
    expect(recovered.missing).toEqual([])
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
    await page.goto('/apps/library/?shelf=' + seeded.rootId)
    await expect(page.getByRole('button', { name: 'Shelf actions' })).toBeVisible()
  })
}
