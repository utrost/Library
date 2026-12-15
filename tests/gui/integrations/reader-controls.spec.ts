import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test('PDF links, keyboard scope, page bookmarks and cross-page highlights @reader', async ({page, context}) => {
  const id = process.env.PW_READER_CONTROLS_PDF
  test.skip(!id, 'Requires the three-page linked PDF fixture')
  await login(page)
  await page.goto('/apps/library/items/' + id + '/fixed')
  const frame = page.frameLocator('#fixed-reader-shell iframe')
  const pageNumber = frame.locator('#page')
  const viewport = frame.locator('#viewport')
  const internal = frame.getByRole('link', {name:'Go to linked passage'})
  await expect(page.locator('#reader-web-link')).toBeHidden()
  await internal.focus()
  await page.keyboard.press('Enter')
  await expect(pageNumber).toHaveValue('3')
  await frame.getByRole('button', {name:'Return to passage'}).click()
  await expect(pageNumber).toHaveValue('1')
  await context.route('https://example.org/**', route => route.fulfill({body:'Fixture destination'}))
  await frame.getByRole('link', {name:'https://example.org/'}).click()
  const webLink = page.getByRole('dialog', {name:'Open web link'}).getByRole('link')
  await expect(webLink).toBeFocused()
  await expect(webLink).toHaveAttribute('href','https://example.org/')
  const [outside] = await Promise.all([page.waitForEvent('popup'), webLink.click()])
  await expect(outside.locator('body')).toHaveText('Fixture destination')
  await outside.close()
  await viewport.focus()
  await page.keyboard.press('Shift+ArrowRight')
  await expect(pageNumber).toHaveValue('1')
  await page.keyboard.press('ArrowRight')
  await expect(pageNumber).toHaveValue('2')
  await frame.getByRole('button', {name:'Bookmark page'}).click()
  await expect(frame.locator('#feedback')).toHaveText('Page bookmarked')
  await frame.getByRole('button', {name:'Bookmarks and notes'}).click()
  const dialog = frame.getByRole('dialog', {name:'Reading tools'})
  await expect(dialog.getByRole('button', {name:/Page 2 · Bookmark/i})).toBeVisible()
  await page.keyboard.press('End')
  await expect(pageNumber).toHaveValue('2')
  await dialog.getByRole('button',{name:'Close',exact:true}).click()
  await pageNumber.fill('1')
  await pageNumber.press('Enter')
  await frame.locator('#fit').selectOption('0.5')
  await frame.locator('#layout').selectOption('continuous')
  const first = frame.getByText('Select this ordinary passage.', {exact:true})
  const second = frame.getByText('Second page for bookmarks', {exact:true})
  await expect(second).toBeAttached()
  await first.dblclick()
  const actions = frame.locator('.library-selection-actions')
  await expect(actions).toBeVisible()
  await first.evaluate(element => {
    const end = [...document.querySelectorAll('.textLayer span')].find(el => el.textContent === 'Second page for bookmarks')!
    const range = document.createRange()
    range.setStart(element.firstChild!, 0)
    range.setEnd(end.firstChild!, end.textContent!.length)
    const selection = getSelection()!
    selection.removeAllRanges()
    selection.addRange(range)
  })
  const saved = () => page.waitForResponse(r => r.request().method()==='POST' && r.url().includes('/tools/marks'))
  const [write] = await Promise.all([saved(), actions.getByRole('button', {name:'Highlight',exact:true}).click()])
  expect(write.ok()).toBeTruthy()
  const marks = write.request().postDataJSON().entries.filter((entry: {kind:string}) => entry.kind==='highlight')
  expect(marks.map((entry: {section:number,quote:string}) => [entry.section,entry.quote])).toEqual([
    [0,'Select this ordinary passage.'],[1,'Second page for bookmarks'],
  ])
  expect(marks.every((entry: {rects:number[][]}) => entry.rects.length > 0)).toBeTruthy()
  const [undo] = await Promise.all([saved(), actions.getByRole('button', {name:'Undo'}).click()])
  expect(undo.ok()).toBeTruthy()
  expect(undo.request().postDataJSON().entries.map((entry:{kind:string}) => entry.kind)).toEqual(['bookmark'])
  await Promise.all([
    page.waitForResponse(r => r.request().method()==='GET' && r.url().includes('/tools/marks')),
    page.reload(),
  ])
  let releaseRefresh!: () => void
  const refresh = new Promise<void>(resolve => { releaseRefresh = resolve })
  await page.route('**/tools/marks?**', async route => { await refresh; await route.continue() }, {times:1})
  try {
    await frame.getByRole('button', {name:'Bookmarks and notes'}).click()
    await expect(dialog).toBeVisible()
    await expect(dialog.getByRole('button', {name:/Page 2 · Bookmark/i})).toHaveCount(0)
  } finally { releaseRefresh() }
  await dialog.getByRole('button', {name:/Page 2 · Bookmark/i}).click()
  await expect(pageNumber).toHaveValue('2')
  await page.setViewportSize({width:390,height:844})
  await expect(frame.locator('#reader-more')).toBeVisible()
  await expect(frame.locator('#layout')).toBeHidden()
  await expect(frame.locator('#next')).toBeVisible()
  const arrow = await frame.locator('#next').boundingBox()
  expect(Math.min(arrow!.width,arrow!.height)).toBeGreaterThanOrEqual(44)
  const toolbar = frame.getByRole('navigation', {name:'Reading controls'})
  expect((await toolbar.boundingBox())!.height).toBeLessThan(132)
  const contrast = await page.locator('#fixed-reader-shell header a').first().evaluate(link => {
    const luminance = (color:string) => {
      const components = color.match(/\d+/g)!.slice(0,3).map(value => {
        const channel = Number(value) / 255
        return channel <= .04045 ? channel / 12.92 : ((channel + .055) / 1.055) ** 2.4
      })
      return components[0] * .2126 + components[1] * .7152 + components[2] * .0722
    }
    const fg = luminance(getComputedStyle(link).color)
    const bg = luminance(getComputedStyle(link.closest('header')!).backgroundColor)
    return (Math.max(fg,bg)+.05)/(Math.min(fg,bg)+.05)
  })
  expect(contrast).toBeGreaterThanOrEqual(4.5)
  await frame.locator('#reader-more').click()
  await expect(frame.locator('#layout')).toBeVisible()
  await page.setViewportSize({width:844,height:390})
  await expect(frame.locator('#layout')).toBeVisible()
  await expect(frame.locator('#reader-more')).toBeHidden()
})

test('phone EPUB puts search in reach and secondary controls under More @reader', async ({page}) => {
  const id = process.env.PW_READER_EPUB2_ID
  test.skip(!id, 'Requires the synthetic EPUB')
  await page.setViewportSize({width:390,height:844})
  await login(page)
  await page.goto('/apps/library/items/' + id + '/read')
  const more = page.getByRole('button', {name:'More',exact:true})
  const appearance = page.locator('.lr-appearance summary')
  await expect(appearance).toBeHidden()
  await page.getByRole('button', {name:'Find',exact:true}).click()
  await expect(page.getByRole('dialog', {name:'Reading tools'})).toBeVisible()
  await page.keyboard.press('Escape')
  await more.click()
  await expect(appearance).toBeVisible()
  await expect(more).toHaveAttribute('aria-expanded','true')
  await page.keyboard.press('Escape')
  await expect(more).toBeFocused()
  await expect(appearance).toBeHidden()
})
