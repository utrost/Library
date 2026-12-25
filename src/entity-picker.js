import { ref, computed, watch } from 'vue'
import { pickerIndex } from './picker-keyboard.js'

export function useEntityPicker(editing, lookup, select) {
  const search = ref('')
  const searchReady = computed(() => (search.value.match(/\p{L}/gu) || []).length >= 3)
  const results = ref([])
  const hasNext = ref(false)
  const suggestionsOpen = ref(false)
  const activeIndex = ref(-1)
  const searchBusy = ref(false)
  const lookupError = ref(''), lookupCompleted = ref(false)
  let searchTimer = null
  let searchController = null
  let searchRequest = 0
  watch(search, value => {
    clearTimeout(searchTimer)
    searchController?.abort()
    searchRequest++
    lookupError.value = ''; lookupCompleted.value = false
    results.value = []
    hasNext.value = false
    activeIndex.value = -1
    if (!editing.value || !searchReady.value) {
      suggestionsOpen.value = false
      searchBusy.value = false
      return
    }
    suggestionsOpen.value = true
    searchBusy.value = true
    searchTimer = setTimeout(() => find(value.trim()), 220)
  })
  async function find(term = search.value.trim()) {
    if ((term.match(/\p{L}/gu) || []).length < 3) return
    const request = ++searchRequest
    searchController?.abort()
    const controller = new AbortController()
    searchController = controller
    searchBusy.value = true
    lookupError.value = ''; lookupCompleted.value = false
    try {
      const result = await lookup(term, controller.signal)
      if (request !== searchRequest || !editing.value) return
      results.value = result.candidates
      activeIndex.value = results.value.length ? 0 : -1
      hasNext.value = result.hasNext === true
      lookupCompleted.value = true
    } catch (cause) {
      if (cause.name !== 'AbortError' && request === searchRequest) lookupError.value = cause.message
    } finally {
      if (request === searchRequest) searchBusy.value = false
    }
  }
  function keydown(event) {
    if (event.key === 'Escape') { suggestionsOpen.value = false; return }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      if (!searchReady.value) return
      event.preventDefault()
      suggestionsOpen.value = true
      if (!results.value.length) return
      activeIndex.value = pickerIndex(activeIndex.value, event.key, results.value.length)
    } else if (event.key === 'Enter' && suggestionsOpen.value && results.value.length) {
      event.preventDefault()
      select(results.value[Math.max(0, activeIndex.value)])
    }
  }
  function cancel() {
    clearTimeout(searchTimer)
    searchController?.abort()
    searchRequest++
  }
  return { search, searchReady, results, hasNext, suggestionsOpen, activeIndex, searchBusy, lookupError, lookupCompleted, cancel, keydown, find }
}
