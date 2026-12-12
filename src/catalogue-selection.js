import { computed, reactive, ref } from 'vue'

export function useCatalogueSelection(items) {
  const selectedItemIds = ref([])
  const selectedItemIdSet = computed(() => new Set(selectedItemIds.value))
  const selectionTitles = reactive(new Map())
  const selectedEntries = computed(() => selectedItemIds.value.map(id => ({ id, title: selectionTitles.get(id) })))
  const visibleSelectedCount = computed(() => items.value.filter(item => selectedItemIdSet.value.has(Number(item.id))).length)

  function setChecked(selected, id, checked, title) {
    if (checked) {
      selected.add(id)
      if (title !== undefined) selectionTitles.set(id, title)
    } else {
      selected.delete(id)
      selectionTitles.delete(id)
    }
  }

  function toggleItemSelection(itemId, checked) {
    const id = Number(itemId)
    const selected = new Set(selectedItemIds.value)
    setChecked(selected, id, checked, items.value.find(item => Number(item.id) === id)?.title)
    selectedItemIds.value = [...selected]
  }

  function selectVisibleItems(event) {
    const selected = new Set(selectedItemIds.value)
    for (const item of items.value) setChecked(selected, Number(item.id), event.currentTarget.checked, item.title)
    selectedItemIds.value = [...selected]
  }

  function removeSelection(ids) {
    selectedItemIds.value = selectedItemIds.value.filter(id => !ids.has(id))
    for (const id of ids) selectionTitles.delete(id)
  }

  function replaceSelection(ids) {
    selectedItemIds.value = [...new Set(ids.map(Number))]
    selectionTitles.clear()
    for (const item of items.value) {
      if (selectedItemIdSet.value.has(Number(item.id))) selectionTitles.set(Number(item.id), item.title)
    }
  }

  function clearSelection() { replaceSelection([]) }

  function appendSelectedItemIds(event) {
    const form = event.target
    if (!(form instanceof HTMLFormElement)) return
    form.querySelectorAll('input[data-library-selected-id]').forEach(input => input.remove())
    for (const id of selectedItemIds.value) {
      const input = form.ownerDocument.createElement('input')
      input.type = 'hidden'
      input.name = 'itemIds[]'
      input.value = String(id)
      input.dataset.librarySelectedId = '1'
      form.appendChild(input)
    }
  }

  function removeDeleted(ids, pagination, params) {
    const deleted = new Set(ids.map(Number))
    removeSelection(deleted)
    if (!pagination.nextUrl && pagination.previousUrl && items.value.every(item => deleted.has(Number(item.id)))) {
      params.set('page', String(Math.max(1, Number(pagination.page) - 1)))
    }
    return deleted
  }

  return { selectedItemIds, selectedItemIdSet, selectionTitles, visibleSelectedCount, toggleItemSelection,
    clearSelection, selectVisibleItems, removeSelection, replaceSelection, selectedEntries, appendSelectedItemIds, removeDeleted }
}
