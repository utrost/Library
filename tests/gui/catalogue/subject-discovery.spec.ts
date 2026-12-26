import { execFileSync } from 'node:child_process'
import { readFileSync, writeFileSync } from 'node:fs'
import { expect, test, type Page } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'
import { addRule, ruleValues } from '../fixtures/catalogue-rules'

const fixturePath = process.env.PW_SUBJECT_FIXTURE
test.skip(!fixturePath, 'Requires the disposable subject upgrade fixture')

function fixture() {
  return JSON.parse(readFileSync(fixturePath!, 'utf8'))
}

function advance(...args: string[]) {
  const instance = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
  expect(execFileSync('docker', ['inspect', '--format', '{{index .Config.Labels "library.disposable"}}', instance], { encoding: 'utf8' }).trim()).toBe('personal-lists')
  return execFileSync('docker', ['exec', '-u', 'www-data', '-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', instance,
    'php', '/tmp/library-subject-discovery.php', ...args], { encoding: 'utf8', timeout: 120_000 })
}

for (const width of [1280, 390]) test('focused subject publications at ' + width + ' px', { tag: '@dedicated-fixture' }, async ({ page }) => {
  const { owner, reader, grant } = JSON.parse(advance('focused-topic'))
  await page.setViewportSize({ width, height: 844 })
  await login(page, owner, 'Disposable-topic-browser-2026')
  await page.goto('/apps/library/?subjects=1&shelf=Topic+shelf')
  const directory = page.locator('.library-subject-directory')
  await directory.getByRole('button', { name: 'Browse topic Cameras', exact: true }).press('Enter')
  const preview = directory.locator('.subject-publications')
  await expect(preview.getByRole('heading', { level: 1, name: 'Cameras' })).toBeVisible()
  await expect(preview.getByRole('status').first()).toHaveText('3 publications')
  const books = preview.locator('.library-collection-book')
  await expect(books).toHaveCount(3)
  for (const title of ['Crossover', 'Orbit', 'Private']) {
    const row = books.filter({ has: page.locator('.author-book-title', { hasText: title }) })
    await expect(row.getByText('Writer of ' + title, { exact: true })).toBeVisible()
    await expect(row.locator('.author-book-title')).toHaveAttribute('href', /details=\d+/)
  }
  expect(await preview.evaluate(el => el.scrollWidth <= document.documentElement.clientWidth)).toBe(true)
  await preview.getByRole('link', { name: 'Show publications' }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('subject') === 'Cameras' && url.searchParams.get('shelf') === 'Topic shelf')
  await expect(page.locator('.library-cover-card')).toHaveCount(3)
  await page.goBack()
  await preview.getByRole('button', { name: 'All subjects' }).click()
  await expect(directory.getByRole('heading', { level: 1 })).toHaveText('Subjects')

  const token = await page.locator('#library-vue-root').getAttribute('data-request-token')
  for (const child of ['Hard science fiction', 'Science fiction romance']) {
    expect((await page.request.post('/apps/library/catalogue/subjects/relationship', {
      headers: { requesttoken: token! }, data: { child, parent: 'Fiction' },
    })).ok()).toBe(true)
  }
  await page.goto('/apps/library/?subjects=1&topic=Fiction')
  await expect(preview.getByRole('status').first()).toHaveText('2 publications')
  await expect(books.locator('.author-book-title')).toHaveText(['Crossover', 'Orbit'])
  await page.goto('/apps/library/?subjects=1&topic=Cameras&shelf=Another+shelf')
  await expect(preview.getByRole('status').first()).toHaveText('0 publications')
  await expect(preview.getByText('No matching publications.')).toBeVisible()

  const recipient = await page.context().browser()!.newPage({ viewport: { width, height: 844 } })
  try {
    await login(recipient, reader, 'Disposable-topic-browser-2026')
    await recipient.goto('/apps/library/?subjects=1&topic=Cameras&share=' + grant)
    const shared = recipient.locator('.subject-publications')
    await expect(shared.getByRole('status').first()).toHaveText('2 publications')
    await expect(shared.locator('.author-book-title')).toHaveText(['Crossover', 'Orbit'])
    await shared.locator('.author-book-title').first().click()
    await expect(recipient).toHaveURL(url => url.searchParams.get('grant') === String(grant) && url.searchParams.has('details'))
  } finally { await recipient.close() }
})

for (const mobile of [false, true]) test('follow a scoped subject branch from a book' + (mobile ? ' @mobile' : ''), { tag: '@dedicated-fixture' }, async ({ page, browser }) => {
  const { owner, reader, grant, book } = JSON.parse(advance('tree-ui'))
  await login(page, owner, 'Disposable-topic-browser-2026')
  await page.goto('/apps/library/?subjects=1')
  const directory = page.locator('.library-subject-directory')
  await expect(directory.getByText('Your subjects are currently a flat list')).toBeVisible()
  await directory.getByRole('button', { name: 'Review a subject draft' }).click()
  await expect(directory.locator('input[type=file]')).toBeFocused()
  await page.reload()
  await directory.getByRole('button', { name: 'Add a broader topic' }).click()
  await expect(directory.getByLabel('Narrower subject')).toBeFocused()
  await directory.getByLabel('Narrower subject').fill('Hard science fiction')
  await directory.getByLabel('Broader subject', { exact: true }).fill('Science fiction')
  await directory.getByRole('button', { name: 'Add relationship' }).click()
  await expect(directory.getByRole('heading', { name: 'Hard science fiction' })).toBeVisible()
  const token = await page.locator('#library-vue-root').getAttribute('data-request-token')
  for (const [child, parent] of [['Science fiction','Fiction'], ['Science fiction romance','Romance'], ['Science fiction romance','Science fiction'], ['Hidden leaf','Private root']]) {
    const response = await page.request.post('/apps/library/catalogue/subjects/relationship', { headers: { requesttoken: token! }, data: { child, parent } })
    expect(response.ok()).toBe(true)
  }
  await page.goto('/apps/library/?shelf=Topic+shelf')
  if (mobile) await page.locator('.library-mobile-filter-trigger').click()
  const form = page.locator(mobile ? '.library-mobile-filter-form' : '.library-sidebar-filters')
  await expect(form.getByRole('link',{ name:'Browse subjects' })).toHaveAttribute('href',/shelf=Topic\+shelf/)
  const row = await addRule(form, 'subject', 'topic')
  const input = row.locator('.rule-value')
  await input.fill('Fiction')
  await expect(form.getByRole('option', {name:'Fiction', exact:true})).toBeVisible()
  await form.getByRole('option', {name:'Fiction', exact:true}).click()
  await expect(page).toHaveURL(url => ruleValues(url, 'subject', 'topic').includes('Fiction'))
  if (mobile && await form.isVisible()) await page.keyboard.press('Escape')
  const card = page.locator('.library-cover-card').filter({ has: page.getByText('Crossover', {exact:true}) })
  await card.getByRole('button',{name:/Quick view/}).click()
  const quick = page.locator('.library-quick-subjects')
  await quick.getByRole('link',{name:'Browse topic Science fiction romance'}).click()
  await expect(directory.getByRole('heading',{name:'Science fiction romance'})).toBeVisible()
  await expect(page).toHaveURL(url => url.searchParams.get('shelf') === 'Topic shelf')
  await page.goBack()
  await expect(quick).toBeVisible()
  await expect(page).toHaveURL(url => ruleValues(url, 'subject', 'topic').includes('Fiction') && url.searchParams.get('item') === String(book))
  await page.getByRole('link',{name:'Full details',exact:true}).click()
  const paths = page.locator('.library-subject-paths')
  await paths.getByRole('button',{name:'Subject paths'}).click()
  await expect(paths.locator('li')).toHaveCount(2)
  await expect(paths.locator('li').filter({ hasText: /Fiction.*Science fiction.*Science fiction romance/ })).toHaveCount(1)
  await expect(paths.locator('li').filter({ hasText: /Romance.*Science fiction romance/ })).toHaveCount(1)
  await expect(paths.getByRole('link',{name:'Fiction',exact:true})).toHaveAttribute('href',/shelf=Topic\+shelf/)

  const shared = await browser.newPage()
  try {
    await login(shared,reader,'Disposable-topic-browser-2026')
    await shared.goto('/apps/library/?subjects=1&share='+grant)
    await expect(shared.locator('.subject-list').first()).toBeVisible()
    await expect(shared.getByRole('button',{name:'Add a broader topic'})).toHaveCount(0)
    for (const [term, expected] of [['Fiction',true],['Private',false]] as const) {
      const response = await shared.request.get('/apps/library/catalogue/subject-suggestions',{params:{share:grant,subjectSearch:term,includeBranches:'1'}})
      expect(response.ok()).toBe(true)
      expect((await response.json()).subjects.includes(expected ? 'Fiction' : 'Private root')).toBe(expected)
    }
    await shared.goto('/apps/library/?share='+grant+'&subject=Fiction')
    await shared.locator('.library-cover-card').filter({ has: shared.getByText('Crossover',{exact:true}) }).getByRole('button',{name:/Quick view/}).click()
    await shared.locator('.library-quick-subjects').getByRole('link',{name:'Browse topic Science fiction romance'}).click()
    await expect(shared).toHaveURL(url => url.searchParams.get('share')===String(grant) && url.searchParams.get('topic')==='Science fiction romance')
    await shared.goBack()
    await expect(shared.locator('.library-quick-subjects')).toBeVisible()
    await shared.goto('/apps/library/?details='+book+'&grant='+grant)
    const sharedPaths = shared.locator('.library-subject-paths')
    await sharedPaths.getByRole('button',{name:'Subject paths'}).click()
    await expect(sharedPaths.locator('li')).toHaveCount(2)
    await sharedPaths.getByRole('link',{name:'Fiction',exact:true}).click()
    await expect(shared).toHaveURL(url => url.searchParams.get('share')===String(grant) && url.searchParams.get('topic')==='Fiction')
  } finally { await shared.close() }
})

test('keyboard subject suggestions respect the shared catalogue', { tag: '@dedicated-fixture' }, async ({ page }) => {
  const { grant, second, hidden: privateBook } = fixture()
  await login(page, 'library-subject-recipient', 'Disposable-subject-recipient-2026')
  await page.goto('/apps/library/?share=' + grant)
  const row = await addRule(page.locator('.library-sidebar-filters'), 'subject')
  const input = row.locator('.rule-value')
  const options = row.getByRole('listbox').getByRole('option')
  const hidden = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname.endsWith('/subject-suggestions') && url.searchParams.get('subjectSearch') === 'Outside'
  })
  await input.fill('Outside')
  const response = await hidden
  expect(response.ok()).toBe(true)
  expect(new URL(response.url()).searchParams.get('share')).toBe(String(grant))
  expect((await response.json()).subjects).toEqual([])
  await input.fill('Chemi')
  await expect(options).toHaveText(['Chemistry', 'Photographic chemistry'])
  await input.press('ArrowDown')
  await expect(options.first()).toHaveAttribute('aria-selected', 'true')
  await input.press('ArrowDown')
  await expect(options.nth(1)).toHaveAttribute('aria-selected', 'true')
  await input.press('ArrowUp')
  await expect(options.first()).toHaveAttribute('aria-selected', 'true')
  await input.press('Enter')
  await expect(page).toHaveURL(url => ruleValues(url, 'subject', 'exact').includes('Chemistry') && url.searchParams.get('share') === String(grant))
  const bookIds = () => page.locator('.library-cover-title-button').evaluateAll(links =>
    links.map(link => new URL((link as HTMLAnchorElement).href).searchParams.get('details')))
  await expect.poll(bookIds).toContain(String(second))
  expect(await bookIds()).not.toContain(String(privateBook))
})

for (const mobile of [false, true]) test('searches and combines catalogue subjects' + (mobile ? ' @mobile' : ''), { tag: '@dedicated-fixture' }, async ({ page }) => {
  const { third, fifth } = fixture()
  await login(page)
  await page.goto('/apps/library/')
  const form = page.locator(mobile ? '.library-mobile-filter-form' : '.library-sidebar-filters')
  if (mobile) await page.locator('.library-mobile-filter-trigger').click()
  const search = (await addRule(form, 'subject', 'topic')).locator('.rule-value')
  await search.fill('(bic')
  await expect(form.getByRole('option', { name: 'Imported (BIC subject category)CFGA', exact: true })).toBeVisible()
  await search.fill('photography')
  await form.getByRole('option', { name: 'Photography', exact: true }).click()
  await expect(page).toHaveURL(url => ruleValues(url, 'subject', 'topic').includes('Photography'))
  if (mobile && !await form.isVisible()) await page.locator('.library-mobile-filter-trigger').click()
  await (await addRule(form, 'subject', 'topic')).locator('.rule-value').fill('chemistry')
  await form.getByRole('option', { name: 'Chemistry', exact: true }).click()
  await expect(page).toHaveURL(url => JSON.stringify(ruleValues(url, 'subject', 'topic')) === JSON.stringify(['Photography', 'Chemistry']))
  await expect(page.locator('.library-cover-card')).toHaveCount(2)
  const ids = await page.locator('.library-cover-title-button').evaluateAll(links => links.map(link =>
    Number(new URL((link as HTMLAnchorElement).href).searchParams.get('details'))))
  expect(ids.sort((a, b) => a - b)).toEqual([third, fifth].sort((a, b) => a - b))
  await page.reload()
  if (mobile) {
    const panel = page.locator('.library-mobile-filter-panel')
    if (await panel.getAttribute('open') === null) await page.locator('.library-mobile-filter-trigger').click()
  }
  await form.getByRole('button', { name: 'Remove filter: Subject Includes topic and narrower subjects Photography', exact: true }).click()
  await expect(page).toHaveURL(url => JSON.stringify(ruleValues(url, 'subject', 'topic')) === JSON.stringify(['Chemistry']))
})

test('multiline subject links preserve exact owned and shared results', { tag: '@dedicated-fixture' }, async ({ page, browser }) => {
  const { first, hidden, grant, multilineSubject } = fixture()
  const label = multilineSubject.replace(/\s+/g, ' ')
  const directory = (view: Page) => view.locator('.library-subject-directory')
  async function expectBooks(view: Page, ids: number[]) {
    const titles = view.locator('.library-cover-card .library-cover-title-button')
    await expect(titles).toHaveCount(ids.length)
    expect(await titles.evaluateAll(links => links.map(link =>
      Number(new URL((link as HTMLAnchorElement).href).searchParams.get('details'))))).toEqual(ids)
  }

  await login(page)
  await page.goto('/apps/library/?subjects=1')
  await directory(page).getByRole('link', { name: label, exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('subject') === multilineSubject)
  await expectBooks(page, [first, hidden])

  await page.goto('/apps/library/?subjects=1')
  const row = directory(page).locator('.subject-list li').filter({
    has: page.getByRole('link', { name: label, exact: true }),
  })
  await row.getByRole('button', { name: /^Toggle subject filter / }).click()
  await directory(page).getByRole('button', { name: 'Toggle subject filter Photography', exact: true }).click()
  await directory(page).getByRole('link', { name: 'Show publications', exact: true }).first().click()
  await expectBooks(page, [first])

  const viewer = await browser.newPage()
  try {
    await login(viewer, 'library-subject-recipient', 'Disposable-subject-recipient-2026')
    await viewer.goto('/apps/library/?subjects=1&share=' + grant)
    await directory(viewer).getByRole('link', { name: label, exact: true }).click()
    await expect(viewer).toHaveURL(url => url.searchParams.get('subject') === multilineSubject
      && url.searchParams.get('share') === String(grant))
    await expectBooks(viewer, [first])
  } finally { await viewer.close() }
})

test('existing subjects, combined filters and broader topics follow the catalogue and share permissions', { tag: '@dedicated-fixture' }, async ({ page, browser }) => {
  const data = fixture()
  await login(page)
  const filteredCatalogue = '/apps/library/?' + new URLSearchParams({ folder: data.folder })
  await page.goto(filteredCatalogue)
  await page.getByRole('link', { name: 'Subjects', exact: true }).click()
  await expect(page).toHaveURL(url => !url.searchParams.has('folder') && url.searchParams.has('subjects'))
  const directory = page.locator('.library-subject-directory')
  await directory.getByRole('searchbox', { name: 'Find a subject' }).fill('Outside-shelf subject')
  await directory.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(directory.getByRole('link', { name: 'Outside-shelf subject', exact: true })).toBeVisible()

  await page.goto(filteredCatalogue)
  await page.locator('.library-sidebar-filters').getByRole('link', { name: 'Browse subjects' }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('folder') === data.folder)
  await expect(directory.getByRole('link', { name: 'Photography', exact: true })).toBeVisible()
  await expect(directory.getByRole('link', { name: 'Outside-shelf subject', exact: true })).toHaveCount(0)
  const subjectDirectoryUrl = page.url()
  await directory.getByRole('link', { name: 'Group spellings and translations' }).click()
  await expect(page).toHaveURL(url => url.pathname.endsWith('/value-mappings') && url.searchParams.get('field') === 'subject')
  await expect(page.getByRole('link', { name: 'Subjects', exact: true }).last()).toHaveAttribute('aria-current', 'page')
  await page.goto(subjectDirectoryUrl)
  await directory.getByRole('button', { name: 'Toggle subject filter Photography' }).click()
  await directory.getByRole('button', { name: 'Toggle subject filter Chemistry' }).click()
  await directory.getByRole('link', { name: 'Show publications', exact: true }).first().click()
  await expect(page.locator('.library-cover-card')).toHaveCount(2)
  await page.getByRole('link', { name: 'Remove filter: Chemistry' }).first().click()
  await expect(page.locator('.library-cover-card')).toHaveCount(4)

  await page.goto('/apps/library/?genres=1')
  await expect(directory.getByRole('link', { name: 'Open curation archives' })).toBeVisible()
  await page.goto('/apps/library/?genreId=' + data.genre)
  await expect(page.locator('.library-cover-card')).toHaveCount(1)
  await expect(page.getByText('Original source genre', { exact: true })).toHaveCount(0)
  await page.goto('/apps/library/?subjects=1&topic=Photographic+chemistry')
  await expect(directory.getByRole('button', { name: 'Photography', exact: true })).toBeVisible()
  await expect(directory.getByRole('button', { name: 'Chemistry', exact: true })).toBeVisible()
  await directory.getByRole('button', { name: 'Manage broader topics' }).click()
  await directory.getByLabel('Narrower subject', { exact: true }).fill('Science')
  await directory.getByLabel('Broader subject', { exact: true }).fill('Photographic chemistry')
  await directory.getByRole('button', { name: 'Add relationship' }).click()
  await expect(directory.getByRole('alert')).toHaveText('This broader topic would create a cycle.')

  const viewer = await browser.newPage()
  try {
    await login(viewer, 'library-subject-recipient', 'Disposable-subject-recipient-2026')
    await viewer.goto('/apps/library/?genres=1&share=' + data.grant)
    const received = viewer.locator('.library-subject-directory')
    await expect(received.getByRole('link', { name: 'Photography', exact: true })).toBeVisible()
    await expect(received.getByText('Private taxonomy marker', { exact: true })).toHaveCount(0)
    await expect(received.getByText('Outside-shelf subject', { exact: true })).toHaveCount(0)
    await expect(received.getByRole('button', { name: 'Manage broader topics' })).toHaveCount(0)
    await expect(received.getByRole('link', { name: 'Group spellings and translations' })).toHaveCount(0)
    await expect(received.getByRole('button', { name: /^(Rename subject|Remove recorded subject)/ })).toHaveCount(0)
    await received.getByRole('button', { name: 'Toggle subject filter Photography' }).click()
    await received.getByRole('button', { name: 'Toggle subject filter Chemistry' }).click()
    await received.getByRole('link', { name: 'Show publications', exact: true }).first().click()
    await expect(viewer.locator('.library-cover-card')).toHaveCount(1)
    await expect(viewer.getByRole('button', { name: 'Result actions' })).toHaveCount(0)
    await viewer.locator('.library-cover-card').getByRole('checkbox', { name: /^Select publication:/ }).check()
    await expect(viewer.getByRole('button', { name: 'Selection actions' })).toHaveCount(0)
    await viewer.getByRole('button', { name: 'Add to list…' }).click()
    await viewer.getByRole('combobox', { name: 'Choose a list' }).selectOption('new')
    await viewer.getByRole('textbox', { name: 'List name' }).fill('Shared reading list')
    await viewer.getByRole('button', { name: 'Create list and add 1 publication' }).click()
    await expect(viewer.getByRole('status').filter({ hasText: 'Created Shared reading list' })).toBeVisible()
  } finally { await viewer.close() }
})

test('Subjects uses the directory pager and keeps the selected results page in the URL', { tag: '@dedicated-fixture' }, async ({ page }) => {
  await login(page)
  await page.goto('/apps/library/?subjects&findSubject=Indexed+subject')
  const directory = page.locator('.library-subject-directory')
  const pager = directory.getByRole('navigation', { name: 'Pagination', exact: true })
  const previous = pager.getByRole('button', { name: 'Previous', exact: true })
  const next = pager.getByRole('button', { name: 'Next', exact: true })
  const first = directory.getByRole('link', { name: 'Indexed subject 01', exact: true })
  const last = directory.getByRole('link', { name: 'Indexed subject 60', exact: true })
  await expect(first).toBeVisible()
  await expect(last).toHaveCount(0)
  await expect(previous).toBeDisabled()
  await next.click()
  await expect(pager).toContainText('Page 2')
  await expect(page).toHaveURL(/[?&]subjectPage=2(?:&|$)/)
  await expect(first).toHaveCount(0)
  await expect(last).toBeVisible()
  await expect(next).toBeDisabled()
  await page.reload()
  await expect(last).toBeVisible()
  await previous.click()
  await expect(first).toBeVisible()
  await expect(pager).toContainText('Page 1')
  await next.click()
  await expect(last).toBeVisible()
  await directory.getByLabel('Find a subject').fill('Indexed subject 05')
  await directory.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(pager).toContainText('Page 1')
  await expect(next).toBeDisabled()
  await expect(directory.getByRole('link', { name: 'Indexed subject 05', exact: true })).toBeVisible()
  await expect(last).toHaveCount(0)

  await page.goto('/apps/library/?subjects=1&findSubject=Indexed+subject+05&subjectPage=2')
  await expect(directory.getByRole('link', { name: 'Indexed subject 05', exact: true })).toBeVisible()
  await expect(pager).toContainText('Page 1')
  await expect(page).not.toHaveURL(/[?&]subjectPage=/)
})

test('All publications can filter immediately and reports exact counts and subject pages', { tag: '@dedicated-fixture' }, async ({ page }) => {
  await login(page)
  const hydration = /\/apps\/library\/catalogue\?hydrate=1(?:&|$)/
  const blocked = []
  await page.route(hydration, async route => {
    blocked.push(route.request().url())
    await route.abort()
  })
  await page.goto('/apps/library/')
  const sidebar = page.locator('.library-sidebar-filters')
  const shelfRow = await addRule(sidebar, 'shelf')
  const shelf = shelfRow.locator('select.rule-value')
  await expect(shelf.locator('option[value="Subject discovery fixture"]')).toHaveCount(1)
  await shelfRow.getByRole('button', { name: 'Cancel' }).click()
  const format = (await addRule(sidebar, 'format')).locator('select.rule-value')
  await expect(format.locator('option[value="pdf"]')).toHaveCount(1)
  await format.selectOption('pdf')
  await expect(page.locator('.library-filter-result-summary')).toContainText('of 206 catalogue items')
  expect(blocked).toEqual([])

  await page.goto('/apps/library/?subject=Photography&limit=2')
  await expect(page.locator('.library-cover-card')).toHaveCount(2)
  await expect(page.locator('.library-filter-result-summary')).toContainText('of 4 catalogue items')
  const data = fixture()
  const cards = page.locator('.library-cover-card')
  const bookLink = (id: number) => cards.locator(`a.library-cover-title-button[href*="?details=${id}&"]`)
  await expect(bookLink(data.first)).toHaveCount(1)
  await expect(bookLink(data.third)).toHaveCount(1)
  const paging = page.locator('.library-pagination--top')
  await paging.getByRole('link', { name: 'Next', exact: true }).click()
  await expect(cards).toHaveCount(2)
  await expect(bookLink(data.fifth)).toHaveCount(1)
  await expect(bookLink(data.first)).toHaveCount(0)
  await expect(bookLink(data.third)).toHaveCount(0)
})

async function prepareEdit(page: Page) {
  const apply = page.locator('.curation').getByRole('button', { name: /^Apply \(\d+\)$/ })
  await apply.evaluate(button => {
    button.addEventListener('click', () => {
      performance.mark('subject-apply')
      const observer = new MutationObserver(() => {
        if (document.querySelector('.curation [role="status"]')?.textContent.includes('Updating')) {
          performance.measure('subject-feedback', 'subject-apply')
          observer.disconnect()
        }
      })
      observer.observe(document.querySelector('.curation'), {childList:true, subtree:true})
    }, {once:true, capture:true})
  })
  const request = page.waitForResponse(response => response.url().includes('/catalogue/subjects/add') && response.request().method() === 'POST')
  await apply.click()
  const response = await request
  expect(response.status(), await response.text()).toBe(200)
  const feedback = await page.evaluate(() => performance.getEntriesByName('subject-feedback').at(-1)?.duration)
  expect(feedback).toBeDefined()
  console.log('Subject Apply to visible feedback (ms)', feedback)
  const job = await response.json()
  advance('advance', job.id, 'complete')
  await expect(page.getByRole('heading', { name: /Complete/ })).toBeVisible({ timeout: 12_000 })
  return job
}

async function applyOrUndo(page: Page, id: string, label: string, status: 'complete' | 'undone') {
  await page.getByRole('button', { name: label, exact: true }).click()
  const request = page.waitForResponse(response => response.url().includes('/control') && response.request().method() === 'POST')
  await page.getByRole('dialog').getByRole('button', { name: label, exact: true }).click()
  expect((await request).status()).toBe(200)
  advance('advance', id, status)
  await expect(page.getByRole('heading', { name: new RegExp(status, 'i') })).toBeVisible({ timeout: 12_000 })
}

test('Subjects directory reviews an exact rename and a scoped file write', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  const filters = new URLSearchParams({ subjects: '1', folder: data.folder })
  await page.goto('/apps/library/?' + filters)
  await page.getByLabel('Actions for Photography', { exact: true }).press('Enter')
  await page.getByRole('button', { name: 'Rename subject Photography', exact: true }).click()
  await expect(page.getByRole('list', { name: 'Active filters' })).toContainText('Foto und Labor')
  await page.getByRole('textbox', { name: 'Replacement subject' }).fill('Chemistry')
  const rename = await prepareEdit(page)
  expect(rename.count).toBe(2)
  expect(advance('verify-edit', rename.id, 'complete')).toContain('source bytes verified')
  await expect(page.getByRole('button', { name: 'File write status' })).toHaveCount(0)
  await applyOrUndo(page, rename.id, 'Undo', 'undone')
  expect(advance('verify-edit', rename.id, 'undone')).toContain('source bytes verified')
  await page.getByRole('button', { name: 'Back to Subjects' }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('folder') === data.folder && url.searchParams.get('subjects') === '1')
  await expect(page.getByRole('button', { name: 'Remove recorded subject Science', exact: true })).toHaveCount(0)
  await page.getByLabel('Actions for ' + data.multilineSubject.replace(/\s+/g, ' '), { exact: true }).press('Enter')
  await page.getByRole('button', { name: 'Remove recorded subject ' + data.multilineSubject.replace(/\s+/g, ' '), exact: true }).click()
  await page.getByRole('combobox', {name:/File updates/}).selectOption('write')
  const removal = await prepareEdit(page)
  expect(removal.count).toBe(1)
  await page.getByRole('button',{name:'File write status'}).click()
  const result = JSON.parse(advance('advance-file-review', removal.id))
  expect(result.phase).toBe('complete')
  expect(result.rows.map(row => row.item)).toEqual([data.first])
  // The removable catalogue label was never embedded in the fixture PDF.
  expect(result.counts.unchanged).toBe(1)
  // Restore this fixture label so later directory journeys start with their declared scope.
  advance('undo-fixture', removal.id)

})

test('replacing one subject on checked publications merges a duplicate and supports Undo', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, q: 'Foto und Labor', limit: '2' }))
  for (const id of [data.first, data.second, data.third]) {
    const card = page.locator('.library-cover-card').filter({ has: page.locator(`[id="library-card-title-${id}"]`) })
    if (!(await card.count())) {
      await page.locator('.library-pagination--top').getByRole('link', { name: 'Next', exact: true }).click()
      await expect(card).toBeVisible()
    }
    await card.getByRole('checkbox', { name: /^Select publication:/ }).check()
  }
  await page.getByRole('button', { name: 'Selection actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.locator('.library-action-scope')).toContainText('3 publications selected')
  const change = page.getByRole('combobox', { name: 'Change', exact: true })
  await expect(change).toHaveValue('add')
  await change.selectOption('replace')
  const replace = page.getByRole('combobox', { name: 'Subject to replace' })
  await replace.fill('Photography')
  await page.getByRole('option', { name: 'Photography', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Apply' })).toBeDisabled()
  await page.getByRole('combobox', { name: 'Replacement subject' }).fill('Chemistry')
  await page.getByRole('option', { name: 'Chemistry', exact: true }).click()

  const job = await prepareEdit(page)
  expect(job.count).toBe(3)
  await expect(page.getByText('Applied: 2', { exact: true })).toBeVisible()
  await expect(page.getByText('Unchanged: 1', { exact: true })).toBeVisible()
  const third = page.getByRole('row').filter({ has: page.locator(`a[href*="details=${data.third}"]`) })
  await expect(third).toContainText('Chemistry; Photographic chemistry; Photography')
  await expect(third).toContainText('Chemistry; Photographic chemistry')
  expect(advance('verify-edit', job.id, 'complete')).toContain('subjects, other metadata, and source bytes verified')
  await applyOrUndo(page, job.id, 'Undo', 'undone')
  expect(advance('verify-edit', job.id, 'undone')).toContain('subjects, other metadata, and source bytes verified')
})

test('removing a recorded subject from matching results leaves aliases and narrower subjects alone', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, subject: 'Photography', limit: '2' }))
  await expect(page.locator('.library-cover-card')).toHaveCount(2)
  await page.getByRole('button', { name: 'Result actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.locator('.library-action-scope')).toContainText('All matching publications')
  await page.getByRole('combobox', { name: 'Change', exact: true }).selectOption('remove')
  await page.getByRole('combobox', { name: 'Subjects to remove' }).fill('Photography')
  await page.getByRole('option', { name: 'Photography', exact: true }).click()

  const job = await prepareEdit(page)
  expect(job.count).toBe(4)
  await expect(page.getByText('Applied: 2', { exact: true })).toBeVisible()
  await expect(page.getByText('Unchanged: 2', { exact: true })).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: 'Fotografie' })).toContainText('Unchanged')
  expect(advance('verify-edit', job.id, 'complete')).toContain('subjects, other metadata, and source bytes verified')
  await applyOrUndo(page, job.id, 'Undo', 'undone')
  expect(advance('verify-edit', job.id, 'undone')).toContain('subjects, other metadata, and source bytes verified')
})

test('bulk add subjects applies the reviewed results across pages and supports conditional Undo', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(240_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, q: 'Foto und Labor', limit: '50' }))
  await expect(page.locator('.library-cover-card')).toHaveCount(50)
  await page.getByRole('button', { name: 'Result actions' }).click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.locator('.library-action-scope')).toContainText('All matching publications')
  await expect(page.getByRole('list', { name: 'Active filters' })).toContainText('Foto und Labor')
  await page.getByRole('combobox', { name: 'Search subjects' }).fill('Darkroom photography')
  await page.getByRole('option', { name: 'Darkroom photography', exact: true }).click()
  // Matching scope is a public filtered operation even when no IDs are supplied.
  let sentWithoutIds = false
  await page.route('**/catalogue/subjects/add?**', async route => {
    const body = route.request().postDataJSON()
    expect(body.scope).toBe('matching')
    delete body.ids
    sentWithoutIds = true
    await route.continue({ postData: JSON.stringify(body) })
  }, { times: 1 })
  const creating = page.waitForResponse(response => response.url().includes('/catalogue/subjects/add') && response.request().method() === 'POST')
  await page.getByRole('button', { name: 'Apply' }).click()
  const created = await creating
  expect(created.status(), await created.text()).toBe(200)
  const job = await created.json()
  expect(sentWithoutIds).toBe(true)
  expect(job.count).toBe(205)
  advance('late-match')
  advance('advance', job.id, 'complete')
  await expect(page.getByText('Books changed: 204', { exact: false })).toBeVisible({ timeout: 12_000 })
  const verification = advance('verify-bulk', job.id)
  expect(verification).toContain('conditional Undo verified')
  writeFileSync(fixturePath! + '.verified', verification)
})

test('checked books across pages keep the same actions at phone width and can create a list or prepare subjects', { tag: '@dedicated-fixture' }, async ({ page }) => {
  test.setTimeout(120_000)
  const data = fixture()
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ folder: data.folder, q: 'Foto und Labor', limit: '2' }))
  const results = page.getByRole('button', { name: 'Result actions', exact: true })
  await results.focus()
  await results.press('Enter')
  await expect(page.getByRole('menuitem', { name: 'Edit subjects…', exact: true })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(results).toBeFocused()

  const ids = []
  async function check(card) {
    const link = await card.locator('.library-cover-title-button').getAttribute('href')
    ids.push(Number(new URL(link, page.url()).searchParams.get('details')))
    await card.getByRole('checkbox', { name: /^Select publication:/ }).check()
  }
  const cards = page.locator('.library-cover-card')
  await check(cards.first())
  await check(cards.nth(1))
  await page.locator('.library-pagination--top').getByRole('link', { name: 'Next', exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('page') === '2')
  await check(cards.first())
  const actions = page.getByRole('button', { name: 'Selection actions', exact: true })
  await actions.click()
  await expect(page.getByRole('menuitem', { name: 'Find book details', exact: true })).toBeVisible()
  const labels = await page.getByRole('menuitem').allTextContents()
  await page.keyboard.press('Escape')
  await expect(actions).toBeFocused()
  await page.setViewportSize({ width: 390, height: 844 })
  await actions.click()
  await expect(page.getByRole('menuitem')).toHaveText(labels)
  await page.keyboard.press('Escape')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)


  await page.getByRole('button', { name: 'Add to list…' }).click()
  const picker = page.locator('#library-selection-list-picker')
  await picker.getByRole('combobox', { name: 'Choose a list' }).selectOption('new')
  await picker.getByRole('textbox', { name: 'List name' }).fill('Across pages')
  const created = page.waitForResponse(response => response.url().endsWith('/api/lists') && response.request().method() === 'POST')
  await picker.getByRole('button', { name: 'Create list and add 3 publications' }).click()
  const listResponse = await created
  expect(listResponse.ok()).toBe(true)
  expect(listResponse.request().postDataJSON().itemIds).toEqual(ids)
  await expect(picker.getByRole('status')).toContainText('Created Across pages and added 3 publications.')
  await picker.getByRole('button', { name: 'Close', exact: true }).click()

  await actions.click()
  await page.getByRole('menuitem', { name: 'Edit subjects…', exact: true }).click()
  await expect(page.locator('.library-action-scope')).toContainText('3 publications selected')
  await expect(page.getByRole('combobox', { name: 'Change', exact: true })).toHaveValue('add')
  await page.getByRole('combobox', { name: 'Search subjects' }).fill('Cross-page subject')
  await page.getByRole('button', { name: 'Create subject “Cross-page subject”', exact: true }).click()
  const creating = page.waitForRequest(request => request.url().includes('/catalogue/subjects/add') && request.method() === 'POST')
  const job = await prepareEdit(page)
  expect(job.count).toBe(3)
  expect((await creating).postDataJSON()).toMatchObject({ scope: 'selected', ids, mode: 'add' })
  await expect(page.getByText('Applied: 3', { exact: true })).toBeVisible()
  await page.getByRole('button', { name: 'Back to Library' }).click()
  await expect(actions).toBeFocused()
  await expect(page.getByRole('region', { name: 'Selection', exact: true })).toContainText('3 publications selected')

  await page.goto('/apps/library/?shelves=1')
  const shelfActions = page.getByRole('button', { name: 'Shelf actions for Subject discovery fixture' })
  await shelfActions.click()
  await expect(page.getByRole('menuitem', { name: 'Send shelf PDFs needing OCR' })).toHaveCount(0)
})

test('one path Apply persists the chosen year and returns the receipt', { tag: '@dedicated-fixture' }, async ({page}) => {
  await login(page)
  await page.goto('/apps/library/')
  const headers = {requesttoken:await page.evaluate(()=>(window as any).OC.requestToken)}
  const proposal = JSON.parse(advance('path-proposal'))
  const base = '/apps/library/api/inference/batches'
  const response = await page.request.post(base,{headers,data:{context:'fixture',proposals:[proposal],directApply:true,writeFiles:false}})
  expect(response.status(),await response.text()).toBe(200)
  const receipt = await response.json()
  expect(receipt).toMatchObject({status:'applied',appliedCount:1,fileRun:null})
  const result = await page.request.get(base+'/'+receipt.id,{headers})
  expect((await result.json()).status).toBe('applied')
  const undo = await page.request.post(base+'/'+receipt.id+'/undo',{headers,data:{}})
  expect((await undo.json()).status).toBe('undone')
})


test('merges recorded subjects with a reviewed snapshot and conflict-aware Undo', { tag: '@dedicated-fixture' }, async ({ page, browser }) => {
  test.setTimeout(120_000)
  const { labels, books } = JSON.parse(advance('merge-seed'))
  const [target, , variant] = labels
  await login(page)
  await page.goto('/apps/library/?' + new URLSearchParams({ subjects: '1', folder: fixture().folder }))
  await page.getByRole('button', { name: 'Select subjects to merge' }).click()
  const search = page.getByRole('searchbox', { name: 'Find a subject' })
  for (const label of labels) {
    await search.fill(label)
    await search.press('Enter')
    await page.getByRole('checkbox', { name: label, exact: true }).check()
  }
  await page.getByRole('button', { name: 'Merge subjects', exact: true }).click()
  await page.getByRole('combobox', { name: 'Subject to keep' }).selectOption(variant)
  await page.getByRole('button', { name: 'Preview subject merge' }).click()
  await expect(page.getByRole('alert')).toContainText('The subject to keep is mapped to another label')
  await page.getByRole('combobox', { name: 'Subject to keep' }).selectOption(target)
  const created = page.waitForResponse(response => response.url().endsWith('/jobs/subject-merge'))
  await page.getByRole('button', { name: 'Preview subject merge' }).click()
  const response = await created
  expect(response.status(), await response.text()).toBe(200)
  const job = await response.json()
  expect(job.count).toBe(2)
  const request = response.request().postDataJSON()
  const headers = { requesttoken: response.request().headers().requesttoken }
  const retry = await page.request.post('/apps/library/api/curation/jobs/subject-merge', { headers, data: request })
  expect((await retry.json()).id).toBe(job.id)
  advance('advance', job.id, 'review')
  await expect(page.getByRole('heading', { name: /Ready for review/ })).toBeVisible()
  await expect(page.getByText('1 book with overlapping subjects')).toBeVisible()
  const overlap = page.getByRole('row').filter({ has: page.locator(`a[href*="details=${books[1]}"]`) })
  await expect(overlap).toContainText('Overlapping subjects')
  await expect(overlap).toContainText(variant)
  await page.reload()
  await expect(page.getByRole('heading', { name: /Ready for review/ })).toBeVisible()

  const received = await browser.newPage()
  try {
    await login(received, 'library-subject-recipient', 'Disposable-subject-recipient-2026')
    await received.goto('/apps/library/?subjects=1&share=' + fixture().grant)
    await expect(received.getByRole('link', { name: 'Photography', exact: true })).toBeVisible()
    await expect(received.getByRole('button', { name: 'Select subjects to merge' })).toHaveCount(0)
    const token = await received.evaluate(() => (window as any).OC.requestToken)
    const inaccessible = await received.request.post('/apps/library/api/curation/jobs/' + job.id, { headers: { requesttoken: token }, data: {} })
    expect(inaccessible.status()).toBe(404)
  } finally { await received.close() }

  advance('merge-drift')
  await page.getByRole('button', { name: 'Merge subjects', exact: true }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Merge subjects', exact: true }).click()
  await expect(page.getByRole('alert')).toContainText('The recorded values or matching books changed')
  advance('merge-reset')
  await applyOrUndo(page, job.id, 'Merge subjects', 'complete')
  await expect(page.getByText('Books changed: 2')).toBeVisible()
  expect(advance('merge-verify', 'complete')).toContain('filters, exports and file bytes verified')
  advance('merge-edit')
  await applyOrUndo(page, job.id, 'Undo', 'undone')
  await expect(overlap).toContainText('Undo blocked by later changes')
  expect(advance('merge-verify', 'undone')).toContain('filters, exports and file bytes verified')
})

for (const mobile of [false, true]) test('browse a topic path and review an offline proposal with the keyboard' + (mobile ? ' @mobile' : ''), { tag: '@dedicated-fixture' }, async ({ page }, testInfo) => {
  await login(page)
  const suffix = testInfo.project.name + '-' + Date.now()
  const parent = 'Fixture Art ' + suffix
  const leaf = 'Fixture Composition ' + suffix
  await page.goto('/apps/library/?subjects=1')
  const directory = page.locator('.library-subject-directory')
  await directory.getByRole('button', { name: 'Manage broader topics' }).click()
  const draft = directory.locator('.subject-draft')
  await draft.locator('summary').press('Enter')
  const file = {
    name: 'subjects.json', mimeType: 'application/json',
    buffer: Buffer.from(JSON.stringify({version: 1, proposals: [{kind: 'broader', source: leaf, target: parent}]})),
  }
  await draft.locator('input').setInputFiles(file)
  await draft.getByRole('button', { name: 'Approve', exact: true }).press('Enter')
  await expect(draft.getByRole('status')).toHaveText('Approved')
  await draft.locator('input').setInputFiles(file)
  await expect(draft.getByRole('button', { name: 'Undo' })).toBeVisible()
  await directory.getByLabel('Find a subject').fill(parent)
  await directory.getByRole('button', {name:'Search',exact:true}).press('Enter')
  await directory.getByRole('button', { name: 'Expand ' + parent }).press('Enter')
  await expect(page).toHaveURL(url => url.searchParams.has('topicId'))
  await directory.getByRole('button', { name: 'Expand ' + leaf }).press('Enter')
  await expect(directory.getByRole('navigation', { name: 'Subject path' })).toContainText(parent)
  await expect(directory.locator('.subject-publications').getByRole('link', {name:'Show publications',exact:true})).toHaveAttribute('href',/subject=/)
  await page.goBack()
  await expect(directory.getByRole('heading', { level: 1 })).toHaveText(parent)
  await draft.getByRole('button', {name:'Undo'}).press('Enter')
  await expect(draft.getByRole('button', {name:'Approve',exact:true})).toBeEnabled()
})

for (const suffix of ['', ' @mobile']) test('preview inherited subjects for filtered publications and cancel without writing' + suffix, { tag: '@dedicated-fixture' }, async ({ page }) => {
  await login(page)
  await page.goto('/apps/library/?subject=Chemistry')
  await page.getByRole('button', { name: 'Result actions', exact: true }).click()
  await page.getByText('Sync metadata to files', { exact: true }).last().click()
  const action = (name: string) => page.waitForRequest(request =>
    request.method() === 'POST' && new URL(request.url()).pathname.endsWith('/api/file-sync') && request.postDataJSON().action === name)
  const preview = action('preview')
  await page.getByRole('button', { name: 'Preview inherited subjects in files' }).click()
  expect((await preview).postDataJSON()).toMatchObject({ subject: 'Chemistry', selection: { fields: ['subjects'], refreshParents: true } })
  const cancel = action('cancel')
  await page.getByRole('button', { name: 'Cancel', exact: true }).click()
  await cancel
  await expect(page.locator('.library-naming [role="status"]')).toContainText('Complete')
})
