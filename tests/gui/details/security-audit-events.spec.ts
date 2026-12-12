import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

test('Nextcloud records bounded Library audit events for real requests', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.skip(process.env.PW_AUDIT_FIXTURE !== '1', 'Requires the explicit audit fixture setup')
  const container = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
  expect(execFileSync('docker', ['inspect', '--format', '{{index .Config.Labels "library.disposable"}}', container], { encoding: 'utf8' }).trim()).toBe('personal-lists')
  const run = (...args: string[]) => execFileSync('docker', ['exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', container, ...args], { encoding: 'utf8' })
  const { root, item } = JSON.parse(run('php', '/tmp/security-audit-http.php'))
  await login(page)
  const token = await page.evaluate(() => document.head.getAttribute('data-requesttoken') || '')
  const headers = { requesttoken: token, Accept: 'application/json' }
  const route = '/apps/library'
  await page.request.post(`${route}/roots/${root}/toggle`, { form: { enabled: '0' }, headers, maxRedirects: 0 })
  await page.request.post(`${route}/roots/${root}/toggle`, { form: { enabled: '1' }, headers, maxRedirects: 0 })
  await page.request.post(`${route}/roots/${root}/delete`, { form: { confirmDeleteText: 'wrong-confirmation' }, headers, maxRedirects: 0 })
  const rejected = await page.request.post(route + '/import/metadata/preview', { form: { metadataJson: '{audit-private-body' }, headers })
  expect(rejected.status()).toBe(400)
  const exceeded = await page.request.post(route + '/health/covers/probe', { data: { limit: 31 }, headers })
  expect(exceeded.status()).toBe(400)
  const cover = await page.request.get(`${route}/items/${item}/cover`)
  expect(cover.headers()['x-library-cover-status']).toBe('placeholder')
  await page.request.post(`${route}/roots/${root}/delete`, { form: { confirmDeleteText: 'DELETE' }, headers, maxRedirects: 0 })
  await page.request.post(`${route}/roots/${root}/delete`, { form: { confirmDeleteText: 'DELETE' }, headers, maxRedirects: 0 })

  const allowed = new Set(['event_schema', 'app', 'event', 'actor_id', 'operation', 'target_type', 'target_id', 'target_count',
    'outcome', 'reason', 'request_id', 'correlation_id', 'http_status', 'limit_name', 'limit_value', 'duration_ms'])
  const cases: [string, string, string, number | undefined][] = [
    ['root.enabled', 'success', 'disabled', root], ['root.enabled', 'success', 'enabled', root],
    ['root.delete', 'rejected', 'delete confirmation mismatch', root],
    ['metadata_import.preview', 'rejected', '', undefined],
    ['diagnostics.limit_rejected', 'rejected', 'probe_limit', undefined],
    ['archive_cover.blocked', 'blocked', 'blocked-resource-limit', item],
    ['root.delete', 'success', 'confirmed_delete', root],
    ['root.delete', 'not_authorized', 'root_unavailable', root],
  ]
  const events = run('cat', '/var/www/html/data/nextcloud.log').trim().split('\n').map(line => JSON.parse(line))
    .filter(row => row.message?.startsWith('library.security_audit.') && row.data?.actor_id === requiredEnvironment('PW_USER'))
  for (const [event, outcome, reason, id] of cases) {
    const row = events.find(record => record.message === 'library.security_audit.library.' + event &&
      record.data.outcome === outcome && (!reason || record.data.reason === reason) && (id === undefined || Number(record.data.target_id) === id))
    expect(row, `${event} ${outcome} ${reason}`).toBeDefined()
    expect(Number(row.data.event_schema)).toBe(1)
    expect(row.data.request_id).toBe(row.reqId)
    expect(row.data.correlation_id).toMatch(/^libaudit-[a-f0-9]{16}$/)
    expect(Object.keys(row.data).every(key => allowed.has(key))).toBe(true)
    expect(JSON.stringify(row.data)).not.toMatch(/audit-private-filename|audit-private-body|wrong-confirmation/)
  }
})
