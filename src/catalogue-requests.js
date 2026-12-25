import { reactive } from 'vue'

export function useCatalogueRequests(navigation, translate) {
  const request = navigation.catalogue
  const state = reactive({ loading: false, error: '', completed: false, activity: '' })

  async function load({ url, params, generation, historyMode, historyTraversal, review, prefetch, apply, fallback, closeDrawer }) {
    const signal = request.start()
    Object.assign(state, { loading: true, error: '', completed: false })
    const current = () => request.isCurrent(generation)
    const fail = () => {
      if (historyTraversal) fallback(params)
      else state.error = review ? translate('library', 'Could not load this review queue. Try again.')
        : translate('library', 'Could not update the catalogue. Try again.')
    }
    try {
      const pending = fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal })
      const total = prefetch(params, signal)
      const response = await pending
      if (!current()) return
      if (!response.ok) {
        if (response.status === 400 && params.has('rules')) {
          const problem = await response.json()
          if (current()) state.error = problem.error || translate('library', 'Check the filter values.')
        } else fail()
        return
      }
      const payload = await response.json()
      if (!current()) return
      apply(payload, total)
      state.completed = true
      if (historyMode !== 'none') {
        navigation.writeCatalogue(params, historyMode)
        closeDrawer()
      }
      return generation
    } catch (error) {
      if (current() && error?.name !== 'AbortError') fail()
    } finally {
      if (current()) {
        request.finish(generation)
        state.loading = false
      }
    }
  }
  return { state, load }
}
