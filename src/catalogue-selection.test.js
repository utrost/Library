import { expect, it } from 'vitest'
import { ref } from 'vue'
import { useCatalogueSelection } from './catalogue-selection.js'

it('retains off-page checks and the title of a skipped deletion', () => {
  const page = ref([{id: 3, title: 'Three'}, {id: 4, title: 'Four'}])
  const selection = useCatalogueSelection(page)
  selection.selectVisibleItems({ currentTarget: { checked: true } })
  page.value = [{id: 5, title: 'Five'}]
  selection.toggleItemSelection(page.value[0], true)
  selection.removeDeleted([3, 5], {}, new URLSearchParams())
  expect(selection.selectedItemIds.value).toEqual([4])
  expect(selection.selectedEntries.value).toEqual([{ id: 4, title: 'Four' }])
  expect(selection.visibleSelectedCount.value).toBe(0)
  selection.clearSelection()
  expect(selection.selectedEntries.value).toEqual([])
})

it('submits only checked books and keeps skipped books when the final page empties', () => {
  const page = ref([{ id: 8, title: 'Skipped book' }])
  const selection = useCatalogueSelection(page)
  selection.selectVisibleItems({ currentTarget: { checked: true } })
  page.value = [{ id: 9, title: 'Deleted book' }, { id: 10, title: 'Unchecked book' }]
  selection.toggleItemSelection(page.value[0], true)
  const form = document.createElement('form')
  const scope = document.createElement('input')
  scope.name = 'q'
  scope.value = 'original search'
  form.append(scope)
  selection.appendSelectedItemIds({ target: form })
  selection.appendSelectedItemIds({ target: form })
  expect(new FormData(form).getAll('itemIds[]')).toEqual(['8', '9'])
  expect(new FormData(form).get('q')).toBe('original search')

  page.value = [{ id: 9, title: 'Deleted book' }]
  const params = new URLSearchParams({ q: 'original search', page: '2', view: 'list' })
  expect([...selection.removeDeleted(['9'], { page: 2, previousUrl: '/?page=1' }, params)]).toEqual([9])
  expect(selection.selectedEntries.value).toEqual([{ id: 8, title: 'Skipped book' }])
  expect(params.toString()).toBe('q=original+search&page=1&view=list')
  selection.clearSelection()
  selection.appendSelectedItemIds({ target: form })
  expect(new FormData(form).getAll('itemIds[]')).toEqual([])
})
