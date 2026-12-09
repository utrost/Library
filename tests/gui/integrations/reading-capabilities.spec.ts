import { test, expect } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test('reading capabilities and optional Files viewer leave Library checkpoints independent @reader', async ({page})=>{
  test.skip(!process.env.PW_READER_EPUB2_ID || !process.env.PW_READER_VIEWER,'Requires an explicit optional viewer configuration')
  test.setTimeout(70000)
  const id=process.env.PW_READER_EPUB2_ID!
  const version=process.env.PW_READER_VIEWER!
  await login(page)
  await page.goto('/settings/user/library')
  const panel=page.locator('#library-reading-apps')
  await panel.getByText('What each reader can sync',{exact:true}).click()
  if (version==='absent') await expect(panel.getByText('Disabled on this account. The built-in reader is available.')).toBeVisible()
  else await expect(panel.getByText('Version '+version+' is available through Files. EPUB Viewer manages its own positions.')).toBeVisible()
  await expect(panel.getByText(/Library has no verified importer for these readers/)).toBeVisible()
  const route='/apps/library/items/'+id+'/read'
  const before=await (await page.request.get(route+'/history')).json()
  await page.goto('/apps/library/items/'+id+'/open')
  await expect(page.locator('.lr-scroll')).toHaveAttribute('data-ready','')
  const source=await page.getByRole('link',{name:'Download source'}).getAttribute('href')
  expect((await page.request.get(source!)).status()).toBe(200)
  const files=await page.getByRole('link',{name:'Open in Files'}).getAttribute('href')
  await page.goto(files!)
  if (version!=='absent') {
    await expect.poll(()=>page.frames().some(f=>f.url().includes('/apps/epubviewer/'))).toBeTruthy()
    const shell=page.frames().find(f=>f.url().includes('/apps/epubviewer/'))!
    await expect(shell.locator('#book-title')).toContainText('Reader 2')
  } else {
    await expect(page).toHaveURL(url=>url.pathname.includes('/apps/files'))
  }
  expect(await (await page.request.get(route+'/history')).json()).toEqual(before)
})
