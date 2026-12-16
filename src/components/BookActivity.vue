<script setup>
import { generateUrl } from '@nextcloud/router'
import { confirmAction } from '../confirm-action.js'
import LookupReceipts from './LookupReceipts.vue'
import { ref, watch, onBeforeUnmount } from 'vue'
import { t } from '@nextcloud/l10n'
import { curationRequest } from '../curation-api.js'
const props = defineProps({ catalogueUrl: String, section: { type: String, required: true }, itemId: { type: Number, required: true }, shareGrant: { type: Number, default: 0 }, revision: { type: String, default: '' }, requestToken: { type: String, required: true }, disabled: Boolean })
const emit = defineEmits(['changed'])
const history = ref([]), notes = ref([]), next = ref(null), error = ref(''), busy = ref(false), opened = ref(false), picker = ref(false), path = ref(''), entries = ref([]), limited = ref(false)
const writableFields = ref([])
const historyLoaded = ref(false), notesLoaded = ref(false)
let generation = 0, controller
function reset() { generation++; controller?.abort(); history.value = []; notes.value = []; next.value = null; error.value = ''; busy.value = false; picker.value = false; historyLoaded.value = false; notesLoaded.value = false; capabilities.value = null }
watch(() => [props.itemId, props.shareGrant, props.revision], () => { reset(); if (opened.value) load() })
onBeforeUnmount(reset)
async function act(work) {
  if (busy.value) return
  busy.value = true; error.value = ''; const current = ++generation
  controller = new AbortController()
  try { await work(controller.signal, current) } catch (e) { if (current === generation && e.name !== 'AbortError') error.value = e.message }
  finally { if (current === generation) busy.value = false }
}
function load(more = false) { act(async (signal, token) => {
  if (props.section === 'notes') {
    const data = await curationRequest(`/books/${props.itemId}/notes`, props.requestToken, { grant: props.shareGrant }, signal)
    if (token !== generation) return
    notes.value = data.notes
    capabilities.value = data.capabilities
    notesLoaded.value = true
  } else {
    const data = await curationRequest(`/books/${props.itemId}/history`, props.requestToken, { before: more ? next.value : 0 }, signal)
    if (token !== generation) return
    history.value = more ? [...history.value, ...data.rows] : data.rows
    writableFields.value = data.writableFields || []
    next.value = data.next
    historyLoaded.value = true
  }
}) }
function toggle(event) {
  opened.value = event.target.open
  if (opened.value && !(props.section === 'notes' ? notesLoaded.value : historyLoaded.value)) load()
}
function changeNote(action, fileId = 0) { act(async (signal, token) => { const data = await curationRequest(`/books/${props.itemId}/notes`, props.requestToken, { action, fileId, grant: props.shareGrant }, signal); if (token === generation) { notes.value = data.notes; picker.value = false } }) }
function browse(folder = '') { act(async (signal, token) => { const data = await curationRequest('/note-files', props.requestToken, { path: folder }, signal); if (token === generation) { path.value = folder; entries.value = data.entries; limited.value = data.limited; picker.value = true } }) }
function undo(row) { act(async (signal, token) => { await curationRequest(`/books/${props.itemId}/history/undo`, props.requestToken, { eventId: row.id }, signal); if (token === generation) emit('changed') }) }
function runUrl(id, format = '') {
  const url = new URL(props.catalogueUrl || generateUrl('/apps/library/'), location.origin)
  url.searchParams.set('fileSyncRun', id)
  url.searchParams.set('fileSyncItem', props.itemId)
  if (format) url.searchParams.set('fileSyncFormat', format)
  return url.href
}
async function request(path, body, signal) {
  const response = await fetch(generateUrl('/apps/library/api/' + path), {
    method:'POST', credentials:'same-origin', cache:'no-store', signal,
    headers:{requesttoken:props.requestToken, 'Content-Type':'application/json'}, body:JSON.stringify(body),
  })
  if (!response.ok) throw Error(t('library','The operation could not finish. Refresh the history and check the current file.'))
  return response.json()
}
function compareFields(row) {
  const recorded = row?.changes.fields || []
  return recorded.length ? writableFields.value.filter(field => recorded.includes(field)) : writableFields.value
}
function compare(row) { act(async (signal, token) => {
  const data = await request('file-sync', { action:'preview', selection:{ids:[props.itemId], fields:compareFields(row)} }, signal)
  if (token === generation) location.assign(runUrl(data.id))
}) }
async function restore(row) {
  const current = generation
  if (!await confirmAction(t('library','Restore the retained original only if this file still matches the written version? Library-only edits stay unchanged.'), t('library','Restore original file')) || current !== generation) return
  act(async (signal, token) => {
    await request('writeback/' + row.receipt.id, {action:'restore'}, signal)
    if (token === generation) { emit('changed'); busy.value = false; load() }
  })
}
const isFile = row => ['source_write', 'file_check'].includes(row.kind)
const canUndo = row => ['manual','organisation'].includes(row.kind) && !row.undone
const laterEdit = row => Boolean(props.revision && row.changes.revision && props.revision !== row.changes.revision)
function assignmentUrl(row) {
  const url = new URL(props.catalogueUrl || generateUrl('/apps/library/'), location.origin)
  url.search = row.kind === 'author_assignment' ? 'authors=1' : 'series=1'
  url.hash = 'operation-' + row.changes.source.operationId
  return url.href
}
const display = value => value == null ? '—' : Array.isArray(value) ? value.map(v => typeof v === 'object' ? v.displayValue || v.value || JSON.stringify(v) : v).join('; ') : typeof value === 'object' ? JSON.stringify(value) : String(value)
const fieldLabels = { printedIssue:t('library','Printed issue'),coverDateEnd:t('library','Cover date end'),coverDateLabel:t('library','Original cover-date wording'),publicationType:t('library','Type'),title:t('library','Title'),subtitle:t('library','Subtitle'),creators:t('library','Authors'),authors:t('library','Authors'),publication:t('library','Publication'),series:t('library','Series'),seriesNumber:t('library','Part in series'),genre:t('library','Genre'),publicationDate:t('library','Publication date'),language:t('library','Language'),publisher:t('library','Publisher'),description:t('library','Description'),subjects:t('library','Subjects'),classifications:t('library','Classifications'),personalRating:t('library','Personal rating'),identifiers:t('library','Identifiers'),starred:t('library','Favorite'),workflowStatus:t('library','Reading status'),markedForDeletionAt:t('library','Marked for deletion'),coverRevision:t('library','Cover'),links:t('library','Authors, series and genres') }
const outcomes = { applied: t('library', 'File write verified'), unchanged:t('library','Already in sync'), ready:t('library','Difference found'), conflict:t('library','Conflict requires review'), changed:t('library','File or catalogue changed'), unsupported:t('library','Comparison unavailable'), failed:t('library','File write failed'), restore_failed:t('library','Restore needs attention'), restored: t('library', 'Original restored'), rolled_back: t('library', 'Write failed; original restored'), recovery_required: t('library', 'Recovery required — download the original') }
const capabilities = ref(null)
const kinds = { file_check: t('library','File comparison or sync check'), source_write: t('library', 'Source-file write'), scanner_accept: t('library', 'Imported changes'), restore:t('library','Restore'), path:t('library','Path extraction'), personal:t('library','Personal status'), cover:t('library','Cover'), author_assignment:t('library','Author assignment'),series_assignment:t('library','Series assignment'),author_undo:t('library','Undo author assignment'),series_undo:t('library','Undo series assignment'), imported_evidence:t('library','Imported history evidence'), manual: t('library', 'Manual edit'), organisation: t('library', 'Bulk organisation'), provider: t('library', 'Provider suggestion'), undo: t('library', 'Undo'), scan: t('library', 'Imported metadata') }
</script>
<template>
  <details class="library-full-details-card" @toggle="toggle">
    <summary>{{ section === 'notes' ? t('library', 'Book notes') : t('library', 'Change history') }}</summary>
    <p v-if="busy" role="status">{{ t('library', 'Loading…') }}</p>
    <p v-if="error" role="alert">{{ error }} <button type="button" :disabled="busy" @click="load()">{{ t('library', 'Retry') }}</button></p>
    <template v-if="section === 'notes'">
    <p v-if="capabilities && !capabilities.text && !capabilities.notes">{{ t('library', 'Neither Text nor Notes is enabled. Notes still open through Files; enable an editor to edit them in Nextcloud.') }}</p>
    <p>{{ t('library', 'Notes are ordinary files. Removing a link never deletes the note.') }}</p>
    <ul><li v-for="note in notes" :key="note.id"><a v-if="note.available" :href="note.url" target="_blank" rel="noopener noreferrer">{{ note.name }}</a><span v-else>{{ t('library', 'Note unavailable') }}</span> <button type="button" :disabled="busy || disabled" @click="changeNote('detach', note.id)">{{ t('library', 'Unlink') }}</button></li></ul>
    <button type="button" :disabled="busy || disabled || !notesLoaded" @click="changeNote('create')">{{ t('library', 'Create reading note') }}</button>
    <button type="button" :disabled="busy || disabled || !notesLoaded" @click="browse()">{{ t('library', 'Attach existing note') }}</button>
    <section v-if="picker" :aria-label="t('library', 'Choose a note')">
      <form @submit.prevent="browse(path)"><label>{{ t('library', 'Folder') }} <input v-model="path" maxlength="1024"></label><button type="submit" :disabled="busy">{{ t('library', 'Browse') }}</button></form>
      <button type="button" :disabled="busy || !path" @click="browse(path.split('/').slice(0, -1).join('/'))">{{ t('library', 'Parent folder') }}</button>
      <ul><li v-for="entry in entries" :key="entry.id"><button type="button" :disabled="busy" @click="entry.folder ? browse(entry.path) : changeNote('attach', entry.id)">{{ entry.name }}{{ entry.folder ? '/' : '' }}</button></li></ul>
      <p v-if="limited">{{ t('library', 'Only the first 200 entries are shown. Choose a more specific folder.') }}</p>
      <button type="button" @click="picker = false">{{ t('library', 'Cancel') }}</button>
    </section>
    </template>
    <template v-else>
    <p>{{ t('library', 'History records new changes for 180 days. Older unrecorded changes are not reconstructed. Provider and merge receipts retain their own Undo controls.') }}</p>
    <p v-if="historyLoaded && !history.length && !busy">{{ t('library', 'No recorded changes yet.') }}</p>
    <template v-if="historyLoaded && !history.length && writableFields.length">
      <p>{{ t('library','No retained file-write record') }}</p>
      <button :disabled="busy || disabled" @click="compare()">{{ t('library','Compare current file') }}</button>
    </template>
    <details v-for="row in history" :key="row.id" class="history-entry">
      <summary>
        <time :datetime="new Date(Number(row.created_at)*1000).toISOString()">{{ new Date(Number(row.created_at)*1000).toLocaleString() }}</time>
        · {{ kinds[row.kind] || row.kind }}
        <template v-if="isFile(row)"> · {{ row.changes.source.name }} {{ outcomes[row.changes.source.outcome] || row.changes.source.outcome }}</template>
        <template v-else-if="row.changes.source?.provider"> · {{ row.changes.source.provider }}</template>
      </summary>
      <dl><template v-for="field in row.changes.fields" :key="field">
        <dt>{{ fieldLabels[field] || field }}</dt>
        <dd>{{ display(field === 'links' ? row.changes.linkNames?.before || row.changes.before[field] : row.changes.before[field]) }} → {{ display(field === 'links' ? row.changes.linkNames?.after || row.changes.after[field] : row.changes.after[field]) }}</dd>
      </template></dl>
      <pre v-if="row.kind === 'imported_evidence'">{{ display(row.changes.source) }}</pre>
      <template v-else-if="isFile(row)">
        <LookupReceipts v-if="row.changes.source.provider && row.changes.source.outcome === 'failed'" :item-id="itemId" :initial-file="row.changes.source.operationId" :request-token="requestToken" :disabled="busy || disabled" />
        <p v-if="row.changes.source.reason">{{ row.changes.source.reason.replaceAll('_',' ') }}</p>
        <p v-if="row.changes.source.review?.after">{{ t('library','Compared values in the file and proposed values') }}</p>
        <dl><template v-for="(value, field) in row.changes.source.review?.after" :key="field">
          <dt>{{ fieldLabels[field] || field }}</dt><dd>{{ display(row.changes.source.review.before[field]) }} → {{ display(value) }}</dd>
        </template></dl>
        <a v-if="row.changes.source.runId || row.receipt?.sync_run_id" :href="runUrl(row.changes.source.runId || row.receipt.sync_run_id,row.changes.source.format)">{{ t('library','Review file difference') }}</a>
        <button v-if="row.receipt && !row.receipt.sync_run_id && ['applied','writing','recovery_required'].includes(row.receipt.status)" :disabled="busy || disabled" @click="restore(row)">{{ t('library','Restore original file') }}</button>
        <p v-if="row.kind==='source_write' && !row.receipt">{{ t('library','The original backup is no longer retained for this action.') }}</p>
        <p v-else-if="row.receipt?.sync_run_id">{{ t('library','Restore is managed in the file sync run and can affect the entire batch.') }}</p>
      </template>
      <template v-else>
        <a v-if="row.changes.source?.comicVineUrl?.startsWith('https://comicvine.gamespot.com/')" :href="row.changes.source.comicVineUrl" target="_blank" rel="noreferrer">{{ t('library', 'View on Comic Vine') }}</a>
        <p v-for="(file, format) in row.changes.fileOutcomes" :key="format">{{ file.name || file.format }} · {{ outcomes[file.outcome] || file.outcome }} <span v-if="file.fields?.length">({{ file.fields.map(field => fieldLabels[field] || field).join(', ') }})</span>
          <a v-if="file.runId" :href="runUrl(file.runId,file.format)">{{ t('library','Review file difference') }}</a>
        </p>
        <a v-if="row.changes.requestedRun && !row.changes.fileOutcomes" :href="runUrl(row.changes.requestedRun)">{{ t('library','View file sync') }}</a>
        <template v-else-if="!row.changes.fileOutcomes && compareFields(row).length">
          <p>{{ t('library','No retained file-write record') }}</p>
          <button :disabled="busy || disabled" @click="compare(row)">{{ t('library','Compare current file') }}</button>
        </template>
        <LookupReceipts v-if="row.kind === 'provider' && row.changes.source?.operationId" :item-id="itemId" :initial-job="row.changes.source.operationId" :revision="revision" :request-token="requestToken" :disabled="busy || disabled" @undone="emit('changed')" />
        <p v-if="canUndo(row) && laterEdit(row)">{{ t('library','A later change prevents undoing this catalogue edit.') }}</p>
        <button v-else-if="canUndo(row)" :disabled="busy || disabled" @click="undo(row)">{{ t('library','Undo catalogue edit') }}</button>
        <p v-if="['author_assignment','series_assignment'].includes(row.kind)">{{ t('library','Undo this assignment from its operation receipt. It may affect other books.') }} <a :href="assignmentUrl(row)">{{ t('library','Recent changes') }}</a></p>
        <p v-if="row.undone">{{ t('library','Undone') }}</p>
      </template>
    </details>
    <LookupReceipts :item-id="itemId" :revision="revision" :request-token="requestToken" :disabled="busy || disabled" @undone="emit('changed')" />
    <button v-if="next" type="button" :disabled="busy" @click="load(true)">{{ t('library', 'Load more') }}</button>
    </template>
  </details>
</template>
<style scoped>
.history-entry { padding-block: .4rem; overflow-wrap: anywhere; }
pre { white-space:pre-wrap; overflow-wrap:anywhere; max-height:20rem; overflow:auto; } ul { padding-inline-start: 1rem; } li { margin-block: .5rem; } dd { margin-inline-start: 0; overflow-wrap: anywhere; white-space: pre-wrap; } section { border: 1px solid var(--color-border); border-radius: 8px; padding: .75rem; } button { white-space: normal; } input { max-width: 100%; }
</style>
