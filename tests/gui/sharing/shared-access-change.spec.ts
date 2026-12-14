import { expect, test } from '@playwright/test'
import { login, requiredEnvironment, requiredPositiveIntegerEnvironment } from '../fixtures/nextcloud'

test.skip(!process.env.PW_FILES_SHARE_ID, 'Requires the disposable Files share revocation fixture')

test('revoking Files access denies previously opened Library covers and source downloads', async ({ page, browser }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-chromium', 'Run once with the disposable Files share')
  await login(page, requiredEnvironment('PW_RECIPIENT_USER'), requiredEnvironment('PW_RECIPIENT_PASSWORD'))
  await page.goto('/apps/library/shares')
  await page.getByRole('link', { name: 'Lifecycle fixture' }).click()
    const grant = new URL(page.url()).searchParams.get('share')
    expect(grant).toMatch(/^\d+$/)
    await page.goto(`/apps/library/shares/${grant}`)
  const shelfUrl = page.url()
  const book = page.locator('.library-shared-book-row a')
  await expect(book).toHaveCount(1)
  const coverUrl = await book.locator('img').getAttribute('src')
  expect(coverUrl).toBeTruthy()
  await book.click()
  const bookUrl = page.url()
  const downloadUrl = await page.getByRole('link', { name: 'Download source' }).getAttribute('href')
  expect(downloadUrl).toBeTruthy()
  const cover = await page.request.get(coverUrl!)
  expect(cover.status()).toBe(200)
  expect(cover.headers()['cache-control']).toContain('no-store')
  const download = await page.request.get(downloadUrl!)
  expect(download.status()).toBe(200)
  expect((await download.body()).subarray(0, 4).toString()).toBe('%PDF')

  const ownerContext = await browser.newContext({ baseURL: new URL(shelfUrl).origin })
  try {
    const owner = await ownerContext.newPage()
    await login(owner)
    await owner.goto('/apps/library/shares')
    const requesttoken = await owner.locator('head').getAttribute('data-requesttoken')
    expect(requesttoken).toBeTruthy()
    const filesShareId = requiredPositiveIntegerEnvironment('PW_FILES_SHARE_ID')
    const revoke = await owner.request.delete(`/ocs/v2.php/apps/files_sharing/api/v1/shares/${filesShareId}?format=json`, {
      headers: { 'OCS-APIRequest': 'true', requesttoken: requesttoken! },
    })
    expect((await revoke.json()).ocs.meta.status).toBe('ok')
  } finally {
    await ownerContext.close()
  }

  for (const url of [shelfUrl, bookUrl, coverUrl!]) {
    expect((await page.request.get(url)).status(), `access remained for ${url}`).toBe(404)
  }
  expect((await page.request.get(downloadUrl!)).status()).toBe(404)
  await page.goto('/apps/library/shares')
  await expect(page.getByText('No shared libraries yet.')).toBeVisible()
})
