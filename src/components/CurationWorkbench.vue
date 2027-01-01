<script setup>
import EditOutcomeSummary from './EditOutcomeSummary.vue'
import FileWriteMode from './FileWriteMode.vue'
import { useFileWriteChoice } from '../file-write-choice.js'
const { writeFiles, fileMode, explicitChoice, resetWriteChoice } = useFileWriteChoice()
import { undoConflictText } from '../undo-conflict.js'
import FieldChange from './FieldChange.vue'
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { curationRequest } from '../curation-api.js'
import { confirmAction } from '../confirm-action.js'
import { readCurationContext, curationContextUrl } from '../curation-context.js'
import { detailsUrlWithReturn } from '../details-return.js'
import CurationEntityPicker from './CurationEntityPicker.vue'
import MetadataValuePicker from './MetadataValuePicker.vue'
const props = defineProps({ requestToken: String, itemIds: { type: Array, default: () => [] }, authorScope: { type: String, default: null }, subjectScope: { type: String, default: null }, scopeSummary: { type: Array, default: () => [] }, matchedCount: Number, lockedScope: Boolean, subjectDirectoryEdit: Object })
const emit = defineEmits(['close', 'lookup', 'changed', 'file', 'subject-files'])
const initial = readCurationContext()
const authorAction = props.authorScope !== null
const editingSubjects = props.subjectScope !== null
const mergeLabels = props.subjectDirectoryEdit?.mode === 'merge' ? props.subjectDirectoryEdit.labels : []
const mergeTarget = ref(mergeLabels[0] || '')
const isMergeJob = computed(() => job.value?.spec.mode === 'merge')
const scope = ref(props.itemIds.length && !props.subjectDirectoryEdit ? 'selected' : 'matching')
let resuming = new URLSearchParams(window.location.search).get('resumeIncoming') === '1'
const day = ref(initial.day), rootId = ref(initial.rootId), roots = ref([])
const tab = ref(props.subjectDirectoryEdit || authorAction ? 'jobs' : (editingSubjects || props.itemIds.length) && !new URLSearchParams(window.location.search).has('curationTab') ? 'jobs' : initial.tab)
const filter = ref(initial.filter), inbox = ref([]), next = ref(null), before = ref(initial.before), pages = ref(initial.pages), selected = ref(initial.selected), jobs = ref([]), job = ref(null), busy = ref(false), error = ref(''), notice = ref(''), scanned = ref(0)
const field = ref(editingSubjects ? 'subjects' : 'authors'), mode = ref(authorAction ? 'set' : props.subjectDirectoryEdit?.mode || 'add'), entities = ref([]), value = ref(props.subjectDirectoryEdit?.label || ''), replacement = ref(''), requestId = ref('')
const sourceAuthor = ref([]), targetAuthor = ref([])
const replacingAuthor = computed(() => field.value === 'authors' && mode.value === 'replace')
const reviewCredits = computed(() => authorAction || replacingAuthor.value)
const matchingAuthors = computed(() => authorAction && !props.itemIds.length)
const root = generateUrl('/apps/library/')
const reviewedOnPage = computed(() => inbox.value.filter(row => row.state === 'done' && (!selected.value.length || selected.value.includes(Number(row.id)))))
const ids = computed(() => authorAction || props.itemIds.length ? props.itemIds : selected.value)
const entityField = computed(() => ['authors', 'series', 'genres'].includes(field.value))
const fieldLabels = { title: t('library','Title'), publicationDate: t('library','Publication date'), subjects: t('library', 'Subjects'), authors: t('library', 'Authors'), genres: t('library', 'Genres'), series: t('library', 'Series'), part: t('library', 'Part in series'), language: t('library', 'Language'), publisher: t('library', 'Publisher') }
const sourceLabels = {sourceSubjects:t('library','Subjects'),sourceSeries:t('library','Source series name'),creators:t('library','Source author credits'),subtitle:t('library','Subtitle'),publication:t('library','Publication / periodical'),seriesNumber:t('library','Source part in series'),genre:t('library','Source genre'),classifications:t('library','Classifications'),publicationType:t('library','Publication type')}
const availableFields = Object.fromEntries(Object.entries(fieldLabels).filter(([key]) => key !== 'genres'))
const subjectModes = { add: t('library', 'Add'), remove: t('library', 'Remove'), replace: t('library', 'Replace'), merge: t('library', 'Merge subjects') }
const approveLabel = computed(() => isMergeJob.value && job.value.spec.field === 'subjects' ? subjectModes.merge : t('library', 'Apply reviewed changes'))
const canReviewSubjects = computed(() => !!value.value.trim()
  && (mode.value !== 'replace' || (!!replacement.value.trim() && value.value !== replacement.value))
  && ((editingSubjects && scope.value === 'matching') || ids.value.length > 0))
const statuses = { preparing: t('library', 'Preparing review'), review: t('library', 'Ready for review'), applying: t('library', 'Applying…'), complete: t('library', 'Complete'), paused: t('library', 'Paused'), cancelled: t('library', 'Cancelled'), undoing: t('library', 'Undoing…'), undone: t('library', 'Undone'), failed: t('library', 'Failed'), ready: t('library', 'Ready'), applied: t('library', 'Applied'), conflict: t('library', 'Changed or unavailable'), undo_conflict: t('library', 'Undo blocked by later changes'), skipped: t('library', 'Skipped'), unchanged: t('library', 'Unchanged') }
const rowErrors = { series_required: t('library', 'Assign a series before setting its part.'), unavailable_or_invalid: t('library', 'This book is unavailable or cannot accept the proposed change.'), changed_or_unavailable: t('library', 'The book or its file changed after review. Prepare a new review to continue.') }
const initialUrl = new URL(window.location.href)
if (initialUrl.searchParams.get('reviewFinished') === '1') {
  notice.value = t('library', 'Book reviewed. You reached the end of this queue.')
  initialUrl.searchParams.delete('reviewFinished')
  window.history.replaceState(window.history.state, '', initialUrl)
}
let controller, generation = 0, timer
onBeforeUnmount(() => { generation++; controller?.abort(); clearTimeout(timer) })
function schedule() { clearTimeout(timer); if (tab.value === 'jobs' && job.value && ['preparing', 'applying', 'undoing'].includes(job.value.status)) timer = setTimeout(() => loadJob(job.value.id, job.value.page), 3000) }
async function run(work) {
  if (busy.value) return
  busy.value = true; error.value = ''; const current = ++generation; controller = new AbortController()
  try { await work(controller.signal, current) } catch (e) { if (current === generation && e.name !== 'AbortError') error.value = e.message }
  finally { if (current === generation) { busy.value = false; schedule() } }
}
function loadInbox(cursor = 0, history = pages.value, resetSelection = false) { return run(async (signal, token) => {
  let data, examined = 0, windowCursor = cursor
  // Browse up to four windows per page. Resume follows the same descending cursor until it finds work.
  for (let attempt = 0; resuming || attempt < 4; attempt++) {
    data = await curationRequest('/inbox', props.requestToken, { before: windowCursor, filter: filter.value, day: day.value, rootId: rootId.value, remember: true }, signal)
    if (token !== generation) return
    examined += data.scanned || 0
    if (resuming) {
      const nextBook = data.rows.find(row => row.state !== 'done')
      if (nextBook) {
        before.value = windowCursor
        window.location.assign(bookUrl(nextBook.id))
        return
      }
    }
    if ((!resuming && data.rows.length) || !data.next || (windowCursor > 0 && data.next >= windowCursor)) break
    windowCursor = data.next
  }
  if (resuming) {
    resuming = false
    notice.value = t('library', 'You reached the end of this review session.')
    persistContext()
  }
  inbox.value = data.rows; next.value = data.next; before.value = cursor; pages.value = history; scanned.value = examined
  if (data.roots) roots.value = data.roots
  selected.value = resetSelection ? [] : selected.value.filter(id => data.rows.some(row => Number(row.id) === id))
}) }
function loadJobs() { return run(async (signal, token) => { const data = await curationRequest('/jobs', props.requestToken, {}, signal); if (token === generation) jobs.value = data.jobs }) }
function loadJob(id, page = 1) { return run(async (signal, token) => { const data = await curationRequest(`/jobs/${id}`, props.requestToken, { page }, signal); if (token !== generation) return; job.value = data; tab.value = 'jobs' }) }
const outcomes = ref(null), outcomeFailed = ref(false), outcomeRetry = ref(0)
watch(() => JSON.stringify([tab.value, job.value?.id, ids.value, editingSubjects && scope.value, props.subjectScope, props.subjectDirectoryEdit?.label, outcomeRetry.value]), (_, __, cleanup) => {
  outcomes.value = null
  outcomeFailed.value = false
  if (tab.value !== 'jobs' || job.value || mergeLabels.length) return
  const matching = matchingAuthors.value || (editingSubjects && scope.value === 'matching')
  if (!matching && !ids.value.length) return
  const controller = new AbortController()
  const timer = setTimeout(async () => {
    try {
      const response = await fetch(generateUrl('/apps/library/api/edit-outcomes') + '?' + (props.authorScope ?? props.subjectScope ?? ''), {
        method:'POST', headers:{'Content-Type':'application/json',requesttoken:props.requestToken}, signal:controller.signal,
        body:JSON.stringify({scope:matching ? 'matching' : 'selected', ids:matching ? [] : ids.value, recorded:props.subjectDirectoryEdit?.label}),
      })
      if (!response.ok) throw Error()
      const data = await response.json()
      if (!controller.signal.aborted) outcomes.value = data
    } catch { if (!controller.signal.aborted) outcomeFailed.value = true }
  },150)
  cleanup(() => { clearTimeout(timer); controller.abort() })
}, {immediate:true})
function start() { return run(async (signal, token) => {
  if (!requestId.value) requestId.value = Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join('')
  const selection = matchingAuthors.value ? Object.keys(outcomes.value?.stamps || {}).map(Number) : ids.value
  if (reviewCredits.value && (!selection.length || !validCreditChoice.value)) return
  const spec = { directApply: !reviewCredits.value, outcomeStamps: outcomes.value?.stamps, writeFiles: writeFiles.value, inheritShelf: !explicitChoice.value, field: field.value, mode: mode.value, value: entityField.value ? (field.value === 'series' ? entities.value[0]?.id ?? null : entities.value.map(v => v.id)) : value.value }
  if (replacingAuthor.value) spec.value = [sourceAuthor.value[0].id, targetAuthor.value[0].id]
  const data = mergeLabels.length
    ? await curationRequest('/jobs/subject-merge', props.requestToken, { labels: mergeLabels, target: mergeTarget.value, requestId: requestId.value }, signal)
    : editingSubjects || field.value === 'subjects'
      ? await createSubjectJob(signal)
      : await curationRequest('/jobs/create', props.requestToken, { ids: selection, spec, requestId: requestId.value }, signal)
  if (token !== generation) return; job.value = data; requestId.value = ''; resetWriteChoice(); tab.value = 'jobs'
}) }
async function createSubjectJob(signal) {
  const subjectSelection = editingSubjects ? scope.value : 'selected'
  const values = mode.value === 'replace' ? [value.value, replacement.value]
    : props.subjectDirectoryEdit ? [value.value] : value.value.split('\n').filter(Boolean)
  const response = await fetch(`${generateUrl('/apps/library/catalogue/subjects/add')}?${props.subjectScope || ''}`, {
    method: 'POST', credentials: 'same-origin', signal,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', requesttoken: props.requestToken },
    body: JSON.stringify({ directApply: true, outcomeStamps: outcomes.value?.stamps, writeFiles: writeFiles.value, inheritShelf: !explicitChoice.value, scope: subjectSelection, ids: subjectSelection === 'selected' ? ids.value : [], mode: mode.value, values, requestId: requestId.value, subjectDirectory: Boolean(props.subjectDirectoryEdit) }),
  })
  const data = await response.json()
  if (!response.ok) {
    if (data.error === 'metadata_changed') {
      outcomes.value = null
      outcomeRetry.value++
      throw new Error(t('library', 'The book or its file changed after review. Prepare a new review to continue.'))
    }
    throw new Error(data.error === 'batch_limit'
      ? t('library', 'Narrow the search to at most 5,000 publications.')
      : data.error === 'no_recorded_subject' ? t('library', 'No publications in this scope have this exact subject.')
        : t('library', 'Could not prepare the subject changes. Check the selection and try again.'))
  }
  return data
}
const canReviewDirectoryFiles = computed(() => (job.value?.subjectDirectory || isMergeJob.value)
  && ['complete', 'cancelled'].includes(job.value.status)
  && job.value.counts.some(row => row.status === 'applied' && Number(row.n) > 0))
function reviewDirectoryFiles() {
  return run(async signal => {
    const response = await fetch(generateUrl('/apps/library/api/file-sync'), {
      method: 'POST', credentials: 'same-origin', signal,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', requesttoken: props.requestToken },
      body: JSON.stringify({ action: job.value.spec.field === 'publisher' ? 'previewPublisherEdits' : 'previewSubjectEdits', id: job.value.id }),
    })
    if (!response.ok) throw new Error(t('library', 'Could not prepare the file comparison. Try again.'))
    emit('subject-files', (await response.json()).id)
  })
}
async function control(action, itemId = 0) {
  if (['approve', 'undo', 'delete'].includes(action) && !await confirmAction(action === 'approve' ? t('library', 'Apply the ready rows in this reviewed job? Existing values in the selected field will be changed as shown.') : action === 'undo' ? t('library', 'Undo applied rows only where the book and its file have not changed?') : t('library', 'Delete this job and its Undo receipts? Book values will remain unchanged.'), action === 'approve' ? approveLabel.value : action === 'undo' ? t('library', 'Undo') : t('library', 'Delete job'), action === 'delete')) return
  return run(async (signal, token) => { const data = await curationRequest(`/jobs/${job.value.id}/control`, props.requestToken, { action, itemId }, signal); if (token !== generation) return; job.value = data.deleted ? null : data; emit('changed') })
}
function decide(row, state) { return run(async (signal, token) => { const result = await curationRequest(`/inbox/${row.id}`, props.requestToken, { revision: row.revision, state }, signal); if (token !== generation) return; notice.value = t('library', 'Review state saved.'); if (filter.value !== 'all' && filter.value !== state) inbox.value = inbox.value.filter(r => r.id !== row.id); else Object.assign(row, { state, decisionId: result.decisionId }); selected.value = selected.value.filter(id => id !== row.id) }) }
function switchTab(nextTab) { if (busy.value) return; clearTimeout(timer); tab.value = nextTab; if (nextTab === 'inbox') loadInbox(before.value); else { job.value = null; loadJobs() } }
const undoRows = ref([])
const pendingRows = computed(() => inbox.value.filter(row => row.state === 'pending'))
const selectedPending = computed(() => pendingRows.value.filter(row => selected.value.includes(Number(row.id))))
function selectShown() {
  selected.value = pendingRows.value.map(row => Number(row.id))
}
async function reviewSelection(undo = false) {
  const rows = undo ? undoRows.value : selectedPending.value.map(({ id, revision, decisionId }) => ({ id: Number(id), revision, decisionId }))
  if (!rows.length || busy.value) return
  let saved = false
  await run(async signal => {
    const result = await curationRequest('/inbox-selection', props.requestToken, { rows, action: undo ? 'undo' : 'review' }, signal)
    undoRows.value = undo ? [] : result.applied
    selected.value = []
    notice.value = undo
      ? t('library', 'Returned to review: {count}. Changed or unavailable: {skipped}.', { count: result.applied.length, skipped: result.skipped })
      : t('library', 'Marked reviewed: {count}. Changed or unavailable: {skipped}.', { count: result.applied.length, skipped: result.skipped })
    saved = true
  })
  if (saved) await loadInbox(before.value)
}
function resetInbox() { notice.value = ''; loadInbox(0, [], true) }
function nextInbox() { loadInbox(next.value, [...pages.value, before.value].slice(-100), true) }
function previousInbox() { loadInbox(pages.value.at(-1), pages.value.slice(0, -1), true) }
function allJobs() { job.value=null;loadJobs() }
function contextUrl() {
  return curationContextUrl(window.location.href, { tab: tab.value, day: day.value, rootId: rootId.value, filter: filter.value, before: before.value, pages: pages.value, selected: selected.value, job: job.value?.id || '', page: job.value?.page || 1 })
}
function persistContext() { if (props.subjectDirectoryEdit && !mergeLabels.length) return; window.history.replaceState(window.history.state, '', contextUrl()) }
function bookUrl(id) { return detailsUrlWithReturn(`${root}?details=${id}`, root, contextUrl().href) }
function inferenceUrl() {
  const url = new URL(`${root}?infer=1`, window.location.origin), source = contextUrl()
  url.searchParams.set('rootId', String(rootId.value)); url.searchParams.set('returnTo', source.pathname + source.search)
  return url.href
}
function lookup() { persistContext(); emit('lookup', [...selected.value]) }
watch([tab, day, rootId, filter, before, pages, selected, () => job.value?.id, () => job.value?.page], persistContext, { deep: true })
function batch(row) { day.value = row.batchDay; rootId.value = row.rootId; resetInbox() }
function clearBatch() { day.value = ''; rootId.value = 0; resetInbox() }
function comparison(row, after, key = job.value.spec.field) {
  const values = after ? row.proposed : row.before
  if (!values) return ''
  const raw = entityFieldFor(key) || key === 'part' ? values.links?.[key] : after ? values.metadata?.[key] : values[key]
  const names = row.names || {}
  if (Array.isArray(raw)) return raw.map(entry => entityFieldFor(key) ? names[key]?.[entry] || `#${entry}` : entry).join('; ')
  return key === 'series' ? names.series?.[raw] || (raw ? `#${raw}` : '') : String(raw ?? '')
}
function rowStatus(status) {
  return status === 'unchanged' && job.value.spec.field === 'subjects' && job.value.spec.mode === 'add'
    ? t('library', 'Already has these subjects') : statuses[status] || (status==='queued' ? t('library','Queued') : status)
}
const entityFieldFor = key => ['authors', 'genres', 'series'].includes(key)
watch(field, () => { entities.value = []; value.value = ''; mode.value = ['authors', 'genres', 'subjects'].includes(field.value) ? 'add' : 'set'; requestId.value = '' })
const validCreditChoice = computed(() => authorAction ? entities.value.length === 1 : sourceAuthor.value.length === 1 && targetAuthor.value.length === 1 && sourceAuthor.value[0].id !== targetAuthor.value[0].id)
watch([mode, field], () => { sourceAuthor.value = []; targetAuthor.value = [] })
watch(mode, () => { if (field.value === 'subjects') { value.value = ''; replacement.value = '' } })
watch([mode, value, replacement, entities, sourceAuthor, targetAuthor, scope, writeFiles, mergeTarget], () => { requestId.value = '' }, { deep: true })
onMounted(() => { if (props.subjectDirectoryEdit) return; if (tab.value === 'jobs' && initial.job) loadJob(initial.job, initial.page); else tab.value === 'inbox' ? loadInbox(before.value) : loadJobs() })
</script>
<template>
  <main class="library-panel curation">
    <header><h2>{{ authorAction ? t('library', 'Replace all authors') : mergeLabels.length ? subjectModes.merge : props.subjectDirectoryEdit ? (mode === 'replace' ? t('library', 'Rename subject') : t('library', 'Remove subject')) : editingSubjects ? t('library', 'Edit subjects') : t('library', 'Organise books') }}</h2><button type="button" @click="emit('close')">{{ props.subjectDirectoryEdit ? t('library', 'Back to Subjects') : t('library', 'Back to Library') }}</button></header>
    <slot name="scope" />
    <nav v-if="!editingSubjects && !authorAction" :aria-label="t('library', 'Review sections')"><button type="button" :aria-pressed="tab === 'inbox'" :disabled="busy" @click="switchTab('inbox')">{{ t('library', 'Incoming books') }}</button><button type="button" :aria-pressed="tab === 'jobs'" :disabled="busy" @click="switchTab('jobs')">{{ t('library', 'Organisation jobs') }}</button></nav>
    <p v-if="busy" role="status">{{ t('library', 'Updating…') }}</p><p v-if="notice" role="status">{{ notice }}</p><p v-if="error" role="alert">{{ error }} <button type="button" :disabled="busy" @click="job ? loadJob(job.id, job.page) : switchTab(tab)">{{ t('library', 'Retry') }}</button></p>
    <section v-if="tab === 'inbox'">
      <p>{{ t('library', 'Newest books first. Mark reviewed books Done. Changed metadata returns a book to review.') }}</p>
      <label>{{ t('library', 'Show') }}<select :aria-label="t('library', 'Show')" v-model="filter" :disabled="busy" @change="resetInbox"><option value="pending">{{ t('library', 'To review') }}</option><option value="done">{{ t('library', 'Done') }}</option><option value="all">{{ t('library', 'All') }}</option></select></label>
      <label>{{ t('library', 'Shelf') }}<select v-model="rootId" :aria-label="t('library', 'Shelf')" :disabled="busy" @change="resetInbox"><option :value="0">{{ t('library', 'All shelves') }}</option><option v-for="shelf in roots" :key="shelf.id" :value="Number(shelf.id)">{{ shelf.label || shelf.path }}</option></select></label>
      <label>{{ t('library', 'First indexed on (UTC)') }}<input v-model="day" type="date" :disabled="busy" @change="resetInbox"></label><button v-if="day || rootId" type="button" :disabled="busy" @click="clearBatch">{{ t('library', 'All incoming batches') }}</button><p>{{ t('library', 'A batch groups books by shelf and the day they were first indexed. Rescanning does not change that date.') }}</p><p v-if="rootId"><a :href="inferenceUrl()">{{ t('library', 'Extract metadata from this shelf') }}</a></p>
      <p v-if="!inbox.length && !busy" role="status">{{ next ? t('library', 'No matches among the {count} books checked. Continue to older books.', { count: scanned }) : t('library', 'No more books match this review filter.') }}</p>
      <div v-if="pendingRows.length || undoRows.length" class="actions">
        <button v-if="pendingRows.length && filter === 'pending'" type="button" :disabled="busy || selectedPending.length === pendingRows.length" @click="selectShown">{{ t('library', 'Select all shown ({count})', { count: pendingRows.length }) }}</button>
        <button v-if="selectedPending.length" type="button" :disabled="busy" @click="reviewSelection()">{{ t('library', 'Mark {count} reviewed', { count: selectedPending.length }) }}</button>
        <button v-if="undoRows.length" type="button" :disabled="busy" @click="reviewSelection(true)">{{ t('library', 'Undo batch review') }}</button>
      </div>
      <article v-for="row in inbox" :key="row.id" class="inbox-row">
        <label><input v-model="selected" type="checkbox" :value="Number(row.id)" :aria-label="`${t('library', 'Select')}: ${row.title}`" :disabled="busy"></label>
        <a :href="bookUrl(row.id)"><img :src="generateUrl(`/apps/library/items/${row.id}/cover`)" alt="" loading="lazy" @error="$event.target.hidden = true"></a>
        <div>
          <a :href="bookUrl(row.id)">{{ row.title }}</a>
          <p>{{ row.creators }}</p>
          <button type="button" :disabled="busy" @click="batch(row)">{{ row.batchDay }} · {{ row.rootPath }}</button>
          <p v-if="row.missing.length">{{ t('library', 'Missing details') }}: {{ row.missing.map(key => fieldLabels[key] || (key === 'title' ? t('library', 'Title') : t('library', 'Description'))).join(', ') }}</p>
        </div>
        <div class="actions">
          <button type="button" :disabled="busy" @click="decide(row, 'done')">{{ t('library', 'Done') }}</button>
          <button v-if="row.state !== 'pending'" type="button" :disabled="busy" @click="decide(row, 'pending')">{{ t('library', 'Review again') }}</button>
        </div>
      </article>
      <nav :aria-label="t('library', 'Pagination')"><button type="button" :disabled="busy || !pages.length" @click="previousInbox">{{ t('library', 'Previous') }}</button><button type="button" :disabled="busy || !next" @click="nextInbox">{{ !inbox.length && next ? t('library', 'Continue to older books') : t('library', 'Next') }}</button></nav>
      <button v-if="filter === 'done' && inbox.length" type="button" :disabled="busy" @click="emit('file', reviewedOnPage)">{{ selected.length ? t('library', 'File selected reviewed books') : t('library', 'File reviewed books shown') }} ({{ reviewedOnPage.length }})</button>
      <div v-if="selected.length"><p role="status">{{ n('library', '%n book selected', '%n books selected', selected.length) }}</p><button type="button" :disabled="busy" @click="lookup">{{ t('library', 'Find book details') }}</button><button type="button" @click="switchTab('jobs')">{{ t('library', 'Organise selected books') }}</button></div>
    </section>
    <section v-else>
      <form v-if="mergeLabels.length && !job" @submit.prevent="start">
        <label>{{ t('library', 'Subject to keep') }}
          <select v-model="mergeTarget" :disabled="busy">
            <option v-for="label in mergeLabels" :key="label" :value="label">{{ label }}</option>
          </select>
        </label>
        <p>{{ t('library', 'This changes catalogue assignments only.') }}</p>
        <button type="submit" class="primary" :disabled="busy">{{ t('library', 'Preview subject merge') }}</button>
      </form>
      <form v-else-if="(authorAction || editingSubjects || ids.length) && !job" @submit.prevent="start">
        <template v-if="props.subjectDirectoryEdit">
          <p>{{ t('library', 'Subject') }} · <bdi class="recorded-label">{{ value }}</bdi></p>
          <p>{{ scopeSummary.length ? t('library', 'All matching publications') : t('library', 'All shelves') }}</p>
          <ul v-if="scopeSummary.length" class="subject-scope-filters" :aria-label="t('library', 'Active filters')">
            <li v-for="chip in scopeSummary" :key="chip.key"><strong>{{ chip.label }}</strong><template v-if="chip.displayValue"> · <bdi>{{ chip.displayValue }}</bdi></template></li>
          </ul>
        </template>
        <fieldset v-else-if="editingSubjects && !lockedScope">
          <legend>{{ t('library', 'Publications to update') }}</legend>
          <label><input v-model="scope" type="radio" value="selected" :disabled="busy || !ids.length">{{ n('library', '%n book selected', '%n books selected', ids.length) }}</label>
          <label><input v-model="scope" type="radio" value="matching" :disabled="busy">{{ matchedCount == null ? t('library', 'All matching publications') : t('library', 'All matching publications ({count})', { count: matchedCount }) }}</label>
          <p>{{ t('library', 'All matching publications includes every results page you can edit.') }}</p>
          <p>{{ t('library', 'Received publications have read-only access.') }}</p>
          <ul v-if="scope === 'matching' && scopeSummary.length" class="subject-scope-filters" :aria-label="t('library', 'Active filters')">
            <li v-for="chip in scopeSummary" :key="chip.key">
              <strong>{{ chip.label }}</strong><template v-if="chip.displayValue"> · <bdi>{{ chip.displayValue }}</bdi></template>
            </li>
          </ul>
        </fieldset>
        <h3 v-else-if="!lockedScope">{{ n('library', '%n book selected', '%n books selected', ids.length) }}</h3>
        <label v-if="!editingSubjects && !authorAction">{{ t('library', 'Field') }}<select :aria-label="t('library', 'Field')" v-model="field" :disabled="busy"><option v-for="(label, key) in availableFields" :key="key" :value="key">{{ label }}</option></select></label>
        <label v-if="field === 'authors' && !authorAction">{{ t('library', 'Change') }}<select :aria-label="t('library', 'Change')" v-model="mode" :disabled="busy"><option value="add">{{ t('library', 'Add') }}</option><option value="remove">{{ t('library', 'Remove') }}</option><option value="replace">{{ t('library', 'Replace author') }}</option><option value="set">{{ t('library', 'Replace all') }}</option></select></label>
        <CurationEntityPicker v-if="authorAction" v-model="entities" kind="authors" single create-author :request-token="requestToken"
          :disabled="busy" :label="t('library', 'Replacement author')" />
        <template v-else-if="replacingAuthor">
          <CurationEntityPicker v-model="sourceAuthor" kind="authors" single :disabled="busy" :label="t('library', 'Author to replace')" />
          <CurationEntityPicker v-model="targetAuthor" kind="authors" single :disabled="busy" :label="t('library', 'Replacement author')" />
        </template>
        <CurationEntityPicker v-else-if="entityField" v-model="entities" :kind="field" :disabled="busy" />
        <template v-else-if="props.subjectDirectoryEdit">
          <label v-if="mode === 'replace'">{{ t('library', 'Replacement subject') }}
            <input v-model.trim="replacement" :disabled="busy" maxlength="255" required>
          </label>
        </template>
        <template v-else-if="field === 'subjects'">
          <label>{{ t('library', 'Change') }}<select v-model="mode" :disabled="busy"><option v-for="key in ['add', 'remove', 'replace']" :key="key" :value="key">{{ subjectModes[key] }}</option></select></label>
          <MetadataValuePicker :key="mode" v-model="value" kind="subject" :disabled="busy" :single="mode === 'replace'"
            :recorded-subject="mode !== 'add'" :field-label="mode === 'replace' ? t('library', 'Subject to replace') : mode === 'remove' ? t('library', 'Subjects to remove') : undefined" />
          <MetadataValuePicker v-if="mode === 'replace'" v-model="replacement" kind="subject" :disabled="busy" single :field-label="t('library', 'Replacement subject')" />
        </template>
        <label v-else>{{ t('library', 'New value') }}<input v-model="value" :disabled="busy" :maxlength="field === 'part' ? 64 : 255"></label>
        <FileWriteMode v-if="!['genres','series','part'].includes(field)" v-model="fileMode" :disabled="busy" />
        <EditOutcomeSummary v-if="outcomes" :preview="outcomes" :fields="[field]" :write="writeFiles" :explicit="explicitChoice" />
        <p v-if="outcomeFailed" role="alert">{{ t('library','Could not load the selection. Check the scope and retry.') }} <button type="button" @click="outcomeRetry++">{{ t('library','Retry') }}</button></p>
        <button type="submit" class="primary" :disabled="busy || !outcomes || (reviewCredits ? !validCreditChoice || (matchingAuthors && !Object.keys(outcomes.stamps || {}).length) : field === 'subjects' ? !canReviewSubjects : mode !== 'set' && !entities.length)">{{ reviewCredits ? t('library', 'Preview credit changes') : t('library', 'Apply') }} <template v-if="outcomes">({{ Object.keys(outcomes.stamps || {}).length }})</template></button>
      </form>
      <template v-if="job">
        <button v-if="job.spec.writeFiles" type="button" :disabled="!job.hasFileRun" @click="emit('subject-files', job.id)">{{ t('library', 'File write status') }}</button>
        <h3>{{ job.spec.field === 'authors' && job.spec.mode === 'set' ? t('library', 'Replace all authors') : job.spec.field === 'authors' && job.spec.mode === 'replace' ? t('library', 'Replace author') : fieldLabels[job.spec.field] || sourceLabels[job.spec.field] }}<template v-if="job.spec.field === 'subjects'"> · {{ subjectModes[job.spec.mode] }}</template> · {{ statuses[job.status] }}</h3><p>{{ job.prepared }} / {{ job.count }} · {{ t('library', 'Receipts available until') }} {{ new Date(job.expiresAt * 1000).toLocaleDateString() }}</p>
        <template v-if="job.spec.rename">
          <p>{{ t('library', 'Rename publisher') }} · <bdi>{{ job.spec.value[1] }}</bdi> → <bdi>{{ job.spec.value[0] }}</bdi></p>
          <p>{{ t('library', 'Catalogue only') }} · {{ n('library', '%n book', '%n books', Number(job.count)) }}</p>
        </template>
        <template v-else-if="isMergeJob">
          <p>{{ t('library', 'Catalogue only') }} · {{ n('library', '%n book', '%n books', Number(job.count)) }}</p>
          <p>{{ job.spec.field === 'publisher' ? t('library', 'Publisher to keep') : t('library', 'Subject to keep') }} · <bdi>{{ job.spec.value[0] }}</bdi></p>
          <p>{{ job.spec.field === 'publisher' ? t('library', 'Publishers to merge') : t('library', 'Subjects to merge') }} · <bdi>{{ job.spec.value.slice(1).join('; ') }}</bdi></p>
        </template>
        <template v-if="isMergeJob && job.spec.field === 'subjects'">
          <p v-if="job.topicImpact?.length">{{ t('library','These discovery links would conflict if the labels were grouped. This book edit preserves the links.') }}</p>
          <ul v-if="job.topicImpact?.length"><li v-for="edge in job.topicImpact" :key="JSON.stringify(edge)">{{ edge.parent }} → {{ edge.child }} · {{ edge.reason === 'cycle' ? t('library','Cycle') : t('library','Duplicate link') }}</li></ul>
          <p>{{ n('library', '%n book with overlapping subjects', '%n books with overlapping subjects', job.mergeOverlaps) }}</p>
        </template>
        <p v-if="['preparing', 'applying', 'undoing'].includes(job.status)" role="status">{{ t('library', 'The background worker continues while you leave this page. Updates appear automatically.') }}</p>
        <p v-for="count in job.counts" :key="count.status">{{ rowStatus(count.status) }}: {{ count.n }}</p>
        <div class="actions"><button v-if="['preparing', 'applying'].includes(job.status)" type="button" :disabled="busy" @click="control('pause')">{{ t('library', 'Pause') }}</button><button v-if="['paused', 'failed'].includes(job.status)" type="button" :disabled="busy" @click="control('resume')">{{ t('library', 'Resume') }}</button><button v-if="!['complete', 'undone', 'cancelled'].includes(job.status)" type="button" :disabled="busy" @click="control('cancel')">{{ t('library', 'Cancel job') }}</button><button v-if="job.canUndo !== false && ['complete', 'cancelled'].includes(job.status) && job.counts.some(row => row.status === 'applied' && Number(row.n) > 0)" type="button" :disabled="busy" @click="control('undo')">{{ t('library', 'Undo') }}</button><button v-if="['complete', 'cancelled', 'undone', 'review'].includes(job.status)" type="button" :disabled="busy" @click="control('delete')">{{ t('library', 'Delete job') }}</button><button type="button" :disabled="busy" @click="allJobs">{{ t('library', 'All jobs') }}</button></div>
        <button v-if="canReviewDirectoryFiles && !job.spec.directApply" type="button" :disabled="busy" @click="reviewDirectoryFiles">{{ job.spec.field === 'publisher' ? t('library', 'Review publisher changes in files') : t('library', 'Review subject changes in files') }}</button>
        <p v-if="['complete','cancelled','undone'].includes(job.status)">{{ t('library', 'Books changed: {count}', { count: job.counts.filter(row => ['applied','undo_conflict'].includes(row.status)).reduce((sum,row) => sum + Number(row.n), 0) }) }}
          <a href="#organisation-receipt">{{ t('library', 'View receipt') }}</a>
        </p>
        <div id="organisation-receipt" tabindex="-1" class="table-wrap"><table role="table"><thead role="rowgroup"><tr role="row"><th role="columnheader">{{ t('library', 'Book') }}</th><th role="columnheader">{{ fieldLabels[job.spec.field] || sourceLabels[job.spec.field] }}</th><th role="columnheader">{{ t('library', 'Status') }}</th></tr></thead><tbody role="rowgroup"><tr v-for="row in job.rows" :key="row.id" role="row"><td role="cell"><span class="mobile-label" aria-hidden="true">{{ t('library', 'Book') }}</span><a :href="bookUrl(row.id)">{{ row.title || t('library', 'Unavailable book') }}</a></td><td role="cell"><span class="mobile-label" aria-hidden="true">{{ fieldLabels[job.spec.field] || sourceLabels[job.spec.field] }}</span><template v-if="row.proposed">
          <FieldChange :before="comparison(row, false)" :after="comparison(row, true)" />
          <template v-if="job.spec.field === 'series' && row.before?.links?.part != null && row.before.links.part !== row.proposed.links.part">
            <strong>{{ fieldLabels.part }}</strong>
            <FieldChange :before="comparison(row, false, 'part')" :after="comparison(row, true, 'part')" />
          </template>
        </template><span v-else>—</span></td><td role="cell"><span class="mobile-label" aria-hidden="true">{{ t('library', 'Status') }}</span>{{ rowStatus(row.status) }}<p v-if="row.status === 'applied' && row.currentPath"><strong>{{ t('library','Current file path') }}</strong> · <bdi v-if="row.approvedPath && row.approvedPath !== row.currentPath">{{ row.approvedPath }} → </bdi><bdi>{{ row.currentPath }}</bdi></p><p v-if="row.mergeOverlap">{{ t('library', 'Overlapping subjects') }}</p><span v-if="row.fileStatus"> · {{ row.fileStatus === 'unavailable' ? t('library', 'Unavailable book') : row.fileStatus === 'catalogue_only' ? t('library', 'Catalogue only') : rowStatus(row.fileStatus) }}</span><p v-if="row.undoFields">{{ undoConflictText(row.title, row.undoFields, fieldLabels) }}</p><p v-else-if="row.error">{{ rowErrors[row.error] || t('library', 'Could not complete the operation. Check your input and try again.') }}</p> <button v-if="!isMergeJob && job.status === 'review' && ['ready', 'skipped'].includes(row.status)" type="button" :disabled="busy" @click="control(row.status === 'ready' ? 'skip' : 'include', row.id)">{{ row.status === 'ready' ? t('library', 'Skip') : t('library', 'Include') }}</button> <a v-if="row.managedSync" :href="generateUrl('/apps/library/shelves/' + row.managedSync.root + '/sync') + '?filter=all&amp;after=' + (row.id-1)">{{ row.managedSync.status === 'synced' ? t('library','In sync') : row.managedSync.status === 'pending' ? t('library','Syncing') : t('library','Needs attention') }}</a></td></tr></tbody></table></div>
        <button v-if="job.status === 'review'" type="button" :disabled="busy || ((isMergeJob || (job.spec.field === 'authors' && ['set', 'replace'].includes(job.spec.mode))) && !job.counts.some(row => row.status === 'ready'))" @click="control('approve')">{{ approveLabel }}</button>
        <nav :aria-label="t('library', 'Pagination')"><button :disabled="busy || job.page === 1" @click="loadJob(job.id, job.page - 1)">{{ t('library', 'Previous') }}</button><span>{{ t('library', 'Page') }} {{ job.page }}</span><button :disabled="busy || !job.hasNext" @click="loadJob(job.id, job.page + 1)">{{ t('library', 'Next') }}</button></nav>
      </template>
      <ul v-else><li v-for="row in jobs" :key="row.id"><button type="button" :disabled="busy" @click="loadJob(row.id)">{{ new Date(row.created_at * 1000).toLocaleString() }} · {{ statuses[row.status] }}</button></li></ul>
    </section>
    <a v-if="!editingSubjects" id="library-curation-archives" :href="generateUrl('/settings/user/library') + '#library-curation-archives'">{{ t('library', 'Open curation archives') }}</a>
  </main>
</template>
<style scoped>
nav button[aria-pressed="true"] { background:var(--color-primary-element); color:var(--color-primary-element-text); } .curation { padding: 1.25rem; } header, nav, .actions { display: flex; align-items: center; flex-wrap: wrap; gap: .5rem; margin-block: .75rem; } header { justify-content: space-between; } label { display: inline-flex; flex-direction: column; gap: .25rem; margin: .5rem; max-width: 100%; } button { white-space: normal; } .inbox-row { display: flex; align-items: center; gap: .75rem; border-block-end: 1px solid var(--color-border); padding-block: .75rem; } .inbox-row > div:first-of-type { flex: 1; min-width: 0; overflow-wrap: anywhere; } .inbox-row img { width: 42px; height: 60px; object-fit: contain; } p { margin-block: .5rem; } a { text-decoration: underline; color: var(--color-primary-element); } .table-wrap { overflow: auto; } th, td { padding: .5rem; text-align: start; vertical-align: top; overflow-wrap: anywhere; } table { width: 100%; } @media(max-width:600px) { .inbox-row { flex-wrap: wrap; } .inbox-row .actions { width:100%; } }
.recorded-label { white-space: pre-wrap; overflow-wrap: anywhere; }
.subject-scope-filters { display: flex; flex-wrap: wrap; gap: .75rem; list-style: none; padding: 0; }
.mobile-label { display: none; }
@media(max-width:600px) {
  .table-wrap { overflow: visible; }
  .table-wrap table, .table-wrap tbody { display: block; }
  .table-wrap thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
  .table-wrap tr { display: grid; margin-block:.75rem; padding:.5rem; border:1px solid var(--color-border); border-radius:8px; }
  .table-wrap td { display:flex; flex-direction:column; min-width:0; gap:.25rem; }
  .table-wrap td button { align-self:flex-start; }
  .mobile-label { display:block; font-weight:600; }
}
</style>
