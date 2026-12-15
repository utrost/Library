import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'

export function folderScanNeedsAttention(job) {
  return ['failed', 'cancelled'].includes(job?.status) || job?.filesMissing > 0 || job?.metadataErrors > 0
}

export function useFolderScan(folder, token, refresh) {
  const job = ref(null)
  const starting = ref(false)
  const error = ref('')
  const active = computed(() => starting.value || ['queued', 'running'].includes(job.value?.status))
  let request
  let timer

  function stop() {
    clearTimeout(timer)
    request?.abort()
  }

  function remember(path, id) {
    try {
      const key = 'library-folder-scan:' + path
      if (id) sessionStorage.setItem(key, String(id))
      else sessionStorage.removeItem(key)
    } catch { /* The scan still runs without browser storage. */ }
  }

  async function poll(path, id) {
    stop()
    error.value = ''
    const signal = (request = new AbortController()).signal
    try {
      const endpoint = generateUrl('/apps/library/scan/progress')
      const response = await fetch(endpoint + '?' + new URLSearchParams({ jobId: id }), {
        credentials: 'same-origin', cache: 'no-store', signal,
      })
      if (signal.aborted) return
      if (response.status === 404) {
        remember(path, null)
        job.value = null
        return
      }
      if (!response.ok) throw new Error()
      const current = (await response.json()).job
      if (signal.aborted) return
      if (current?.scopeType !== 'folder' || current.scopePath !== path) {
        remember(path, null)
        job.value = null
        return
      }
      job.value = current
      if (active.value) timer = setTimeout(() => poll(path, id), 2000)
      else {
        if (!folderScanNeedsAttention(current)) remember(path, null)
        if (current.status === 'completed') refresh()
      }
    } catch {
      if (!signal.aborted) error.value = 'progress'
    }
  }

  async function start() {
    const path = folder.value
    if (!path || active.value) return
    stop()
    starting.value = true
    error.value = ''
    job.value = null
    const signal = (request = new AbortController()).signal
    try {
      const response = await fetch(generateUrl('/apps/library/scan/folder'), {
        method: 'POST', credentials: 'same-origin', signal,
        headers: { 'Content-Type': 'application/json', requesttoken: token.value },
        body: JSON.stringify({ path }),
      })
      if (!response.ok) throw new Error()
      const { job: queued } = await response.json()
      remember(path, queued.id)
      if (signal.aborted) return
      job.value = queued
      starting.value = false
      void poll(path, queued.id)
    } catch {
      if (!signal.aborted) error.value = 'start'
    } finally {
      if (!signal.aborted) starting.value = false
    }
  }

  watch(folder, path => {
    stop()
    job.value = null
    starting.value = false
    error.value = ''
    if (!path) return
    let id
    try { id = Number(sessionStorage.getItem('library-folder-scan:' + path)) } catch { /* Optional. */ }
    if (Number.isSafeInteger(id) && id > 0) {
      job.value = { id, status: 'queued' }
      void poll(path, id)
    }
  }, { immediate: true })
  onBeforeUnmount(stop)

  return { job, active, error, start, retry: () => poll(folder.value, job.value.id) }
}
