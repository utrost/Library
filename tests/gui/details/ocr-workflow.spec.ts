import { expandBookMetadata } from '../fixtures/book-details'
import { test, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) {
  test('review a PDF selection and reopen its OCR history' + suffix, { tag: '@dedicated-fixture' }, async ({ page }) => {
    const container = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
    expect(execFileSync('docker', ['inspect', '--format', '{{index .Config.Labels "library.disposable"}}', container], { encoding: 'utf8' }).trim()).toBe('personal-lists')
    const fixture = JSON.parse(execFileSync('docker', ['exec', '-u', 'www-data', container, 'cat', '/tmp/ocr-browser-fixture.json'], { encoding: 'utf8' }))
    await login(page, fixture.user, fixture.password)
    await page.goto('/apps/library/?ocrDispatch=unsent')
    await page.getByRole('button', { name: 'Result actions' }).click()
    await page.getByRole('menuitem', { name: 'PDF OCR', exact: true }).click()
    const workbench = page.locator('.library-ocr')
    await workbench.getByRole('button', { name: 'Review selection' }).click()
    await expect(workbench).toContainText('Eligible PDFs · 2')
    await expect(workbench.getByRole('button', { name: 'Check PDF text quality', exact: true }).first()).toBeEnabled()
    await workbench.getByRole('button', { name: 'Close', exact: true }).click()
    await expect(page).toHaveURL(/ocrDispatch=unsent/)
    await page.goto('/apps/library/?ocrDispatch=unsent&details=' + fixture.book)
    await expandBookMetadata(page)
    const details = page.locator('.library-ocr')
    await details.locator('summary').focus()
    await page.keyboard.press('Enter')
    await expect(details.getByRole('button', { name: 'Mark as Looks usable' })).toBeVisible()
    await details.getByRole('button', { name: /Restored ·/ }).first().click()
    await expect(details.getByRole('link', { name: 'Open searchable copy' })).toBeVisible()
    await details.getByRole('button', { name: 'Mark as Looks usable' }).click()
    await expect(details).toContainText('Manual decision')
  })
}
