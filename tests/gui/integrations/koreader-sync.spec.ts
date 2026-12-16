import { createHash } from 'node:crypto'
import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test('two KOReader devices, offline conflicts, backward reading and disconnect @reading-apps', async ({ page, request }) => {
  const itemId = process.env.PW_READER_EPUB2_ID
  test.skip(!itemId, 'Requires a disposable EPUB fixture')
  await page.setViewportSize({width:375,height:720})
  await login(page)
  await page.goto('/settings/user/library')
  const panel = page.locator('#library-reading-apps')
  const server = await panel.getByLabel('Custom sync server').inputValue()
  const labels = ['Device A ', 'Device B '].map(label => label + Date.now())
  const devices: Record<string,string>[] = []
  let digest = ''
  const openBooks = async () => {
    const summary = panel.locator('summary').filter({ hasText:'Books to sync with KOReader' })
    if (!await panel.getByLabel('Library publication number').isVisible()) await summary.click()
  }
  try {
    for (const label of labels) {
      await panel.getByLabel('KOReader device name').fill(label)
      await panel.getByRole('button',{name:'Create sync login'}).press('Enter')
      await expect(panel.getByLabel('Sync username')).toBeFocused()
      devices.push({
        'X-Auth-User':await panel.getByLabel('Sync username').inputValue(),
        'X-Auth-Key':createHash('md5').update(await panel.getByLabel('Sync password').inputValue()).digest('hex'),
      })
      await panel.getByRole('button',{name:'Done',exact:true}).click()
      await expect(panel.getByRole('listitem').filter({hasText:label})).toBeVisible()
    }
    const check = panel.getByRole('listitem').filter({ hasText:labels[0] }).getByRole('button',{name:'Check device activity'})
    const checkUrl = (await panel.getByRole('status').getAttribute('data-check-url'))!
    await page.route('**' + checkUrl, route => route.fulfill({ status:503, body:'' }), {times:1})
    await check.press('Enter')
    await expect(panel.getByRole('status')).toContainText('temporarily unavailable')
    await check.press('Enter')
    await expect(panel.getByRole('status')).toContainText('Awaiting first request')
    await expect(panel.getByRole('status')).toContainText('has not synced a book')
    const details = await page.context().newPage()
    await details.goto('/apps/library/items/' + itemId)
    await details.getByText('More actions', {exact:true}).click()
    await details.getByRole('link',{name:'KOReader progress sync'}).click()
    await details.getByRole('button',{name:'Enable progress sync for this book'}).click()
    await expect(details.getByRole('status')).toContainText('Push or pull')
    await page.reload()
    await openBooks()
    const row = panel.locator('[data-documents] li').filter({hasText:'Library publication number ' + itemId})
    digest = (await row.locator('[data-forget]').getAttribute('data-forget'))!
    const point = {document:digest,progress:'/body/DocFragment[1]/body/p[8].4',percentage:0.65,device:'Test',device_id:'A'}
    const pull = (n: number) => request.get(server + '/syncs/progress/' + digest,{headers:devices[n]})
    const push = (n: number, data: object) => request.put(server + '/syncs/progress',{headers:devices[n],data})
    expect((await request.get(server + '/users/auth')).status()).toBe(401)
    for (const headers of devices) expect((await request.get(server + '/users/auth',{headers})).status()).toBe(200)
    await check.press('Enter')
    await expect(panel.getByRole('status')).toContainText('Last successful device request')
    await expect(panel.getByRole('status')).toContainText('has not synced a book')
    expect(await (await pull(0)).json()).not.toHaveProperty('progress')
    await details.reload()
    await expect(details.getByRole('status')).toContainText('KOReader has synced this edition.')
    await details.close()
    expect((await pull(1)).status()).toBe(200)
    expect((await push(0,point)).status()).toBe(200)
    expect((await push(0,point)).status()).toBe(200)
    expect((await push(1,{...point,device_id:'B'})).status()).toBe(409)
    expect(await (await pull(1)).json()).toMatchObject(point)
    const earlier = {...point,progress:'/body/DocFragment[1]/body/p[2].2',percentage:0.1,device_id:'B'}
    expect((await push(1,earlier)).status()).toBe(200)
    expect((await push(0,point)).status()).toBe(409)
    expect(await (await pull(0)).json()).toMatchObject(earlier)
    expect((await push(0,{...point,percentage:2})).status()).toBe(400)
    expect((await push(0,{...point,progress:'a'.repeat(2049)})).status()).toBe(400)
    const catalogue = await page.context().newPage()
    const base = '/apps/library/items/' + itemId
    const nativeBefore = await (await catalogue.request.get(base + '/read/history')).json()
    const widget = await catalogue.request.get('/ocs/v2.php/apps/dashboard/api/v1/widget-items?format=json&widgets[]=library&limit=12',
      { headers:{'OCS-APIRequest':'true'} })
    expect((await widget.json()).ocs.data.library.some((entry: {subtitle:string}) => entry.subtitle.includes('KOReader') && entry.subtitle.includes('10%'))).toBe(true)
    await catalogue.goto('/apps/library/?home=1')
    const card = catalogue.locator('.library-home-card').filter({ hasText:'Resume in KOReader' }).first()
    await expect(card).toContainText('10% read')
    await card.locator('.library-cover-title-button').click()
    const activity = catalogue.locator('.library-reading-activity').filter({ hasText:'KOReader' })
    await expect(activity).toContainText('pulling progress')
    await catalogue.route('**/read/history?adapter=koreader', route=>route.fulfill({status:503,body:''}), {times:1})
    await activity.getByText('Reading history',{exact:true}).press('Enter')
    await expect(activity.getByRole('status')).toContainText('could not be loaded')
    await activity.getByRole('button',{name:'Retry'}).click()
    await expect(activity.getByRole('button',{name:'Restore this place'}).first()).toBeVisible()
    // A device advances while the chooser is open.
    expect((await push(0,{...point,percentage:0.80})).status()).toBe(200)
    await activity.getByRole('button',{name:'Restore this place'}).first().click()
    await expect(activity.getByRole('status')).toContainText('saved place changed')
    const selected = activity.getByRole('listitem').filter({hasText:'65% read'}).first()
    await selected.getByRole('button',{name:'Restore this place'}).press('Enter')
    await expect(activity.getByRole('status')).toContainText('Pull progress in KOReader')
    expect(await (await pull(1)).json()).toMatchObject({progress:point.progress,percentage:0.65,device:'Library'})
    expect(await (await catalogue.request.get(base+'/read/history')).json()).toEqual(nativeBefore)
    await catalogue.close()
    await check.press('Enter')
    await expect(panel.getByRole('status')).toContainText('Last position sync')
    await row.getByRole('button',{name:'Stop syncing this book'}).click()
    await expect(row).toHaveCount(0)
    expect((await pull(0)).status()).toBe(404)
    expect((await push(1,earlier)).status()).toBe(404)
  } finally {
    for (let n=0; n<devices.length; n++) {
      const row = panel.getByRole('listitem').filter({hasText:labels[n]})
      await row.getByRole('button',{name:'Disconnect device'}).click()
      await expect(row).toHaveCount(0)
      expect((await request.get(server+'/users/auth',{headers:devices[n]})).status()).toBe(401)
    }
  }
})
