import { execFileSync } from 'node:child_process'
import { mkdirSync } from 'node:fs'
import { chromium, firefox, expect } from '@playwright/test'
import { createTemporaryAppPassword } from './temporary-app-password.mjs'

const container = process.env.NC_CONTAINER || 'nextcloud'
const base = process.env.NC_URL || 'http://localhost:8088'
const out = process.env.EVIDENCE_DIR || '/tmp/library-author-preferred-suggestions'
mkdirSync(out, { recursive: true, mode: 0o700 })
const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
for (const name of ['author_directory_fixture', 'author_preferred_suggestions_integration', 'author_search_bounds_integration']) {
  docker('exec', '-u', 'root', container, 'rm', '-rf', `/tmp/${name}.php`)
  docker('cp', `tests/php/${name}.php`, `${container}:/tmp/${name}.php`)
  docker('exec', '-u', 'root', container, 'chmod', '0644', `/tmp/${name}.php`)
  docker('exec', '-u', 'www-data', container, 'test', '-f', `/tmp/${name}.php`)
}
let fixtureCreated = false
try {
  docker('exec', '-u', 'www-data', container, 'php', '/tmp/author_directory_fixture.php', 'setup')
  fixtureCreated = true
  const result = JSON.parse(docker('exec', '-u', 'www-data', container, 'php', '/tmp/author_preferred_suggestions_integration.php'))
  const bounds = JSON.parse(docker('exec', '-u', 'www-data', container, 'php', '/tmp/author_search_bounds_integration.php'))
  if (!bounds.passed) throw new Error('Author search bounds failed')
  const text = createTemporaryAppPassword(container, result.uid, 'author-preferred-smoke')
  const token = text.match(/app password is:\s*(\S+)/i)?.[1] || text.match(/app password:\s*\n\s*(\S+)/i)?.[1]
  if (!token) throw new Error('Could not create fixture app password')
  const authorization = `Basic ${Buffer.from(`${result.uid}:${token}`).toString('base64')}`
  for (const [engine, driver] of Object.entries({ chromium, firefox })) {
    const browser = await driver.launch()
    try {
      const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })
      await context.route('**/*', route => route.continue({ headers: { ...route.request().headers(), ...(new URL(route.request().url()).origin === new URL(base).origin ? { authorization } : {}) } }))
      const page = await context.newPage()
      const errors = []
      page.on('pageerror', error => errors.push(error.message))
      await page.goto(`${base}/apps/library/`)
      const panel = page.locator('.library-sidebar-filters')
      await panel.getByRole('button', { name: 'Add filter', exact: true }).click()
      await panel.getByRole('option', { name: 'Author', exact: true }).click()
      await panel.locator('.rule-operator').selectOption('contains')
      await panel.locator('.rule-value').fill('Preferred')
      const matchesTyped = url => JSON.parse(url.searchParams.get('rules') || '{"rows":[]}').rows.some(
        row => row.field === 'creator' && row.op === 'contains' && row.values[0] === 'Preferred')
      const [filteredCatalogue] = await Promise.all([
        page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/apps/library/catalogue') && matchesTyped(new URL(response.url())), { timeout: 20000 }),
        panel.getByRole('button', { name: 'Apply filter', exact: true }).click(),
      ])
      if (!filteredCatalogue.ok()) throw new Error(`${engine} author catalogue returned HTTP ${filteredCatalogue.status()}`)
      await expect(page).toHaveURL(matchesTyped, { timeout: 20000 })
      await expect(page.locator('.library-cover-card')).toHaveCount(2)
      await panel.getByRole('button', { name: 'Add filter', exact: true }).click()
      await panel.getByRole('option', { name: 'Author', exact: true }).click()
      await panel.locator('.rule-value').fill('Doe')
      const choice = panel.getByRole('option', { name: /^John Preferred \(#\d+\)$/ })
      await expect(choice).toBeVisible()
      await choice.scrollIntoViewIfNeeded()
      await page.screenshot({ path: `${out}/${engine}-preferred-suggestion.png`, animations: 'disabled' })
      await choice.click()
      await expect(panel.getByRole('button', { name: /^Author Selected directory entry John Preferred \(#\d+\)$/ })).toBeVisible()
      await expect(page).toHaveURL(url => matchesTyped(url) && JSON.parse(url.searchParams.get('rules')).rows.some(
        row => row.field === 'creator' && row.op === 'identity' && /^[1-9]\d*$/.test(row.values[0])))
      await expect(page.locator('.library-cover-card')).toHaveCount(2)
      if (errors.length) throw new Error(`${engine} page errors: ${errors.join('; ')}`)
      await context.close()
    } finally { await browser.close() }
  }
  console.log(JSON.stringify({ passed: true, preferredFromSortName: true, filteredSuggestions: true, sourceCreditsPreserved: true, engines: ['chromium', 'firefox'] }))
} finally {
  if (fixtureCreated) docker('exec', '-u', 'www-data', container, 'php', '/tmp/author_directory_fixture.php', 'cleanup')
  for (const name of ['author_directory_fixture', 'author_preferred_suggestions_integration', 'author_search_bounds_integration']) docker('exec', container, 'rm', '-f', `/tmp/${name}.php`)
}
