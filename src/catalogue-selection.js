import { computed, reactive, ref } from 'vue'

export function useCatalogueSelection(items) {
  const selection = reactive(new Map())
  const selectedItemIds = computed(() => [...selection.keys()])
  const selectedEntries = computed(() => Array.from(selection, ([id, item]) => ({ id, title: item?.title, ...(item?.shared ? { shared: true } : {}) })))
  const visibleSelectedCount = computed(() => items.value.filter(item => isSelected(item.id)).length)

  function isSelected(id) { return selection.has(Number(id)) }

  function removeItemSelection(id) { selection.delete(Number(id)) }

  function toggleItemSelection(item, checked) {
    const id = Number(item.id)
    if (checked) selection.set(id, { title: item.title, shared: item.shared === true })
    else removeItemSelection(id)
  }

  function selectVisibleItems(event) {
    for (const item of items.value) toggleItemSelection(item, event.currentTarget.checked)
  }

  function replaceSelection(ids) {
    const visible = new Map(items.value.map(item => [Number(item.id), item]))
    selection.clear()
    for (const id of ids.map(Number)) selection.set(id, visible.get(id))
  }

  function clearSelection() { selection.clear() }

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
    for (const id of deleted) removeItemSelection(id)
    if (!pagination.nextUrl && pagination.previousUrl && items.value.every(item => deleted.has(Number(item.id)))) {
      params.set('page', String(Math.max(1, Number(pagination.page) - 1)))
    }
    return deleted
  }

  return { selectedItemIds, isSelected, visibleSelectedCount, toggleItemSelection, removeItemSelection,
    clearSelection, selectVisibleItems, replaceSelection, selectedEntries, appendSelectedItemIds, removeDeleted }
}
