import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test('finds the new text on the original SSD catalogue entry', async ({ page }) => {
  const id = process.env.PW_LOCAL_OCR_ITEM
  test.skip(!id, 'Requires the disposable rewritten SSD fixture')
  await login(page)
  await page.goto('/apps/library/items/' + id + '/fixed')
  const frame = page.frameLocator('#fixed-reader-shell iframe')
  await frame.locator('#find').click()
  await frame.locator('#query').fill('orchard keeper')
  await frame.locator('#query').press('Enter')
  await expect(frame.locator('#find-status')).toHaveText(/1 \/ [1-9]/)
  await expect(frame.locator('.textLayer').first()).toContainText('orchard')
})
