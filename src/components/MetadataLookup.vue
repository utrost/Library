<script setup>
import { isbnFromTitle, filenameCandidate } from '../book-title-review.js'
import LookupAuthorCredits from './LookupAuthorCredits.vue'
import ComicVineReference from './ComicVineReference.vue'
import { generateUrl } from '@nextcloud/router'
import { displayLanguages, normalizeLanguageCode } from '../language-code.js'
import { matchedIsbn } from '../lookup-evidence.js'
import { reviewOrder } from '../review-order.js'
import { runLabel } from '../provider-runs.js'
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
  comicVine: { type: Object, default: null },
  staged: { type: Boolean, default: false },
  headingId: { type: String, default: 'library-book-metadata-lookup' },
  allowStage: { type: Boolean, default: true },
  canSave: { type: Boolean, default: false },
  preferFile: { type: Boolean, default: false },
})
const emit = defineEmits(['stage', 'save', 'close'])
const provider = ref(props.options.defaultProvider || props.options.providers?.[0] || (props.comicVine?.enabled && props.comicVine.configured ? 'comicvine' : 'openlibrary'))
const googleSettings = generateUrl('/settings/user/library') + '#library-googlebooks-key'
const panel = ref(null)
const reviewHeading = ref(null)
let compareTrigger = null
function clearComparison() {
  edition.value = null
  selectedFields.value = []
}
async function backToResults() {
  clearComparison()
  await nextTick()
  if (compareTrigger?.isConnected) compareTrigger.focus()
  else panel.value?.querySelector('button[type="submit"]')?.focus()
}
defineExpose({ clearComparison })
const unavailable = computed(() => props.options.unavailable?.[provider.value])
const queryEdited = ref(false)
const inferred = ref(false)
const filenameQuery = ref('')
const providerName = computed(() => provider.value === 'loc' ? t('library', 'Library of Congress') : provider.value === 'dnb' ? t('library', 'DNB (German National Library)') : provider.value === 'googlebooks' ? t('library', 'Google Books') : t('library', 'Open Library'))
const lastRun = ref(null)
let historyGeneration = 0
async function loadLastRun() {
  const token = ++historyGeneration
  lastRun.value = null
  if (provider.value === 'comicvine') return
  try {
    const response = await fetch(props.baseUrl + '/metadata-lookup/last-run', { method: 'POST', credentials: 'same-origin', headers: { requesttoken: props.requestToken }, body: new URLSearchParams({ provider: provider.value }) })
    if (!response.ok) return
    const { run } = await response.json()
    if (token === historyGeneration) lastRun.value = run
  } catch { /* Optional local history is also accessible under Book activity. */ }
}
const mode = ref('title')
const isbn = ref('')
const title = ref('')
const author = ref('')
const unknownAuthorLabels = ['unknown', 'unbekannt', t('library', 'Unknown').toLowerCase()]
const busy = ref(false)
const error = ref('')
const comparisonError = ref(null)
const results = ref([])
const searched = ref(false)
const submittedIsbn = ref('')
const edition = ref(null)
const languageDiffers = computed(() => {
  const codes = value => String(value || '').split(/[;,\n]/).map(normalizeLanguageCode).filter(Boolean).sort().join(';')
  const current = codes(props.draft.language), suggested = codes(edition.value?.fields?.language)
  return Boolean(current && suggested && current !== suggested)
})
const authorLinks = ref(null)
watch(edition, () => { authorLinks.value = null }, { flush: 'sync' })
const editionPage = ref(null)
const activity = ref('search')
const selectedFields = ref([])
const canSearch = computed(() => !busy.value && !props.disabled && !props.staged && !unavailable.value
  && (mode.value === 'isbn' ? Boolean(isbn.value.trim()) : title.value.trim().length >= 3))
let generation = 0
let requestController = null
const labels = {
  title: t('library', 'Title'), subtitle: t('library', 'Subtitle'),
  publisher: t('library', 'Publisher'), publicationDate: t('library', 'Publication date'),
  description: t('library', 'Description'), subjects: t('library', 'Subjects'), classifications: t('library', 'Classifications'), language: t('library', 'Language'),
}
function seedQuery() {
  const identifier = (props.draft.identifiers ?? props.item.identifiers ?? []).find(row => row.scheme === 'isbn' && row.valid !== false && isbnFromTitle(row.displayValue))
  const titleIsbn = isbnFromTitle(props.item.title)
  isbn.value = identifier?.displayValue || titleIsbn
  inferred.value = !identifier && !!titleIsbn
  const draftTitle = String(props.draft.title || props.item.title || '').trim()
  filenameQuery.value = (!draftTitle || isbnFromTitle(draftTitle) || /\.(?:pdf|epub)$/i.test(draftTitle)) ? filenameCandidate(props.item).title : ''
  title.value = filenameQuery.value || (isbnFromTitle(draftTitle) ? '' : draftTitle)
  const names = (props.draft.authorLinks ?? props.item.canonicalAuthors ?? []).map(entry => entry.name.trim())
  if (!names.length) names.push(String(props.item.creators || '').trim())
  author.value = names.find(name => name && !unknownAuthorLabels.includes(name.toLowerCase())) || ''
  mode.value = isbn.value ? 'isbn' : 'title'
}
function cancelRequest() {
  generation++
  requestController?.abort()
  requestController = null
  busy.value = false
}
watch(() => [props.draft.title, props.draft.authorLinks?.[0]?.name, props.draft.identifiers], () => {
  if (!queryEdited.value) seedQuery()
}, { deep: true })
watch(() => [props.item.id, props.item.metadataRevision], ([id], [previousId] = []) => {
  cancelRequest()
  error.value = ''
  comparisonError.value = null
  selectedFields.value = []
  if (id !== previousId) queryEdited.value = false
  if (!queryEdited.value) seedQuery()
  results.value = []
  editionPage.value = null
  edition.value = null
  searched.value = false
  historyGeneration++
  lastRun.value = null
}, { immediate: true })
watch(provider, () => {
  cancelRequest()
  error.value = ''
  comparisonError.value = null
  results.value = []
  editionPage.value = null
  edition.value = null
  selectedFields.value = []
  searched.value = false
  void loadLastRun()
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
    throw new Error(response.status === 429
    ? t('library', '{provider} is busy. Wait a moment and try again.', { provider: providerName.value })
    : failure.error === 'invalid_edition_page'
    ? t('library', 'This edition page is unavailable. Search again to refresh the results.')
    : response.status === 400
    ? t('library', 'Enter a valid ISBN or at least three title characters.')
    : failure.error === 'provider_unconfigured'
    ? t('library', 'Add your Google Books API key in Personal settings → Library.')
    : response.status === 503
    ? t('library', '{provider} lookup is disabled on this Nextcloud server.', { provider: providerName.value })
    : t('library', '{provider} is unavailable. Try again later or edit the book directly.', { provider: providerName.value }))
  }
  return response.json()
}
async function search() {
  if (!canSearch.value) return
  const current = ++generation
  activity.value = 'search'
  busy.value = true
  error.value = ''
  comparisonError.value = null
  results.value = []
  editionPage.value = null
  edition.value = null
  selectedFields.value = []
  searched.value = false
  requestController = new AbortController()
  const values = mode.value === 'isbn' ? { isbn: isbn.value } : { title: title.value, author: author.value }
  try {
    const response = await request('', values, requestController.signal)
    if (current !== generation) return
    ++historyGeneration
    lastRun.value = response.lastRun || null
    submittedIsbn.value = isbnFromTitle(values.isbn) || ''
    results.value = response.results || []
    searched.value = true
  } catch (cause) { if (current === generation && cause.name !== 'AbortError') error.value = cause.message }
  finally { if (current === generation) { busy.value = false; requestController = null } }
  if (current !== generation || results.value.length !== 1) return
  const [candidate] = results.value
  if (matchedIsbn(candidate, submittedIsbn.value)) {
    await choose(candidate)
  }
}
async function browseEditions(values) {
  if (busy.value || props.disabled || props.staged) return
  const current = ++generation
  activity.value = 'editions'
  busy.value = true
  error.value = ''
  comparisonError.value = null
  edition.value = null
  selectedFields.value = []
  requestController = new AbortController()
  try {
    const page = await request('/editions', values, requestController.signal)
    if (current === generation) editionPage.value = page
  } catch (cause) { if (current === generation && cause.name !== 'AbortError') error.value = cause.message }
  finally { if (current === generation) { busy.value = false; requestController = null } }
}
async function choose(candidate, trigger) {
  if (busy.value || props.disabled || props.staged) return
  compareTrigger = trigger ?? (panel.value?.contains(document.activeElement) ? document.activeElement : null)
  activity.value = 'edition'
  const current = ++generation
  busy.value = true
  error.value = ''
  comparisonError.value = null
  edition.value = null
  selectedFields.value = []
  requestController = new AbortController()
  try {
    const result = await request('/edition', { editionId: candidate.editionId }, requestController.signal)
    if (current !== generation) return
    edition.value = { ...result, title: result.title || candidate.title, matchedIsbn: matchedIsbn(candidate, submittedIsbn.value), year: candidate.year }
    selectedFields.value = fields.value.filter(row => Object.hasOwn(labels, row.key) && !row.current.trim()).map(row => row.key)
    await nextTick()
    const active = document.activeElement
    if (current === generation && (active === document.body || panel.value?.contains(active))) {
      reviewHeading.value?.focus()
    }
  } catch (cause) {
    if (current === generation && cause.name !== 'AbortError') {
      comparisonError.value = { candidate, message: cause.message }
    }
  }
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
const groups = computed(() => {
  const ordered = reviewOrder(fields.value)
  return [
    { label: t('library', 'Add missing details'), rows: ordered.filter(row => !row.current.trim()) },
    { label: t('library', 'Replace existing details'), rows: ordered.filter(row => row.current.trim()) },
  ].filter(group => group.rows.length)
})
function fieldValue(key, value) { return key === 'language' ? displayLanguages(value) : value }
function coverVersion(job) { edition.value.lookup.reviewVersion = job.rows[0].reviewVersion; selectedFields.value = selectedFields.value.filter(f => f !== 'cover') }
const portableFields = ['title', 'publisher', 'isbn', 'ggkey', 'language', 'publicationDate', 'subjects', 'classifications']
const selectionCount = computed(() => selectedFields.value.length + Number(!!authorLinks.value))
const fileOption = computed(() => edition.value?.lookup?.fileEligible
  && selectedFields.value.some(key => portableFields.includes(key.split(':', 1)[0])))
function approve(destination) {
  if (busy.value || props.disabled || props.staged || !edition.value?.lookup) return
  const rows = fields.value.filter(row => selectedFields.value.includes(row.key))
  const selected = Object.fromEntries(rows.filter(row => !row.key.startsWith('isbn:') && !row.key.startsWith('ggkey:')).map(row => [row.key, row.suggested]))
  const isbns = rows.filter(row => row.key.startsWith('isbn:')).map(row => row.suggested)
  if (isbns.length) selected.isbn = isbns
  const ggkeys = rows.filter(row => row.key.startsWith('ggkey:')).map(row => row.suggested)
  if (ggkeys.length) selected.ggkey = ggkeys
  const cover = selectedFields.value.includes('cover')
  if (!rows.length && !cover && !authorLinks.value) return
  const approved = [...new Set(rows.map(row => row.key.startsWith('isbn:') ? 'isbn' : row.key.startsWith('ggkey:') ? 'ggkey' : row.key))]
  if (authorLinks.value) { selected.authorLinks = authorLinks.value; approved.push('authors') }
  if (cover) approved.push('cover')
  const approval = { ...edition.value.lookup, fields: approved }
  if (destination) {
    emit('save', selected, { ...approval, destination }, destination === 'file')
  } else {
    emit('stage', selected, approval)
    selectedFields.value = []
  }
}
</script>

<template>
  <section ref="panel" @keydown.esc.stop="$emit('close')" class="library-metadata-lookup library-full-details-card" :aria-labelledby="headingId" @focusin.once="loadLastRun">
    <header class="library-lookup-header">
      <h2 :id="headingId" tabindex="-1">{{ t('library', 'Find book details') }}</h2>
      <button type="button" @click="$emit('close')">{{ t('library', 'Close') }}</button>
    </header>
    <slot name="notice" />
    <p v-if="staged && provider !== 'comicvine'">{{ t('library', 'Save or discard staged suggestions before choosing another edition.') }}</p>
    <div class="library-metadata-lookup-content">
      <label v-show="!edition">{{ t('library', 'Provider') }}
        <select v-model="provider" :disabled="disabled || staged">
          <option value="openlibrary">{{ t('library', 'Open Library') }}</option>
          <option value="googlebooks">{{ t('library', 'Google Books') }}</option>
          <option value="dnb">{{ t('library', 'DNB (German National Library)') }}</option>
          <option value="loc">{{ t('library', 'Library of Congress') }}</option>
          <option v-if="comicVine" value="comicvine">{{ t('library', 'Comic Vine') }}</option>
        </select>
      </label>
      <ComicVineReference v-if="provider === 'comicvine' && comicVine" :item="item" :draft="draft" :options="comicVine" :request-token="requestToken"
        :disabled="disabled" :staged="staged" :can-save="canSave" :prefer-file="preferFile" :allow-stage="allowStage" @stage="(...args) => emit('stage', ...args)" @save="(...args) => emit('save', ...args)" />
      <template v-else>
        <div v-show="!edition" class="library-lookup-search">
          <form class="library-metadata-lookup-form" @submit.prevent="search">
            <div class="library-lookup-inputs">
              <label>{{ t('library', 'Search by') }} <select v-model="mode" @input="queryEdited = true" :disabled="busy || disabled || staged"><option value="isbn">{{ t('library', 'ISBN') }}</option><option value="title">{{ t('library', 'Title and author') }}</option></select></label>
              <label v-if="mode === 'isbn'">{{ t('library', 'Search ISBN') }} <input v-model="isbn" @input="queryEdited = true" inputmode="text" maxlength="50" :disabled="busy || disabled || staged"></label>
              <template v-else><label>{{ t('library', 'Search title') }} <input v-model="title" @input="queryEdited = true" maxlength="200" :disabled="busy || disabled || staged"></label><label>{{ t('library', 'Search author') }} <input v-model="author" @input="queryEdited = true" maxlength="200" :disabled="busy || disabled || staged"></label></template>
            </div>
            <button type="submit" class="button primary" :disabled="!canSearch">{{ busy && activity === 'search' ? t('library', 'Searching…') : t('library', 'Search {provider}', { provider: providerName }) }}</button>
            <button v-if="busy" type="button" class="button secondary" @click="cancelRequest">{{ t('library', 'Cancel') }}</button>
          </form>
          <div class="library-lookup-source">
            <p class="library-muted">{{ t('library', 'Search sends your query to the selected provider.') }}</p>
            <GoogleBooksAttribution v-if="provider === 'googlebooks'" />
          </div>
          <p v-if="lastRun">{{ t('library', 'Last processed with {provider} on {date}', { provider: providerName, date: new Date(Number(lastRun.started) / 1000).toLocaleString() }) }}<template v-if="!searched"> · {{ runLabel(lastRun.outcome) }}</template></p>
          <p v-if="unavailable === 'key_missing'" role="status"><a :href="googleSettings">{{ t('library', 'Add your Google Books API key in Personal settings → Library.') }}</a></p>
          <p v-else-if="unavailable" role="status">{{ t('library', '{provider} lookup is disabled on this Nextcloud server.', { provider: providerName }) }}</p>
          <p v-if="mode === 'isbn' && inferred && isbn === isbnFromTitle(item.title)">{{ t('library', 'ISBN suggested from the saved title') }}</p>
          <p v-if="mode === 'title' && filenameQuery && title === filenameQuery">{{ t('library', 'Title suggested from the filename') }}</p>
          <p v-if="busy" role="status" aria-live="polite">{{ activity === 'editions' ? t('library', 'Loading other editions…') : activity === 'edition' ? t('library', 'Loading edition details…') : t('library', 'Searching {provider}…', { provider: providerName }) }}</p>
          <p v-if="error" role="alert" class="library-full-details-error">{{ error }}</p>
          <p v-if="searched && !results.length" role="status">{{ t('library', 'No matching editions found. Try the title and author search or edit the book directly.') }}</p>
          <p v-if="searched && results.length && !busy && !edition" role="status">{{ n('library', '%n matching edition found. Choose one to compare.', '%n matching editions found. Choose one to compare.', results.length) }}</p>
          <LookupCandidates v-if="results.length" :results="results" :searched-isbn="submittedIsbn" :book-languages="draft.language" :book-isbns="(draft.identifiers || []).filter(id => id.scheme === 'isbn').map(id => id.displayValue)" :edition-page="editionPage" :comparison-error="comparisonError" :disabled="busy || disabled || staged" :compare-label="t('library', 'Compare edition')" @choose="choose" @editions="browseEditions" />
        </div>
        <div v-if="edition" class="library-metadata-lookup-review">
          <div class="library-lookup-source">
            <button type="button" :disabled="disabled || staged" @click="backToResults">{{ t('library', 'Back to results') }}</button>
            <a v-if="edition.url" :href="edition.url" target="_blank" rel="noopener noreferrer">{{ t('library', 'View source at {provider}', { provider: providerName }) }}</a>
            <GoogleBooksAttribution v-if="provider === 'googlebooks'" />
          </div>
          <p v-if="edition.matchedIsbn">{{ t('library', 'Exact ISBN match') }} · <bdi>{{ edition.matchedIsbn }}</bdi></p>
          <h3 ref="reviewHeading" tabindex="-1"><bdi>{{ edition.title || edition.editionId }}</bdi></h3>
          <p class="library-muted">{{ [edition.authors?.join(', '), edition.fields.publicationDate || edition.year, displayLanguages(edition.languages), !edition.matchedIsbn && edition.isbn?.length ? 'ISBN ' + edition.isbn.join(', ') : ''].filter(Boolean).join(' · ') }}</p>
          <p v-if="edition.lookup?.retainUndo === false">{{ t('library', 'Lookup changes are final once applied.') }}</p>
          <p v-if="edition.languages?.length && !edition.fields.language">{{ t('library', 'Unrecognized language evidence. Review it manually; no language change is offered.') }}</p>
          <p v-if="languageDiffers" role="status">{{ t('library', 'The suggested language differs from this book. Check that the selected edition is the same language before approving a replacement.') }}</p>
          <p v-if="edition.authorCreditsUnavailable" role="status">{{ t('library', 'Author credits are temporarily unavailable.') }}</p>
          <LookupAuthorCredits v-if="edition.authors?.length && item.authorSyncStatus === 0" :credits="edition.authors.map(name => ({ name }))" :matches="edition.authorMatches" :current="draft.authorLinks" :disabled="disabled || staged" @change="authorLinks = $event" />
          <p v-if="!fields.length && !edition.authors?.length" role="status">{{ t('library', 'This edition has no different supported details to suggest.') }}</p>
          <div v-if="fields.length > 1" class="library-metadata-lookup-actions">
            <button type="button" class="button secondary" :disabled="disabled || staged" @click="selectedFields = [...fields.map(row => row.key), ...selectedFields.filter(key => key === 'cover')]">{{ t('library', 'Select all metadata fields') }}</button>
            <button type="button" class="button secondary" :disabled="disabled || staged || !selectedFields.length" @click="selectedFields = []">{{ t('library', 'Clear selection') }}</button>
          </div>
          <table v-if="groups.length" class="lookup-comparison" :aria-labelledby="headingId">
            <thead><tr><th scope="col">{{ t('library', 'Field') }}</th><th scope="col">{{ t('library', 'Current') }}</th><th scope="col">{{ providerName }}</th></tr></thead>
            <tbody v-for="group in groups" :key="group.label">
              <tr><th scope="rowgroup" colspan="3">{{ group.label }}</th></tr>
              <tr v-for="row in group.rows" :key="row.key" class="library-metadata-lookup-field">
                <th scope="row"><label><input v-model="selectedFields" type="checkbox" :value="row.key" :disabled="disabled || staged"><span>{{ row.label }}<span v-if="row.key.includes(':')" class="hidden-visually"> {{ row.suggested }}</span></span></label></th>
                <td dir="auto">{{ fieldValue(row.key, row.current) || '—' }}</td>
                <td dir="auto">{{ fieldValue(row.key, row.suggested) }}</td>
              </tr>
            </tbody>
          </table>
          <LookupCover v-if="edition.coverId && edition.lookup" :job-id="edition.lookup.jobId" :item-id="item.id" :review-version="edition.lookup.reviewVersion" :request-token="requestToken" :disabled="disabled || staged" :selected="selectedFields.includes('cover')" @version="coverVersion" @select="selectedFields = $event ? [...selectedFields, 'cover'] : selectedFields.filter(f => f !== 'cover')" />
          <div v-if="fields.length || edition.coverId || authorLinks" class="library-lookup-save">
            <div class="library-lookup-save-options">
              <span role="status">{{ n('library', '%n field selected', '%n fields selected', selectionCount) }}</span>
              <button v-if="allowStage" type="button" class="button" :class="canSave ? 'secondary' : 'primary'" :disabled="disabled || staged || !selectionCount" @click="approve()">{{ n('library', 'Add %n field to draft', 'Add %n fields to draft', selectionCount) }}</button>
            </div>
            <div v-if="canSave" class="library-metadata-lookup-actions">
              <button type="button" class="button" :class="fileOption && preferFile ? 'secondary' : 'primary'" :disabled="disabled || staged || !selectionCount" @click="approve('catalogue')">{{ fileOption ? t('library', 'Save to catalogue') : t('library', 'Save selected details') }}</button>
              <button v-if="fileOption" type="button" class="button" :class="preferFile ? 'primary' : 'secondary'" :disabled="disabled || staged" @click="approve('file')">{{ t('library', 'Save and write to file') }}</button>
            </div>
          </div>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped>
.library-metadata-lookup-content, .library-lookup-search, .library-metadata-lookup-review { display: grid; gap: .65rem; min-width: 0; }
.library-lookup-header { display: flex; justify-content: space-between; align-items: center; gap: .5rem; margin-bottom: .65rem; }
.library-lookup-header h2, .library-metadata-lookup-review h3 { margin: 0; }

.library-metadata-lookup { container: metadata-lookup / inline-size; }
.library-lookup-header h2 { font-size: clamp(1.2rem, 4cqw, 1.65rem); }
.library-metadata-lookup-review h3 { font-size: clamp(1.05rem, 3cqw, 1.3rem); justify-self: start; }
.library-metadata-lookup h2:focus, .library-metadata-lookup h3:focus { outline: 2px solid var(--color-primary-element); outline-offset: 3px; }
.library-metadata-lookup h2, .library-metadata-lookup h3 { scroll-margin-top: 5rem; }
.library-metadata-lookup-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
.library-metadata-lookup-actions button { max-width: 100%; white-space: normal; }
.library-metadata-lookup-content p { margin: 0; }
.library-metadata-lookup-form, .library-lookup-source { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; }
.library-lookup-inputs { display: flex; flex-wrap: wrap; gap: .5rem .75rem; margin-top: .5rem; }
.library-metadata-lookup-form label { display: grid; gap: .25rem; min-width: min(100%, 8rem); flex: 1; }
.library-metadata-lookup-form :is(select, input) { min-width: 0; width: 100%; }
.library-metadata-lookup-form button { max-width: 100%; white-space: normal; }
.lookup-comparison { width: 100%; table-layout: fixed; border-collapse: collapse; }
.lookup-comparison :is(th, td) { padding: .4rem; text-align: start; vertical-align: top; white-space: pre-line; overflow-wrap: anywhere; }
.lookup-comparison thead th { border-bottom: 1px solid var(--color-border); }
.lookup-comparison th[scope="rowgroup"] { background: var(--color-background-hover); }
.lookup-comparison label { display: flex; align-items: center; gap: .35rem; margin: 0; white-space: normal; }
.library-lookup-save { position: sticky; inset-block-end: 0; z-index: 1; background: var(--color-main-background); border-top: 1px solid var(--color-border); padding: .5rem 0; }
.library-lookup-save-options { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .25rem .5rem; }
.library-lookup-save-options button { margin: 0; }
@container metadata-lookup (max-width: 30rem) {
  .library-metadata-lookup-actions { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 8.5rem), 1fr)); gap: .3rem; }
  .library-metadata-lookup-actions button { min-width: 0; }
}
</style>
