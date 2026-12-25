<script setup>
import { computed, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { labels, message, renameNotes } from '../filing-messages.js'

const props = defineProps({ item: Object, offer: Object, disabled: Boolean, requestToken: String })
const emit = defineEmits(['moved', 'working'])
const preview = ref(null)
const moving = ref(false)
const job = ref(null)
const mode = ref('current-shelf')
const choseMode = ref(false)
const shown = ref(null)
const statusError = ref('')
const retry = ref(0)
const undoBusy = ref(false)

async function api(action, data, signal) {
  const response = await fetch(generateUrl('/apps/library/api/filing/' + action), {
    method: 'POST', headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken },
    body: JSON.stringify(data), signal,
  })
  const value = await response.json()
  if (!response.ok) throw Error(value.error || t('library', 'Could not prepare filing preview.'))
  return value
}
watch([() => props.offer.token, mode, retry], async ([token, rename], _, cleanup) => {
  const controller = new AbortController()
  cleanup(() => controller.abort())
  preview.value = { state: 'loading' }
  try {
    const result = await api('savedPreview', { item: props.item.id, token, rename }, controller.signal)
    if (controller.signal.aborted) return
    if (result.reason === 'pattern' && rename === 'current-shelf' && !choseMode.value) {
      mode.value = 'author-title-year'
    } else preview.value = result
  } catch (e) {
    if (!controller.signal.aborted) preview.value = { state: 'error', reason: e.message }
  }
}, { flush: 'sync', immediate: true })

async function refile() {
  if (props.disabled || moving.value || job.value || preview.value?.state !== 'ready') return
  moving.value = true
  emit('working', true)
  statusError.value = ''
  try {
    job.value = await api('refileNow', { item: props.item.id, token: props.offer.token,
      rename: mode.value, approval: preview.value.approval })
  } catch (e) {
    statusError.value = message(e.message)
    retry.value++
  } finally {
    moving.value = false
    emit('working', false)
  }
}

watch(job, (initial, _, cleanup) => {
  shown.value = initial
  statusError.value = ''
  if (!initial) return
  const controller = new AbortController()
  let timer
  function schedule() {
    if (['preparing', 'moving'].includes(shown.value?.status)) timer = setTimeout(async () => {
      try {
        const job = await api('show', {job: initial.id}, controller.signal)
        if (!controller.signal.aborted) shown.value = job
      } catch { /* The move remains available from its detail link. */ }
      if (!controller.signal.aborted) schedule()
    }, 1800)
  }
  schedule()
  cleanup(() => { clearTimeout(timer); controller.abort() })
}, { immediate: true })
const moveUrl = id => generateUrl('/apps/library/') + '?moves=1&filing=' + encodeURIComponent(id)
const row = computed(() => shown.value?.rows?.[0])
watch(() => row.value?.status, state => { if (state === 'moved') emit('moved') })
async function retryMove() {
  if (moving.value) return
  moving.value = true
  statusError.value = ''
  try { job.value = await api('retry', { job: shown.value.id }) }
  catch (e) { statusError.value = message(e.message) }
  finally { moving.value = false }
}
async function undo() {
  if (undoBusy.value) return
  undoBusy.value = true
  try {
    const job = await api('undo', {job: shown.value.id, item: props.item.id})
    location.assign(moveUrl(job.id))
  } catch (e) { statusError.value = message(e.message) }
  finally { undoBusy.value = false }
}
const basename = path => path?.split('/').pop()
const folder = path => path?.slice(0, path.lastIndexOf('/') + 1)
</script>
<template>
  <div v-if="!job" class="library-inline-filing">
    <label>{{ t('library', 'Filename convention') }}
      <select v-model="mode" :disabled="disabled || moving" @change="choseMode = true">
        <option value="current-shelf">{{ t('library', 'Use shelf rule') }}</option>
        <option value="author-title-year">{{ t('library', 'Surname, Given name - Title (Year)') }}</option>
      </select>
    </label>
    <div role="status">
      <p v-if="preview?.state === 'loading'">{{ t('library', 'Preparing preview') }}</p>
      <p v-else-if="preview?.state === 'already'">{{ t('library', 'File already matches') }}</p>
      <template v-else-if="preview?.state === 'ready'">
        <p v-if="preview.numbered">{{ t('library', 'The original filename is taken. This numbered name keeps both files.') }}</p>
        <p>{{ basename(preview.source) }} → <strong>{{ basename(preview.target) }}</strong></p>
        <template v-if="folder(preview.source) !== folder(preview.target)">
          <p>{{ folder(preview.source) }} → {{ folder(preview.target) }}</p>
          <p>{{ t('library', 'People with access to the destination folder or shelf can gain access. Source-folder access may end. Across mounts, Files links and external reading progress may change.') }}</p>
        </template>
      </template>
      <p v-else-if="preview?.reason">{{ preview.reason === 'pattern' ? t('library', 'No usable shelf rule. Choose a filename convention for this book.') : renameNotes[preview.reason] || message(preview.reason) }}</p>
    </div>
    <button v-if="preview?.state === 'ready'" type="button" class="button primary" :disabled="disabled || moving" @click="refile">{{ t('library', 'Refile now') }}</button>
    <button v-if="preview?.state === 'error'" type="button" @click="retry++">{{ t('library', 'Retry') }}</button>
  </div>
  <div v-if="row" role="status">
    <a :href="moveUrl(shown.id)">{{ t('library', 'Moves') }}</a> · {{ labels[row.status === 'ready' ? shown.state : row.status] }}
    <span v-if="row.error"> · {{ message(row.error) }}</span>
    <button v-if="['paused', 'finished'].includes(shown.status) && ['attention', 'cleanup'].includes(row.status)" type="button" :disabled="moving || disabled" @click="retryMove">{{ t('library', 'Retry move') }}</button>
    <span v-if="row.status === 'moved' && row.numbered"> · {{ row.target }}</span>
    <button v-if="row.status === 'moved'" type="button" :disabled="undoBusy" @click="undo">{{ t('library', 'Review undo') }}</button>
  </div>
  <span v-if="statusError" role="alert">{{ statusError }}</span>
</template>
<style scoped>
.library-inline-filing { display: grid; gap: .5rem; overflow-wrap: anywhere; }
.library-inline-filing label { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
</style>
