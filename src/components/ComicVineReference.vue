<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'

const props = defineProps({ item: Object, options: Object, requestToken: String })
const localSeries = computed(() => props.item.canonicalSeries?.[0]?.name || props.item.series || props.item.publication || '')
const localNumber = computed(() => props.item.printedIssue || props.item.canonicalSeries?.[0]?.part || props.item.seriesNumber || '')
const series = ref(localSeries.value), number = ref(String(localNumber.value))
const open = ref(false), run = ref(null), issue = ref(null), results = ref(null), error = ref(''), busy = ref(false)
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
onBeforeUnmount(reset)
function toggle() {
  reset()
  run.value = null
  open.value = !open.value
}
function clearRun() {
  reset()
  run.value = null
}
function changeRun() {
  clearRun()
  search()
}
async function search(at = 0, history = []) {
  reset()
  busy.value = true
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
    if (run.value && data.rows.length === 1 && data.next === null && at === 0) issue.value = data.rows[0]
  } catch {
    if (!controller.signal.aborted) error.value = t('library', 'Comic Vine is unavailable.')
  } finally {
    if (!controller.signal.aborted) busy.value = false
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
  <section class="library-full-details-card comic-vine">
    <button type="button" :aria-expanded="open" @click="toggle">{{ t('library', 'Look up on Comic Vine') }}</button>
    <div v-if="open">
      <p>{{ t('library', 'For non-commercial use. A search sends the series name or the selected run and issue number to Comic Vine.') }}</p>
      <a v-if="!options.configured" :href="options.settings">{{ t('library', 'Add your Comic Vine key in personal settings.') }}</a>
      <template v-else>
        <form @submit.prevent="search()">
          <label>{{ t('library', 'Series') }}<input v-model="series" maxlength="200" required @input="clearRun"></label>
          <label>{{ t('library', 'Issue number') }}<input v-model="number" maxlength="64" :required="!!run" @input="run && reset()"></label>
          <button type="submit" :disabled="busy || !series.trim() || (!!run && !number.trim())">{{ run ? t('library', 'Find issue') : t('library', 'Find series') }}</button>
          <button v-if="run" type="button" @click="changeRun">{{ t('library', 'Choose another run') }}</button>
        </form>
        <p v-if="run"><a :href="run.url" target="_blank" rel="noreferrer">{{ run.name }} · {{ run.year || '—' }} · {{ run.publisher || '—' }}</a></p>
        <p v-if="busy" role="status">{{ t('library', 'Searching…') }}</p>
        <p v-if="error" role="alert">{{ error }} <a :href="options.settings">{{ t('library', 'Personal settings') }}</a></p>
        <template v-if="results">
          <p v-if="!results.rows.length" role="status">{{ t('library', 'No matching results on this page.') }}</p>
          <template v-else-if="!issue">
            <p>{{ run ? t('library', 'Choose an issue to compare.') : t('library', 'Choose a series run.') }}</p>
            <ul><li v-for="row in results.rows" :key="row.id">
              <button type="button" @click="run ? issue = row : selectRun(row)">{{ row.name || t('library', 'Unnamed issue') }} · {{ run ? row.number : row.year || '—' }} · {{ run ? row.coverDate || '—' : row.publisher || '—' }}</button>
              <a :href="row.url" target="_blank" rel="noreferrer">{{ t('library', 'View on Comic Vine') }} #{{ row.id }}</a>
            </li></ul>
          </template>
          <template v-if="issue">
            <table><thead><tr><th>{{ t('library', 'Field') }}</th><th>{{ t('library', 'Local record') }}</th><th><a :href="issue.url" target="_blank" rel="noreferrer">{{ t('library', 'View on Comic Vine') }} #{{ issue.id }}</a></th></tr></thead>
              <tbody><tr v-for="[field, local, remote] in comparison" :key="field"><th scope="row">{{ field }}</th><td>{{ local || '—' }}</td><td>{{ remote || '—' }}</td></tr></tbody>
            </table>
            <button v-if="results.rows.length > 1" type="button" @click="issue = null">{{ t('library', 'Choose another issue') }}</button>
          </template>
          <button v-if="previous.length" type="button" @click="search(previous.at(-1), previous.slice(0, -1))">{{ t('library', 'Previous') }}</button>
          <button v-if="results.next !== null" type="button" @click="search(results.next, [...previous, offset])">{{ t('library', 'Next') }}</button>
        </template>
      </template>
    </div>
  </section>
</template>

<style scoped>
.comic-vine form, .comic-vine li { display: flex; flex-wrap: wrap; align-items: end; gap: .5rem; }
.comic-vine label { display: grid; }
.comic-vine th, .comic-vine td { padding: .35rem .65rem; text-align: start; overflow-wrap: anywhere; }
.comic-vine table { width: 100%; table-layout: fixed; }
</style>
