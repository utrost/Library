import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { login } from '../fixtures/nextcloud'

test('review comic roles and verify a CBR conversion in Book details', async ({ page }) => {
  test.skip(!process.env.PW_COMIC_CREDIT_FIXTURE, 'Requires the disposable comic credit fixture')
  test.setTimeout(150000)
  const fixture = (...args: string[]) => execFileSync('docker', [
    'exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', process.env.LIBRARY_LISTS_CONTAINER!,
    'php', '/tmp/credit-test.php', ...args,
  ], { encoding: 'utf8' })
  const { item } = JSON.parse(fixture('browser'))
  await login(page)
  const details = '/apps/library/?details=' + item
  await page.goto(details)
  await page.getByText('More actions', { exact: true }).click()
  await page.getByRole('button', { name: 'Review conversion to CBZ' }).click()
  await expect(page).toHaveURL(/fileSyncRun=/)
  const run = new URL(page.url()).searchParams.get('fileSyncRun')!
  fixture('advance', run)
  await page.reload()
  const panel = page.locator('.library-naming').filter({ hasText: 'Convert.cbr' })
  await expect(panel.getByText(/Approving replaces this file with Convert.cbz/)).toBeVisible()
  await panel.getByLabel('Writer', { exact: true }).fill('Reviewer')
  await panel.getByRole('button', { name: 'Preview credit changes' }).click()
  await panel.getByRole('checkbox', { name: 'Approve changes to Convert.cbr' }).check()
  await panel.getByRole('button', { name: 'Approve writing original files' }).click()
  await expect(panel.getByRole('button', { name: 'Approve writing original files' })).toHaveCount(0)
  fixture('advance', run)
  await page.goto(details)
  await expect(page.getByText(/Embedded credits verified/)).toBeVisible()
  await page.getByRole('link', { name: 'View file sync' }).click()
  await page.getByRole('button', { name: 'Restore original files' }).click()
  await expect(page.getByRole('button', { name: 'Restore original files' })).toHaveCount(0)
  fixture('advance', run)
  await page.goto(details)
  await expect(page.getByText(/Original restored/).first()).toBeVisible()
})
