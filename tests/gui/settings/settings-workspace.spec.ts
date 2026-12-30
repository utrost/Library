import { expect, test } from '@playwright/test'
import { attachCheckpoint, login, requiredEnvironment } from '../fixtures/nextcloud'

test.skip(!process.env.PW_SHARE_WORKSPACE, 'Requires the disposable 29-shelf settings fixture')

test('supports task navigation and keyboard shelf management at desktop widths', async ({ page, context }, testInfo) => {
  await login(page)
  await context.grantPermissions(['clipboard-read', 'clipboard-write']).catch(() => {})
  await page.setViewportSize({ width: 1920, height: 1080 })
  await page.goto('/settings/user/library')
  const settings = page.locator('#library-settings')
  await expect(settings.getByRole('heading', { name: 'Library settings' })).toBeVisible()
  await expect(settings.getByRole('button', { name: 'Scan enabled shelves' })).toBeVisible()
  await expect(settings.locator('[data-library-shelf-row]')).toHaveCount(32)
  await settings.getByRole('link', { name: 'Shelves and sharing', exact: true }).click()
  const filter = settings.getByRole('searchbox', { name: 'Search shelves' })
  await filter.focus()
  await filter.pressSequentially('/Settings fixture 29')
  const row = settings.locator('[data-library-shelf-row]:visible')
  await expect(row).toHaveCount(1)
  await expect(row).toContainText('Settings fixture 29')
  await row.locator('summary').first().press('Enter')
  await expect(row.getByRole('link', { name: 'Share shelf' })).toHaveAttribute('href', /rootId=\d+/)
  await expect(row.getByRole('button', { name: 'Scan this shelf' })).toBeVisible()
  await row.getByText('Edit shelf', { exact: true }).press('Enter')
  await expect(row.getByRole('textbox', { name: 'Folder path' })).toHaveValue('/Settings fixture 29')

  await settings.getByRole('link', { name: 'Import and export', exact: true }).click()
  const textarea = settings.locator('textarea[name="metadataJson"]')
  await expect(textarea).toBeVisible()
  expect((await textarea.boundingBox())!.width).toBeGreaterThan(400)
  await expect(settings.getByRole('link', { name: 'Export corrected metadata', exact: true })).toHaveCount(1)
  await settings.getByRole('link', { name: 'Reading apps', exact: true }).click()
  const copy = settings.getByRole('button', { name: 'Copy URL' }).first()
  await expect(copy).toBeVisible()
  await copy.press('Enter')
  await expect(settings.locator('.library-settings-copy [role="status"]').first()).not.toBeEmpty()

  await page.setViewportSize({ width: 1120, height: 850 })
  await settings.getByRole('link', { name: 'Scans and jobs', exact: true }).click()
  await expect(settings.getByRole('heading', { name: 'Scan progress' })).toBeVisible()
  expect(await settings.evaluate(element => element.scrollWidth <= element.clientWidth + 2)).toBe(true)
  await attachCheckpoint(page, testInfo, 'settings-workspace', '#library-settings')
  await settings.getByRole('link', { name: 'Administration settings' }).click()
  await expect(page.getByRole('heading', { name: 'Background work', exact: true })).toBeVisible()
  await expect(page.locator('[data-queue-value="ready"]')).toHaveText(/^\d+$/)
  const advanced = page.getByText('Advanced worker status and intervals', { exact: true })
  await advanced.focus()
  await page.keyboard.press('Enter')
  const maintenance = page.locator('[data-worker="MaintenanceJob"]')
  await expect(maintenance.getByRole('combobox')).toBeEnabled()
  await expect(maintenance.getByRole('option', { name: '6 hours (Default)' })).toHaveCount(1)
  await expect(page.locator('[data-worker="OcrJob"]').getByRole('combobox')).toHaveCount(0)
})

test('keeps global worker intervals unavailable to regular users', async ({ page }) => {
  await login(page, requiredEnvironment('PW_RECIPIENT_USER'), requiredEnvironment('PW_RECIPIENT_PASSWORD'))
  await page.goto('/settings/user/library')
  await expect(page.getByText('Set the scan frequency on each shelf.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Save schedule', exact: true })).toHaveCount(0)
  await expect(page.getByRole('link', { name: 'Administration settings' })).toHaveCount(0)
  const inventory = await page.request.get('/apps/library/api/background-jobs?inventory=1')
  const result = await page.request.get('/settings/admin/library', { maxRedirects: 0 })
  expect(await inventory.json()).not.toHaveProperty('queueHealth')
  expect([302, 303, 403, 404]).toContain(result.status())
})

test('fits expanded shelf forms and confirmation within the settings panel', async ({ page }) => {
  await login(page)
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto('/settings/user/library')
  const settings = page.locator('#library-settings')
  await settings.getByRole('searchbox', { name: 'Search shelves' }).fill('/Settings fixture 28 LongShelfPath')
  const row = settings.locator('[data-library-shelf-row]:visible')
  await expect(row).toHaveCount(1)
  await row.locator('.library-settings-shelf-actions > summary').press('Enter')
  await row.getByText('Edit shelf', { exact: true }).press('Enter')
  await row.getByText('Danger zone', { exact: true }).press('Enter')
  await expect(row.getByRole('textbox', { name: 'Folder path' })).toHaveValue(/^\/Settings fixture 28 LongShelfPath/)
  await expect(row.getByRole('button', { name: 'Enable shelf', exact: true })).toBeVisible()
  const checklist = row.getByRole('region', { name: 'Shelf removal checklist' })
  await expect(checklist.getByRole('listitem')).toHaveCount(4)
  const confirmation = row.getByRole('textbox', { name: 'Type DELETE to confirm' })
  await confirmation.fill('DELETE')
  const remove = row.getByRole('button', { name: 'Remove shelf', exact: true })
  await expect(remove).toBeVisible()

  const clippedControls = () => row.evaluate(element => {
    const panel = element.closest('.library-settings-section-roots')!.getBoundingClientRect()
    const left = Math.max(0, panel.left)
    const right = Math.min(document.documentElement.clientWidth, panel.right)
    const targets = element.querySelectorAll([
      '.library-settings-shelf-actions > summary',
      '.library-root-edit-form :is(label, input[type="text"], button)',
      '.library-root-card-actions button',
      '.library-root-recovery-checklist li',
      '.library-root-delete-form :is(label, input[type="text"], button)',
    ].join(', '))
    return [...targets].filter(target => {
      const rect = target.getBoundingClientRect()
      return rect.left < left - 1 || rect.right > right + 1
        || (target instanceof HTMLElement && target.tagName !== 'INPUT' && target.scrollWidth > target.clientWidth + 2)
    }).map(target => target.textContent?.trim().slice(0, 65) || target.getAttribute('name'))
  })

  for (const width of [1440, 1120, 900, 650, 390, 320]) {
    await page.setViewportSize({ width, height: 900 })
    await expect.poll(clippedControls, { message: `Shelf controls must fit at ${width}px` }).toEqual([])
  }

  await settings.evaluate(element => element.setAttribute('dir', 'rtl'))
  await expect.poll(clippedControls).toEqual([])
  await confirmation.focus()
  await page.keyboard.press('Tab')
  await expect(remove).toBeFocused()
})
