import { test, expect } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { createHash } from 'node:crypto'
import { login, collectBrowserFailures, assertKnownNextcloudLoginFailuresAndClear, attachCheckpoint, requiredEnvironment } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) test('complex EPUB write is queued without blocking the editor' + suffix, { tag: '@dedicated-fixture' }, async ({ page }, info) => {
  const fixture = JSON.parse(readFileSync(requiredEnvironment('PW_CURATION_HTTP_FIXTURE'), 'utf8'))
  expect(requiredEnvironment('PW_USER')).toBe(fixture.owner)
  expect(fixture.owner).toMatch(/^library-http-owner-/)
  expect(fixture.complexBookId).toBeGreaterThan(0)
  const failures = collectBrowserFailures(page)
  await login(page)
  assertKnownNextcloudLoginFailuresAndClear(failures)
  await page.goto(`/apps/library/?details=${fixture.complexBookId}&edit=1`)
  const moreActions = page.locator('.library-full-details-actions').getByText('More actions', { exact: true })
  await moreActions.click()
  const source = page.getByRole('link', { name: 'Download source', exact: true })
  await expect(source).toBeVisible()
  await expect(source).toHaveAttribute('download', '')
  const sourceURL = (await source.getAttribute('href'))!
  await moreActions.click()
  const sourceHash = async () => {
    const response = await page.request.get(sourceURL)
    expect(response.status()).toBe(200)
    return createHash('sha256').update(await response.body()).digest('hex')
  }
  expect(await sourceHash()).toBe(fixture.complexHash)
  const panel = page.locator('details').filter({ has: page.locator('summary', { hasText: /^Write metadata to EPUB$/ }) }).first()
  await panel.locator('summary').focus()
  await page.keyboard.press('Enter')
  const write = panel.getByRole('button', {name:'Write to EPUB',exact:true})
  const pending = page.waitForResponse(response => response.url().endsWith('/queue') && response.request().method()==='POST')
  await write.click()
  const accepted = await pending
  expect(accepted.status()).toBe(200)
  const {id} = await accepted.json()
  await expect(panel.getByRole('link',{name:'File write status'})).toHaveAttribute('href',new RegExp(id))
  expect(await sourceHash()).toBe(fixture.complexHash)
  await attachCheckpoint(page,info,'complex-epub-queued')
  failures.assertNone()
})
