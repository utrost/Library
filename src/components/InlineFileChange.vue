<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { languageText } from '../metadata-draft.js'
import { labels, message, renameNotes } from '../filing-messages.js'

const props = defineProps({ item: Object, draft: Object, selection: Object, job: Object, disabled: Boolean, requestToken: String })
const preview = defineModel({ default: null })
const enabled = ref(false)
const mode = ref('current-shelf')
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
watch(() => !!props.selection, available => {
  if (!available) { enabled.value = false; mode.value = 'current-shelf' }
})
const request = computed(() => {
  if (!enabled.value || !props.selection) return null
  const d = props.draft
  return JSON.stringify({ item: props.item.id, filenameOnly: !!props.selection.filenameOnly, rename: mode.value,
    draft: { title: d.title, subtitle: d.subtitle, publicationDate: d.publicationDate, publisher: d.publisher,
      ...(props.selection.filenameOnly ? {} : { author: d.authorLinks[0] || { name: '' } }),
      ...(d.seriesLink?.name !== props.item.canonicalSeries?.[0]?.name ? {series:d.seriesLink?.name || ''} : {}),
      ...(d.seriesPart !== String(props.item.canonicalSeries?.[0]?.part || '') ? {seriesNumber:d.seriesPart} : {}),
      ...(d.language !== undefined && d.language !== languageText(props.item.language) ? {language:d.language.split('\n').map(s => s.trim()).filter(Boolean).join('; ')} : {}),
      ...(d.genres && d.genres.map(row => row.id).join() !== (props.item.canonicalGenres || []).map(row => row.id).join()
        ? {genre:d.genres.map(row => row.name).join('; ')} : {}),
    } })
})
watch([request, retry], ([body], _, cleanup) => {
  preview.value = body ? { state: 'loading' } : null
  if (!body) return
  const controller = new AbortController()
  const timer = setTimeout(async () => {
    try {
      const result = await api('inlinePreview', JSON.parse(body), controller.signal)
      if (!controller.signal.aborted) preview.value = { ...result, mode: mode.value }
    } catch (e) {
      if (!controller.signal.aborted) preview.value = { state: 'error', reason: e.message }
    }
  }, 200)
  cleanup(() => { clearTimeout(timer); controller.abort() })
}, { flush: 'sync' })
onBeforeUnmount(() => { preview.value = null })

watch(() => props.job, (initial, _, cleanup) => {
  shown.value = initial
  statusError.value = ''
  if (!initial) return
  const controller = new AbortController()
  let timer
  function schedule() {
    if (shown.value?.status === 'moving') timer = setTimeout(async () => {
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
  <div v-if="selection" class="library-inline-filing">
    <label><input v-model="enabled" type="checkbox" :disabled="disabled">
      {{ selection.filenameOnly ? t('library', 'Also rename the file') : t('library', 'Also update the folder and filename') }}</label>
    <template v-if="enabled">
      <label>{{ t('library', 'Filename convention') }}
        <select v-model="mode" :disabled="disabled">
          <option value="current-shelf">{{ t('library', 'Use shelf rule') }}</option>
          <option value="author-title-year">{{ t('library', 'Surname, Given name - Title (Year)') }}</option>
        </select>
      </label>
      <div role="status">
        <p v-if="preview?.state === 'loading'">{{ t('library', 'Preparing preview') }}</p>
        <p v-else-if="preview?.state === 'already'">{{ t('library', 'File already matches') }}</p>
        <template v-else-if="preview?.state === 'ready'">
          <p>{{ basename(preview.source) }} → <strong>{{ basename(preview.target) }}</strong></p>
          <template v-if="folder(preview.source) !== folder(preview.target)">
            <p>{{ folder(preview.source) }} → {{ folder(preview.target) }}</p>
            <p>{{ t('library', 'People with access to the destination folder or shelf can gain access. Source-folder access may end. Across mounts, Files links and external reading progress may change.') }}</p>
          </template>
        </template>
        <p v-else-if="preview?.reason">{{ preview.reason === 'pattern' ? t('library', 'No usable shelf rule. Choose a filename convention for this book.') : renameNotes[preview.reason] || message(preview.reason) }}</p>
      </div>
      <button v-if="preview?.state === 'error'" type="button" @click="retry++">{{ t('library', 'Retry') }}</button>
    </template>
  </div>
  <div v-if="row" role="status">
    <a :href="moveUrl(shown.id)">{{ t('library', 'Moves') }}</a> · {{ labels[row.status === 'ready' ? shown.state : row.status] }}
    <span v-if="row.error"> · {{ message(row.error) }}</span>
    <button v-if="row.status === 'moved'" type="button" :disabled="undoBusy" @click="undo">{{ t('library', 'Review undo') }}</button>
    <span v-if="statusError" role="alert">{{ statusError }}</span>
  </div>
</template>
<style scoped>
.library-inline-filing { display: grid; gap: .5rem; overflow-wrap: anywhere; }
.library-inline-filing label { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
</style>
