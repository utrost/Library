import { onScopeDispose, reactive, ref, watch } from 'vue'

/** One independently cancellable typeahead within the current catalogue. */
export function useFilterSuggestions(input, context, minimum, load, errorMessage) {
  const options = ref([])
  const status = reactive({ loading: false, error: '' })
  let timer
  let request

  function clear() {
    clearTimeout(timer)
    request?.abort()
    request = undefined
    options.value = []
    status.loading = false
    status.error = ''
  }

  function search(immediate = false) {
    clear()
    const query = String(input.value ?? '').trim()
    if (query.length < minimum) return
    const controller = new AbortController()
    request = controller
    status.loading = true
    async function run() {
      try {
        const results = await load(query, controller.signal)
        if (!controller.signal.aborted) options.value = results
      } catch {
        if (!controller.signal.aborted) status.error = errorMessage()
      } finally {
        if (!controller.signal.aborted) status.loading = false
      }
    }
    if (immediate) void run()
    else timer = setTimeout(run, 200)
  }

  watch([input, context], () => search(), { flush: 'sync' })
  onScopeDispose(clear)
  return { options, status, clear, retry: () => search(true) }
}
