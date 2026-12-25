<script setup>
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

function tr(message) { return t('library', message) }
const props = defineProps({ initialRun: String, filters: Object, ids: Array, lockedScope: Boolean, requestToken: String })
const emit = defineEmits(['close','sync'])
const filename = ref(''), fields = ref('both'), convention = ref('literal'), placeholder = ref('')
const checked = ref(Boolean(props.ids.length)), remember = ref(false)
const history = ref([]), run = ref(null), busy = ref(false), error = ref('')
const page = ref(1), filter = ref('')
const discovery = ref(null), discovering = ref(false)
const options = { literal:t('library','Use matched issue and date'), month:t('library','Month/year'), issue:t('library','Issue/year') }
let timer, closed = false
const working = computed(() => ['previewing','applying','undoing'].includes(run.value?.status))
const displayedFilters = computed(() => Object.entries(run.value?.spec.filters || props.filters)
  .filter(([key,value]) => !['view','sort','searchScope'].includes(key) && String(value || '').length))
const labels = {
  special:t('library','Annuals, supplements and specials'), conflicting_name:t('library','Conflicting names'),
  decision:t('library','Choose a convention'), rule:t('library','Naming pattern'), number_year:t('library','Number and year'),
  previewing:t('library','Preparing preview'), review:t('library','Ready for approval'), applying:t('library','Applying changes'),
  applied:t('library','Applied'), undoing:t('library','Undo in progress'), undone:t('library','Undone'),
  ready:t('library','Ready to apply'), excluded:t('library','Excluded'), ambiguous:t('library','Ambiguous name'),
  unmatched:t('library','No naming match'), unchanged:t('library','Already matches'), manual:t('library','Manual edits preserved'),
  conflict:t('library','Existing value differs'), overlap:t('library','Rules disagree'), changed:t('library','Changed since preview'),
  unavailable:t('library','Unavailable'), left_search:t('library','Left this search'),
  publicationDate:t('library','Cover date'), printedIssue:t('library','Printed issue'), coverDateEnd:t('library','Cover date end'),
  coverDateLabel:t('library','Cover date wording'),
}
const fieldModes = { both: tr('Printed issue and cover date'), issue: labels.printedIssue, date: labels.publicationDate }
const conventionLabels = {
  literal: tr('Leave ambiguous labels for review'),
  month: tr('Month/year (11/2006 means November 2006)'),
  issue: tr('Issue/year (11/2006 means issue 11 of 2006)'),
}
const errors = {
  owned_books_only: tr('Choose books from your own library.'),
  naming_run_incomplete: tr('Finish this naming run first.'),
  'Invalid checked selection': tr('Choose the books again.'),
  'Choose a filter, filename or checked books first': tr('Choose a filter, filename or checked books first'),
  'Future rules require a search selection': tr('Future rules require a search selection'),
  'This run has already changed. Refresh the preview.': tr('This run has already changed. Refresh the preview.'),
  'No matching books': tr('No matching books'),
  'Invalid naming rule': tr('Check the naming rule and try again.'),
  'Invalid discovery group': tr('Refresh the suggested naming rules.'),
}
function ruleSummary(spec) {
  return [conventionLabels[spec.convention], fieldModes[spec.fields]].filter(Boolean).join(' · ')
}
function countSummary(counts) {
  return Object.entries(counts).filter(([key, count]) => labels[key] && count > 0)
    .map(([key, count]) => labels[key] + ' (' + count + ')').join(' · ')
}
async function request(action, extra = {}) {
  const response = await fetch(generateUrl('/apps/library/api/naming-runs'), {
    method:'POST', headers:{ 'Content-Type':'application/json', requesttoken:props.requestToken },
    body:JSON.stringify({ ...props.filters, id:run.value?.id || '', page:page.value, rowStatus:filter.value, action, ...extra }),
  })
  const data = await response.json()
  if (!response.ok) throw new Error(errors[data.error] || t('library','Could not load naming rule'))
  return data
}
async function perform(action, extra = {}) {
  if (busy.value) return
  clearTimeout(timer)
  busy.value = true
  error.value = ''
  try {
    if (action === 'list') history.value = (await request(action)).runs
    else run.value = await request(action, extra)
    if (!closed && working.value) timer = setTimeout(() => perform('advance'), 350)
  } catch (e) { error.value = e instanceof TypeError || e instanceof SyntaxError ? tr('Could not load naming rule') : e.message }
  finally { busy.value = false }
}
function reset() {
  clearTimeout(timer)
  run.value = null
  remember.value = false
  filter.value = ''
  page.value = 1
  perform('list')
}
function ruleInput() {
  return {filename:filename.value, fields:fields.value, convention:convention.value,
    placeholder:placeholder.value, ids:(props.lockedScope ? props.ids.length : checked.value) ? props.ids : null}
}
function preview(group, choice) {
  perform('preview',{rule:{...ruleInput(),group:group || '',convention:choice || convention.value}})
}
async function discover(targetPage = 1) {
  if (busy.value) return
  const rule = ruleInput()
  discovering.value = true
  busy.value = true
  error.value = ''
  try {
    const data = await request('discover',{rule,page:targetPage})
    if (JSON.stringify(rule) === JSON.stringify(ruleInput())) discovery.value = data
  } catch (e) { error.value = e instanceof TypeError || e instanceof SyntaxError ? tr('Could not load naming rule') : e.message }
  finally { busy.value = false; discovering.value = false }
}
watch([filename,fields,checked,placeholder,convention],()=>{discovery.value=null})
function showPage(n) { page.value = n; perform('show') }
function openRun(id) { page.value=1; filter.value=''; remember.value=false; perform('show',{id}) }
onMounted(() => props.initialRun ? openRun(props.initialRun) : perform('list'))
onBeforeUnmount(() => { closed=true; clearTimeout(timer) })
</script>
<template>
  <section class="library-naming">
    <button @click="emit('close')">{{ tr('Back to results') }}</button>
    <h2>{{ tr('Magazine naming rules') }}</h2>
    <slot name="scope" />
    <p v-if="displayedFilters.length"><strong>{{ tr('Search filters') }}</strong>
      <span v-for="[key,value] in displayedFilters" :key="key"> · {{ key }} = {{ value }}</span>
    </p>
    <p v-if="error" role="alert">{{ error }}</p>
    <template v-if="!run">
      <form @submit.prevent="preview()">
        <label v-if="ids.length && !lockedScope"><input type="checkbox" v-model="checked"> {{ tr('Limit to checked books') }} ({{ ids.length }})</label>
        <label>{{ tr('Filename contains') }} <input v-model="filename" maxlength="255"></label>
        <label>{{ tr('Extract') }} <select v-model="fields">
          <option v-for="(label, value) in fieldModes" :key="value" :value="value">{{ label }}</option>
        </select></label>
        <label>{{ tr('Number/year convention') }} <select v-model="convention">
          <option v-for="(label, value) in conventionLabels" :key="value" :value="value">{{ label }}</option>
        </select></label>
        <label>{{ tr('Replace this exact placeholder date (optional)') }} <input v-model="placeholder" maxlength="10"></label>
        <button type="button" class="primary" :disabled="busy" @click="discover()">{{ tr('Suggest naming rules') }}</button>
        <button :disabled="busy">{{ tr('Preview matching books') }}</button>
      </form>
      <p v-if="discovering" role="status">{{ tr('Checking indexed filenames…') }}</p>
      <section v-if="discovery" :aria-label="tr('Suggested naming rules')">
        <h3>{{ tr('Suggested naming rules') }}</h3>
        <p>{{ tr('Books in selection') }}: {{ discovery.total }} · {{ tr('Groups') }}: {{ discovery.groupCount }}</p>
        <p>{{ countSummary(discovery.counts) }}</p>
        <ol :start="(discovery.page-1)*20+1"><li v-for="g in discovery.groups" :key="g.key">
          <strong>{{ g.pattern === '.' ? labels[g.kind] : g.pattern }}</strong> · {{ g.count }}
          <p>{{ countSummary(g.counts) }}</p>
          <details><summary>{{ tr('Examples and matched text') }}</summary>
            <ul><li v-for="sample in g.samples" :key="sample.name"><bdi>{{ sample.name }}</bdi>
              <p v-if="sample.evidence.length">{{ tr('Matched text') }}: {{ sample.evidence.join(' · ') }}</p>
              <p v-for="(values,choice) in sample.alternatives" :key="choice">
                {{ options[choice] }} · <span v-for="(value,field) in values" :key="field">{{ labels[field] }}: {{ value }} </span>
              </p>
            </li></ul>
          </details>
          <button v-for="(counts,choice) in g.options" :key="choice" :disabled="busy" @click="preview(g.key,choice)">
            {{ tr('Preview') }} · {{ options[choice] }} · {{ labels.ready }} ({{ counts.ready || 0 }})
          </button>
        </li></ol>
        <button v-if="discovery.page>1" :disabled="busy" @click="discover(discovery.page-1)">{{ tr('Previous groups') }}</button>
        <button v-if="discovery.more" :disabled="busy" @click="discover(discovery.page+1)">{{ tr('Next groups') }}</button>
      </section>
      <h3 v-if="history.length">{{ tr('Previous naming rules') }}</h3>
      <ul><li v-for="entry in history" :key="entry.id"><button :disabled="busy" @click="openRun(entry.id)">
        {{ [new Date(Number(entry.created_at)*1000).toLocaleString(), labels[entry.status], ruleSummary(entry.spec), entry.spec.filename || Object.values(entry.spec.filters || {}).filter(Boolean).join(' · ') || tr('Checked books')].filter(Boolean).join(' · ') }}
      </button></li></ul>
    </template>
    <template v-else>
      <p><strong>{{ labels[run.status] }}</strong> · {{ ruleSummary(run.spec) }}
        <template v-if="run.spec.groupLabel"> · {{ run.spec.groupLabel }}</template>
        <template v-if="run.spec.filename"> · {{ tr('Filename contains') }} “{{ run.spec.filename }}”</template>
        <template v-if="run.spec.placeholder"> · {{ tr('Placeholder') }} {{ run.spec.placeholder }}</template>
      </p>
      <p>{{ countSummary(run.counts) }}</p>
      <button :disabled="busy" @click="reset">{{ tr('All naming rules') }}</button>
      <button v-if="working" :disabled="busy" @click="perform('advance')">{{ tr('Refresh progress') }}</button>
      <template v-if="run.status === 'review'">
        <label v-if="!run.spec.checked"><input type="checkbox" v-model="remember"> {{ tr('Also apply to future imports matching this search') }}</label>
        <button :disabled="busy || (!run.counts.ready && !remember)" class="primary" @click="perform('approve',{remember})">{{ tr('Approve naming rule') }} ({{ run.counts.ready || 0 }})</button>
      </template>
      <p v-if="run.enabled">{{ tr('Stopping this rule affects its entire search across matching shelves. Pending import events will ignore it. Changes already applied stay in the catalogue. Use Undo this run to review reversal separately.') }}</p>
      <button v-if="run.enabled" :disabled="busy" @click="perform('disable')">{{ tr('Stop applying to future imports') }}</button>
      <button v-if="run.status === 'applied' && run.counts.applied" :disabled="busy" @click="emit('sync',run.id)">{{ tr('Sync metadata to files') }}</button>
      <button v-if="run.status === 'applied'"  :disabled="busy" @click="perform('undo')">{{ tr('Undo this run') }}</button>
      <label>{{ tr('Review rows') }} <select v-model="filter" :disabled="busy" @change="showPage(1)">
        <option value="">{{ tr('All') }}</option>
        <option v-for="status in Object.keys(labels).filter(s=>run.counts[s] || s===filter)" :value="status" :key="status">{{ labels[status] }}</option>
      </select></label>
      <ul><li v-for="row in run.rows" :key="row.id"><bdi>{{ row.path }}</bdi> · {{ labels[row.status] }}
        <span v-for="(change,key) in row.changes" :key="key"> · {{ labels[key] }} {{ change.before || '—' }} → {{ change.after }}</span>
        <span v-if="row.evidence"> · {{ row.evidence }}</span>
        <button v-if="run.status==='review' && ['ready','excluded'].includes(row.status)" :disabled="busy"
          @click="perform(row.status==='ready'?'exclude':'include',{item:row.id})">{{ row.status==='ready'?tr('Exclude'):tr('Include') }}</button>
      </li></ul>
      <button :disabled="busy || page===1" @click="showPage(page-1)">{{ tr('Previous') }}</button>
      <button :disabled="busy || !run.more" @click="showPage(page+1)">{{ tr('Next') }}</button>
    </template>
  </section>
</template>
<style scoped>
.library-naming { max-width: 76rem; margin: 1.5rem auto; padding: 1rem; }
.library-naming form, .library-naming label { display: grid; gap: .35rem; margin: .65rem 0; justify-items: start; }
.library-naming li { margin: .45rem 0; overflow-wrap: anywhere; }
</style>
