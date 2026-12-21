<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { labels, renameNotes, message } from '../filing-messages.js'
import FilingRenameOptions from './FilingRenameOptions.vue'

const props = defineProps({ itemIds: Array, filters: Object, lockedScope: Boolean, reviewed: {type:Array, default:()=>[]}, historyOnly: Boolean, requestToken: String })
const emit = defineEmits(['close', 'queued'])
const convention = ref(null)
const roots = ref([]), rootId = ref(0), path = ref(''), folders = ref([]), writable = ref(false)
const recent = ref(null), job = ref(null), createFolder = ref(false), newName = ref('')
const fileByAuthor = ref(false), authorLayout = ref('name'), renameMode = ref('')
const scope = ref(props.itemIds.length ? 'selected' : 'matching'), busy = ref(false), error = ref('')
const rules = ref({}), overrides = ref({})
const originalRules = ref({}), rememberRules = ref(false)
const genreChoices = computed(() => [...new Map(props.reviewed.flatMap(row => (row.genres || []).map(genre => [genre.id, genre]))).values()])
function target(row) {
  const assigned = overrides.value[row.id]
  if (assigned !== undefined) return assigned
  const matches = [...new Set((row.genres || []).map(genre => rules.value[genre.id]).filter(Boolean))]
  return matches.length === 1 ? matches[0] : 0
}
const groups = computed(() => {
  const values = new Map()
  for (const row of props.reviewed) {
    const id = target(row)
    if (!values.has(id)) values.set(id, [])
    values.get(id).push(row)
  }
  return [...values.entries()]
})
function previewReviewed() {
  return run(async () => {
    const rows = props.reviewed.filter(row => target(row)).map(row => ({id:row.id, decision:row.decisionId, target:target(row)}))
    const changes = Object.fromEntries(genreChoices.value.filter(({id}) => (rules.value[id] || 0) !== (originalRules.value[id] || 0)).map(({id}) => [id, rules.value[id] || 0]))
    rememberRules.value = false
    setJob(await api('reviewedPreview',{rows, rename:renameMode.value, rules:changes}))
  })
}
const destinationsOnPage = computed(() => {
  const values = new Map()
  for (const row of job.value?.rows || []) {
    const destination = row.destination || ''
    if (!values.has(destination)) values.set(destination, [])
    values.get(destination).push(row)
  }
  return [...values.entries()]
})
const root = computed(() => roots.value.find(r => r.id === rootId.value))
const moving = computed(() => ['preparing','moving'].includes(job.value?.status))
const ready = computed(() => job.value?.counts.ready || 0)
const activeMoves = computed(() => recent.value?.some(move => move.status === 'moving'))
function details({ counts }) {
  const attention = ['blocked', 'collision', 'attention', 'cleanup'].reduce((sum, state) => sum + (counts[state] || 0), 0)
  return t('library', '{completed} moved · {attention} need attention', { completed: counts.moved || 0, attention })
}
function rowLabel(state) { return labels[job.value.status === 'moving' && state === 'ready' ? 'queued' : state] }
let timer, disposed = false
async function api(action, data = {}) {
  const route = action === 'matchingPreview' ? '/apps/library/api/filing-matching-preview' : '/apps/library/api/filing/' + action
  let response, body
  try {
    response = await fetch(generateUrl(route), { method:'POST', headers:{ 'Content-Type':'application/json', requesttoken:props.requestToken }, body:JSON.stringify(data) })
    if (response.status === 423) return null
    body = await response.json()
  } catch {
    throw Error(t('library', 'Nextcloud could not return the move information. Refresh to try again.'))
  }
  if (!response.ok) throw Error(typeof body?.error === 'string' ? body.error : t('library','Could not complete the operation. Check your input and try again.'))
  return body
}
function remember(id) {
  const url = new URL(location.href)
  if (id) url.searchParams.set('filing',id)
  else url.searchParams.delete('filing')
  history.replaceState(history.state,'',url)
}
function schedule() {
  clearTimeout(timer)
  if (!disposed && moving.value && !error.value) {
    const preparing = job.value.status === 'preparing'
    timer = setTimeout(() => control(preparing ? 'advance' : 'show'), preparing ? 650 : 1800)
  } else if (!disposed && props.historyOnly && !job.value && activeMoves.value && !error.value) {
    timer = setTimeout(() => run(loadRecent), 2500)
  }
}
async function run(work) {
  if (busy.value) return
  busy.value = true; error.value = ''
  try { await work() } catch (e) { error.value = message(e.message) }
  finally { busy.value = false; schedule() }
}
async function browse(target) {
  convention.value = null
  writable.value = false; folders.value = []; newName.value = ''; createFolder.value = false
  path.value = target
  if (!root.value) return
  const result = await api('browse',{ rootId:rootId.value, path:target })
  if (target !== path.value) return
  convention.value = result.convention || null
  writable.value = result.writable; folders.value = result.folders
}
function setJob(result) {
  if (result) { job.value = result; remember(result.id) }
}
function preview() {
  return run(async () => {
    const dest = { rootId:rootId.value, path:path.value, name:!fileByAuthor.value && createFolder.value ? newName.value : '',
      authorLayout:fileByAuthor.value ? authorLayout.value : '', rename:renameMode.value }
    if (convention.value) Object.assign(dest, {name:'', authorLayout:'', rename:'', convention:convention.value.stamp})
    const result = scope.value === 'selected'
      ? await api('preview',{ ...dest, ids:props.itemIds })
      : await api('matchingPreview',{ ...props.filters, ...dest })
    setJob(result)
  })
}
function control(action,item=0,page=job.value?.page || 1) {
  return run(async () => setJob(await api(action,{job:job.value.id,item,page})))
}
function confirmMove() {
  return run(async () => {
    const result = await api('confirm', { job:job.value.id, rememberRules:rememberRules.value })
    if (!result) return
    rememberRules.value = false
    remember('')
    emit('queued', result.counts?.ready || 0, result)
  })
}
async function loadRecent() {
  const result = await api('recent')
  if (!Array.isArray(result)) throw Error(t('library', 'Nextcloud could not return the move information. Refresh to try again.'))
  recent.value = result
}
async function loadMoves() {
  const id = new URL(location.href).searchParams.get('filing')
  if (!id) return loadRecent()
  const result = await api('show',{job:id})
  if (!result?.id) throw Error(t('library', 'Nextcloud could not return the move information. Refresh to try again.'))
  setJob(result)
}
function showMoves() {
  job.value = null
  remember('')
  run(loadRecent)
}
function close() {
  const counts=job.value?.counts || {}
  remember('')
  emit('close',Boolean(counts.moved || counts.active || counts.attention || counts.cleanup))
}
onMounted(() => run(async () => {
  const id = new URL(location.href).searchParams.get('filing')
  if (id || props.historyOnly) await loadMoves()
  else {
    roots.value = (await api('browse')).roots
    if (props.reviewed.length) {
      originalRules.value = await api('rules')
      rules.value = {...originalRules.value}
    }
  }
}))
onBeforeUnmount(() => { disposed = true; clearTimeout(timer) })
</script>
<template>
  <main class="filing">
    <button type="button" @click="close">{{ t('library','Back to catalogue') }}</button>
    <h2>{{ historyOnly ? t('library','Moves') : t('library','Move to shelf or folder') }}</h2>
    <slot name="scope" />
    <p v-if="error" role="alert">{{ error }}</p>
    <section v-if="!job && historyOnly" aria-live="polite">
      <button type="button" :disabled="busy" @click="run(loadMoves)">{{ t('library','Refresh') }}</button>
      <p v-if="recent?.length === 0 && !busy && !error">{{ t('library','No moves yet.') }}</p>
      <ul class="filing-rows"><li v-for="move in recent" :key="move.id">
        <button type="button" @click="run(async () => setJob(await api('show',{job:move.id})))">
          {{ labels[move.state] }} · <bdi>{{ move.destination || new Date(move.created_at*1000).toLocaleString() }}</bdi>
        </button>
        <p>{{ details(move) }}</p>
      </li></ul>
    </section>
    <section v-else-if="!job && reviewed.length">
      <h3>{{ t('library','File reviewed books shown') }}</h3>
      <fieldset v-if="genreChoices.length"><legend>{{ t('library','Destination shelf by genre') }}</legend>
        <label v-for="genre in genreChoices" :key="genre.id">{{ genre.name || genre.label }}
          <select v-model="rules[genre.id]"><option :value="0">{{ t('library','Choose a shelf') }}</option><option v-for="shelf in roots" :key="shelf.id" :value="Number(shelf.id)">{{ shelf.label || shelf.path }}</option></select>
        </label>
      </fieldset>
      <section v-for="[id, books] in groups" :key="id"><h4>{{ roots.find(shelf => Number(shelf.id) === id)?.label || roots.find(shelf => Number(shelf.id) === id)?.path || t('library','Choose a shelf') }} ({{ books.length }})</h4>
        <label>{{ t('library','Move entire group to') }} <select :value="id" @change="books.forEach(row => overrides[row.id] = Number($event.target.value))"><option :value="0">{{ t('library','Keep in Intake') }}</option><option v-for="shelf in roots" :key="shelf.id" :value="shelf.id">{{ shelf.label || shelf.path }}</option></select></label>
        <label v-for="row in books" :key="row.id">{{ row.title }} <select :value="id" @change="overrides[row.id] = Number($event.target.value)"><option :value="0">{{ t('library','Keep in Intake') }}</option><option v-for="shelf in roots" :key="shelf.id" :value="shelf.id">{{ shelf.label || shelf.path }}</option></select></label>
      </section>
      <FilingRenameOptions v-model="renameMode" :disabled="busy" />
      <button type="button" :disabled="busy || !reviewed.some(row => target(row))" @click="previewReviewed">{{ t('library','Preview move') }}</button>
    </section>
    <template v-else-if="!job">
      <label v-if="!lockedScope">{{ t('library','Books to move') }}
        <select v-model="scope" :disabled="busy">
          <option v-if="itemIds.length" value="selected">{{ t('library','Selected books ({count})',{count:itemIds.length}) }}</option>
          <option value="matching">{{ t('library','All books matching this search') }}</option>
        </select>
      </label>
      <label>{{ t('library','Destination shelf') }}
        <select v-model="rootId" :disabled="busy" @change="run(() => browse(root?.path || ''))">
          <option :value="0">{{ t('library','Choose a shelf') }}</option>
          <option v-for="r in roots" :key="r.id" :value="r.id">{{ r.label || r.path }}</option>
        </select>
      </label>
      <template v-if="root">
        <p v-if="convention"><strong>{{ convention.name }}</strong></p>
        <template v-if="!convention || convention.keepFolder"><p><strong>{{ t('library','Destination folder') }}</strong> <bdi>{{ path }}</bdi></p>
        <button v-if="path !== root.path" type="button" :disabled="busy" @click="run(() => browse(path.slice(0,path.lastIndexOf('/')) || '/'))">{{ t('library','Up one folder') }}</button>
        <label v-if="folders.length">{{ t('library','Open subfolder') }}
          <select :key="path" :disabled="busy" @change="run(() => browse(path.replace(/\/$/,'') + '/' + $event.target.value))">
            <option value="" disabled selected>{{ t('library','Choose a folder') }}</option>
            <option v-for="folder in folders" :key="folder" :value="folder">{{ folder }}</option>
          </select>
        </label>
        </template><template v-if="!convention"><label><input v-model="fileByAuthor" type="checkbox" :disabled="!writable || busy"> {{ t('library','File into author folders') }}</label>
        <template v-if="fileByAuthor">
          <label>{{ t('library','Author folder layout') }}
            <select v-model="authorLayout" :disabled="busy">
              <option value="name">{{ t('library','Author name') }}</option>
              <option value="initial">{{ t('library','Initial / Surname, Given name') }}</option>
            </select>
          </label>
          <small>{{ t('library','Uses each book’s first author. The initial layout uses existing letter folders.') }}</small>
        </template>
        <template v-else>
          <label><input v-model="createFolder" type="checkbox" :disabled="!writable || busy"> {{ t('library','New folder') }}</label>
          <label v-if="createFolder">{{ t('library','New folder name') }} <input v-model="newName" :disabled="busy"></label>
        </template>
        <FilingRenameOptions v-model="renameMode" :disabled="!writable || busy" /></template>
        <p v-if="!writable && !busy" role="status">{{ t('library','Read-only destination') }}</p>
      </template>
      <button type="button" class="primary" :disabled="busy || !writable || (!fileByAuthor && createFolder && !newName.trim())" @click="preview">{{ convention ? t('library','Move') : t('library','Preview move') }}</button>
    </template>
    <template v-else>
      <button v-if="historyOnly" type="button" :disabled="busy" @click="showMoves">{{ t('library','Back to moves') }}</button>
      <h3>{{ labels[job.state || job.status] }}</h3>
      <p v-if="job.destination"><strong>{{ t('library','Destination folder') }}</strong> <bdi>{{ job.destination }}</bdi></p>
      <p v-if="job.newFolder && ['review','preparing'].includes(job.status)">{{ t('library','Confirming this move creates the new folder.') }}</p>
      <p v-if="job.status === 'review'">{{ t('library','People with access to the destination folder or shelf can gain access. Source-folder access may end. Across mounts, Files links and external reading progress may change.') }}</p>
      <p role="status"><span v-for="(count,state) in job.counts" :key="state">{{ rowLabel(state) }} ({{ count }}) </span></p>
      <p v-if="job.error" role="alert">{{ message(job.error) }}</p>
      <section v-for="[destination, rows] in destinationsOnPage" :key="destination">
      <h4 v-if="destination">{{ destination }}</h4>
      <p v-if="job.status === 'review' && rows.some(row => row.newFolder && row.status === 'ready')">{{ t('library','Confirming this move creates the new folder.') }}</p>
      <ul class="filing-rows"><li v-for="row in rows" :key="row.id">
        <strong>{{ row.title || '#' + row.id }}</strong> · {{ rowLabel(row.status) }}
        <p v-if="row.source"><bdi>{{ row.source }}</bdi> → <bdi>{{ row.target }}</bdi></p>
        <p v-if="renameNotes[row.renameSkipped]">{{ renameNotes[row.renameSkipped] }}</p>
        <p v-if="row.opf">{{ t('library','Companion OPF') }} · <bdi>{{ row.opf }}</bdi></p>
        <span v-if="row.crossMount">{{ t('library','Across storage mounts') }}</span>
        <p v-if="row.gains?.length">{{ t('library','Destination shelf recipients') }} ({{ row.gains.length }}): {{ row.gains.join(', ') }}</p>
        <p v-if="row.losses?.length">{{ t('library','Source shelf recipients losing shelf access') }}: {{ row.losses.join(', ') }}</p>
        <p v-if="row.staging?.length">{{ t('library','Unverified temporary files to inspect') }}: {{ row.staging.join(', ') }}</p>
        <p v-if="row.status === 'attention' && row.atDestination && !row.linked">{{ t('library','The book file reached the destination. Catalogue or sidecar work is pending.') }}</p>
        <p v-if="row.error && !(row.renameSkipped && row.error === 'Filename convention needs review')">{{ message(row.error) }}</p>
        <button v-if="row.canPreviewStandardName" type="button" :disabled="busy" @click="control('previewStandardName', row.id)">{{ t('library', 'Preview Surname, Given name - Title (Year)') }}</button>
        <button v-if="job.status === 'review' && row.status === 'ready'" :disabled="busy" @click="control('exclude',row.id)">{{ t('library','Exclude') }}</button>
        <button v-if="job.status === 'finished' && row.status === 'moved'" :disabled="busy" @click="control('undo',row.id)">{{ t('library','Review undo') }}</button>
      </li></ul>
      </section>
      <div v-if="job.pages > 1"><button :disabled="busy || job.page <= 1" @click="control('show',0,job.page-1)">{{ t('library','Previous') }}</button> {{ job.page }} / {{ job.pages }} <button :disabled="busy || job.page >= job.pages" @click="control('show',0,job.page+1)">{{ t('library','Next') }}</button></div>
      <label v-if="job.status === 'review' && job.hasGenreChanges"><input v-model="rememberRules" type="checkbox"> {{ t('library', 'Remember these genre destinations') }}</label>
      <button v-if="job.status === 'review'" class="primary" :disabled="busy || !ready" @click="confirmMove">{{ t('library','Queue move') }}</button>
      <button v-if="['preparing','review','moving','paused'].includes(job.status)" :disabled="busy" @click="control('cancel')">{{ t('library','Cancel') }}</button>
      <button v-if="job.status === 'paused' || (job.status === 'finished' && (job.counts.attention || job.counts.cleanup))" :disabled="busy" @click="control('retry')">{{ t('library','Retry') }}</button>
      <button v-if="error" :disabled="busy" @click="control('show')">{{ t('library','Refresh') }}</button>
    </template>
  </main>
</template>
<style scoped>
.filing { max-width: 62rem; padding: 1rem; overflow-wrap: anywhere; }
.filing label { display: block; margin-block: .75rem; }
.filing select,.filing input { max-width: 100%; }
.filing-rows { padding: 0; list-style: none; }
.filing-rows li { padding-block: .5rem; border-bottom: 1px solid var(--color-border); }
.filing p { margin-block: .4rem; }
</style>
