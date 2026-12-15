import { expect, test } from '@playwright/test'
import { login } from '../fixtures/nextcloud'

test('private highlight and targeted undo survive a second browser edit @reader', async ({ browser, page, baseURL }) => {
  const id = process.env.PW_READER_EPUB2_ID
  test.skip(!id, 'Requires the synthetic two-chapter reader fixture')
  await login(page)
  const path = '/apps/library/items/' + id + '/read?chapter=1'
  await page.goto(path)
  await expect(page.getByRole('button', { name: 'Reading tools' })).toBeVisible()
  const passage = page.getByText(/^Passage 50\./).first()
  await passage.evaluate(element => {
    const range = document.createRange()
    range.selectNodeContents(element)
    const selection = getSelection()!
    selection.removeAllRanges()
    selection.addRange(range)
  })
  const actions = page.locator('.library-selection-actions')
  await expect(actions).toBeVisible()
  await page.keyboard.press('Alt+Shift+h')
  await expect(actions.getByRole('button', { name: 'Highlight', exact: true })).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(actions).toContainText('Private highlight saved')
  const phone = await browser.newContext({ baseURL, storageState: await page.context().storageState(), viewport: { width: 390, height: 844 } })
  try {
    const other = await phone.newPage()
    await other.goto(path)
    await other.getByRole('button', { name: 'More', exact:true }).click()
    await other.getByRole('button', { name: 'Reading tools' }).click()
    await other.getByText('Bookmarks and notes', { exact: true }).click()
    const marks = other.getByRole('button', { name: 'Remove', exact: true })
    await expect(marks.first()).toBeVisible()
    const before = await marks.count()
    await other.getByRole('button', { name: 'Add bookmark', exact: true }).click()
    await expect(marks).toHaveCount(before + 1)
    await actions.getByRole('button', { name: 'Undo' }).click()
    await expect(actions).toContainText('Highlight removed')
    await other.reload()
    await other.getByRole('button', { name: 'More', exact:true }).click()
    await other.getByRole('button', { name: 'Reading tools' }).click()
    await other.getByText('Bookmarks and notes', { exact: true }).click()
    await expect(marks).toHaveCount(before)

    let releaseMarks!: () => void
    const refresh = new Promise<void>(resolve => { releaseMarks = resolve })
    await page.route('**/tools/marks?**', async route => {
      await refresh
      await route.continue()
    }, { times: 1 })
    await actions.getByRole('button', { name: 'Add note' }).click()
    const dialog = page.getByRole('dialog', { name: 'Reading tools' })
    const save = dialog.getByRole('button', { name: 'Add note', exact: true })
    try {
      await dialog.getByLabel('Note', { exact: true }).fill('Remember this passage')
      await expect(save).toBeDisabled()
    } finally { releaseMarks() }
    await save.click()
    await expect(dialog.getByRole('listitem').filter({ hasText: 'Remember this passage' })).toBeVisible()
  } finally { await phone.close() }
})
