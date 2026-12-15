import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { login } from '../fixtures/nextcloud'

test('Search, export and reopen private annotations from Home', async ({page}) => {
  const title = process.env.PW_NOTEBOOK_TITLE
  test.skip(!title, 'Requires the disposable annotation-notebook.php fixture')
  await login(page)
  await page.goto('/apps/library/?home=1')
  await page.getByRole('button', {name:'My reading notes'}).click()
  await page.getByLabel('Book title', {exact:true}).fill(title!)
  await page.getByLabel('Search notes and quotations').fill('second passage')
  const form = page.locator('form').filter({has:page.getByLabel('Search notes and quotations')})
  await form.getByRole('combobox', {name:'Type',exact:true}).selectOption('highlight')
  await form.getByRole('button',{name:'Search',exact:true}).click()
  const link = form.getByRole('link', {name:new RegExp(title!)})
  await expect(link).toHaveCount(1)
  for (const ext of ['md','csv','json']) {
    await form.getByRole('combobox', {name:'Export format',exact:true}).selectOption(ext)
    const pending = page.waitForEvent('download')
    await form.getByRole('button',{name:'Export matching notes'}).click()
    const download = await pending
    expect(download.suggestedFilename()).toBe('library-notes.' + ext)
    const content = await readFile((await download.path())!, 'utf8')
    expect(content).toContain(title!)
    expect(content).toContain('Second passage')
    expect(content).toContain('#annotation-')
    expect(content).not.toContain('Private owner note')
  }
  await link.click()
  await expect(page.locator('#reader-article, article').first()).toContainText('Second passage')
})
