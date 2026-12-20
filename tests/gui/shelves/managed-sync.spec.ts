import { test, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) test('configure shelf sync, resolve a field and resume layout' + suffix, async ({ page }) => {
  const box = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
  const user = requiredEnvironment('PW_USER')
  const run = (...args: string[]) => execFileSync('docker', ['exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1',
    '-e', 'LIBRARY_FIXTURE_USER=' + user, box, 'php', '/tmp/managed.php', 'browser', ...args], { encoding: 'utf8' })
  const { root, id } = JSON.parse(run('create'))
  const tick = (action: string) => run(action, String(root), String(id))
  await login(page)
  await page.goto('/index.php/apps/library/shelves/' + root + '/sync')
  const main = page.locator('main.library-sync-page')
  await expect(main.getByRole('heading', { name: 'Shelf sync' })).toBeVisible()
  await main.getByRole('combobox', { name: 'Metadata', exact: true }).selectOption('two-way')
  await main.getByRole('combobox', { name: 'Filing', exact: true }).selectOption('current-shelf')
  await main.getByRole('button', { name: 'Save', exact: true }).click()
  tick('work')
  await page.reload()
  const resolve = main.getByRole('button', { name: 'Use catalogue value' })
  await resolve.focus()
  await resolve.press('Enter')
  tick('work')
  tick('move')
  await main.getByRole('combobox', { name: 'Show books', exact: true }).selectOption('all')
  await main.getByRole('button', { name: 'Refresh' }).click()
  await expect(main.getByText('Custom location', { exact: true })).toBeVisible()
  await main.getByRole('button', { name: 'Use shelf layout' }).click()
  await expect(main.getByText('Custom location', { exact: true })).toHaveCount(0)
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy()
})
