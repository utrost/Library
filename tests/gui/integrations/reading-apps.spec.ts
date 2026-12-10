import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test('OPDS device login, acquisition, private history and revocation @reading-apps', async ({page, playwright, baseURL}) => {
  test.skip(!process.env.PW_READER_EPUB2_ID || !process.env.PW_OPDS_APP_PASSWORD, 'Requires the synthetic reader fixtures')
  await login(page)
  await page.goto('/settings/user/library')
  const panel = page.locator('#library-reading-apps')
  await expect(panel).toBeVisible()
  const label = 'OPDS test ' + Date.now()
  const user = process.env.PW_USER!
  const password = process.env.PW_OPDS_APP_PASSWORD!
  await panel.getByLabel('Device name', {exact:true}).fill(label)
  await panel.getByLabel('Nextcloud app password').fill(password)
  await panel.getByRole('button', {name:'Connect reader'}).click()
  const device = panel.getByRole('listitem').filter({hasText:label})
  await expect(device).toBeVisible()
  const client = await playwright.request.newContext({baseURL, httpCredentials:{username:user,password,send:'always'}})
  const noAuth = await playwright.request.newContext({baseURL})
  const url = '/apps/library/opds'
  try {
    expect((await noAuth.get(url)).status()).toBe(401)
    const feed = await client.get(url)
    expect(feed.status()).toBe(200)
    expect(feed.headers()['cache-control']).toContain('no-store')
    expect(feed.headers()['content-type']).toContain('application/atom+xml')
    const root = await feed.text()
    expect(root).toContain('rel="subsection"')
    expect(root).toContain('opensearchdescription+xml')
    const detail = await client.get(url + '?view=books')
    expect(detail.status()).toBe(200)
    const xml = await detail.text()
    const links = await page.evaluate(xml => {
      const doc = new DOMParser().parseFromString(xml,'application/xml')
      return Array.from(doc.querySelectorAll('entry link[rel="http://opds-spec.org/acquisition"]'),e=>e.getAttribute('href')!)
    }, xml)
    expect(links.length).toBeGreaterThan(0)
    const file = await client.get(links[0])
    expect(file.status()).toBe(200)
    const bytes = await file.body()
    expect(bytes.subarray(0,2).toString()).toBe('PK')
    const range = await client.get(links[0],{headers:{Range:'bytes=0-31'}})
    expect(range.status()).toBe(206)
    expect((await range.body()).equals(bytes.subarray(0,32))).toBeTruthy()
    expect((await client.get(url + '?view=books&q=nonexistent0123456789')).status()).toBe(200)
    const empty = await (await client.get(url + '?view=books&q=nonexistent0123456789')).text()
    expect(empty).not.toContain('<entry>')
    expect((await client.get(url+'/search.xml')).headers()['content-type']).toContain('opensearchdescription+xml')
    const cover = await client.get(links[0].replace(/\/file$/, '/cover'))
    expect(cover.status()).toBe(200)
    expect(cover.headers()['content-type']).toContain('image/')
  } finally {
    await device.getByRole('button',{name:'Disconnect device'}).click()
    await expect(panel.getByRole('status')).toContainText('Device disconnected')
    expect((await client.get(url)).status()).toBe(401)
    await client.dispose()
    await noAuth.dispose()
  }
})
