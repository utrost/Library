import { expect, test } from '@playwright/test'
import { login, requiredEnvironment, requiredPositiveIntegerEnvironment } from '../fixtures/nextcloud'

const quote = 'Über den Fluß blieb die alte Brücke sichtbar.'
const source = {
  name: 'Under the bridge',
  place: { Passage: { spine: 'Text/one.xhtml', offset: 156, figure: null } },
  quote,
  note: 'Read this after the chapter.',
  reference: 'River chapter · Paragraph 2',
}
const bookmark = { name: 'Return to the bridge', place: { Page: 2 } }
const mark = (name: string, value: unknown) => ({ name, mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(value)) })

test('imports RustReader bookmarks privately, keeps conflicts and reviews append to a shared note', { tag: '@dedicated-fixture' }, async ({page}) => {
  test.skip(process.env.PW_RUSTREADER_MARKS_FIXTURE !== '1', 'Requires an explicit disposable reader and sharing fixture')
  await login(page)
  const id = requiredPositiveIntegerEnvironment('PW_RUSTREADER_MARKS_ITEM')
  await page.goto('/apps/library/items/' + id + '/read')
  const view = page.locator('.lr-scroll')
  const revision = await view.getAttribute('data-revision')
  const token = await page.locator('head').getAttribute('data-requesttoken') ?? ''
  const headers = {requesttoken: token}
  const create = await page.request.post('/apps/library/api/curation/books/' + id + '/notes', {headers, data:{action:'create'}})
  expect(create.ok()).toBeTruthy()
  const note = (await create.json()).notes.at(-1)
  const relative = '/Library notes/' + note.name
  const notePath = '/remote.php/dav/files/' + encodeURIComponent(requiredEnvironment('PW_USER')) + '/Library%20notes/' + encodeURIComponent(note.name)
  const sharing = await page.request.post('/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', {
    headers:{...headers,'OCS-APIRequest':'true'},
    form:{path:relative,shareType:'0',shareWith:requiredEnvironment('PW_RUSTREADER_MARKS_RECIPIENT'),permissions:'1'},
  })
  expect((await sharing.json()).ocs.meta.status).toBe('ok')

  await page.getByRole('button', {name:'Reading tools', exact:true}).click()
  const panel = page.getByRole('dialog', {name:'Reading tools'})
  await panel.getByText('Import RustReader annotations', {exact:true}).click()
  const importSection = panel.locator('details[open]').filter({has: page.getByText('Import RustReader annotations', {exact:true})})
  const files = importSection.getByLabel('RustReader bookmark files')
  const save = importSection.getByRole('button',{name:'Import new annotations'})
  const readMarks = async () => {
    const response = await page.request.get('/apps/library/items/' + id + '/tools/marks', {params:{revision:revision!}})
    expect(response.ok()).toBeTruthy()
    return (await response.json()).entries as Array<{id:string; quote:string; kind:string}>
  }
  const initial = await readMarks()

  await files.setInputFiles([mark('mark-passage01.json', source), mark('mark-page02.json', bookmark)])
  await expect(importSection).toContainText('Ready to import · 2')
  expect(await readMarks()).toEqual(initial)
  await save.click()
  await expect(importSection.getByRole('status')).toHaveText('RustReader annotations saved.')
  const added = await readMarks()
  expect(added).toHaveLength(initial.length + 2)
  expect(added.some(entry => entry.kind === 'bookmark')).toBeTruthy()
  expect(added.some(entry => entry.kind === 'highlight' && entry.quote === quote)).toBeTruthy()

  await files.setInputFiles([mark('mark-passage01.json', source), mark('mark-page02.json', bookmark)])
  await expect(importSection).toContainText('Already imported · 2')
  await expect(save).toBeDisabled()
  await files.setInputFiles(mark('mark-passage01.json', {...source, quote:'The source editor changed this.'}))
  await expect(importSection).toContainText('Changed in RustReader: saved copy kept · 1')
  await expect(save).toBeDisabled()
  expect(await readMarks()).toEqual(added)

  await panel.getByText('Bookmarks and notes', {exact:true}).click()
  const row = panel.getByRole('listitem').filter({ hasText: source.reference }).filter({has: page.getByRole('button', {name:'Preview imported quotation'})})
  await row.getByRole('button', {name:'Preview imported quotation'}).click()
  await expect(panel.getByRole('textbox', {name:'Preview', exact:true})).toHaveValue(new RegExp(quote.replace('.', '\\.')))
  const destination = panel.getByLabel('Linked note',{exact:true})
  await expect(destination.getByRole('option',{name:note.name})).toBeAttached()
  await destination.selectOption(String(note.id))
  const before = await (await page.request.get(notePath, {headers})).text()
  expect(before).not.toContain(quote)
  await panel.getByRole('button', {name:'Preview append', exact:true}).click()
  await expect(panel.getByText('Anyone with access to this note can read the addition.', {exact:false})).toBeVisible()
  expect(await (await page.request.get(notePath, {headers})).text()).toBe(before)
  await panel.getByRole('button', {name:'Confirm append', exact:true}).click()
  await expect.poll(async () => (await (await page.request.get(notePath, {headers})).text()).includes(quote)).toBeTruthy()
  const after = await (await page.request.get(notePath, {headers})).text()
  expect(after.split(quote)).toHaveLength(2)
  expect(after).toContain('RustReader · ' + source.reference)
})
