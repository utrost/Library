<script setup>
import FileWriteMode from './FileWriteMode.vue'
import { useFileWriteChoice } from '../file-write-choice.js'
const { writeFiles, fileMode, explicitChoice, resetWriteChoice } = useFileWriteChoice()
import { undoConflictText } from '../undo-conflict.js'
import FieldChange from './FieldChange.vue'
import { reviewOrder } from '../review-order.js'
import OperationStatus from './OperationStatus.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import LabelHelp from './LabelHelp.vue'
const props = defineProps({ results: { type: Array, required: true }, labels: { type: Object, required: true }, context: { type: String, default: '' }, requestToken: { type: String, default: '' }, disabled: Boolean, wholeFolder:Boolean, compact:Boolean, previewFields: Boolean, externalSelection: { type: Array, default: null } })
const emit = defineEmits(['changed', 'failed', 'selection', 'choose-pattern'])
const selected = ref([]), plan = ref(null), history = ref([]), busy = ref(false), error = ref(''), message = ref(''), confirmation = ref('')
const lastReceipt = ref(null)
const supported = new Set(['printedIssue','publicationDate','coverDateEnd','coverDateLabel','author', 'title', 'subtitle', 'series', 'seriesNumber', 'genre', 'language', 'publisher', 'subject', 'year', 'isbn'])
const candidates = computed(() => props.results.filter(item => ['ready', 'conflict'].includes(item.status) && item.revision).map(item => ({ ...item, changes: item.changes.filter(change => supported.has(change.field) && ['ready', 'conflict'].includes(change.status)) })).filter(item => item.changes.length))
const key = (item, change) => `${item.id}:${change.field}`
const chosen = computed(() => candidates.value.map(item => ({ id: item.id, revision: item.revision, changes: Object.fromEntries(item.changes.filter(change => selected.value.includes(key(item, change))).map(change => [change.field, change.field === 'author' ? (change.values || [change.value]) : change.value])) })).filter(item => Object.keys(item.changes).length))
const statuses = computed(() => ({ prepared: t('library', 'Awaiting approval'), applied: t('library', 'Applied'), undone: t('library', 'Undone') }))
let generation = 0
watch(() => JSON.stringify([props.results, props.context]), () => { selected.value = props.externalSelection === null ? [] : [...props.externalSelection]; plan.value = null; confirmation.value = ''; generation++ })
watch(() => props.externalSelection, value => { if (value !== null) selected.value = [...value] }, { immediate: true, deep: true })
watch(() => JSON.stringify(selected.value), () => { if (plan.value?.status === 'prepared') plan.value = null; confirmation.value = ''; generation++ })
function setSelection(keys) {
  selected.value = keys
  if (props.previewFields) emit('selection', keys)
}
function selectEmpty() { setSelection(candidates.value.flatMap(item => item.changes.filter(change => change.status === 'ready').map(change => key(item, change)))) }
async function api(path = '', body) {
  const response = await fetch(generateUrl(`/apps/library/api/inference/batches${path}`), { credentials: 'same-origin', cache: 'no-store', method: body === undefined ? 'GET' : 'POST', headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken }, ...(body === undefined ? {} : { body: JSON.stringify(body) }) })
  const data = await response.json()
  if (!response.ok) {
    if (data.error === 'undo_conflict') {
      if (plan.value) plan.value = { ...plan.value, blocked: true }
      const book = plan.value?.entries.find(row => row.id === data.bookId)
      throw new Error(undoConflictText(book?.path || String(data.bookId), data.fields, props.labels))
    }
    if (response.status === 409) {
      if (plan.value) plan.value = { ...plan.value, blocked: true }
      throw new Error(t('library', 'This review is stale or expired. Reload the sample and review again. Undo cannot overwrite later metadata changes.'))
    }
    if (data.error === 'history_limit') throw new Error(t('library', 'Recent batch history is full. Discard unused reviews or wait for history to expire.'))
    if (response.status === 404) throw new Error(t('library', 'The batch or one of its books is no longer available.'))
    throw new Error(t('library', 'Could not save these changes. Check the selected values or use a smaller selection.'))
  }
  return data
}
const historyError = ref(false)
async function refreshHistory() {
  try {
    const data = await api()
    if (!Array.isArray(data?.batches)) throw new TypeError('Invalid batch history')
    history.value = data.batches
    historyError.value = false
  } catch {
    historyError.value = true
  }
}
async function run(action) { busy.value = true; error.value = ''; message.value = ''; try { return await action() } catch(e) { error.value = e.message; emit('failed', error.value); return null } finally { busy.value = false } }
function reloadSample() { plan.value = null; error.value = ''; confirmation.value = ''; emit('changed', 'reload') }
async function reviewSelected() {
  if (busy.value || props.disabled || !chosen.value.length) return
  const current = generation
  await run(async () => {
    const prepared = await api('', { proposals: chosen.value, context: props.context })
    if (current === generation) plan.value = prepared
    await refreshHistory()
  })
}
async function applySelected() {
  if (busy.value || props.disabled || !chosen.value.length) return
  const current = generation
  return run(async () => {
    const result = await api('', {proposals:chosen.value, context:props.context, directApply:true, writeFiles:writeFiles.value, inheritShelf:!explicitChoice.value})
    if (current === generation) await showApplied(result)
    return result
  })
}
defineExpose({ applySelected })
async function open(id) { await run(async () => { plan.value = await api(`/${id}`); confirmation.value = '' }) }
async function undoFromReceipt() {
  const id = lastReceipt.value.id
  await open(id)
  if (plan.value?.id === id && plan.value.status === 'applied') confirmation.value = id
}
async function apply() {
  if (!plan.value || props.disabled) return
  const approved = plan.value, id = approved.id
  return run(async () => {
    const result=await api('/'+id+'/apply',{writeFiles:writeFiles.value, inheritShelf:!explicitChoice.value})
    await showApplied({...approved,...result})
  })
}
async function showApplied(result) {
  plan.value=result
  lastReceipt.value={id:result.id,count:result.appliedCount ?? result.entries.length}
  message.value=writeFiles.value || !explicitChoice.value ? t('library','Applied') : t('library','Selected metadata changes were applied. Source files were not changed.')
  resetWriteChoice()
  selected.value=[]
  emit('changed',lastReceipt.value.count ? 'applied' : 'skipped')
  await refreshHistory()
}
async function undo() {
  const approved = plan.value, id = approved.id
  await run(async () => { const result = await api(`/${id}/undo`, {}); plan.value = { ...approved, ...result }; confirmation.value = ''; if (lastReceipt.value?.id === id) lastReceipt.value = null; message.value = t('library', 'The batch was undone. Previous metadata and provenance were restored.'); await refreshHistory(); emit('changed', 'undone') })
}
async function discard() { await run(async () => { await api(`/${plan.value.id}/discard`, {}); plan.value = null; await refreshHistory() }) }
onMounted(() => run(refreshHistory))
</script>
<template>
  <section v-show="!compact || selected.length || plan || lastReceipt || history.length || historyError || busy || error || message" class="library-inference-apply" :aria-label="compact && !selected.length && !plan ? t('library', 'Recent metadata batches') : t('library', 'Review and apply metadata')" :aria-busy="busy ? 'true' : 'false'">
    <FileWriteMode v-model="fileMode" :disabled="busy" />
    <h2 v-if="!previewFields && (!compact || selected.length || plan)"><LabelHelp :text="wholeFolder ? t('library','Choose fields from this page only. Existing values require individual selection. Apply and Undo operate on this reviewed batch of at most 40 books.') : t('library', 'Choose fields from this sample only. Replacements require individual selection. Authors are stored in their preview order, with exact duplicates removed.')">{{ t('library', 'Review and apply metadata') }}</LabelHelp></h2>
    <OperationStatus v-if="!compact || selected.length || plan || busy || error || message" :loading="busy" :error="error" :message="message" @retry="reloadSample" /><button v-if="plan?.blocked" class="button secondary" :disabled="busy" @click="reloadSample">{{ t('library', 'Load sample') }}</button>
    <p v-if="compact && selected.length" role="status">{{ t('library', '{count} fields selected for review.', { count: selected.length }) }}</p>
    <div v-if="compact && selected.length" class="library-inference-presets"><button class="button primary" :disabled="busy || disabled || !chosen.length || plan?.status === 'prepared'" @click="applySelected">{{ t('library', 'Apply') }} ({{ selected.length }})</button></div>
    <fieldset v-else-if="!compact && (!previewFields || plan?.status !== 'prepared')" :disabled="busy || disabled" class="library-inference-approval-fields">
      <div class="library-inference-presets"><button class="button secondary" :disabled="!candidates.some(item => item.changes.some(change => change.status === 'ready'))" @click="selectEmpty">{{ t('library', 'Select empty fields') }}</button><button class="button secondary" :disabled="!selected.length" @click="setSelection([])">{{ t('library', 'Clear selection') }}</button><button class="button primary" :disabled="!chosen.length || plan?.status === 'prepared'" @click="previewFields ? reviewSelected() : applySelected()">{{ previewFields ? t('library', 'Review selected changes') : t('library', 'Apply') }} ({{ selected.length }})</button></div>
      <div v-if="previewFields" class="library-inference-table-scroll">
        <table class="library-inference-preview">
          <thead><tr><th scope="col">{{ t('library', 'File') }}</th><th scope="col">{{ t('library', 'Proposed fields') }}</th></tr></thead>
          <tbody><tr v-for="item in results" :key="item.id">
            <th scope="row"><bdi>{{ item.path }}</bdi></th>
            <td>
              <button v-if="!item.changes.length" type="button" class="button secondary" @click="emit('choose-pattern', item.id)">{{ t('library', 'Choose a pattern') }}</button>
              <small v-if="item.ambiguous">{{ t('library', 'Several patterns match; choose one.') }}</small>
              <small v-if="item.status === 'unchanged'">{{ t('library', 'No changes') }}</small>
              <label v-for="change in reviewOrder(item.changes).filter(field => field.status !== 'unchanged')" :key="change.field" class="library-inference-checkbox">
                <input type="checkbox" :checked="selected.includes(key(item, change))" :aria-label="`${labels[change.field]}: ${change.value} · ${item.path}`"
                  @change="setSelection($event.target.checked ? [...selected, key(item, change)] : selected.filter(k => k !== key(item, change)))">
                <span><strong>{{ labels[change.field] }}</strong> · <bdi>{{ change.value }}</bdi><small v-if="change.status === 'conflict'">{{ t('library', 'Before') }}: <bdi>{{ change.before }}</bdi></small></span>
              </label>
            </td>
          </tr></tbody>
        </table>
      </div>
      <div v-else class="library-inference-approval-candidates" :class="{ 'library-inference-approval-scroll': candidates.length > 8 }" role="region" tabindex="0" :aria-label="t('library','Select metadata fields')"><details v-for="item in candidates" :key="item.id" class="library-inference-result">
        <summary>{{ item.path }}</summary>
        <label v-for="change in reviewOrder(item.changes)" :key="change.field" class="library-inference-approval-field"><input v-model="selected" type="checkbox" :value="key(item, change)" :aria-label="`${labels[change.field]}: ${item.path}`"><span><strong>{{ labels[change.field] }}</strong><FieldChange :before="change.before" :after="change.value" /></span></label>
      </details></div>
    </fieldset>
    <p v-if="lastReceipt" role="status">{{ t('library', 'Books changed: {count}', { count: lastReceipt.count }) }}
      <span v-if="plan?.skippedCount">{{ t('library','Changed or unavailable') }} · {{plan.skippedCount}}</span>
      <a v-if="plan?.fileRun" :href="generateUrl('/apps/library/')+'?fileSyncRun='+plan.fileRun">{{t('library','File write status')}}</a>
      <button type="button" :disabled="busy" @click="open(lastReceipt.id)">{{ t('library', 'View receipt') }}</button>
      <button v-if="!plan || plan.id !== lastReceipt.id" type="button" :disabled="busy" @click="undoFromReceipt">{{ t('library', 'Undo this batch') }}</button>
    </p>
    <section v-if="plan" class="library-inference-confirm" :aria-label="t('library', 'Confirmed change review')">
      <h3>{{ statuses[plan.status] }}</h3>
      <p><LabelHelp :text="t('library', 'Reviews expire after 30 minutes. Applied batches can be undone for seven days, provided their metadata, source file and access have not changed. A stale item blocks the entire batch.')">{{ t('library', 'Available until') }}</LabelHelp>: {{ new Date(plan.expiresAt * 1000).toLocaleString() }}</p>
      <div class="library-inference-confirm-entries" :class="{ 'library-inference-approval-scroll': plan.entries.length > 4 }" role="region" tabindex="0" :aria-label="t('library','Reviewed metadata changes')"><article v-for="item in plan.entries" :key="item.id"><h4 class="library-inference-path">{{ item.path }}</h4><dl><div v-for="change in reviewOrder(item.changes)" :key="change.field"><dt>{{ labels[change.field] }}</dt><dd><FieldChange :before="change.before" :after="change.after" /></dd></div></dl></article></div>
      <div class="library-inference-presets"><button v-if="plan.status === 'prepared'" class="button primary" :disabled="busy || disabled || plan.blocked" @click="apply">{{ t('library', 'Apply reviewed changes') }}</button><button v-if="plan.status !== 'applied'" class="button secondary" :disabled="busy" @click="discard">{{ t('library', 'Discard review') }}</button><button v-if="plan.status === 'applied' && !confirmation" class="button secondary" :disabled="busy || plan.blocked" @click="confirmation = plan.id">{{ t('library', 'Undo this batch') }}</button><template v-if="confirmation"><button class="button primary" :disabled="busy || plan.blocked" @click="undo">{{ t('library', 'Confirm undo') }}</button><button class="button secondary" :disabled="busy" @click="confirmation = ''">{{ t('library', 'Cancel') }}</button></template></div>
    </section>
    <p v-if="historyError" role="alert">{{ t('library', 'Could not load batch history.') }} <button type="button" :disabled="busy" @click="refreshHistory">{{ t('library', 'Retry') }}</button></p>
    <details v-if="!compact || history.length" class="library-inference-history"><summary>{{ t('library', 'Recent metadata batches') }} ({{ history.length }})</summary><ul><li v-for="batch in history" :key="batch.id"><button class="button secondary" :disabled="busy" @click="open(batch.id)">{{ new Date(Number(batch.created_at) * 1000).toLocaleString() }} · {{ statuses[batch.status] }}</button></li></ul></details>
  </section>
</template>
<style>
.library-inference-preview th, .library-inference-preview td { vertical-align: top; }
.library-inference-preview th { width: 40%; }
.library-inference-preview label { margin-block: 4px; }
.library-inference-approval-fields { border: 0; margin: 0; padding: 0; min-width: 0; }
.library-inference .library-inference-approval-field { display: flex; align-items: start; gap: 12px; margin: 12px 0; padding: 10px; border: 1px solid var(--color-border); border-radius: 8px; }
.library-inference-approval-field > span { min-width: 0; overflow-wrap: anywhere; }
.library-inference-before-after, .library-inference-approval-field small { display: block; }
.library-inference-confirm { margin-block: 16px; padding: 16px; border: 2px solid var(--color-primary-element); border-radius: 12px; }
.library-inference-confirm h3 { font-size: 18px; font-weight: bold; }
.library-inference-confirm article { margin-block: 16px; }
.library-inference-confirm article h4 { font-size: 14px; line-height: 1.5; margin-block: 8px 12px; font-weight: normal; }
.library-inference-confirm dl > div { display: grid; grid-template-columns: minmax(100px, 150px) minmax(0, 1fr); gap: 8px; margin-block: 12px; }
.library-inference .library-inference-confirm dt { font-weight: bold; width: auto; margin: 0; padding: 0; float: none; text-align: start; }
.library-inference .library-inference-confirm dd { width: auto; padding: 0; float: none; }
@media (max-width: 600px) { .library-inference-confirm dl > div { grid-template-columns: minmax(0, 1fr); gap: 4px; } }
.library-inference-confirm dd { margin: 0 0 12px; overflow-wrap: anywhere; }
.library-inference-confirm dd > * { display: block; }
.library-inference-history li { margin-block: 8px; }
.library-inference-approval-scroll { max-height:440px; overflow:auto; margin-block:12px; }
@media (max-width:600px) { .library-inference-approval-scroll { max-height:40dvh; } .library-analysis-results { max-height:32dvh; } }
</style>
