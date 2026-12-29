<script setup>
import LookupSaveActions from './LookupSaveActions.vue'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import LookupAuthorCredits from './LookupAuthorCredits.vue'
import ComicVineCover from './ComicVineCover.vue'

const props = defineProps({ item: Object, draft: Object, options: Object, requestToken: String, disabled: Boolean, staged: Boolean, canSave: Boolean, shelfPolicy: Boolean, preferFile: Boolean, allowStage: { type: Boolean, default: true } })
const emit = defineEmits(['stage', 'save'])
const localSeries = computed(() => props.item.canonicalSeries?.[0]?.name || props.item.series || props.item.publication || '')
const localNumber = computed(() => props.item.printedIssue || props.item.canonicalSeries?.[0]?.part || props.item.seriesNumber || '')
const series = ref(props.options.defaults?.series ?? localSeries.value)
const number = ref(props.options.defaults?.number ?? String(localNumber.value))
let seriesEdited = false
let numberEdited = false
watch(() => props.options.defaults, defaults => {
  if (!seriesEdited) series.value = defaults?.series ?? localSeries.value
  if (!numberEdited) number.value = defaults?.number ?? String(localNumber.value)
})
const run = ref(null), issue = ref(null), results = ref(null), error = ref(''), busy = ref(false)
const previous = ref([]), offset = ref(0)
const review = ref(null)
const selected = ref([])
const authorLinks = ref(null)
const unavailable = computed(() => props.disabled || props.staged)
function resetReview() {
  review.value = null
  selected.value = []
  authorLinks.value = null
}
let request
function reset() {
  request?.abort()
  request = null
  results.value = issue.value = null
  resetReview()
  previous.value = []
  offset.value = 0
  busy.value = false
  error.value = ''
}
onBeforeUnmount(() => request?.abort())
function clearRun() {
  reset()
  run.value = null
}
function editSeries() {
  seriesEdited = true
  clearRun()
}
function editNumber() {
  numberEdited = true
  if (run.value) reset()
}
function changeRun() {
  clearRun()
  search()
}
async function requestDetails(params) {
  if (busy.value || unavailable.value) return null
  busy.value = true
  error.value = ''
  const controller = new AbortController()
  request = controller
  try {
    const response = await fetch(props.options.url, { method: 'POST', signal: controller.signal,
      headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken },
      body: JSON.stringify(params) })
    const data = await response.json()
    if (controller.signal.aborted) return null
    if (!response.ok) {
      const messages = {
        missing_key: t('library', 'Add your Comic Vine key in personal settings.'),
        invalid_key: t('library', 'Comic Vine rejected this key. Replace it in personal settings.'),
        invalid: t('library', 'Check the series name or issue number.'),
        disabled: t('library', 'Comic Vine lookup is disabled.'),
        rate_limited: t('library', 'Try again in {seconds} seconds.', { seconds: data.seconds }),
      }
      error.value = messages[data.error] || t('library', 'Comic Vine is unavailable.')
      return null
    }
    return data
  } catch {
    if (!controller.signal.aborted) error.value = t('library', 'Comic Vine is unavailable.')
    return null
  } finally {
    if (request === controller) {
      request = null
      busy.value = false
    }
  }
}
async function search(at = 0, history = []) {
  const params = run.value ? { run: run.value.id, number: number.value.trim() } : { series: series.value.trim() }
  const data = await requestDetails({ ...params, offset: at })
  if (!data) return
  resetReview()
  issue.value = null
  results.value = data
  offset.value = at
  previous.value = history
  if (run.value && data.rows.length === 1 && data.next === null && at === 0) await chooseIssue(data.rows[0])
}
async function chooseIssue(row) {
  issue.value = row
  resetReview()
  const data = await requestDetails({ run: run.value.id, issue: row.id })
  if (!data) return
  review.value = data
  selected.value = comparison.value.filter(field => field.selectable && !field.current).map(field => field.key)
}
function chooseAnotherIssue() {
  issue.value = null
  resetReview()
}
watch(() => props.item.metadataRevision, chooseAnotherIssue)
function selectRun(row) {
  reset()
  run.value = row
  if (number.value.trim()) search()
}
const comparison = computed(() => {
  if (!issue.value) return []
  const fields = review.value?.fields || {}
  const choices = [
    ['series', t('library', 'Series'), props.draft.seriesLink?.name || props.draft.publication, run.value.name, props.item.seriesSyncStatus === 0],
    ['printedIssue', t('library', 'Issue number'), props.draft.printedIssue || props.draft.seriesPart, issue.value.number, true],
    ['title', t('library', 'Title'), props.draft.title, issue.value.name || t('library', 'Unnamed issue'), true],
    ['publisher', t('library', 'Publisher'), props.draft.publisher, run.value.publisher, true],
    ['coverDateLabel', t('library', 'Cover date'), props.draft.coverDateLabel, issue.value.coverDate, true],
    ['publicationDate', t('library', 'In-store date'), props.draft.publicationDate, issue.value.storeDate, true],
    ['description', t('library', 'Description'), props.draft.description, '', true],
  ]
  return choices.map(([key, label, current, fallback, editable]) => {
    const value = fields[key]
    const suggested = Array.isArray(value) ? value.join('\n') : value || fallback
    return { key, label, current, suggested, value, selectable: editable && !!fields[key] && !!suggested && suggested !== current }
  }).filter(row => row.suggested || row.current)
})
const selectedRows = computed(() => comparison.value.filter(row => row.selectable && selected.value.includes(row.key)))
const selectionDisabled = computed(() => unavailable.value || busy.value || (!selectedRows.value.length && !authorLinks.value))
const fileOption = computed(() => {
  const fields = review.value?.fileFields ?? []
  return selectedRows.value.some(row => fields.includes(row.key)) || (!!authorLinks.value && fields.includes('authors'))
})
const proposal = computed(() => {
  const fields = Object.fromEntries(selectedRows.value.map(row => [row.key, row.value]))
  const keys = Object.keys(fields)
  if (authorLinks.value) { fields.authorLinks = authorLinks.value; keys.push('authors') }
  return { fields, keys }
})
defineExpose({ clearComparison: reset })
function approve(destination) {
  if (!review.value || selectionDisabled.value || (destination === 'file' && !fileOption.value)) return
  const { fields, keys } = proposal.value
  const approval = { comicVineToken: review.value.reviewToken, fields: keys }
  if (destination) {
    emit('save', fields, approval, destination === 'inherit' ? undefined : destination === 'file')
  } else {
    emit('stage', fields, approval)
    selected.value = []
  }
}
</script>

<template>
  <div class="comic-vine">
    <p>{{ t('library', 'For non-commercial use. A search sends the series name or the selected run and issue number to Comic Vine.') }}</p>
    <p v-if="!options.enabled" role="status">{{ t('library', 'Comic Vine lookup is disabled.') }}</p>
    <a v-else-if="!options.configured" :href="options.settings">{{ t('library', 'Add your Comic Vine key in personal settings.') }}</a>
    <template v-else>
      <p>{{ t('library', 'Cover thumbnails load directly from Comic Vine.') }}</p>
      <p v-if="staged">{{ t('library', 'Save or discard staged suggestions before choosing another edition.') }}</p>
      <form @submit.prevent="search()">
        <label>{{ t('library', 'Series') }}<input v-model="series" maxlength="200" required :disabled="unavailable" @input="editSeries"></label>
        <label>{{ t('library', 'Issue number') }}<input v-model="number" maxlength="64" :required="!!run" :disabled="unavailable" @input="editNumber"></label>
        <button type="submit" :disabled="busy || unavailable || !series.trim() || (!!run && !number.trim())">{{ run ? t('library', 'Find issue') : t('library', 'Find series') }}</button>
        <button v-if="run" type="button" :disabled="busy || unavailable" @click="changeRun">{{ t('library', 'Choose another run') }}</button>
      </form>
      <p v-if="run"><a :href="run.url" target="_blank" rel="noreferrer">{{ run.name }} · {{ run.year || '—' }} · {{ run.publisher || '—' }}</a></p>
      <p v-if="busy" role="status">{{ t('library', 'Searching…') }}</p>
      <p v-if="error" role="alert">{{ error }} <a :href="options.settings">{{ t('library', 'Personal settings') }}</a></p>
      <template v-if="results">
        <p v-if="!results.rows.length" role="status">{{ run ? t('library', 'No matching results on this page.') : t('library', 'No series on this page contain all the search words.') }}</p>
        <template v-else-if="!issue">
          <p>{{ run ? t('library', 'Choose an issue to compare.') : t('library', 'Choose a series run.') }}</p>
          <ul class="comic-vine-results">
            <li v-for="row in results.rows" :key="row.id">
              <ComicVineCover :url="row.coverUrl" />
              <div class="comic-vine-result">
                <button type="button" :disabled="busy || unavailable" @click="run ? chooseIssue(row) : selectRun(row)">
                  <template v-if="run">#{{ row.number }} · {{ row.name || t('library', 'Unnamed issue') }}</template>
                  <template v-else>{{ row.name }} · {{ row.year || '—' }} · {{ row.publisher || '—' }}</template>
                </button>
                <span v-if="row.issueCount">{{ n('library', '%n issue', '%n issues', row.issueCount) }}</span>
                <span v-if="row.coverDate">{{ t('library', 'Cover date') }} {{ row.coverDate }}</span>
                <span v-if="row.storeDate">{{ t('library', 'In-store date') }} {{ row.storeDate }}</span>
                <a :href="row.url" target="_blank" rel="noreferrer">{{ t('library', 'View on Comic Vine') }} #{{ row.id }}</a>
              </div>
            </li>
          </ul>
        </template>
        <template v-if="issue">
          <div class="comic-vine-comparison">
            <ComicVineCover :url="issue.coverUrl" />
            <table><thead><tr><th>{{ t('library', 'Field') }}</th><th>{{ t('library', 'Local record') }}</th><th><a :href="issue.url" target="_blank" rel="noreferrer">{{ t('library', 'View on Comic Vine') }} #{{ issue.id }}</a></th></tr></thead>
              <tbody>
                <tr v-for="row in comparison" :key="row.key">
                  <th scope="row">
                    <label v-if="row.selectable"><input v-model="selected" type="checkbox" :value="row.key" :disabled="unavailable">{{ row.label }}</label>
                    <template v-else>{{ row.label }}</template>
                  </th>
                  <td>{{ row.current || '—' }}</td>
                  <td>{{ row.suggested || '—' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <LookupAuthorCredits v-if="review?.credits.length && item.authorSyncStatus === 0" :current="draft.authorLinks" :credits="review.credits" :matches="review.authorMatches" :disabled="unavailable" @change="authorLinks = $event" />
          <div class="comic-vine-result">
            <LookupSaveActions v-if="review && canSave" :item="item" :fields="proposal.fields" comic-vine
              :disabled="selectionDisabled" :file-option="fileOption" :prefer-file="preferFile" :shelf-policy="shelfPolicy" @save="approve" />
            <button v-if="review && allowStage" type="button" :disabled="selectionDisabled" @click="approve()">{{ t('library', 'Edit before saving') }}</button>
            <button v-if="!review && error" type="button" :disabled="unavailable || busy" @click="chooseIssue(issue)">{{ t('library', 'Retry') }}</button>
            <button v-if="results.rows.length > 1" type="button" :disabled="unavailable || busy" @click="chooseAnotherIssue">{{ t('library', 'Choose another issue') }}</button>
          </div>
        </template>
        <div v-if="previous.length || results.next !== null" class="comic-vine-paging">
          <button type="button" :disabled="unavailable || busy || !previous.length" @click="search(previous.at(-1), previous.slice(0, -1))">{{ t('library', 'Previous') }}</button>
          <span aria-live="polite">{{ t('library', 'Page {page}', { page: previous.length + 1 }) }}</span>
          <button type="button" :disabled="unavailable || busy || results.next === null" @click="search(results.next, [...previous, offset])">{{ t('library', 'Next') }}</button>
        </div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.comic-vine form, .comic-vine-result, .comic-vine-paging { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.comic-vine form { align-items: end; }
.comic-vine-results { padding-inline-start: 0; }
.comic-vine li, .comic-vine-comparison { display: flex; align-items: start; gap: .75rem; }
.comic-vine li { padding-block: .5rem; border-block-end: 1px solid var(--color-border); }
.comic-vine-result, .comic-vine-comparison table { flex: 1; min-inline-size: 0; }
.comic-vine-result button { max-inline-size: 100%; white-space: normal; text-align: start; }
.comic-vine li span { color: var(--color-text-maxcontrast); }
.comic-vine form label { display: grid; }
.comic-vine th label, .comic-vine-credit { display: flex; align-items: start; gap: .35rem; }
.comic-vine td { white-space: pre-line; }
.comic-vine th, .comic-vine td { padding: .35rem .65rem; text-align: start; overflow-wrap: anywhere; }
.comic-vine table { width: 100%; table-layout: fixed; }
</style>
