<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import ComicVineCover from './ComicVineCover.vue'

const props = defineProps({ item: Object, options: Object, requestToken: String })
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
let request
function reset() {
  request?.abort()
  request = null
  results.value = issue.value = null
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
async function search(at = 0, history = []) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  const controller = new AbortController()
  request = controller
  try {
    const params = run.value ? { run: run.value.id, number: number.value.trim() } : { series: series.value.trim() }
    const response = await fetch(props.options.url, { method: 'POST', signal: controller.signal,
      headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken },
      body: JSON.stringify({ ...params, offset: at }) })
    const data = await response.json()
    if (controller.signal.aborted) return
    if (!response.ok) {
      const messages = {
        missing_key: t('library', 'Add your Comic Vine key in personal settings.'),
        invalid_key: t('library', 'Comic Vine rejected this key. Replace it in personal settings.'),
        invalid: t('library', 'Check the series name or issue number.'),
        disabled: t('library', 'Comic Vine lookup is disabled.'),
        rate_limited: t('library', 'Try again in {seconds} seconds.', { seconds: data.seconds }),
      }
      error.value = messages[data.error] || t('library', 'Comic Vine is unavailable.')
      return
    }
    results.value = data
    offset.value = at
    previous.value = history
    issue.value = run.value && data.rows.length === 1 && data.next === null && at === 0 ? data.rows[0] : null
  } catch {
    if (!controller.signal.aborted) error.value = t('library', 'Comic Vine is unavailable.')
  } finally {
    if (request === controller) {
      request = null
      busy.value = false
    }
  }
}
function selectRun(row) {
  reset()
  run.value = row
  if (number.value.trim()) search()
}
const comparison = computed(() => issue.value ? [
  [t('library', 'Series'), localSeries.value, run.value.name],
  [t('library', 'Issue number'), localNumber.value, issue.value.number],
  [t('library', 'Title'), props.item.title, issue.value.name || t('library', 'Unnamed issue')],
  [t('library', 'Publisher'), props.item.publisher, run.value.publisher],
  [t('library', 'Cover date'), props.item.coverDateLabel, issue.value.coverDate],
  [t('library', 'In-store date'), '', issue.value.storeDate],
] : [])
</script>

<template>
  <div class="comic-vine">
    <p>{{ t('library', 'For non-commercial use. A search sends the series name or the selected run and issue number to Comic Vine.') }}</p>
    <p v-if="!options.enabled" role="status">{{ t('library', 'Comic Vine lookup is disabled.') }}</p>
    <a v-else-if="!options.configured" :href="options.settings">{{ t('library', 'Add your Comic Vine key in personal settings.') }}</a>
    <template v-else>
      <p>{{ t('library', 'Cover thumbnails load directly from Comic Vine.') }}</p>
      <form @submit.prevent="search()">
        <label>{{ t('library', 'Series') }}<input v-model="series" maxlength="200" required @input="editSeries"></label>
        <label>{{ t('library', 'Issue number') }}<input v-model="number" maxlength="64" :required="!!run" @input="editNumber"></label>
        <button type="submit" :disabled="busy || !series.trim() || (!!run && !number.trim())">{{ run ? t('library', 'Find issue') : t('library', 'Find series') }}</button>
        <button v-if="run" type="button" :disabled="busy" @click="changeRun">{{ t('library', 'Choose another run') }}</button>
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
                <button type="button" :disabled="busy" @click="run ? issue = row : selectRun(row)">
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
              <tbody><tr v-for="[field, local, remote] in comparison" :key="field"><th scope="row">{{ field }}</th><td>{{ local || '—' }}</td><td>{{ remote || '—' }}</td></tr></tbody>
            </table>
          </div>
          <button v-if="results.rows.length > 1" type="button" :disabled="busy" @click="issue = null">{{ t('library', 'Choose another issue') }}</button>
        </template>
        <div v-if="previous.length || results.next !== null" class="comic-vine-paging">
          <button type="button" :disabled="busy || !previous.length" @click="search(previous.at(-1), previous.slice(0, -1))">{{ t('library', 'Previous') }}</button>
          <span aria-live="polite">{{ t('library', 'Page {page}', { page: previous.length + 1 }) }}</span>
          <button type="button" :disabled="busy || results.next === null" @click="search(results.next, [...previous, offset])">{{ t('library', 'Next') }}</button>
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
.comic-vine label { display: grid; }
.comic-vine th, .comic-vine td { padding: .35rem .65rem; text-align: start; overflow-wrap: anywhere; }
.comic-vine table { width: 100%; table-layout: fixed; }
</style>
