import { expect, test } from '@playwright/test'
import { requiredEnvironment } from '../fixtures/nextcloud'

test.skip(!process.env.PW_RECIPIENT_USER,
  'Requires the disposable three-account sharing fixture')

test('owner can revoke and regrant without changing the Files share', async ({ page, browser }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-chromium', 'Run this mutating journey once after recipient browsing')
  await page.goto('/login')
  await page.locator('#user').fill(requiredEnvironment('PW_USER'))
  await page.locator('#password').fill(requiredEnvironment('PW_PASSWORD'))
  await Promise.all([
    page.waitForURL((url) => !url.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' }),
    page.locator('button[type="submit"]').click({ noWaitAfter: true }),
  ])
  await page.goto('/apps/library/shares')
  await expect(page.getByRole('heading', { name: 'People with access' })).toBeVisible()
  const remove = page.getByRole('button', { name: /Remove access for.*library-recipient.*Lifecycle fixture/ })
  await expect(remove).toBeVisible()
  const recipient = await browser.newContext({ baseURL: new URL(page.url()).origin })
  try {
    const recipientPage = await recipient.newPage()
    await recipientPage.goto('/login')
    await recipientPage.locator('#user').fill(requiredEnvironment('PW_RECIPIENT_USER'))
    await recipientPage.locator('#password').fill(requiredEnvironment('PW_RECIPIENT_PASSWORD'))
    await Promise.all([
      recipientPage.waitForURL((url) => !url.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' }),
      recipientPage.locator('button[type="submit"]').click({ noWaitAfter: true }),
    ])
    await recipientPage.goto('/apps/library/shares')
    await recipientPage.getByRole('link', { name: 'Lifecycle fixture' }).click()
    const grant = new URL(recipientPage.url()).searchParams.get('share')
    expect(grant).toMatch(/^\d+$/)
    await recipientPage.goto(`/apps/library/shares/${grant}`)
    await recipientPage.locator('.library-shared-book-row a').first().click()
    const download = await recipientPage.getByRole('link', { name: 'Download source' }).getAttribute('href')
    const open = await recipientPage.getByRole('link', { name: 'Open in Nextcloud' }).getAttribute('href')
    const folder = await recipientPage.getByRole('link', { name: 'Show in Files' }).getAttribute('href')
    expect((await recipientPage.request.get(download!)).status()).toBe(200)
    for (const url of [open!, folder!]) {
      const redirect = await recipientPage.request.get(url, { maxRedirects: 0 })
      expect(redirect.status()).toBe(303)
      expect(redirect.headers()['cache-control']).toContain('no-store')
    }
    await remove.click()
    await expect(page.getByRole('status')).toContainText('Library access was removed')
    await expect(remove).toHaveCount(0)
    for (const url of [download!, open!, folder!]) {
      expect((await recipientPage.request.get(url, { maxRedirects: 0 })).status()).toBe(404)
    }
    await recipientPage.goto('/apps/library/shares')
    await expect(recipientPage.getByText('No shared libraries yet.')).toBeVisible()

    await page.getByRole('combobox', { name: 'Shelf', exact: true }).selectOption({ label: 'Lifecycle fixture' })
    const picker = page.getByRole('combobox', { name: 'Nextcloud user' })
    await picker.fill('li')
    await expect(page.getByRole('listbox')).toHaveCount(0)
    await page.emulateMedia({ colorScheme: 'dark' })
    const suggestions = '**/shares/recipients?**'
    await picker.fill('unlisted-fixture-person')
    await expect(page.getByText('No shareable users found.')).toBeVisible()
    await page.route(suggestions, route => route.fulfill({ status: 503, body: '' }))
    await picker.fill('temporary lookup')
    await expect(page.locator('.library-share-recipient-picker [role="alert"]')).toBeVisible()
    await page.unroute(suggestions)
    await picker.fill('library-reci')
    await expect(page.getByRole('option', { name: /library-recipient/ })).toBeVisible()
    await picker.press('Escape')
    await expect(picker).toHaveAttribute('aria-expanded', 'false')
    await picker.press('ArrowUp')
    await expect(page.getByRole('listbox').getByRole('option', { selected: true })).toContainText('library-recipient')
    await picker.press('Enter')
    await expect(page.locator('.library-share-recipient-picker [role="status"]')).toContainText('library-recipient')
    await page.getByRole('button', { name: 'Review sharing' }).click()
    await expect(page.getByRole('heading', { name: 'Review read-only sharing' })).toBeVisible()
    await expect(page.getByText('Use the recipient’s existing read-only Files access.')).toBeVisible()
    await expect(page.getByText('Newly indexed books in this shelf', { exact: false })).toBeVisible()
    await expect(page.getByText('Revoking this grant ends access', { exact: false })).toBeVisible()
    await page.getByRole('button', { name: 'Share read-only' }).click()
    await expect(page.getByRole('status')).toContainText('Library access was shared')
    await expect(page.getByRole('button', { name: /Remove access for.*library-recipient.*Lifecycle fixture/ })).toBeVisible()
    await recipientPage.reload()
    await expect(recipientPage.getByRole('link', { name: 'Lifecycle fixture' })).toBeVisible()
  } finally {
    await recipient.close()
  }
})
