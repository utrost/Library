import { onBeforeUnmount, onMounted, shallowRef, watch } from 'vue'

export function filingIsActive(status) {
  return status?.state === 'queued' || status?.state === 'moving'
}

export function useCatalogueFilingStatus(url, token, visibleIds, refreshCatalogue) {
  const statuses = shallowRef({})
  const acceptedJobs = new Set()
  const refreshPending = new Set()
  let controller, timer
  let mounted = false
  let previousIds = new Set()

  function stop() {
    clearTimeout(timer)
    controller?.abort()
    controller = undefined
  }

  async function poll() {
    stop()
    const ids = visibleIds.value
    if (!mounted || !url.value || !ids.length || document.hidden) return
    const request = new AbortController()
    controller = request
    try {
      const response = await fetch(url.value, {
        method: 'POST', credentials: 'same-origin', signal: request.signal,
        headers: { 'Content-Type': 'application/json', requesttoken: token.value },
        body: JSON.stringify({ ids }),
      })
      if (!response.ok) return
      const rows = await response.json()
      if (request.signal.aborted || !Array.isArray(rows)) return
      const next = Object.fromEntries(rows.map(row => [row.item, row]))
      for (const row of rows) {
        const previous = statuses.value[row.item]
        const changed = previous?.state !== row.state || previous?.job !== row.job
        if ((row.state === 'moved' || row.state === 'cleanup') && changed
          && (previousIds.has(row.item) || acceptedJobs.has(row.job))) refreshPending.add(row.item)
      }
      statuses.value = next
      previousIds = new Set(ids)
      for (const id of refreshPending) if (!ids.includes(id)) refreshPending.delete(id)
      if (refreshPending.size && await refreshCatalogue()) refreshPending.clear()
    } catch {
      // Retry transient status failures while the catalogue is visible.
    } finally {
      if (controller === request) {
        const active = refreshPending.size || Object.values(statuses.value).some(filingIsActive)
        timer = setTimeout(poll, active ? 2000 : 15000)
      }
    }
  }

  function accepted(job) {
    if (!job?.id) return
    acceptedJobs.add(job.id)
    if (acceptedJobs.size > 50) acceptedJobs.delete(acceptedJobs.values().next().value)
    const next = { ...statuses.value }
    for (const row of job.rows || []) {
      if (row.status === 'ready') next[row.id] = { job: job.id, state: 'queued' }
    }
    statuses.value = next
    void poll()
  }

  watch(() => visibleIds.value.join(','), () => void poll())
  onMounted(() => {
    mounted = true
    document.addEventListener('visibilitychange', poll)
    void poll()
  })
  onBeforeUnmount(() => {
    mounted = false
    document.removeEventListener('visibilitychange', poll)
    stop()
  })
  return { statuses, accepted }
}
