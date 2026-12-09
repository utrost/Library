<script setup>
import { isbnFromTitle, filenameCandidate } from '../book-title-review.js'
import FieldChange from './FieldChange.vue'
import { reviewOrder } from '../review-order.js'
import GoogleBooksAttribution from './GoogleBooksAttribution.vue'
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import LookupCover from './LookupCover.vue'
import LookupCandidates from './LookupCandidates.vue'
import { n, t } from '@nextcloud/l10n'

const props = defineProps({
  item: { type: Object, required: true },
  draft: { type: Object, required: true },
  baseUrl: { type: String, required: true },
  requestToken: { type: String, required: true },
  disabled: { type: Boolean, default: false },
  options: { type: Object, default: () => ({}) },
  staged: { type: Boolean, default: false },
})
const emit = defineEmits(['stage'])
import { runLabel } from '../provider-runs.js'
const provider = ref(props.options.defaultProvider || props.options.providers?.[0] || 'openlibrary')
const panel = ref(null)
const unavailable = computed(() => props.options.unavailable?.[provider.value])
const queryEdited = ref(false)
const inferred = ref(false)
const filenameQuery = ref('')
async function openLookup() {
  panel.value.open = true
  if (!queryEdited.value) seedQuery()
  await nextTick()
  panel.value.querySelector('select')?.focus()
}
defineExpose({ openLookup })
const providerName = computed(() => provider.value === 'loc' ? t('library', 'Library of Congress') : provider.value === 'dnb' ? t('library', 'DNB (German National Library)') : provider.value === 'googlebooks' ? t('library', 'Google Books') : t('library', 'Open Library'))
const opened = ref(false), lastRun = ref(null)
let historyGeneration = 0
async function loadLastRun() {
  const token = ++historyGeneration
  lastRun.value = null
  if (!opened.value) return
  try {
    const response = await fetch(props.baseUrl + '/metadata-lookup/last-run', { method: 'POST', credentials: 'same-origin', headers: { requesttoken: props.requestToken }, body: new URLSearchParams({ provider: provider.value }) })
    if (!response.ok) return
    const { run } = await response.json()
    if (token === historyGeneration) lastRun.value = run
  } catch { /* Optional local history is also accessible under Book activity. */ }
}
watch(() => [opened.value, props.item.id, provider.value], loadLastRun)
const mode = ref('title')
const isbn = ref('')
const title = ref('')
const author = ref('')
const busy = ref(false)
const error = ref('')
const results = ref([])
const searched = ref(false)
const edition = ref(null)
const languageDiffers = computed(() => {
  const codes = value => String(value || '').split(';').map(code => code.trim()).filter(Boolean).sort().join(';')
  const current = codes(props.draft.language), suggested = codes(edition.value?.fields?.language)
  return Boolean(current && suggested && current !== suggested)
})
const editionPage = ref(null)
const activity = ref('search')
const selectedFields = ref([])
const notice = ref('')
let generation = 0
let requestController = null
const labels = {
  title: t('library', 'Title'), subtitle: t('library', 'Subtitle'),
  publisher: t('library', 'Publisher'), publicationDate: t('library', 'Publication date'),
  description: t('library', 'Description'), subjects: t('library', 'Subjects'), classifications: t('library', 'Classifications'), language: t('library', 'Language'),
}
function seedQuery() {
  const identifier = (props.item.identifiers || []).find(row => row.scheme === 'isbn' && row.valid !== false && isbnFromTitle(row.displayValue))
  const titleIsbn = isbnFromTitle(props.item.title)
  isbn.value = identifier?.displayValue || titleIsbn
  inferred.value = !identifier && !!titleIsbn
  const draftTitle = String(props.draft.title || props.item.title || '').trim()
  filenameQuery.value = (!draftTitle || isbnFromTitle(draftTitle) || /\.(?:pdf|epub)$/i.test(draftTitle)) ? filenameCandidate(props.item).title : ''
  title.value = filenameQuery.value || (isbnFromTitle(draftTitle) ? '' : draftTitle)
  author.value = props.draft.authorLinks?.[0]?.name || props.item.canonicalAuthors?.[0]?.name || props.item.creators || ''
  mode.value = isbn.value ? 'isbn' : 'title'
}
watch(opened, value => {
  if (value && !queryEdited.value) seedQuery()
  if (!value && requestController) {
    generation++
    requestController.abort()
    requestController = null
    busy.value = false
  }
})
watch(() => [props.item.id, props.item.metadataRevision], () => {
  generation += 1
  requestController?.abort()
  requestController = null
  busy.value = false
  error.value = ''
  selectedFields.value = []
  queryEdited.value = false
  seedQuery()
  results.value = []
  editionPage.value = null
  edition.value = null
  searched.value = false
  notice.value = ''
}, { immediate: true })
watch(provider, () => {
  generation += 1
  requestController?.abort()
  requestController = null
  busy.value = false
  error.value = ''
  notice.value = ''
  results.value = []
  editionPage.value = null
  edition.value = null
  selectedFields.value = []
  searched.value = false
})
onBeforeUnmount(() => { generation += 1; requestController?.abort() })

async function request(path, values, signal) {
  const body = new FormData()
  body.set('requesttoken', props.requestToken)
  body.set('provider', provider.value)
  Object.entries(values).forEach(([key, value]) => body.set(key, value))
  const response = await fetch(`${props.baseUrl}/metadata-lookup${path}`, {
    method: 'POST', credentials: 'same-origin', cache: 'no-store', body, signal,
  })
  if (!response.ok) {
    const failure = await response.json().catch(() => ({}))
    throw new Error(failure.error === 'job_limit'
    ? t('library', 'Finish or cancel active lookups, or delete an old run before starting another.')
    : response.status === 429
    ? t('library', '{provider} is busy. Wait a moment and try again.', { provider: providerName.value })
    : failure.error === 'invalid_edition_page'
    ? t('library', 'This edition page is unavailable. Search again to refresh the results.')
    : response.status === 400
    ? t('library', 'Enter a valid ISBN or at least three title characters.')
    : failure.error === 'provider_unconfigured'
    ? t('library', 'Google Books needs a server API key. Ask your Nextcloud administrator to configure it.')
    : response.status === 503
    ? t('library', '{provider} lookup is disabled on this Nextcloud server.', { provider: providerName.value })
    : t('library', '{provider} is unavailable. Try again later or edit the book directly.', { provider: providerName.value }))
  }
  return response.json()
}
async function search() {
  if (busy.value || props.disabled || props.staged || unavailable.value) return
  const current = ++generation
  activity.value = 'search'
  busy.value = true
  error.value = ''
  notice.value = ''
  results.value = []
  editionPage.value = null
  edition.value = null
  searched.value = false
  requestController = new AbortController()
  try {
    const values = mode.value === 'isbn' ? { isbn: isbn.value } : { title: title.value, author: author.value }
    const response = await request('', values, requestController.signal)
    if (current !== generation) return
    ++historyGeneration
    lastRun.value = response.lastRun || null
    results.value = response.results || []
    searched.value = true
  } catch (cause) { if (current === generation && cause.name !== 'AbortError') error.value = cause.message }
  finally { if (current === generation) { busy.value = false; requestController = null } }
}
async function browseEditions(values) {
  if (busy.value || props.disabled || props.staged) return
  const current = ++generation
  activity.value = 'editions'
  busy.value = true
  error.value = ''
  notice.value = ''
  edition.value = null
  selectedFields.value = []
  requestController = new AbortController()
  try {
    const page = await request('/editions', values, requestController.signal)
    if (current === generation) editionPage.value = page
  } catch (cause) { if (current === generation && cause.name !== 'AbortError') error.value = cause.message }
  finally { if (current === generation) { busy.value = false; requestController = null } }
}
async function choose(candidate) {
  if (busy.value || props.disabled || props.staged) return
  activity.value = 'edition'
  const current = ++generation
  busy.value = true
  error.value = ''
  edition.value = null
  selectedFields.value = []
  requestController = new AbortController()
  try { const result = await request('/edition', { editionId: candidate.editionId }, requestController.signal); if (current === generation) edition.value = result }
  catch (cause) { if (current === generation && cause.name !== 'AbortError') error.value = cause.message }
  finally { if (current === generation) { busy.value = false; requestController = null } }
}
function display(value) { return Array.isArray(value) ? value.join('\n') : String(value ?? '') }
const fields = computed(() => Object.entries(edition.value?.fields || {}).filter(([key, value]) =>
  Object.hasOwn(labels, key) && display(value).trim() && display(value).trim() !== display(props.draft[key]).trim(),
).map(([key, value]) => ({ key, label: labels[key], current: display(props.draft[key]), suggested: display(value) })).concat(
  (edition.value?.isbn || []).filter(code => !((props.draft.identifiers || []).some(row => row.scheme === 'isbn' && String(row.displayValue || '').replace(/[\s-]/g, '').toUpperCase() === String(code).replace(/[\s-]/g, '').toUpperCase())))
    .map(code => ({ key: `isbn:${code}`, label: t('library', 'ISBN'), current: '', suggested: code })),
  edition.value?.ggkey && !(props.draft.identifiers || []).some(row => row.scheme === 'ggkey' && row.displayValue === edition.value.ggkey)
    ? [{ key: `ggkey:${edition.value.ggkey}`, label: t('library', 'GGKEY'), current: '', suggested: edition.value.ggkey }]
    : [],
))
function coverVersion(job) { edition.value.lookup.reviewVersion = job.rows[0].reviewVersion; selectedFields.value = selectedFields.value.filter(f => f !== 'cover') }
function stage() {
  const rows = fields.value.filter(row => selectedFields.value.includes(row.key))
  const selected = Object.fromEntries(rows.filter(row => !row.key.startsWith('isbn:') && !row.key.startsWith('ggkey:')).map(row => [row.key, row.suggested]))
  const isbns = rows.filter(row => row.key.startsWith('isbn:')).map(row => row.suggested)
  if (isbns.length) selected.isbn = isbns
  const ggkeys = rows.filter(row => row.key.startsWith('ggkey:')).map(row => row.suggested)
  if (ggkeys.length) selected.ggkey = ggkeys
  const cover = selectedFields.value.includes('cover')
  if (!rows.length && !cover) return
  const approved = [...new Set(rows.map(row => row.key.startsWith('isbn:') ? 'isbn' : row.key.startsWith('ggkey:') ? 'ggkey' : row.key))]
  if (cover) approved.push('cover')
  emit('stage', selected, { ...edition.value.lookup, fields: approved })
  notice.value = n('library', '%n suggested field staged. Review and save your book changes.', '%n suggested fields staged. Review and save your book changes.', rows.length + (cover ? 1 : 0))
  selectedFields.value = []
}
</script>

<template>
  <details ref="panel" class="library-metadata-lookup library-full-details-card" @toggle="opened = $event.target.open">
    <summary>{{ t('library', 'Find book details') }}</summary>
    <div class="library-metadata-lookup-content">
      <p>{{ t('library', 'Choose a provider, then search explicitly. Your ISBN or title and author are sent only to the selected provider when you choose Search. Suggestions change nothing until you review and save.') }}</p>
      <p v-if="staged">{{ t('library', 'Save or discard staged suggestions before choosing another edition.') }}</p>
      <p v-if="provider === 'openlibrary'">{{ t('library', 'Other editions requests a page from Open Library only when selected. Check edition details before accepting any changes.') }}</p>
      <p v-if="lastRun">{{ t('library', 'Last processed with {provider} on {date}', { provider: providerName, date: new Date(Number(lastRun.started) / 1000).toLocaleString() }) }} · {{ runLabel(lastRun.outcome) }}</p>
      <form class="library-metadata-lookup-form" @input="queryEdited = true" @submit.prevent="search">
        <GoogleBooksAttribution v-if="provider === 'googlebooks'" /><label>{{ t('library', 'Provider') }} <select v-model="provider" :disabled="disabled || staged"><option value="openlibrary">{{ t('library', 'Open Library') }}</option><option value="googlebooks">{{ t('library', 'Google Books') }}</option><option value="dnb">{{ t('library', 'DNB (German National Library)') }}</option><option value="loc">{{ t('library', 'Library of Congress') }}</option></select></label>
        <p v-if="unavailable === 'key_missing'" role="status">{{ t('library', 'Google Books needs a server API key. Ask your Nextcloud administrator to configure it.') }}</p>
        <p v-else-if="unavailable" role="status">{{ t('library', '{provider} lookup is disabled on this Nextcloud server.', { provider: providerName }) }}</p>
        <p v-if="mode === 'isbn' && inferred && isbn === isbnFromTitle(item.title)">{{ t('library', 'ISBN suggested from the saved title') }}</p>
        <p v-if="mode === 'title' && filenameQuery && title === filenameQuery">{{ t('library', 'Title suggested from the filename') }}</p>
        <label>{{ t('library', 'Search by') }} <select v-model="mode" :disabled="busy || disabled || staged"><option value="isbn">{{ t('library', 'ISBN') }}</option><option value="title">{{ t('library', 'Title and author') }}</option></select></label>
        <label v-if="mode === 'isbn'">{{ t('library', 'ISBN') }} <input v-model="isbn" inputmode="text" maxlength="50" :disabled="busy || disabled || staged"></label>
        <template v-else><label>{{ t('library', 'Title') }} <input v-model="title" maxlength="200" :disabled="busy || disabled || staged"></label><label>{{ t('library', 'Author') }} <input v-model="author" maxlength="200" :disabled="busy || disabled || staged"></label></template>
        <button type="submit" class="button secondary" :disabled="busy || disabled || staged || !!unavailable || (mode === 'isbn' ? !isbn.trim() : title.trim().length < 3)">{{ busy && activity === 'search' ? t('library', 'Searching…') : t('library', 'Search {provider}', { provider: providerName }) }}</button>
      </form>
      <p v-if="busy" role="status" aria-live="polite">{{ activity === 'editions' ? t('library', 'Loading other editions…') : activity === 'edition' ? t('library', 'Loading edition details…') : t('library', 'Searching {provider}…', { provider: providerName }) }}</p>
      <p v-if="error" role="alert" class="library-full-details-error">{{ error }}</p>
      <p v-if="notice" role="status" class="library-full-details-feedback">{{ notice }}</p>
      <p v-if="searched && !results.length" role="status">{{ t('library', 'No matching editions found. Try the title and author search or edit the book directly.') }}</p>
      <p v-if="searched && results.length" role="status">{{ n('library', '%n matching edition found. Choose one to compare.', '%n matching editions found. Choose one to compare.', results.length) }}</p>
      <LookupCandidates v-if="results.length" :results="results" :book-languages="draft.language" :book-isbns="(draft.identifiers || []).filter(id => id.scheme === 'isbn').map(id => id.displayValue)" :edition-page="editionPage" :disabled="busy || disabled || staged" :compare-label="t('library', 'Compare edition')" @choose="choose" @editions="browseEditions" />
      <div v-if="edition" class="library-metadata-lookup-review">
        <h3>{{ t('library', 'Selected edition') }} · {{ edition.editionId }}</h3>
        <p>{{ t('library', 'Compare this edition with your current book details. Select only fields you want to stage.') }} <a :href="edition.url" target="_blank" rel="noopener noreferrer">{{ t('library', 'View source at {provider}', { provider: providerName }) }}</a></p>
        <p v-if="edition.languages?.length && !edition.fields.language">{{ t('library', 'Unrecognized language evidence. Review it manually; no language change is offered.') }}</p>
        <p v-if="languageDiffers" role="status">{{ t('library', 'The suggested language differs from this book. Check that the selected edition is the same language before approving a replacement.') }}</p>
        <p class="library-muted">{{ [edition.isbn?.length ? `ISBN ${edition.isbn.join(', ')}` : '', edition.languages?.length ? `${t('library', 'Language')}: ${edition.languages.join(', ')}` : ''].filter(Boolean).join(' · ') }}</p>
        <p v-if="!fields.length" role="status">{{ t('library', 'This edition has no different supported details to suggest.') }}</p>
        <div v-for="row in reviewOrder(fields)" :key="row.key" class="library-metadata-lookup-field"><label><input v-model="selectedFields" type="checkbox" :value="row.key" :disabled="disabled"><strong>{{ row.label }}<template v-if="row.key.startsWith('isbn:') || row.key.startsWith('ggkey:')"> {{ row.suggested }}</template></strong></label><FieldChange :before="row.current" :after="row.suggested" /></div>
        <LookupCover v-if="edition.coverId && edition.lookup" :job-id="edition.lookup.jobId" :item-id="item.id" :review-version="edition.lookup.reviewVersion" :request-token="requestToken" :disabled="disabled || staged" :selected="selectedFields.includes('cover')" @version="coverVersion" @select="selectedFields = $event ? [...selectedFields, 'cover'] : selectedFields.filter(f => f !== 'cover')" />
        <p v-if="provider === 'googlebooks'">{{ t('library', 'Saving covers from Google Books is not supported.') }}</p>
        <button v-if="fields.length || edition.coverId" type="button" class="button secondary" :disabled="disabled || !selectedFields.length" @click="stage">{{ t('library', 'Stage selected details') }}</button>
      </div>
    </div>
  </details>
</template>

<style scoped>
.library-metadata-lookup-content { display: grid; gap: .75rem; padding-top: 1rem; }
.library-metadata-lookup-content p { margin: 0; }
.library-metadata-lookup-form { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; }
.library-metadata-lookup-form label { display: grid; gap: .25rem; min-width: min(100%, 13rem); flex: 1; }
.library-metadata-lookup-review { display: grid; gap: .75rem; }
.library-metadata-lookup-field { display: grid; grid-template-columns: minmax(8rem, .8fr) minmax(0, 2fr); gap: .75rem; padding: .65rem 0; border-top: 1px solid var(--color-border); }
.library-metadata-lookup-field p { white-space: pre-wrap; overflow-wrap: anywhere; }
.library-metadata-lookup-field label { display: flex; align-items: start; gap: .4rem; }
@media (max-width: 650px) { .library-metadata-lookup-field { grid-template-columns: 1fr; gap: .25rem; } }
</style>
