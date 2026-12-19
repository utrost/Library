<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import FilingRenameOptions from './FilingRenameOptions.vue'

const props = defineProps({ itemIds: Array, filters: Object, lockedScope: Boolean, reviewed: {type:Array, default:()=>[]}, historyOnly: Boolean, requestToken: String })
const emit = defineEmits(['close', 'queued'])
const roots = ref([]), rootId = ref(0), path = ref(''), folders = ref([]), writable = ref(false)
const recent = ref([]), job = ref(null), createFolder = ref(false), newName = ref('')
const fileByAuthor = ref(false), authorLayout = ref('name'), renameMode = ref('')
const scope = ref(props.itemIds.length ? 'selected' : 'matching'), busy = ref(false), error = ref('')
const rules = ref({}), overrides = ref({})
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
    await api('saveRules',{rules:Object.fromEntries(Object.entries(rules.value).filter(([,id]) => id))})
    setJob(await api('reviewedPreview',{rows, rename:renameMode.value}))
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
const activeMoves = computed(() => recent.value.some(move => move.status === 'moving'))
function details({ counts }) {
  const attention = ['blocked', 'collision', 'attention', 'cleanup'].reduce((sum, state) => sum + (counts[state] || 0), 0)
  return t('library', '{completed} moved · {attention} need attention', { completed: counts.moved || 0, attention })
}
function rowLabel(state) { return labels[job.value.status === 'moving' && state === 'ready' ? 'queued' : state] }
const labels = {
  preparing:t('library','Preparing preview'), review:t('library','Review move'), queued:t('library','Queued'), moving:t('library','Moving'),
  paused:t('library','Paused'), finished:t('library','Finished'), waiting:t('library','Waiting'), ready:t('library','Ready to move'),
  already:t('library','Already here'), blocked:t('library','Needs attention'), collision:t('library','Filename conflict'),
  excluded:t('library','Excluded'), moved:t('library','Moved'), active:t('library','In progress'), attention:t('library','Needs attention'), cleanup:t('library','Source cleanup pending'),
}
const renameNotes = {
  author:t('library','Original filename kept because the author is missing.'),
  title:t('library','Original filename kept because the title is missing.'),
  year:t('library','Original filename kept because the publication year is missing.'),
  metadata:t('library','Original filename kept because the convention requires more metadata.'),
  pattern:t('library','Original filename kept because the destination convention cannot generate a filename. Choose the author, title and year convention to rename it.'),
  filename:t('library','Original filename kept because the proposed name is invalid.'),
  sidecar:t('library','Original filename kept for a standalone OPF file.'),
}
const reasons = {
  'Author required for filing': t('library','Author required for filing'),
  'Author changed after preview': t('library','Author changed after preview'),
  'Author initial folder unavailable': t('library','Author initial folder unavailable'),
  'Invalid author folder layout': t('library','Invalid author folder layout'),
  'Review decision changed': t('library','Review decision changed'),
  'Action unavailable': t('library','Action unavailable'),
  'Already here': t('library','Already here'),
  'Another move is in progress': t('library','Another move is in progress'),
  'Book or sidecar changed': t('library','Book or sidecar changed'),
  'Filename convention needs review': t('library','Filename convention needs review'),
  'Book unavailable': t('library','Book unavailable'),
  'Cannot read book': t('library','Cannot read book'),
  'Catalogue identity changed': t('library','Catalogue identity changed'),
  'Choose the nested shelf': t('library','Choose the nested shelf'),
  'Destination OPF conflict': t('library','Destination OPF conflict'),
  'Destination already exists': t('library','Destination already exists'),
  'Destination changed': t('library','Destination changed'),
  'Destination could not be claimed': t('library','Destination could not be claimed'),
  'Destination filename or OPF conflict': t('library','Destination filename or OPF conflict'),
  'File changed': t('library','File changed'),
  'File locking is required': t('library','File locking is required'),
  'File or shelf unavailable': t('library','File or shelf unavailable'),
  'Folder creation failed': t('library','Folder creation failed'),
  'Folder unavailable': t('library','Folder unavailable'),
  'Incomplete transfer': t('library','Incomplete transfer'),
  'Invalid folder name': t('library','Invalid folder name'),
  'Invalid selection': t('library','Invalid selection'),
  'Moved file changed': t('library','Moved file changed'),
  'No books selected': t('library','No books selected'),
  'No eligible books': t('library','No eligible books'),
  'Original folder changed': t('library','Original folder changed'),
  'Outside this shelf': t('library','Outside this shelf'),
  'Outside your Files': t('library','Outside your Files'),
  'Permission denied': t('library','Permission denied'),
  'Read-only destination': t('library','Read-only destination'),
  'Read-only source': t('library','Read-only source'),
  'Shared OPF needs review': t('library','Shared OPF needs review'),
  'Shelf access changed': t('library','Shelf access changed'),
  'Shelf unavailable': t('library','Shelf unavailable'),
  'Sidecars changed': t('library','Sidecars changed'),
  'Source changed': t('library','Source changed'),
  'Source cleanup pending': t('library','Source cleanup pending'),
  'Source folder changed': t('library','Source folder changed'),
  'Source unavailable before verification': t('library','Source unavailable before verification'),
  'Move would change file ownership': t('library','Move would change file ownership'),
  'Storage or catalogue operation failed': t('library','Storage or catalogue operation failed'),
  'Transfer verification failed': t('library','Transfer verification failed'),
  'Undo unavailable': t('library','Undo unavailable'),
}
function message(value) { return reasons[value] || value }
let timer, disposed = false
async function api(action, data = {}) {
  const route = action === 'matchingPreview' ? '/apps/library/api/filing-matching-preview' : '/apps/library/api/filing/' + action
  const response = await fetch(generateUrl(route), { method:'POST', headers:{ 'Content-Type':'application/json', requesttoken:props.requestToken }, body:JSON.stringify(data) })
  if (response.status === 423) return null
  const body = await response.json()
  if (!response.ok) throw Error(body.error || t('library','Could not complete the operation. Check your input and try again.'))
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
  writable.value = false; folders.value = []; newName.value = ''; createFolder.value = false
  path.value = target
  if (!root.value) return
  const result = await api('browse',{ rootId:rootId.value, path:target })
  writable.value = result.writable; folders.value = result.folders
}
function setJob(result) {
  if (result) { job.value = result; remember(result.id) }
}
function preview() {
  return run(async () => {
    const dest = { rootId:rootId.value, path:path.value, name:!fileByAuthor.value && createFolder.value ? newName.value : '',
      authorLayout:fileByAuthor.value ? authorLayout.value : '', rename:renameMode.value }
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
    const result = await api('confirm', { job:job.value.id })
    if (!result) return
    remember('')
    emit('queued', result.counts?.ready || 0, result)
  })
}
async function loadRecent() { recent.value = await api('recent') || recent.value }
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
  if (id) setJob(await api('show',{job:id}))
  if (props.historyOnly) {
    if (!job.value) await loadRecent()
  } else if (!job.value) {
    roots.value = (await api('browse')).roots
    if (props.reviewed.length) rules.value = {...await api('rules')}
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
      <button type="button" :disabled="busy" @click="run(loadRecent)">{{ t('library','Refresh') }}</button>
      <p v-if="!recent.length && !busy">{{ t('library','No moves yet.') }}</p>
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
        <p><strong>{{ t('library','Destination folder') }}</strong> <bdi>{{ path }}</bdi></p>
        <button v-if="path !== root.path" type="button" :disabled="busy" @click="run(() => browse(path.slice(0,path.lastIndexOf('/')) || '/'))">{{ t('library','Up one folder') }}</button>
        <label v-if="folders.length">{{ t('library','Open subfolder') }}
          <select :key="path" :disabled="busy" @change="run(() => browse(path.replace(/\/$/,'') + '/' + $event.target.value))">
            <option value="" disabled selected>{{ t('library','Choose a folder') }}</option>
            <option v-for="folder in folders" :key="folder" :value="folder">{{ folder }}</option>
          </select>
        </label>
        <label><input v-model="fileByAuthor" type="checkbox" :disabled="!writable || busy"> {{ t('library','File into author folders') }}</label>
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
        <FilingRenameOptions v-model="renameMode" :disabled="!writable || busy" />
        <p v-if="!writable && !busy" role="status">{{ t('library','Read-only destination') }}</p>
      </template>
      <button type="button" class="primary" :disabled="busy || !writable || (!fileByAuthor && createFolder && !newName.trim())" @click="preview">{{ t('library','Preview move') }}</button>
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
        <p v-if="row.error">{{ message(row.error) }}</p>
        <button v-if="job.status === 'review' && row.status === 'ready'" :disabled="busy" @click="control('exclude',row.id)">{{ t('library','Exclude') }}</button>
        <button v-if="job.status === 'finished' && row.status === 'moved'" :disabled="busy" @click="control('undo',row.id)">{{ t('library','Review undo') }}</button>
      </li></ul>
      </section>
      <div v-if="job.pages > 1"><button :disabled="busy || job.page <= 1" @click="control('show',0,job.page-1)">{{ t('library','Previous') }}</button> {{ job.page }} / {{ job.pages }} <button :disabled="busy || job.page >= job.pages" @click="control('show',0,job.page+1)">{{ t('library','Next') }}</button></div>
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
