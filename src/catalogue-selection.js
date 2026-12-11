import { computed, reactive, ref } from 'vue'

export function useCatalogueSelection(items) {
  const selectedItemIds = ref([])
  const selectedItemIdSet = computed(() => new Set(selectedItemIds.value))
  const selectionTitles = reactive(new Map())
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
  return { selectedItemIds, selectedItemIdSet, selectionTitles, visibleSelectedCount, toggleItemSelection,
    clearSelection, selectVisibleItems, removeSelection, replaceSelection }
}
