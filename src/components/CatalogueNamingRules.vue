<script setup>
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

const props = defineProps({ filters: Object, ids: Array, requestToken: String })
const emit = defineEmits(['close'])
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
async function request(action, extra = {}) {
  const response = await fetch(generateUrl('/apps/library/api/naming-runs'), {
    method:'POST', headers:{ 'Content-Type':'application/json', requesttoken:props.requestToken },
    body:JSON.stringify({ ...props.filters, id:run.value?.id || '', page:page.value, rowStatus:filter.value, action, ...extra }),
  })
  const data = await response.json()
  if (!response.ok) throw new Error(data.error || t('library','Could not load naming rule'))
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
  } catch (e) { error.value = e.message }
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
    placeholder:placeholder.value, ids:checked.value ? props.ids : null}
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
  } catch (e) { error.value = e.message }
  finally { busy.value = false; discovering.value = false }
}
watch([filename,fields,checked,placeholder,convention],()=>{discovery.value=null})
function showPage(n) { page.value = n; perform('show') }
function openRun(id) { page.value=1; filter.value=''; remember.value=false; perform('show',{id}) }
onMounted(() => perform('list'))
onBeforeUnmount(() => { closed=true; clearTimeout(timer) })
</script>
<template>
  <section class="library-naming">
    <button @click="emit('close')">{{ t('library','Back to results') }}</button>
    <h2>{{ t('library','Magazine naming rules') }}</h2>
    <p v-if="displayedFilters.length"><strong>{{ t('library','Search filters') }}</strong>
      <span v-for="[key,value] in displayedFilters" :key="key"> · {{ key }} = {{ value }}</span>
    </p>
    <p v-if="error" role="alert">{{ error }}</p>
    <template v-if="!run">
      <form @submit.prevent="preview()">
        <label v-if="ids.length"><input type="checkbox" v-model="checked"> {{ t('library','Limit to checked books') }} ({{ ids.length }})</label>
        <label>{{ t('library','Filename contains') }} <input v-model="filename" maxlength="255"></label>
        <label>{{ t('library','Extract') }} <select v-model="fields">
          <option value="both">{{ t('library','Printed issue and cover date') }}</option>
          <option value="issue">{{ labels.printedIssue }}</option><option value="date">{{ labels.publicationDate }}</option>
        </select></label>
        <label>{{ t('library','Number/year convention') }} <select v-model="convention">
          <option value="literal">{{ t('library','Leave ambiguous labels for review') }}</option>
          <option value="month">{{ t('library','Month/year (11/2006 means November 2006)') }}</option>
          <option value="issue">{{ t('library','Issue/year (11/2006 means issue 11 of 2006)') }}</option>
        </select></label>
        <label>{{ t('library','Replace this exact placeholder date (optional)') }} <input v-model="placeholder" maxlength="10"></label>
        <button type="button" class="primary" :disabled="busy" @click="discover()">{{ t('library','Suggest naming rules') }}</button>
        <button :disabled="busy">{{ t('library','Preview matching books') }}</button>
      </form>
      <p v-if="discovering" role="status">{{ t('library','Checking indexed filenames…') }}</p>
      <section v-if="discovery" :aria-label="t('library','Suggested naming rules')">
        <h3>{{ t('library','Suggested naming rules') }}</h3>
        <p>{{ t('library','Books in selection') }}: {{ discovery.total }} · {{ t('library','Groups') }}: {{ discovery.groupCount }}</p>
        <p><span v-for="(n,status) in discovery.counts" :key="status">{{ labels[status] }} ({{ n }}) · </span></p>
        <ol :start="(discovery.page-1)*20+1"><li v-for="g in discovery.groups" :key="g.key">
          <strong>{{ g.pattern === '.' ? labels[g.kind] : g.pattern }}</strong> · {{ g.count }}
          <p><span v-for="(n,status) in g.counts" :key="status">{{ labels[status] }} ({{ n }}) · </span></p>
          <details><summary>{{ t('library','Examples and matched text') }}</summary>
            <ul><li v-for="sample in g.samples" :key="sample.name"><bdi>{{ sample.name }}</bdi>
              <p v-if="sample.evidence.length">{{ t('library','Matched text') }}: {{ sample.evidence.join(' · ') }}</p>
              <p v-for="(values,choice) in sample.alternatives" :key="choice">
                {{ options[choice] }} · <span v-for="(value,field) in values" :key="field">{{ labels[field] }}: {{ value }} </span>
              </p>
            </li></ul>
          </details>
          <button v-for="(counts,choice) in g.options" :key="choice" :disabled="busy" @click="preview(g.key,choice)">
            {{ t('library','Preview') }} · {{ options[choice] }} · {{ labels.ready }} ({{ counts.ready || 0 }})
          </button>
        </li></ol>
        <button v-if="discovery.page>1" :disabled="busy" @click="discover(discovery.page-1)">{{ t('library','Previous groups') }}</button>
        <button v-if="discovery.more" :disabled="busy" @click="discover(discovery.page+1)">{{ t('library','Next groups') }}</button>
      </section>
      <h3 v-if="history.length">{{ t('library','Previous naming rules') }}</h3>
      <ul><li v-for="entry in history" :key="entry.id"><button :disabled="busy" @click="openRun(entry.id)">
        {{ new Date(Number(entry.created_at)*1000).toLocaleString() }} · {{ labels[entry.status] }} · {{ entry.spec.filename || Object.values(entry.spec.filters).join(' · ') || t('library','Checked books') }}
      </button></li></ul>
    </template>
    <template v-else>
      <p><strong>{{ labels[run.status] }}</strong> · {{ run.spec.convention }} · {{ run.spec.fields }}
        <template v-if="run.spec.groupLabel"> · {{ run.spec.groupLabel }}</template>\n        <template v-if="run.spec.filename"> · {{ t('library','Filename contains') }} “{{ run.spec.filename }}”</template>
        <template v-if="run.spec.placeholder"> · {{ t('library','Placeholder') }} {{ run.spec.placeholder }}</template>
      </p>
      <p><span v-for="(count,status) in run.counts" :key="status"><template v-if="status!=='seed'">{{ labels[status] }} ({{ count }}) · </template></span></p>
      <button :disabled="busy" @click="reset">{{ t('library','All naming rules') }}</button>
      <button v-if="working" :disabled="busy" @click="perform('advance')">{{ t('library','Refresh progress') }}</button>
      <template v-if="run.status === 'review'">
        <label v-if="!run.spec.checked"><input type="checkbox" v-model="remember"> {{ t('library','Also apply to future imports matching this search') }}</label>
        <button :disabled="busy || (!run.counts.ready && !remember)" class="primary" @click="perform('approve',{remember})">{{ t('library','Approve naming rule') }} ({{ run.counts.ready || 0 }})</button>
      </template>
      <button v-if="run.enabled" :disabled="busy" @click="perform('disable')">{{ t('library','Stop applying to future imports') }}</button>
      <button v-if="run.status === 'applied'" :disabled="busy" @click="perform('undo')">{{ t('library','Undo this run') }}</button>
      <label>{{ t('library','Review rows') }} <select v-model="filter" :disabled="busy" @change="showPage(1)">
        <option value="">{{ t('library','All') }}</option>
        <option v-for="status in Object.keys(labels).filter(s=>run.counts[s] || s===filter)" :value="status" :key="status">{{ labels[status] }}</option>
      </select></label>
      <ul><li v-for="row in run.rows" :key="row.id"><bdi>{{ row.path }}</bdi> · {{ labels[row.status] }}
        <span v-for="(change,key) in row.changes" :key="key"> · {{ labels[key] }} {{ change.before || '—' }} → {{ change.after }}</span>
        <span v-if="row.evidence"> · {{ row.evidence }}</span>
        <button v-if="run.status==='review' && ['ready','excluded'].includes(row.status)" :disabled="busy"
          @click="perform(row.status==='ready'?'exclude':'include',{item:row.id})">{{ row.status==='ready'?t('library','Exclude'):t('library','Include') }}</button>
      </li></ul>
      <button :disabled="busy || page===1" @click="showPage(page-1)">{{ t('library','Previous') }}</button>
      <button :disabled="busy || !run.more" @click="showPage(page+1)">{{ t('library','Next') }}</button>
    </template>
  </section>
</template>
<style scoped>
.library-naming { max-width: 76rem; margin: 1.5rem auto; padding: 1rem; }
.library-naming form, .library-naming label { display: grid; gap: .35rem; margin: .65rem 0; justify-items: start; }
.library-naming li { margin: .45rem 0; overflow-wrap: anywhere; }
</style>
