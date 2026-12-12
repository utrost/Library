import { expect, test } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

test('retries a committed book save by reloading without reposting the write', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.skip(process.env.PW_EDITOR_RECOVERY_FIXTURE !== '1', 'Requires an explicit disposable editor fixture')
  await login(page)
  const id = requiredEnvironment('PW_EDITOR_ITEM_ID')
  const details = `/apps/library/?details=${id}&edit=1`
  await page.goto(details)
  const publisher = page.getByRole('combobox', { name: 'Publisher', exact: true })
  const value = 'Recovery verification ' + Date.now()
  await publisher.fill(value)

  let writes = 0
  let failReload = true
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname.endsWith('/items/' + id)) writes++
  })
  await page.route(`**/items/${id}/details-context`, async route => {
    if (!failReload) return route.continue()
    failReload = false
    await route.fulfill({ status: 503, body: 'Fixture follow-up read unavailable' })
  })
  await page.getByRole('button', { name: 'Save and queue file sync', exact: true }).click()
  await expect(page.getByRole('alert').filter({ hasText: 'Metadata was saved, but details could not be reloaded.' })).toBeVisible()
  expect(writes).toBe(1)
  await expect(page.getByRole('button', { name: 'Save and queue file sync', exact: true })).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Discard changes', exact: true })).toHaveCount(0)
  await page.getByRole('group', { name: 'Book changes' }).getByRole('button', { name: 'Retry' }).click()
  await expect(publisher).toHaveValue(value)
  await expect(page.getByRole('alert').filter({ hasText: 'Metadata was saved, but details could not be reloaded.' })).toHaveCount(0)
  expect(writes).toBe(1)
  const server = await page.request.get(`/apps/library/items/${id}/sidebar`)
  expect((await server.json()).item.publisher).toBe(value)
})

test('retries only the incoming decision if details saved before the decision failed', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.skip(process.env.PW_EDITOR_RECOVERY_FIXTURE !== '1', 'Requires an explicit disposable editor fixture')
  await login(page)
  await page.goto('/apps/library/?curation=1')
  await page.locator('.inbox-row a').filter({ hasText: /\S/ }).first().click()
  const id = new URL(page.url()).searchParams.get('details')
  expect(id).toMatch(/^\d+$/)
  const value = 'Review verification ' + Date.now()
  const publisher = page.getByRole('combobox', { name: 'Publisher', exact: true })
  await publisher.fill(value)
  let writes = 0
  let decisions = 0
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname.endsWith('/items/' + id)) writes++
  })
  await page.route(`**/api/curation/inbox/${id}`, async route => {
    decisions++
    if (decisions === 1) return route.fulfill({ status: 503, json: { error: 'Unavailable' } })
    await route.continue()
  })
  await page.getByRole('button', { name: 'Save, mark reviewed and next', exact: true }).click()
  await expect(page.locator('.library-full-details-error')).toBeVisible()
  await expect(publisher).toHaveValue(value)
  expect(writes).toBe(1)
  const retry = page.waitForResponse(response => response.url().endsWith('/api/curation/inbox/' + id))
  await page.getByRole('button', { name: 'Mark reviewed and next', exact: true }).click()
  expect((await retry).ok()).toBeTruthy()
  expect(decisions).toBe(2)
  expect(writes).toBe(1)
})
