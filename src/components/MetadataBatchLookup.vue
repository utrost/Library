<script setup>
import { useFileWriteChoice } from '../file-write-choice.js'
import { fileState, fileReason } from '../provider-runs.js'
import { undoConflictText } from '../undo-conflict.js'
import FieldChange from './FieldChange.vue'
import { reviewOrder } from '../review-order.js'
import GoogleBooksAttribution from './GoogleBooksAttribution.vue'
import LookupCover from './LookupCover.vue'
import LookupCandidates from './LookupCandidates.vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { confirmAction } from '../confirm-action.js'
const props = defineProps({ shelf: String, shelfRootId: Number, returnToIncoming: Boolean, itemIds: { type: Array, default: () => [] }, requestToken: { type: String, required: true } })
const emit = defineEmits(['close', 'changed'])
const options = ref({ providers: [], unavailable: {}, fields: [], fieldsByProvider: {}, limit: 50 })
const provider = ref('')
const shelfRun = ref(null), shelfChoices = ref([]), shelfRoot = ref(0), strategy = ref('gaps')
const shelfFilter = ref('all'), shelfPage = ref(0)
const shelfRows = computed(() => (shelfRun.value?.rows || []).filter(row => shelfFilter.value === 'all' || row.status === shelfFilter.value))
const { writeFiles, resetWriteChoice } = useFileWriteChoice()
const portable = row => row.fileEligible && row.selected.some(key => ['title','publisher','isbn','ggkey','language','publicationDate','subjects','classifications'].includes(key))
const policy = ref('missing'), historyFilter = ref('all')
const fields = ref([])
const history = ref([])
const job = ref(null)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const outcomes = ref([])
const undoOutcomes = ref([])
const queueFilter = ref('all')
const pinnedRow = ref(null)
const searchDraft = ref(null)
const selectedIds = [...props.itemIds]
const requestKey = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
const createKey = requestKey()
const fileRuns = computed(() => {
  const counts = new Map()
  for (const row of job.value?.rows || shelfRun.value?.rows || []) {
    const run = row.receipt?.syncRun || row.syncRun
    if (run) counts.set(run, (counts.get(run) || 0) + 1)
  }
  return counts
})
let timer
let disposed = false
let generation = 0
const labels = {
  cover: t('library', 'Cover'), identifiers: t('library', 'Identifiers'), isbn: t('library', 'ISBN'), ggkey: t('library', 'GGKEY'),
  title: t('library', 'Title'), subtitle: t('library', 'Subtitle'), publisher: t('library', 'Publisher'),
  publicationDate: t('library', 'Publication date'), description: t('library', 'Description'), subjects: t('library', 'Subjects'), classifications: t('library', 'Classifications'), language: t('library', 'Language'),
}
const states = {
  selected: t('library','Ready to apply'),
  queued: t('library', 'Queued'), working: t('library', 'Searching…'), matches: t('library', 'Choose a match'),
  ready: t('library', 'Ready to review'), no_match: t('library', 'No matches'), failed: t('library', 'Needs attention'),
  applied: t('library', 'Applied'), skipped: t('library', 'Skipped'), cancelled: t('library', 'Cancelled'), undone: t('library', 'Undone'),
  archived: t('library', 'Change receipts'), running: t('library', 'Finding matches'), paused: t('library', 'Paused'), review: t('library', 'Ready for review'),
}
const providerName = id => id === 'loc' ? t('library', 'Library of Congress') : id === 'dnb' ? t('library', 'DNB (German National Library)') : id === 'googlebooks' ? t('library', 'Google Books') : t('library', 'Open Library')
const availableFields = computed(() => options.value.fieldsByProvider?.[provider.value] || [])
const selectedValidFields = computed(() => fields.value.filter(field => availableFields.value.includes(field)))
watch(provider, id => { fields.value = (options.value.fieldsByProvider?.[id] || []).filter(field => field !== 'cover') })
const display = value => Array.isArray(value) ? value.map(entry => entry && typeof entry === 'object' ? `${entry.scheme}: ${entry.displayValue}` : entry).join('; ') : String(value ?? '')
const reviewed = computed(() => job.value?.rows.filter(row => !['queued', 'working'].includes(row.status)).length || 0)
const selectedCount = computed(() => job.value?.rows.filter(row => row.status === 'ready' && row.selected.length).length || 0)
const selectedFields = computed(() => job.value?.rows.reduce((total, row) => total + (row.status === 'ready' ? row.selected.length : 0), 0) || 0)
const strongCount = computed(() => job.value?.rows.filter(row => row.strongMissingFields?.length).length || 0)
const visibleRows = computed(() => (job.value?.rows || []).filter(row => {
  if (pinnedRow.value === row.id || searchDraft.value?.id === row.id) return true
  return queueFilter.value === 'all'
    || (queueFilter.value === 'review' && ['matches', 'ready'].includes(row.status))
    || (queueFilter.value === 'selected' && row.status === 'ready' && row.selected.length)
    || (queueFilter.value === 'applied' && ['applied', 'undone'].includes(row.status))
    || (queueFilter.value === 'no_match' && row.status === 'no_match')
    || (queueFilter.value === 'failed' && (row.status === 'failed' || row.applyError))
}))
function coverVersion(next) { generation++; job.value = next }
function refine(row) {
  searchDraft.value = { id: row.id, reviewVersion: row.reviewVersion, provider: row.provider, isbn: row.query?.isbn || '', title: row.query?.title || row.title, author: row.query?.author || '' }
}
function searchAgain() {
  const { id, ...draft } = searchDraft.value
  act(async () => {
    job.value = await request(`/${job.value.id}/books/${id}`, { action: 'search', ...draft })
    searchDraft.value = null; pinnedRow.value = id
    notice.value = t('library', 'Search queued for this book. Previous matches and approvals were cleared.')
    await nextTick(); document.getElementById(`lookup-book-${id}`)?.focus({ preventScroll: true })
  })
}
function failure(code) {
  return ({
    review_changed: t('library', 'This review changed in another tab. Reload the lookup before approving fields.'),
    stale_book: t('library', 'This book changed since lookup began. Start a new lookup to review its current values.'),
    not_found: t('library', 'This lookup or book is no longer available.'),
    shelf_limit: t('library','Shelf lookups support up to 1000 books.'),
    job_limit: t('library', 'Finish or cancel active lookups, or delete an old run before starting another.'),
    resume_required: t('library', 'Resume a paused lookup before searching or requesting another edition. Cancelled lookups cannot restart.'),
    provider_disabled: t('library', 'The provider is disabled. Ask your administrator or try later.'),
    provider_unconfigured: t('library', 'Add your Google Books API key in Personal settings → Library.'),
    no_eligible_books: t('library', 'No selected books match this history filter.'),
    rate_limited: t('library', 'The provider is busy. A delayed retry is scheduled while attempts remain.'),
  })[code] || t('library', 'The operation could not finish. Try again; already applied books will not be applied twice.')
}
async function request(path = '', body = {}) {
  const response = await fetch(generateUrl(`/apps/library/api/metadata-batches${path}`), {
    method: 'POST', credentials: 'same-origin', cache: 'no-store',
    headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken }, body: JSON.stringify(body),
  })
  let data
  try { data = await response.json() } catch { throw new Error(failure('operation_failed')) }
  if (data.error === 'undo_conflict') {
    const title = job.value?.rows.find(row => row.id === data.bookId)?.title || String(data.bookId)
    throw new Error(undoConflictText(title, data.fields, labels))
  }
  if (!response.ok) throw new Error(failure(data.error))
  return data
}
async function act(work) {
  if (busy.value) return
  busy.value = true; error.value = ''; notice.value = ''; generation++
  clearTimeout(timer)
  try { await work() } catch (cause) { notice.value = ''; error.value = cause.message }
  finally { busy.value = false; schedule() }
}
function schedule() {
  clearTimeout(timer)
  if (!disposed && !busy.value && !job.value && shelfRun.value?.states.includes('running') && (shelfRun.value.counts.queued || shelfRun.value.counts.working)) {
    timer = setTimeout(() => act(() => refreshShelf(shelfRun.value.id)), 4000)
    return
  }
  if (disposed || busy.value || !job.value || !job.value.rows.some(row => ['queued', 'working'].includes(row.status)) || (job.value.status === 'paused' && !job.value.rows.some(row => row.status === 'working'))) return
  timer = setTimeout(poll, 3000)
}
async function poll() {
  const token = generation
  try {
    const next = await request(`/${job.value.id}`)
    if (disposed || token !== generation) return
    job.value = next; error.value = ''
    schedule()
  } catch (cause) { if (!disposed && token === generation) error.value = cause.message }
}
function setJob(next) {
  if (disposed) return
  job.value = next
  outcomes.value = []; undoOutcomes.value = []
  queueFilter.value = 'all'; pinnedRow.value = null; searchDraft.value = null
  const url = new URL(window.location.href)
  url.searchParams.set('metadataLookup', '1'); url.searchParams.set('lookupJob', next.id)
  window.history.replaceState({}, '', url)
}
async function load() {
  await act(async () => {
    const data = await request()
    options.value = data.options; history.value = data.jobs
    provider.value = data.options.defaultProvider || ''
    const id = new URLSearchParams(window.location.search).get('lookupJob')
    if (props.shelf) {
      shelfChoices.value = await request('/shelf-options',{shelf:props.shelf})
      if (props.shelfRootId) {
        shelfChoices.value = shelfChoices.value.filter(choice => Number(choice.id) === props.shelfRootId)
      }
      shelfRoot.value = Number(shelfChoices.value[0]?.id || 0)
    }
    const parent = new URLSearchParams(location.search).get('shelfRun')
    if (parent) await refreshShelf(parent)
    if (id) setJob(await request(`/${id}`))
  })
}
function showShelf(run) {
  shelfRun.value = run; job.value = null
  shelfPage.value = Math.min(shelfPage.value,Math.max(0,Math.ceil(shelfRows.value.length/40)-1))
  const url = new URL(location.href)
  url.searchParams.set('metadataLookup','1'); url.searchParams.set('shelfRun',run.id); url.searchParams.delete('lookupJob')
  historyReplace(url)
}
function historyReplace(url) { window.history.replaceState(window.history.state,'',url) }
async function refreshShelf(id) { showShelf(await request('/' + id + '/shelf-status')) }
function startShelf() { act(async () => showShelf(await request('/shelf-start',{root:shelfRoot.value,strategy:strategy.value,policy:policy.value,requestId:createKey}))) }
async function shelfControl(action) {
  if (action === 'delete' && !await confirmAction(t('library','Delete lookup suggestions? Applied-change receipts remain available for 90 days after application.'),t('library','Delete lookup'))) return
  act(async () => {
    const next = await request('/'+shelfRun.value.id+'/shelf-control',{action})
    if (next.deleted) { close(); return }
    showShelf(next)
  })
}
function applyShelf() {
  const approved = shelfRun.value.rows.filter(row => row.status === 'selected')
  act(async () => {
    const writeApprovedFiles = writeFiles.value
    const approvalGroup = requestKey()
    let count = 0, conflicts = 0
    const parts = new Map()
    for (const row of approved) {
      if (!parts.has(row.part)) parts.set(row.part,[])
      parts.get(row.part).push({id:row.id,reviewVersion:row.reviewVersion})
    }
    try {
      for (const [part,rows] of parts) {
        for (let offset=0;offset<rows.length;offset+=10) {
          const result = await request('/'+part+'/apply',{rows:rows.slice(offset,offset+10),writeFiles:writeApprovedFiles,approvalGroup})
          count += result.outcomes.filter(row=>row.status==='applied').length
          conflicts += result.outcomes.filter(row=>row.status!=='applied').length
          if (disposed) return
        }
      }
    } finally { if (!disposed) await refreshShelf(shelfRun.value.id) }
    resetWriteChoice()
    if (count) emit('changed')
    notice.value=t('library','Catalogue updates: {count}. Changed or failed: {conflicts}.',{count,conflicts})
  })
}
function inspectShelfRow(row) {
  act(async () => {
    setJob(await request('/'+row.part))
    pinnedRow.value=row.id
    await nextTick(); document.getElementById('lookup-book-'+row.id)?.focus()
  })
}
function create() { act(async () => { setJob(await request('/create', { requestId: createKey, ids: selectedIds, provider: provider.value, policy: policy.value, historyFilter: historyFilter.value, fields: selectedValidFields.value })); notice.value = t('library', 'Lookup queued. Background processing depends on your server’s cron schedule. You can leave and return here.'); }) }
function open(id) { act(async () => { setJob(await request(`/${id}`)) }) }
function control(action) { act(async () => { job.value = await request(`/${job.value.id}/control`, { action }) }) }
function eligibleUndo(row) {
  return row?.status === 'applied' && row.receipt && (!row.receipt.expiresAt || row.receipt.expiresAt * 1000 > Date.now())
}
const undoRows = computed(() => (job.value?.rows || []).filter(eligibleUndo))
const undoLabels = {
  undone: states.undone,
  skipped: states.skipped,
  conflict: t('library', 'Undo blocked by later changes'),
  failed: t('library', 'Could not undo catalogue changes.'),
}
const undoResults = computed(() => undoOutcomes.value.map(outcome => ({
  ...outcome, book: job.value?.rows.find(row => row.id === outcome.id),
})))
const outcomeRows = computed(() => outcomes.value.map(outcome => ({
  ...outcome, book: job.value?.rows.find(row => row.id === outcome.id),
})))
async function showReceipt(row) {
  pinnedRow.value = row.id
  await nextTick()
  const receipt = document.getElementById(`lookup-receipt-${row.id}`)
  if (receipt) { receipt.open = true; receipt.querySelector('summary')?.focus() }
}
function rowAction(row, action, extra = {}) {
  act(async () => {
    job.value = await request(`/${job.value.id}/books/${row.id}`, { action, reviewVersion: row.reviewVersion, ...extra })
    if (action === 'apply') resetWriteChoice()
    if (action === 'apply') outcomes.value = [{ id: row.id, status: 'applied' }]
    if (action === 'editions') notice.value = t('library', 'Other editions queued. Previous edition approvals were cleared; other books are unchanged.')
    if (['apply', 'undo'].includes(action)) emit('changed')
    if (['apply', 'undo', 'skip', 'editions'].includes(action)) { pinnedRow.value = row.id; await nextTick(); document.getElementById(`lookup-book-${row.id}`)?.focus({ preventScroll: true }) }
    if (action === 'apply' || action === 'undo') notice.value = action === 'apply' ? t('library', 'Changes applied. Continue with the next book.') : t('library', 'Changes undone. Later edits are protected.')
  })
}
function toggle(row, field, checked) {
  const selected = new Set(row.selected)
  if (checked) selected.add(field); else selected.delete(field)
  rowAction(row, 'select', { fields: [...selected] })
}
function applySelected() {
  act(async () => {
    const id = job.value.id
    const rows = job.value.rows.filter(row => row.status === 'ready' && row.selected.length).map(row => ({ id: row.id, reviewVersion: row.reviewVersion }))
    const writeApprovedFiles = writeFiles.value
    const approvalGroup = requestKey()
    outcomes.value = []
    for (let offset = 0; offset < rows.length; offset += 10) {
      if (disposed) break
      notice.value = t('library', 'Applying reviewed changes: {done} of {total} books', { done: offset, total: rows.length })
      const result = await request(`/${id}/apply`, { rows: rows.slice(offset, offset + 10), writeFiles: writeApprovedFiles, approvalGroup })
      job.value = result.job; outcomes.value.push(...result.outcomes)
      if (result.outcomes.some(row => row.status === 'applied')) emit('changed')
    }
    resetWriteChoice()
    if (!disposed) notice.value = t('library', 'Batch finished. Check each outcome below.')
  })
}
async function undoApplied() {
  const id = job.value.id
  const rows = undoRows.value.map(({ id, reviewVersion }) => ({ id, reviewVersion }))
  if (!await confirmAction(t('library', 'Undo applied rows only where the book and its file have not changed?'), t('library', 'Undo'))) return
  if (job.value?.id !== id) return
  await act(async () => {
    undoOutcomes.value = []
    for (let offset = 0; offset < rows.length; offset += 10) {
      if (disposed) break
      const result = await request(`/${id}/undo`, { rows: rows.slice(offset, offset + 10) })
      job.value = result.job
      undoOutcomes.value.push(...result.outcomes)
      if (result.outcomes.some(row => row.status === 'undone')) emit('changed')
    }
    if (!disposed) {
      await nextTick()
      document.getElementById('library-batch-undo-results')?.focus({ preventScroll: true })
    }
  })
}
async function remove() {
  const archived = job.value.status === 'archived'
  const message = archived ? t('library', 'Delete these change receipts and their Undo history? Applied metadata stays in your books.') : t('library', 'Delete lookup suggestions? Applied-change receipts remain available for 90 days after application.')
  if (!await confirmAction(message, archived ? t('library', 'Delete receipts') : t('library', 'Delete lookup'))) return
  await act(async () => {
    await request(`/${job.value.id}/control`, { action: archived ? 'delete_receipts' : 'delete' })
    job.value = null
    const url = new URL(window.location.href); url.searchParams.delete('lookupJob'); window.history.replaceState({}, '', url)
    history.value = (await request()).jobs
  })
}
function close() {
  generation++
  const url = new URL(window.location.href); url.searchParams.delete('lookupJob'); url.searchParams.delete('metadataLookup'); url.searchParams.delete('lookupShelf'); url.searchParams.delete('shelfRun'); window.history.replaceState({}, '', url)
  emit('close')
}
onMounted(load)
onBeforeUnmount(() => { disposed = true; generation++; clearTimeout(timer) })
</script>

<template>
<GoogleBooksAttribution v-if="shelf || shelfRun || provider === 'googlebooks' || job?.provider === 'googlebooks'" />
  <section class="library-batch-lookup" :aria-busy="busy" :aria-label="t('library', 'Find book details')">
    <header class="library-batch-toolbar"><h2>{{ t('library', 'Find book details') }}</h2><button type="button" @click="close">{{ returnToIncoming ? t('library', 'Back to incoming books') : t('library', 'Back to browsing') }}</button></header>
    <p v-if="busy" role="status">{{ t('library', 'Updating…') }}</p>
    <p v-if="error" role="alert">{{ error }} <button type="button" :disabled="busy" @click="job ? act(poll) : load()">{{ t('library', 'Retry') }}</button></p>
    <p v-if="notice" role="status">{{ notice }}</p>
    <p v-for="[run, count] in fileRuns" :key="run"><a :href="generateUrl('/apps/library/') + '?fileSyncRun=' + run">{{ t('library', 'View file sync') }} · {{ n('library', '%n book', '%n books', count) }}</a></p>
    <section v-if="shelfRun && !job">
      <h3>{{ t('library','Shelf lookup') }} ({{ shelfRun.rows.length }})</h3>
      <button v-if="shelfRun.states.includes('running')" type="button" :disabled="busy" @click="shelfControl('pause')">{{ t('library','Pause') }}</button>
      <button v-if="shelfRun.states.includes('paused')" type="button" :disabled="busy" @click="shelfControl('resume')">{{ t('library','Resume') }}</button>
      <button v-if="shelfRun.states.some(state => ['paused','running'].includes(state))" type="button" :disabled="busy" @click="shelfControl('cancel')">{{ t('library','Cancel lookup') }}</button>
      <button v-if="shelfRun.states.some(state => state !== 'archived')" type="button" :disabled="busy" @click="shelfControl('delete')">{{ t('library','Delete lookup') }}</button>
      <label>{{ t('library','Show books') }} <select v-model="shelfFilter" @change="shelfPage=0"><option value="all">{{ t('library','All') }}</option><option v-for="(count,state) in shelfRun.counts" :key="state" :value="state">{{ states[state] }} ({{ count }})</option></select></label>
      <p role="status"><span v-for="(count,state) in shelfRun.counts" :key="state">{{ states[state] }} ({{ count }}) · </span></p>
      <label><input v-model="writeFiles" type="checkbox" :disabled="busy"> {{ t('library','Also write approved metadata to eligible files') }}</label>
      <button type="button" class="primary" :disabled="busy || !shelfRun.counts.selected" @click="applyShelf">{{ n('library','Apply selected fields in %n book','Apply selected fields in %n books',shelfRun.counts.selected || 0) }}</button>
      <ul><li v-for="row in shelfRows.slice(shelfPage*40,shelfPage*40+40)" :key="row.id"><button type="button" :disabled="busy" @click="inspectShelfRow(row)">{{ row.title }}</button> · {{ states[row.status] }} <span v-if="row.fileStatus">· {{ fileState(row.fileStatus) }}</span></li></ul>
      <button type="button" :disabled="!shelfPage" @click="shelfPage--">{{ t('library','Previous') }}</button>
      <button type="button" :disabled="(shelfPage+1)*40>=shelfRows.length" @click="shelfPage++">{{ t('library','Next') }}</button>
    </section>
    <template v-else-if="!job">
      <form v-if="shelf" @submit.prevent="startShelf">
        <h3>{{ t('library','Find book details for this shelf') }} · {{ shelf }}</h3>
        <label>{{ t('library','Shelf') }} <select v-model="shelfRoot"><option v-for="choice in shelfChoices" :key="choice.id" :value="Number(choice.id)">{{ choice.path }} ({{ choice.books }})</option></select></label>
        <label>{{ t('library','Provider') }} <select v-model="strategy"><option value="gaps">{{ t('library','Library of Congress first, Google Books for gaps') }}</option><option value="compare">{{ t('library','Compare Library of Congress and Google Books') }}</option></select></label>
        <label>{{ t('library','Update policy') }} <select v-model="policy"><option value="missing">{{ t('library','Fill missing fields') }}</option><option value="review">{{ t('library','Review replacements too') }}</option></select></label>
        <p>{{ t('library','Send ISBNs or titles and authors to these providers. Review proposed catalogue changes before applying them.') }}</p>
        <p v-if="!options.providers.includes('googlebooks') || !options.providers.includes('loc')">{{ t('library','Both providers must be enabled. Add your Google Books key in Personal settings → Library.') }}</p>
        <p v-if="Number(shelfChoices.find(choice => Number(choice.id) === shelfRoot)?.books) > 1000">{{ t('library','Shelf lookups support up to 1000 books.') }}</p>
        <button type="submit" :disabled="busy || Number(shelfChoices.find(choice => Number(choice.id) === shelfRoot)?.books) > 1000 || !shelfRoot || !options.providers.includes('loc') || !options.providers.includes('googlebooks')">{{ t('library','Find matches') }}</button>
      </form>
      <form v-else-if="selectedIds.length" @submit.prevent="create">
        <p>{{ n('library', '%n book selected', '%n books selected', selectedIds.length) }}</p>
        <p>{{ t('library', 'Find matches sends each selected book’s ISBN, or title and author, to your chosen provider. Nothing is saved to books until you select fields and apply them.') }}</p>
        <div class="library-batch-toolbar">
          <label>{{ t('library', 'Provider') }}<select v-model="provider" :disabled="busy"><option value="">{{ t('library', 'Choose a provider') }}</option><option v-for="id in options.providers" :key="id" :value="id">{{ providerName(id) }}</option></select></label>
          <label>{{ t('library', 'Previous lookups with this provider') }}<select v-model="historyFilter" :disabled="busy"><option value="all">{{ t('library', 'All selected books') }}</option><option value="never">{{ t('library', 'Never checked') }}</option><option value="changed">{{ t('library', 'Changed since last check') }}</option><option value="failed">{{ t('library', 'Retry failed searches') }}</option></select></label>
          <label>{{ t('library', 'Update policy') }}<select v-model="policy" :disabled="busy"><option value="missing">{{ t('library', 'Fill missing fields') }}</option><option value="review">{{ t('library', 'Review replacements too') }}</option></select></label>
        </div>
        <fieldset v-if="provider" :disabled="busy"><legend>{{ t('library', 'Fields to look up') }}</legend><label v-for="field in availableFields" :key="field" class="library-batch-check"><input v-model="fields" type="checkbox" :value="field">{{ labels[field] }}</label></fieldset>
        <p v-if="selectedIds.length > options.limit" role="alert">{{ t('library', 'Select at most 50 books for one lookup.') }}</p>
        <p v-if="!options.providers.length">{{ t('library', 'No metadata provider is available. Check Library settings.') }}</p>
        <p v-for="(reason, id) in options.unavailable" :key="id" class="library-muted">{{ providerName(id) }}: {{ reason === 'key_missing' ? t('library', 'Add your Google Books API key in Personal settings → Library.') : t('library', 'The provider is disabled. Ask your administrator or try later.') }}</p>
        <button type="submit" class="button primary" :disabled="busy || !provider || !selectedValidFields.length || selectedIds.length > options.limit">{{ t('library', 'Find matches') }}</button>
      </form>
      <p v-else>{{ t('library', 'Select up to 50 books in your catalogue or a list, then choose Find book details.') }}</p>
      <h3>{{ t('library', 'Recent lookups') }}</h3>
      <p>{{ t('library', 'Lookup suggestions expire after 30 days. Applied-change receipts and Undo remain available for 90 days after application. Applied book metadata is retained.') }}</p>
      <ul><li v-for="run in history" :key="run.id"><button type="button" :disabled="busy" @click="run.shelf_parent ? act(() => refreshShelf(run.shelf_parent)) : open(run.id)">{{ new Date(Number(run.created_at) * 1000).toLocaleString() }} · {{ states[run.status] }}</button></li></ul>
    </template>
    <template v-else>
      <button v-if="shelfRun" type="button" :disabled="busy" @click="act(() => refreshShelf(shelfRun.id))">{{ t('library','Back to shelf lookup') }}</button>
      <div class="library-batch-toolbar">
        <strong>{{ providerName(job.provider) }} · {{ states[job.status] }}</strong>
        <span role="status">{{ t('library', '{done} of {total} books processed', { done: reviewed, total: job.rows.length }) }}</span>
        <progress :value="reviewed" :max="job.rows.length" :aria-label="t('library', 'Lookup progress')" />
        <button v-if="job.status === 'running'" type="button" :disabled="busy" @click="control('pause')">{{ t('library', 'Pause') }}</button>
        <button v-if="job.status === 'paused'" type="button" :disabled="busy" @click="control('resume')">{{ t('library', 'Resume') }}</button>
        <button v-if="['running', 'paused'].includes(job.status)" type="button" :disabled="busy" @click="control('cancel')">{{ t('library', 'Cancel lookup') }}</button>
        <button type="button" :disabled="busy" @click="remove">{{ job.status === 'archived' ? t('library', 'Delete receipts') : t('library', 'Delete lookup') }}</button>
      </div>
      <p v-if="job.status !== 'archived'">{{ t('library', 'Review editions carefully: an ISBN match alone does not guarantee the correct edition. Cancel stops new work; an in-flight request may finish. Completed suggestions remain available.') }}</p>
      <p v-if="job.status === 'archived'">{{ t('library', 'Suggestions have been removed. Change receipts remain available; Undo still protects later edits.') }}</p>
      <div class="library-batch-toolbar">
        <label>{{ t('library', 'Show books') }}<select v-model="queueFilter" @change="pinnedRow = null">
          <option value="all">{{ t('library', 'All') }}</option><option value="review">{{ t('library', 'Needs review') }}</option>
          <option value="selected">{{ t('library', 'Ready to apply') }}</option><option value="applied">{{ t('library', 'Applied') }}</option>
          <option value="no_match">{{ t('library', 'No matches') }}</option><option value="failed">{{ t('library', 'Needs attention') }}</option>
        </select></label>
        <label v-if="job.rows.some(row => row.status === 'ready' && portable(row))"><input v-model="writeFiles" type="checkbox" :disabled="busy"> {{ t('library', 'Also write approved metadata to eligible files') }} ({{ job.rows.filter(row => row.status === 'ready' && portable(row)).length }} / {{ selectedCount }})</label>
      <button v-if="job.status !== 'archived'" type="button" :disabled="busy || !strongCount" @click="control('select_missing')">{{ t('library', 'Select missing fields from strong matches') }}</button>
      </div>
      <p v-if="job.status !== 'archived'" role="status">{{ n('library', '%n book selected', '%n books selected', selectedCount) }} · {{ n('library', '%n field selected', '%n fields selected', selectedFields) }} — {{ t('library', 'Across all filters') }}</p>
      <p v-if="writeFiles && selectedCount">{{ t('library', '{files} eligible for file write · {catalogue} catalogue only · {skipped} unselected', { files: job.rows.filter(row => row.status === 'ready' && portable(row)).length, catalogue: selectedCount - job.rows.filter(row => row.status === 'ready' && portable(row)).length, skipped: job.rows.length - selectedCount }) }}</p>
      <button v-if="job.status !== 'archived'" type="button" class="button primary" :disabled="busy || !selectedCount" @click="applySelected">{{ n('library', 'Apply selected fields in %n book', 'Apply selected fields in %n books', selectedCount) }}</button>
      <button v-if="undoRows.length" type="button" :disabled="busy" @click="undoApplied">{{ n('library', 'Undo catalogue changes in %n book', 'Undo catalogue changes in %n books', undoRows.length) }}</button>
      <section v-if="undoResults.length" id="library-batch-undo-results" tabindex="-1" aria-live="polite">
        <strong>{{ t('library', 'Batch finished. Check each outcome below.') }}</strong>
        <ul><li v-for="row in undoResults" :key="row.id">{{ row.book?.title || row.id }} · {{ row.book?.undoFields?.length ? undoConflictText(row.book.title, row.book.undoFields, labels) : undoLabels[row.status] }}</li></ul>
      </section>
      <section v-if="outcomes.length" aria-live="polite">
        <strong>{{ t('library', 'Books changed: {count}', { count: outcomeRows.filter(row => row.status === 'applied' && row.book?.receipt && row.book.status !== 'undone').length }) }}</strong>
        <ul><li v-for="row in outcomeRows" :key="row.id">{{ row.book?.title }} · {{ row.status === 'applied' ? states[row.book?.status] : t('library', 'Not applied; review this book again.') }}
          <button v-if="row.book?.receipt" type="button" @click="showReceipt(row.book)">{{ t('library', 'View receipt') }}</button>
          <button v-if="eligibleUndo(row.book)" type="button" :disabled="busy" @click="rowAction(row.book, 'undo')">{{ t('library', 'Undo') }}</button>
        </li></ul>
      </section>
      <p v-if="!visibleRows.length">{{ t('library', 'No books match this filter.') }}</p>
      <article v-for="row in visibleRows" :key="row.id" class="library-batch-book">
        <header class="library-batch-toolbar">
          <img :src="generateUrl(`/apps/library/items/${row.id}/cover`)" alt="" loading="lazy" width="40" height="56">
          <h3 :id="`lookup-book-${row.id}`" tabindex="-1">{{ row.title }}</h3><span>{{ states[row.status] }}</span><span class="library-muted">{{ providerName(row.provider) }}</span>
          <p v-if="row.fileWrite" role="status">{{ fileState(row.fileWrite.status) }} {{ fileReason(row.fileWrite.reason) }} <button v-if="row.fileWrite.status === 'failed'" :disabled="busy" @click="rowAction(row, 'retry_file')">{{ t('library', 'Retry file write') }}</button></p>
          <button v-if="eligibleUndo(row)" type="button" :disabled="busy" @click="rowAction(row, 'undo')">{{ t('library', 'Undo') }}</button>
          <button v-if="['failed', 'no_match', 'skipped'].includes(row.status) && !['paused', 'cancelled', 'archived'].includes(job.status)" type="button" :disabled="busy" @click="rowAction(row, 'retry')">{{ t('library', 'Retry') }}</button>
          <button v-if="!['applied', 'undone', 'skipped'].includes(row.status)" type="button" :disabled="busy" @click="rowAction(row, 'skip')">{{ t('library', 'Skip') }}</button>
          <button v-if="!['applied', 'undone'].includes(row.status) && !['paused', 'cancelled', 'archived'].includes(job.status)" type="button" :disabled="busy" @click="refine(row)">{{ t('library', 'Refine search') }}</button>
        </header>
        <div v-if="row.evidence && ['matches','ready','failed','no_match'].includes(row.status)">
          <button v-for="(evidence, source) in row.evidence" :key="source" type="button" :disabled="busy || !evidence.results?.length" @click="rowAction(row,'provider_view',{provider:source})">{{ providerName(source) }} ({{ evidence.results.length }})</button>
          <fieldset v-for="(_,field) in row.differences" :key="field"><legend>{{ labels[field] }}</legend>
            <button v-for="(evidence,source) in row.evidence" :key="source" type="button" :disabled="busy" @click="rowAction(row,'field_source',{provider:source,fields:[field]})">{{ providerName(source) }} · {{ display(evidence.edition.fields[field]) }}</button>
          </fieldset>
        </div>
        <form v-if="searchDraft?.id === row.id" class="library-batch-search" @submit.prevent="searchAgain">
          <p>{{ t('library', 'Changing this search clears its previous matches and field approvals. Other books are unchanged.') }}</p>
          <div class="library-batch-toolbar">
            <label>{{ t('library', 'Provider') }}<select v-model="searchDraft.provider" :disabled="busy"><option v-for="id in options.providers" :key="id" :value="id">{{ providerName(id) }}</option></select></label>
            <label>{{ t('library', 'ISBN') }}<input v-model="searchDraft.isbn" maxlength="50" :disabled="busy"></label>
            <label>{{ t('library', 'Title') }}<input v-model="searchDraft.title" maxlength="200" :disabled="busy"></label>
            <label>{{ t('library', 'Author') }}<input v-model="searchDraft.author" maxlength="200" :disabled="busy"></label>
          </div>
          <p>{{ t('library', 'An ISBN search takes precedence. Clear it to search by title and author.') }}</p>
          <button type="submit" :disabled="busy || !searchDraft.provider || (!searchDraft.isbn.trim() && searchDraft.title.trim().length < 3)">{{ t('library', 'Search this book') }}</button>
          <button type="button" :disabled="busy" @click="searchDraft = null">{{ t('library', 'Cancel') }}</button>
        </form>
        <p v-if="row.phase === 'editions' && ['queued', 'working'].includes(row.status)" role="status">{{ t('library', 'Loading other editions…') }}</p>
        <p v-if="row.retryAt > Date.now() / 1000 && row.status === 'queued'">{{ t('library', 'Retry after {time}', { time: new Date(row.retryAt * 1000).toLocaleString() }) }}</p>
        <p v-if="row.undoFields" role="alert">{{ undoConflictText(row.title, row.undoFields, labels) }}</p>
        <p v-else-if="row.applyError" role="alert">{{ failure(row.applyError) }}</p>
        <p v-if="row.error">{{ failure(row.error) }}</p>
        <details v-if="row.results.length && ['matches', 'ready'].includes(row.status)" :open="row.status === 'matches'">
          <summary>{{ t('library', 'Edition matches') }}</summary>
          <LookupCandidates :results="row.results" :book-languages="row.languageReview?.current" :book-isbns="row.bookIsbns" :edition-page="row.editionPage || null" :disabled="busy || ['paused', 'cancelled'].includes(job.status)" @choose="rowAction(row, 'choose', { editionId: $event.editionId })" @editions="rowAction(row, 'editions', $event)" />
        </details>
        <details v-if="row.receipt" :id="`lookup-receipt-${row.id}`">
          <summary>{{ t('library', 'Change receipt') }}</summary>
          <a :href="row.receipt.url" target="_blank" rel="noopener noreferrer">{{ t('library', 'Provider source') }}</a>
          <div v-for="(value, field) in row.receipt.after" :key="field" class="library-batch-proposal"><span><strong>{{ labels[field] }}</strong><FieldChange :before="display(row.receipt.before[field])" :after="display(value)" /></span></div>
        </details>
        <template v-if="row.status === 'ready'">
          <LookupCover v-if="row.edition.coverId && job.fields.includes('cover')" :job-id="job.id" :item-id="row.id" :review-version="row.reviewVersion" :request-token="requestToken" :disabled="busy" :selected="row.selected.includes('cover')" @version="coverVersion" @select="toggle(row, 'cover', $event)" />
          <p v-if="row.provider === 'googlebooks' && job.fields.includes('cover')">{{ t('library', 'Saving covers from Google Books is not supported.') }}</p>
          <p v-if="row.edition.languages?.length">{{ t('library', 'Language') }}: {{ display(row.edition.languages) }}<span v-if="!row.edition.fields.language"> · {{ t('library', 'Unrecognized language evidence. Review it manually; no language change is offered.') }}</span></p>
          <p v-if="row.languageReview?.conflict" role="status">{{ t('library', 'The suggested language differs from this book. Check that the selected edition is the same language before approving a replacement.') }}</p>
          <p v-if="row.languageReview?.candidateConflict" role="status">{{ t('library', 'The match and selected edition report different languages. Review the edition before applying language.') }}</p>
          <p><a :href="row.edition.url" target="_blank" rel="noopener noreferrer">{{ t('library', 'Provider source') }} · {{ row.edition.fields.title || row.editionId }}</a></p>
          <p v-if="!row.proposals.length">{{ t('library', 'No changes for the selected fields and update policy.') }}</p>
          <label v-for="proposal in reviewOrder(row.proposals).filter(proposal => proposal.key !== 'cover')" :key="proposal.key" class="library-batch-proposal">
            <input type="checkbox" :checked="row.selected.includes(proposal.key)" :disabled="busy" @change="toggle(row, proposal.key, $event.target.checked)">
            <span><strong>{{ labels[proposal.key] }}</strong> <span v-if="row.sources?.[proposal.key]">{{ providerName(row.sources[proposal.key]) }}</span><FieldChange :before="display(proposal.before)" :after="display(proposal.after)" /></span>
          </label>
          <button v-if="row.status === 'ready'" type="button" class="button primary" :disabled="busy || !row.selected.length" @click="rowAction(row, 'apply', { writeFile: writeFiles && portable(row) })">{{ t('library', 'Apply now') }}</button>
        </template>
      </article>
    </template>
  </section>
</template>

<style scoped>
.library-batch-lookup { padding: 20px; max-width: 1200px; margin-inline: auto; }
.library-batch-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-block: 12px; }
.library-batch-toolbar h3 { font-size: 18px; font-weight: 600; flex: 1 1 200px; margin: 0; overflow-wrap: anywhere; }
.library-batch-toolbar img { object-fit: contain; }
.library-batch-toolbar label { display: grid; gap: 4px; min-width: 0; }
.library-batch-search { padding: 12px; background: var(--color-background-hover); border-radius: 8px; }
.library-batch-search input { width: 100%; min-width: 0; box-sizing: border-box; }
.library-batch-search .library-batch-toolbar label { flex: 1 1 180px; }
.library-batch-check { display: inline-flex; align-items: center; gap: 8px; padding: 8px; }
.library-batch-book { border-bottom: 1px solid var(--color-border); padding-block: 12px; }
.library-batch-book li { padding: 12px 0; overflow-wrap: anywhere; }
.library-batch-book a { color: var(--color-primary-element); text-decoration: underline; margin-inline-end: 12px; }
.library-batch-proposal { display: flex; align-items: start; gap: 12px; padding: 10px; }
.library-batch-proposal > span { min-width: 0; flex: 1; }
.library-batch-values { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; white-space: pre-wrap; overflow-wrap: anywhere; }
.library-batch-lookup button, .library-batch-lookup select { min-height: 36px; max-width: 100%; }
.library-batch-lookup :focus-visible { outline: 2px solid var(--color-primary-element); outline-offset: 3px; }
@media (max-width: 600px) { .library-batch-values { grid-template-columns: 1fr; } .library-batch-lookup { padding: 12px; } .library-batch-lookup button { min-height: 44px; } }
</style>
