<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { t, n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const props = defineProps({ requestToken: String })
const emit = defineEmits(['indexed'])
const expanded = ref(window.location.hash === '#add-books'), kind = ref('folder'), path = ref(''), confirmShelf = ref('')
const busy = ref(false), error = ref(''), result = ref(null), queued = ref(0)
let timer, controller
const picker = window.OC?.dialogs
const folderUrl = folder => generateUrl('/apps/library/') + '?' + new URLSearchParams({ folder })
function reset() { confirmShelf.value = ''; error.value = ''; result.value = null }
function choose() {
  try {
    picker.filepicker(t('library', 'Choose from Files'), selected => {
      if (typeof selected === 'string') { path.value = selected; reset() }
    }, false, kind.value === 'folder' ? 'httpd/unix-directory' : '', true)?.catch?.(() => {})
  } catch { error.value = t('library', 'Enter the path from Files below.') }
}
async function poll() {
  try {
    const response = await fetch(generateUrl('/apps/library/scan/progress') + '?' + new URLSearchParams({ jobId: queued.value }), { cache: 'no-store', signal: controller.signal })
    if (!response.ok) throw new Error()
    const { job } = await response.json()
    if (['running', 'queued'].includes(job.status)) { timer = setTimeout(poll, 1800); return }
    queued.value = 0
    if (job.status !== 'completed') throw new Error()
    result.value = { folder: path.value, indexed: job.filesIndexed }
    emit('indexed')
  } catch (e) { if (e.name !== 'AbortError') error.value = t('library', 'Could not check the folder scan.') }
  busy.value = false
}
async function add() {
  if (busy.value) return
  busy.value = true; error.value = ''; result.value = null
  controller = new AbortController()
  try {
    const response = await fetch(generateUrl('/apps/library/api/home/books'), { method: 'POST', signal: controller.signal,
      headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken },
      body: JSON.stringify({ kind: kind.value, path: path.value.trim(), confirmedShelf: confirmShelf.value }) })
    const data = await response.json()
    if (!response.ok) throw new Error(data.error === 'disabled_shelf' ? t('library', 'Enable this shelf in Settings first.') : t('library', 'Choose a readable book or folder in your Files.'))
    if (data.confirmShelf) confirmShelf.value = data.confirmShelf
    else if (data.job) { queued.value = data.job.id; void poll(); return }
    else { result.value = data; emit('indexed') }
  } catch (e) { if (e.name !== 'AbortError') error.value = e.message }
  busy.value = false
}
onBeforeUnmount(() => { clearTimeout(timer); controller?.abort() })
</script>
<template>
  <div id="add-books">
    <button type="button" :aria-expanded="expanded" @click="expanded = !expanded">{{ t('library', 'Add books') }}</button>
    <form v-if="expanded" @submit.prevent="add">
      <label>{{ t('library', 'Add from Files') }} <select v-model="kind" :disabled="busy || !!queued" @change="reset"><option value="folder">{{ t('library', 'Folder') }}</option><option value="book">{{ t('library', 'Book') }}</option></select></label>
      <label>{{ t('library', 'Path in Files') }} <input v-model="path" required :disabled="busy || !!queued" @input="reset"></label>
      <button v-if="picker?.filepicker" type="button" :disabled="busy || !!queued" @click="choose">{{ t('library', 'Choose from Files') }}</button>
      <p v-if="confirmShelf" role="status">{{ t('library', 'Add {folder} as a shelf? Future shelf scans will include its other books.', { folder: confirmShelf }) }}</p>
      <button type="submit" class="primary" :disabled="busy || !!queued || !path.trim()">{{ confirmShelf ? t('library', 'Add shelf and book') : t('library', 'Add to library') }}</button>
      <p v-if="busy" role="status">{{ t('library', 'Indexing books…') }}</p>
      <p v-if="error" role="alert">{{ error }} <button v-if="queued" type="button" @click="poll">{{ t('library', 'Retry') }}</button></p>
      <p v-if="result?.itemId" role="status"><a :href="generateUrl('/apps/library/items/{id}/open', { id: result.itemId })">{{ t('library', 'Open book') }}</a></p>
      <p v-else-if="result?.folder" role="status">{{ n('library', '%n book indexed', '%n books indexed', Number(result.indexed || 0)) }} <a :href="folderUrl(result.folder)">{{ t('library', 'View books') }}</a></p>
    </form>
  </div>
</template>
