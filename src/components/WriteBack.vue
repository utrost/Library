<script setup>
import { ref, onMounted, onBeforeUnmount, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { confirmAction } from '../confirm-action.js'
const props = defineProps({ itemId: Number, extension: { type: String, default: 'epub' }, revision: String, requestToken: String, disabled: Boolean, accountHistory: Boolean })
const emit = defineEmits(['changed'])
const opened = ref(props.accountHistory), page = ref(1), more = ref(false), fields = ref(['title', 'publisher']), job = ref(null), jobs = ref([]), busy = ref(false), error = ref('')
const sources = { googlebooks: t('library', 'Google Books'), loc: t('library', 'Library of Congress'), dnb: t('library', 'DNB (German National Library)'), openlibrary: t('library', 'Open Library'), comicvine: t('library', 'Comic Vine'), ocr: t('library', 'PDF OCR') }
const historyUrl = generateUrl('/apps/library/') + '?fileSyncHistory=1'
const classLabels = { lc_classifications: t('library', 'Library of Congress classification'), dewey_decimal_class: t('library', 'Dewey Decimal Classification') }
const labels = { title: t('library', 'Title'), authors: t('library', 'Authors'), publisher: t('library', 'Publisher'), language: t('library', 'Language'), publicationDate: t('library', 'Publication date'), description: t('library', 'Description'), subjects: t('library', 'Subjects'), identifiers: t('library', 'Identifiers') }
const states = { preview: t('library', 'Ready for review'), writing: t('library', 'Interrupted write — inspect before recovery'), applied: t('library', 'Written to source file'), restored: t('library', 'Original restored'), rolled_back: t('library', 'Write failed; original restored'), recovery_required: t('library', 'Recovery required — download the original') }
const errors = { authors_not_ready: t('library', 'Author migration must finish before editing. Refresh to check progress.'), storage_not_supported: t('library', 'Source-file write-back currently requires writable local filesystem storage. Remote and encrypted storage remain read-only in this workflow; Library metadata edits still work.'), backup_changed: t('library', 'A retained backup could not be verified. Inspect the retained job and original before retrying.'), changed: t('library', 'The file or metadata changed. Prepare a fresh preview.'), not_available: t('library', 'The file is unavailable or not writable.'), complex_metadata: t('library', 'A selected field has complex EPUB refinements. Deselect that field to preserve them.'), protected_epub: t('library', 'Encrypted, signed or rights-managed EPUBs cannot be rewritten.'), unsupported_epub: t('library', 'Write-back currently supports ordinary EPUB 2/3 files up to 128 MiB.'), storage_not_seekable: t('library', 'This storage cannot safely rewrite the file. Use metadata export instead.'), backup_limit: t('library', 'Five write-back backups are already retained. Download and remove an old backup before continuing.'), multiple_renditions: t('library', 'EPUBs with multiple renditions cannot be rewritten.'), locked: t('library', 'The file is busy. Try again later.') }
let controller, generation = 0
onBeforeUnmount(() => { generation++; controller?.abort() })
watch(() => [props.itemId, props.revision], () => { generation++; controller?.abort(); job.value = null; jobs.value = []; page.value = 1; more.value = false; busy.value = false; error.value = ''; if (opened.value) load() })
async function request(path, values, signal) {
  const response = await fetch(generateUrl('/apps/library/api/writeback') + path, { method: 'POST', credentials: 'same-origin', cache: 'no-store', signal, headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken }, body: JSON.stringify(values) })
  const data = await response.json().catch(() => ({}))
  if (!response.ok) {
    const message = errors[data.error] || t('library', 'Write-back could not finish. Inspect the retained job before retrying.')
    throw new Error(data.error === 'complex_metadata' && Object.hasOwn(labels, data.field) ? `${labels[data.field]}: ${message}` : message)
  }
  return data
}
async function run(work) { if (busy.value) return; busy.value = true; error.value = ''; const token = ++generation; controller = new AbortController(); try { await work(controller.signal, token) } catch (e) { if (token === generation && e.name !== 'AbortError') error.value = e.message } finally { if (token === generation) busy.value = false } }
function toggle(event) {
  if (opened.value === event.target.open) return
  opened.value = event.target.open
  if (opened.value) load()
}
async function readJobs(signal, token, nextPage = page.value) {
  const scope = props.accountHistory ? { scope: 'account' } : { itemId: props.itemId }
  let data = await request('/jobs', { ...scope, page: nextPage }, signal)
  if (token !== generation) return
  if (nextPage > 1 && data.jobs.length === 0) {
    nextPage = 1
    data = await request('/jobs', { ...scope, page: nextPage }, signal)
    if (token !== generation) return
  }
  jobs.value = data.jobs
  more.value = data.more === true
  page.value = nextPage
}
function load(nextPage = page.value) { return run((signal, token) => readJobs(signal, token, nextPage)) }
onMounted(() => { if (opened.value) load() })
const queued = ref(null)
watch(() => props.itemId, () => { queued.value = null })
function queue() { return run(async (signal, token) => {
  const data = await request(`/books/${props.itemId}/queue`, { fields: fields.value, revision: props.revision }, signal)
  if (token === generation) { queued.value = data.id; emit('changed') }
}) }
function writeLabel(row) {
  if (row.operation === 'ocr' || row.review.ocr) return t('library', 'Apply reviewed PDF OCR')
  return row.format === 'pdf' || /\.pdf$/i.test(row.name) ? t('library', 'Write to PDF') : t('library', 'Write to EPUB')
}
async function action(row, action) {
  const context = generation
  const file = { file: row.name }
  let message, label
  if (action === 'restore') {
    message = t('library', 'Restore the original of {file} if it still matches the written version? Library-only edits stay unchanged.', file, { escape: false })
    label = t('library', 'Restore original')
  } else if (action === 'delete') {
    message = t('library', 'Delete the retained original of {file}? This removes its recovery option.', file, { escape: false })
    label = t('library', 'Delete backup')
  } else if (row.status === 'preview') {
    message = row.review.ocr ? t('library', 'Apply reviewed PDF OCR to {file}?', file, { escape: false })
      : t('library', 'Write the reviewed fields to {file}? The original is retained for seven days.', file, { escape: false })
    label = writeLabel(row)
  } else {
    message = t('library', 'Resume the interrupted write to {file}?', file, { escape: false })
    label = t('library', 'Resolve interrupted write')
  }
  if (!await confirmAction(message, label) || context !== generation) return
  return run(async (signal, token) => {
    const data = await request(`/${row.id}`, { action }, signal)
    if (token !== generation) return
    job.value = data.deleted ? null : data
    await readJobs(signal, token)
    if (token === generation && action !== 'delete') emit('changed')
  })
}

</script>
<template>
  <details class="library-full-details-card" :open="accountHistory || undefined" @toggle="toggle"><summary>{{ accountHistory ? t('library', 'Retained write-back jobs') : extension === 'epub' ? t('library', 'Write metadata to EPUB') : t('library', 'File writes and backups') }}</summary>
    <template v-if="!accountHistory && extension === 'epub'">
    <p>{{ t('library', 'Optional source-file operation. Save or discard edits first. Only selected publication fields are written; covers, genres, classifications, ratings, notes and reading status are excluded.') }}</p>
    <p>{{ t('library', 'Identifiers are added without removing the EPUB unique identifier or unknown identifiers. Complex refinements, DRM and signed archives are refused. A backup is retained for seven days; download it for longer retention.') }}</p>
    <p>{{ t('library', 'Source-file write-back currently requires writable local filesystem storage. Remote and encrypted storage remain read-only in this workflow; Library metadata edits still work.') }}</p>
    <fieldset><legend>{{ t('library', 'Fields to write') }}</legend><label v-for="(label, key) in labels" :key="key"><input v-model="fields" type="checkbox" :value="key" :disabled="busy || disabled">{{ label }}</label></fieldset>
    <button type="button" :disabled="busy || disabled || !fields.length" @click="queue()">{{ t('library', 'Write to EPUB') }}</button><p v-if="queued" role="status">{{ t('library', 'Queued') }} · <a :href="generateUrl('/apps/library/') + '?fileSyncRun=' + queued + '&amp;fileSyncItem=' + itemId">{{ t('library','File write status') }}</a></p></template><p v-if="busy" role="status">{{ t('library', 'Working…') }}</p><p v-if="error" role="alert">{{ error }} <button type="button" :disabled="busy" @click="load()">{{ t('library', 'Refresh jobs') }}</button></p>
    <section v-if="job"><h3>{{ job.name }} · {{ states[job.status] }}</h3><p v-if="job.review.ocr">{{ t('library', 'PDF OCR') }} · {{ t('library', 'Original PDF') }} → {{ t('library', 'Reviewed searchable PDF') }}</p><p v-else-if="job.format === 'pdf' || /\.pdf$/i.test(job.name) || job.review.entry === 'Document XMP'">{{ t('library', 'PDF metadata') }}</p><p v-else>{{ t('library', 'Changed archive entry') }}: {{ job.review.entry }}</p><dl><template v-for="(values, field) in job.review.after" :key="field"><dt>{{ labels[field] || classLabels[field] || field }}</dt><dd>{{ job.review.before[field].join('; ') || '—' }} → {{ values.join('; ') || '—' }}</dd></template></dl><p v-if="job.review.modified && job.review.entry !== 'Document XMP'">{{ t('library', 'The EPUB modification timestamp is updated too.') }}</p><button v-if="job.status === 'preview'" type="button" :disabled="busy || disabled || job.confirmUntil * 1000 < Date.now()" @click="action(job, 'apply')">{{ writeLabel(job) }}</button></section>
    <h3 v-if="!accountHistory">{{ t('library', 'Retained write-back jobs') }}</h3>
    <p v-if="!accountHistory"><a :href="historyUrl">{{ t('library', 'Recent file syncs') }}</a></p>
    <p v-if="!jobs.length && !busy && !error">{{ accountHistory ? t('library', 'No retained originals.') : t('library', 'No retained backups for this book.') }}</p>
    <article v-for="row in jobs" :key="row.id"><p v-if="row.reconciliationPending" role="status">{{ t('library', 'The file changed, but catalogue refresh is pending. Rescan this shelf.') }}</p><strong>{{ row.name }}</strong> · {{ sources[row.source] || t('library', 'File write') }} · {{ states[row.status] }}<p v-if="['writing', 'recovery_required'].includes(row.status)">{{ t('library', 'Recovery backups are retained while the source-file outcome is unresolved. Download the original for recovery.') }}</p><p v-else>{{ t('library', 'Backup retained until') }} {{ new Date(row.expiresAt * 1000).toLocaleString() }}</p><a :href="row.backupUrl">{{ t('library', 'Download original') }}</a> <button type="button" :disabled="busy || disabled" @click="job = row">{{ t('library', 'View review') }}</button><button v-if="row.status === 'writing'" type="button" :disabled="busy || disabled" @click="action(row, 'apply')">{{ t('library', 'Resolve interrupted write') }}</button><button v-if="['applied', 'writing', 'recovery_required'].includes(row.status)" type="button" :disabled="busy || disabled" @click="action(row, 'restore')">{{ t('library', 'Restore original') }}</button><button v-if="!['writing', 'recovery_required'].includes(row.status)" type="button" :disabled="busy" @click="action(row, 'delete')">{{ t('library', 'Delete backup') }}</button></article>
    <nav v-if="page > 1 || more" :aria-label="t('library', 'Pagination')">
      <button type="button" :disabled="busy || page === 1" @click="load(page - 1)">{{ t('library', 'Previous') }}</button>
      <button type="button" :disabled="busy || !more" @click="load(page + 1)">{{ t('library', 'Next') }}</button>
    </nav>
  </details>
</template>
<style scoped>
label { display:inline-flex; align-items:center; gap:.35rem; margin:.5rem; } article, section { border-block-start:1px solid var(--color-border); padding-block:.75rem; } h3, strong { overflow-wrap:anywhere; } h3 { font-size:1rem; line-height:1.5; margin-block:.75rem; } p { margin-block:.5rem; } dt { font-weight:600; } dd { margin-inline-start:0; white-space:pre-wrap; overflow-wrap:anywhere; } button { white-space:normal; } a { text-decoration:underline; }
</style>
