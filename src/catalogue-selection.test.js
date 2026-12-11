import { expect, it } from 'vitest'
import { ref } from 'vue'
import { useCatalogueSelection } from './catalogue-selection.js'

it('retains off-page checks and the title of a skipped deletion', () => {
  const page = ref([{id: 3, title: 'Three'}, {id: 4, title: 'Four'}])
  const selection = useCatalogueSelection(page)
  selection.selectVisibleItems({ currentTarget: { checked: true } })
  page.value = [{id: 5, title: 'Five'}]
  selection.toggleItemSelection(5, true)
  selection.removeSelection(new Set([3,5]))
  expect(selection.selectedItemIds.value).toEqual([4])
  expect(selection.selectionTitles.get(4)).toBe('Four')
  expect(selection.visibleSelectedCount.value).toBe(0)
  selection.clearSelection()
  expect(selection.selectionTitles.size).toBe(0)
})
