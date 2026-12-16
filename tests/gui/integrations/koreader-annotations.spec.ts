import { createHash } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { copyFileSync, mkdirSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { expect, test } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

test('two KOReader profiles and Library exchange, reopen and recover private EPUB annotations', { tag: '@dedicated-fixture' }, async ({ page, request }) => {
  test.skip(!process.env.PW_KOREADER_WORK, 'Requires the official KOReader runtime and a disposable Nextcloud')
  test.setTimeout(180_000)
  const work = requiredEnvironment('PW_KOREADER_WORK')
  const runtime = requiredEnvironment('PW_KOREADER_RUNTIME')
  const fixture = JSON.parse(readFileSync(join(work, 'fixture.json'), 'utf8'))
  await login(page)
  await page.goto('/settings/user/library')
  const server = await page.getByLabel('Custom sync server').inputValue()
  const pending = page.waitForEvent('download')
  await page.getByRole('link', {name:'Download KOReader annotation plugin'}).click()
  const archive = join(work, 'plugin.zip')
  await (await pending).saveAs(archive)
  for (const profile of ['A', 'B']) {
    mkdirSync(join(work, profile, 'plugins'), {recursive:true})
    execFileSync('unzip', ['-q', archive, '-d', join(work, profile, 'plugins')])
    copyFileSync(join(work, 'annotations.epub'), join(work, profile, 'annotations.epub'))
  }
  const run = (profile: 'A'|'B', action: string, values: object = {}) => {
    const home = join(work, profile)
    const result = execFileSync(join(runtime, 'luajit'), [resolve('tests/gui/fixtures/koreader-annotations.lua')], {
      cwd:runtime, timeout:30000, encoding:'utf8', env:{...process.env, SDL_VIDEODRIVER:'dummy', KO_HOME:home,
        LIBRARY_KOREADER_PLUGIN:join(home, 'plugins/library-annotations.koplugin')},
      input:JSON.stringify({book:join(home, 'annotations.epub'), action, settings:{custom_server:server,...fixture.devices[profile]},...values}),
    })
    return JSON.parse(result.match(/^LIBRARY-RESULT (.+)$/m)![1])
  }
  const sync = (profile: 'A'|'B') => {
    const result = run(profile, 'sync')
    expect(result.outcome).toBeDefined()
    expect(result.outcome.unmatched).toBe(0)
    return result
  }

  const endpoint = server + '/syncs/annotations/' + fixture.digest
  const sha256 = createHash('sha256').update(readFileSync(join(work, 'annotations.epub'))).digest('hex')
  expect((await request.post(endpoint, {data:{sha256}})).status()).toBe(401)
  const device = fixture.devices.A
  const headers = {'X-Auth-User':device.username,'X-Auth-Key':device.userkey}
  expect((await request.post(endpoint, {headers,data:{sha256:'f'.repeat(64)}})).status()).toBe(409)
  expect((await request.post(endpoint.replace(fixture.digest, 'a'.repeat(32)), {headers,data:{sha256}})).status()).toBe(404)

  const read = '/apps/library/items/' + fixture.item + '/read'
  const controls = page.getByRole('dialog',{name:'Reading tools'})
  const boot = async () => {
    await page.goto(read + '?chapter=1')
    await expect(page.locator('.lr-scroll article')).toContainText('A note survives the connection.')
  }
  const select = async (target: string, nth = 0) => {
    await page.locator('.lr-scroll article p').filter({hasText:target}).nth(nth).evaluate(el => {
      const selection = getSelection()!
      const range = document.createRange()
      range.selectNodeContents(el)
      selection.removeAllRanges()
      selection.addRange(range)
      document.dispatchEvent(new Event('selectionchange'))
    })
  }
  const openNotes = async () => {
    await page.getByRole('button',{name:'Reading tools',exact:true}).click()
    await controls.getByText('Bookmarks and notes',{exact:true}).click()
  }
  const rows = () => controls.locator('details').filter({has:page.getByText('Bookmarks and notes',{exact:true})}).getByRole('listitem')
  const row = (text: string) => rows().filter({hasText:text})
  const readMarks = async () => await (await page.request.get(read.replace(/\/read$/, '/tools/marks') + '?revision='
    + await page.locator('[data-revision]').first().getAttribute('data-revision'))).json()

  await boot()
  const repeated = 'A 🐚 repeated phrase waits here.'
  await select(repeated, 1)
  await page.locator('.library-selection-actions').getByRole('button',{name:'Highlight',exact:true}).click()
  await expect(page.locator('.library-selection-actions')).toContainText('Private highlight saved')
  await select('A shared phrase appears in both chapters.')
  await page.locator('.library-selection-actions').getByRole('button',{name:'Add note',exact:true}).click()
  await controls.getByRole('textbox',{name:'Note',exact:true}).fill('Library note')
  await controls.getByRole('button',{name:'Add note',exact:true}).click()
  await expect(row('Library note')).toBeVisible()

  const first = sync('A')
  expect(first.entries).toHaveLength(2)
  expect(first.entries.find((entry: any) => entry.text === repeated).anchor).toMatchObject({occurrence:1,total:2})
  run('A','reopen',{note:'Library note',quote:'A shared phrase appears in both chapters.'})
  expect(sync('B').entries).toHaveLength(2)

  run('A','add',{quote:'A note survives the connection.',note:'Native note'})
  run('A','add',{quote:'Choose the exact destination.'})
  const lost = run('A','lost')
  expect(lost.status).toBe(0)
  expect(sync('A').entries).toHaveLength(4)
  expect(sync('B').entries).toHaveLength(4)
  await boot()
  await openNotes()
  await expect(row('Native note')).toBeVisible()
  await row('Native note').getByRole('button',{name:/Section 2/}).click()
  await expect(controls).toBeHidden()
  expect(await page.evaluate(() => (globalThis.CSS as any).highlights.get('reading-match').size)).toBe(1)

  // Both devices were offline from the same base. Retain their note versions.
  run('A','edit',{previous:'Native note',note:'Offline from A'})
  run('B','edit',{previous:'Native note',note:'Offline from B'})
  sync('A')
  expect(sync('B').outcome.conflicts).toBe(1)
  expect(sync('A').entries.map((entry: any) => entry.note)).toEqual(expect.arrayContaining(['Offline from A','Offline from B']))
  expect(sync('B').entries).toHaveLength(5)

  await boot()
  await openNotes()
  await row('Offline from A').getByRole('button',{name:'Edit',exact:true}).click()
  await controls.getByRole('textbox',{name:'Note',exact:true}).fill('Edited in Library')
  await controls.getByRole('button',{name:'Save changes',exact:true}).click()
  await expect(row('Edited in Library')).toBeVisible()
  await row('Offline from B').getByRole('button',{name:'Remove',exact:true}).click()
  await expect(row('Offline from B')).toHaveCount(0)
  expect(sync('A').entries.map((entry: any) => entry.note)).toContain('Edited in Library')
  expect(sync('B').entries).toHaveLength(4)
  run('B','remove',{note:'Library note'})
  expect(sync('B').entries).toHaveLength(3)
  expect(sync('A').entries).toHaveLength(3)
  await boot()
  await openNotes()
  await expect(rows()).toHaveCount(3)
  await expect(row('Library note')).toHaveCount(0)
  await expect(row('Choose the exact destination.')).toContainText('Section 1')
  await row('Edited in Library').getByRole('button',{name:'Remove',exact:true}).click()
  await expect(row('Edited in Library')).toHaveCount(0)
  const replay = await request.post(endpoint, {headers, data:lost.sent})
  expect(replay.status()).toBe(200)
  expect((await replay.json()).entries).toHaveLength(2)
  expect((await readMarks()).entries).toHaveLength(2)

  const token = await page.evaluate(() => (window as any).OC.requestToken)
  const requestHeaders = {requesttoken:token}
  const link = '/apps/library/reading-apps/documents'
  expect((await page.request.post(link + '/forget', {headers:requestHeaders, data:{document:fixture.digest}})).status()).toBe(200)
  expect((await page.request.post(link, {headers:requestHeaders, data:{itemId:fixture.item}})).status()).toBe(200)
  expect(run('A','sync').outcome.retry).toBe(true)
  expect(sync('A').entries).toHaveLength(2)
  expect(run('B','sync').outcome.retry).toBe(true)
  expect(sync('B').entries).toHaveLength(2)
})
