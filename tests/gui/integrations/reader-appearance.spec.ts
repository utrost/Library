import { expect, test, type Page } from '@playwright/test'
import { login, requiredPositiveIntegerEnvironment } from '../fixtures/nextcloud'

async function settle(page: Page) {
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
}

for (const edition of [2, 3]) {
  test('EPUB ' + edition + ' retains a long passage while changing appearance @reader', async ({page}) => {
    test.skip(!process.env.PW_READER_EPUB2_ID || !process.env.PW_READER_EPUB3_ID, 'Requires the synthetic reader fixtures')
    test.setTimeout(90000)
    const id = requiredPositiveIntegerEnvironment('PW_READER_EPUB' + edition + '_ID')
    await login(page)
    await page.setViewportSize({width: 320, height: 740})
    await page.evaluate(() => localStorage.setItem('library-reader-size', '22'))
    const path = '/apps/library/items/' + id + '/read?chapter=1'
    await page.goto(path)
    const view = page.locator('.lr-scroll')
    await expect(view).toHaveAttribute('data-ready', '')
    const paragraph = page.getByText(/^Long passage\./)
    const moved = page.waitForResponse(r => r.url().endsWith('/read/position') && r.ok())
    const offset = await paragraph.evaluate(el => {
      const area = el.closest('.lr-scroll')!
      const node = el.firstChild!
      const range = document.createRange()
      function top(i: number) {
        range.setStart(node, i)
        range.setEnd(node, i + 1)
        return range.getBoundingClientRect().top
      }
      let i = node.textContent!.indexOf('Stone 95 ')
      const lineTop = top(i)
      while (i > 0 && Math.abs(top(i - 1) - lineTop) < 1) --i
      area.scrollTop += lineTop - area.getBoundingClientRect().top - 1
      return i
    })
    await moved
    const requests: string[] = []
    page.on('request', req => {
      if (/\/items\/\d+\/read(?:\?|$|\/position)/.test(req.url())) requests.push(req.method())
    })
    const summary = page.getByText('Reading appearance', {exact: true})
    await page.getByRole('button', {name:'More',exact:true}).click()
    await summary.focus()
    await page.keyboard.press('Enter')
    const smaller = page.getByRole('button', {name:'Smaller text'})
    await page.keyboard.press('Tab')
    await expect(smaller).toBeFocused()
    const panel = page.locator('.lr-settings')
    const bounds = await panel.boundingBox()
    expect(bounds!.x).toBeGreaterThanOrEqual(0)
    expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(320)
    await expect(panel.locator('output')).toHaveText('22 px')
    const movements: number[] = []
    async function checkPassage() {
      await settle(page)
      const [distance, lineHeight] = await paragraph.evaluate((el, i) => {
        const range = document.createRange()
        range.setStart(el.firstChild!, i)
        range.setEnd(el.firstChild!, i + 1)
        return [Math.abs(range.getBoundingClientRect().top - el.closest('.lr-scroll')!.getBoundingClientRect().top - 1),
          parseFloat(getComputedStyle(el).lineHeight)]
      }, offset)
      movements.push(distance)
      expect(distance).toBeLessThanOrEqual(lineHeight)
    }
    await page.getByLabel('Larger text').click()
    await checkPassage()
    for (const value of ['compact','standard','relaxed']) {
      await page.getByLabel('Line spacing').selectOption(value)
      await checkPassage()
    }
    for (const value of ['light','dark']) {
      await page.getByRole('combobox', {name:'Theme', exact:true}).selectOption(value)
      const contrast = await page.locator('#library-reader').evaluate(shell => {
        function luminance(rgb: string) {
          const values = rgb.match(/\d+/g)!.slice(0, 3).map(v => {
            const x = Number(v) / 255
            return x <= .04045 ? x / 12.92 : ((x + .055) / 1.055) ** 2.4
          })
          return values[0] * .2126 + values[1] * .7152 + values[2] * .0722
        }
        const fg = luminance(getComputedStyle(shell.querySelector('article p')!).color)
        const bg = luminance(getComputedStyle(shell).backgroundColor)
        return (Math.max(fg,bg) + .05) / (Math.min(fg,bg) + .05)
      })
      expect(contrast).toBeGreaterThanOrEqual(4.5)
      await checkPassage()
    }
    await page.keyboard.press('Escape')
    await expect(summary).toBeFocused()
    await page.setViewportSize({width:740, height:320})
    await checkPassage()
    await page.setViewportSize({width:320, height:740})
    await checkPassage()
    // Include the full scroll-save debounce after the last programmatic adjustment.
    await page.waitForTimeout(800)
    expect(requests).toEqual([])
    console.log('EPUB', edition, 'maximum passage displacement (CSS px)', Math.max(...movements))
    await page.goto(path.split('?')[0])
    await expect(page.locator('#library-reader')).toHaveAttribute('data-theme','dark')
    await page.getByRole('button', {name:'More',exact:true}).click()
    await summary.click()
    await expect(page.getByLabel('Line spacing')).toHaveValue('relaxed')
    await expect(panel.locator('output')).toHaveText('24 px')
    await page.getByRole('combobox', {name:'Theme', exact:true}).selectOption('auto')
    await expect(page.locator('#library-reader')).toHaveAttribute('data-theme','auto')
  })
}

test('keyboard, touch and theme links remain readable across narrow viewports @reader', async ({ browser }) => {
  const item = process.env.PW_READER_EPUB3_ID
  test.skip(!item, 'Requires the synthetic illustrated EPUB')
  const context = await browser.newContext({ baseURL: process.env.PW_BASE_URL, hasTouch:true, viewport:{ width:320, height:680 } })
  try {
    const page = await context.newPage()
    await login(page)
    await page.goto('/apps/library/items/' + item + '/read?chapter=0')
    const reader = page.locator('#library-reader')
    const contents = reader.locator('.lr-contents summary')
    await contents.focus()
    await page.keyboard.press('Enter')
    await page.keyboard.press('Tab')
    await expect(reader.getByRole('link', {name:'Opening', exact:true})).toBeFocused()
    const outline = await page.locator(':focus').evaluate(el => {
      const css = getComputedStyle(el)
      return [css.outlineStyle, parseFloat(css.outlineWidth)]
    })
    expect(outline).toEqual(['solid', 2])
    await page.keyboard.press('Escape')
    await expect(contents).toBeFocused()
    const appearance = reader.locator('.lr-appearance summary')
    await reader.getByRole('button',{name:'More',exact:true}).tap()
    await appearance.tap()
    for (const theme of ['auto','light','dark']) {
      await page.getByRole('combobox',{name:'Theme',exact:true}).selectOption(theme)
      const contrast = await reader.evaluate(shell => {
        function luminance(color:string) {
          const [red,green,blue] = color.match(/\d+/g)!.slice(0,3).map(v => {
            const c=Number(v)/255
            return c<=0.04045 ? c/12.92 : ((c+0.055)/1.055)**2.4
          })
          return 0.2126*red + 0.7152*green + 0.0722*blue
        }
        const background = luminance(getComputedStyle(shell).backgroundColor)
        const colours = ['.lr-back', '#reader-text a', '.lr-turn a'].map(selector =>
          luminance(getComputedStyle(shell.querySelector(selector)!).color))
        return Math.min(...colours.map(c => (Math.max(c,background)+0.05)/(Math.min(c,background)+0.05)))
      })
      expect(contrast, theme + ' header, chapter and passage links').toBeGreaterThanOrEqual(4.5)
    }
    await appearance.tap()
    await reader.getByRole('link',{name:'Cross the bridge'}).tap()
    await expect(reader.locator('p[lang=ar]')).toHaveCSS('direction','rtl')
    await expect(reader.locator('.lr-scroll')).toHaveAttribute('data-ready','')
    await reader.locator('.lr-scroll').focus()
    await page.keyboard.press('ArrowLeft')
    await expect(reader.getByRole('heading', {name:'Opening'})).toBeVisible()
    await expect(reader.getByAltText('River illustration')).toHaveJSProperty('naturalWidth', 256)
    await page.setViewportSize({width:320,height:400})
    expect(await reader.evaluate(el => el.scrollWidth <= el.clientWidth)).toBeTruthy()
  } finally { await context.close() }
})
