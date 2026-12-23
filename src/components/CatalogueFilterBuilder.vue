<script setup>
import { computed, inject, nextTick, onBeforeUnmount, provide, reactive, ref, useId, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { pickerIndex } from '../picker-keyboard.js'
import { fields, operators, labels, choices as choiceLabels } from '../catalogue-rules.js'

const props = defineProps({ group: { type: Object, required: true }, choices: Object, suggest: Function, scope: String, path: { type: Array, default: () => [] } })
const emit = defineEmits(['apply'])
const root = ref(null)
const addButton = ref(null)
const uid = useId()
const rows = ref([])
const match = ref('all')
const message = ref('')
const retryGroup = ref(null)
// Include uncommitted rows in the same budget as applied groups and rules.
const sizes = inject('catalogueFilterSizes', null) ?? reactive(new Map())
provide('catalogueFilterSizes', sizes)
watch(() => rows.value.length, size => sizes.set(uid,size), { immediate:true, flush:'sync' })
onBeforeUnmount(() => sizes.delete(uid))
const full = computed(() => [...sizes.values()].reduce((total,size) => total + size, 0) >= 32)
let nextId = 0
let submitted = ''
const emptyOps = ['yes','no','missing','present','blankCredit']
const multiple = ['any','all','none']
const requests = new Map()
function cancelLookup(row) {
  if (row.group) return
  requests.get(row.id)?.abort()
  requests.delete(row.id)
  row.pending++
  row.suggestions = []
  row.index = -1
  row.lookupStatus = ''
}
function cancelLookups() {
  rows.value.forEach(cancelLookup)
}
onBeforeUnmount(cancelLookups)
watch(() => props.scope, cancelLookups)
function entry(rule) {
  if (rule?.rows) return { id: ++nextId, group:rule, applied:rule.rows.length ? rule : null }
  return { id: ++nextId, applied: rule, editing: !rule, field: rule?.field || '', op: rule?.op || 'exact',
    values: [...(rule?.values?.length ? rule.values : [''])], search: '', label: rule?.label || '', unit: 1, suggestions: [], pending: 0, index: -1, input: 0, lookupStatus: '', minimum: 0 }
}
watch(() => JSON.stringify(props.group), encoded => {
  if (encoded !== submitted) {
    cancelLookups()
    rows.value = props.group.rows.map(entry)
    match.value = props.group.match
    message.value = ''
    retryGroup.value = null
  }
  submitted = ''
}, { immediate: true })
const active = computed(() => rows.value.filter(r => r.applied))
const drafts = computed(() => rows.value.filter(row => row.editing && row.field))
function publish() {
  retryGroup.value = null
  const group = { match: match.value, rows: active.value.map(r => r.applied) }
  submitted = JSON.stringify(group)
  const attempted = submitted
  emit('apply', group, () => {
    if (submitted !== attempted) return
    submitted = ''
    cancelLookups()
    if ([...group.rows,...props.group.rows].some(row => row.rows)) {
      rows.value = props.group.rows.map(entry)
      retryGroup.value = group
    } else {
      const retry = group.rows.filter(rule => !props.group.rows.some(saved => JSON.stringify(saved) === JSON.stringify(rule)))
      rows.value = [...props.group.rows.map(entry), ...retry.map(rule => ({ ...entry(rule), applied:null, editing:true }))]
    }
    match.value = props.group.match
  })
}
function retryGrouping() {
  rows.value = retryGroup.value.rows.map(entry)
  match.value = retryGroup.value.match
  publish()
}
function rowPath(row) {
  return [...props.path, active.value.indexOf(row)]
}
function updateGroup(row, group) {
  const previous = row.applied
  row.group = group
  row.applied = group.rows.length ? group : null
  if (previous || row.applied) publish()
}
function addGroup() {
  const row = entry({ match:'any', rows:[] })
  rows.value.push(row)
  focusRow(row,'select')
}
function focusRow(row, selector) {
  nextTick(() => root.value?.querySelector(':scope > [data-row="' + row.id + '"]')?.querySelector(selector)?.focus())
}
function add() {
  const row = entry(null)
  rows.value.push(row)
  focusRow(row, 'input')
}
function remove(row) {
  cancelLookup(row)
  const index = rows.value.indexOf(row)
  rows.value.splice(index, 1)
  if (row.applied) publish()
  const next = rows.value[index] || rows.value[index - 1]
  if (next) focusRow(next, 'button,input,select')
  else nextTick(() => addButton.value?.focus())
}
function edit(row) {
  row.editing = true
  focusRow(row, 'select')
}
function resetValues(row) {
  row.values = row.op === 'between' ? ['', ''] : ['']
  cancelLookup(row)
}
function selectField(row) {
  row.op = operators[fields[row.field][1]][0]
  row.search = ''
  row.label = ''
  row.unit = 1
  resetValues(row)
}
function availableOps(row) {
  const standard = row.field === 'subject' ? [...operators.names,'topic'] : operators[fields[row.field][1]]
  return row.applied?.field === row.field && !standard.includes(row.applied.op) ? [row.applied.op, ...standard] : standard
}
function changeOp(row) {
  resetValues(row)
  if (emptyOps.includes(row.op)) apply(row)
}
function validatedRule(row) {
  if (!row.field) return
  const values = emptyOps.includes(row.op) ? [] : row.values.map(v => String(v).trim())
  if (values.some(v => !v)) { message.value = t('library','Enter a value for this filter.'); return }
  if (row.field === 'fileSize' && values.length) {
    for (let i=0;i<values.length;i++) {
      const bytes = Number(values[i]) * row.unit
      if (!Number.isSafeInteger(bytes) || bytes < 0 || bytes >= 1e15) { message.value = t('library','Enter a valid file size.'); return }
      values[i] = String(bytes)
    }
  }
  if (row.field === 'year' && row.op !== 'legacy' && values.some(v => !/^\d{4}$/.test(v))) {
    message.value = t('library','Enter a four-digit year.'); return
  }
  if (row.op === 'between' && (row.field === 'fileSize' ? Number(values[0]) > Number(values[1]) : values[0] > values[1])) {
    message.value = t('library','The lower bound must come first.'); return
  }
  const rule = { field: row.field, op: row.op, values }
  if (row.op === 'identity' && row.label) rule.label = row.label
  return rule
}
function commitDraft(row, rule) {
  row.applied = rule
  cancelLookup(row)
  row.unit = 1
  row.values = rule.values.length ? [...rule.values] : ['']
  row.editing = false
  message.value = ''
}
function applyDrafts() {
  const pending = drafts.value.map(row => [row,validatedRule(row)])
  if (pending.some(([,rule]) => !rule)) return
  pending.forEach(([row,rule]) => commitDraft(row,rule))
  publish()
}
function apply(row) {
  const rule = validatedRule(row)
  if (!rule) return
  commitDraft(row,rule)
  publish()
  focusRow(row, 'button')
}
function cancel(row) {
  if (!row.applied) return remove(row)
  cancelLookup(row)
  Object.assign(row, entry(row.applied), { id: row.id, pending: row.pending })
  focusRow(row, 'button')
}
function fieldChoices(row) {
  const term = row.search.trim().toLocaleLowerCase()
  return Object.entries(fields).filter(([key,[label]]) => key === row.field || t('library',label).toLocaleLowerCase().includes(term))
}
function displayValue(field, value) {
  if (choiceLabels[field]?.[value]) return t('library',choiceLabels[field][value])
  return field === 'format' ? value.toUpperCase() : value
}
function summary(rule) {
  return [t('library', fields[rule.field][0]), t('library',labels[rule.op]), rule.label || rule.values.map(value => displayValue(rule.field,value)).join(', '), rule.field === 'fileSize' && rule.values.length ? 'B' : ''].filter(Boolean).join(' ')
}
function acceptSuggestion(row, option) {
  if (option.identity && row.op === 'exact') {
    row.op = 'identity'
    row.label = option.label
    row.values = [option.value]
  } else row.values[row.input] = option.identity ? option.label.replace(/ \(#\d+\)$/, '') : option.value
  row.suggestions = []
  if (!multiple.includes(row.op) && row.op !== 'between') apply(row)
}
function handleKey(row, event) {
  if (event.key === 'Enter') {
    event.preventDefault()
    if (row.lookupStatus === 'error') return
    if (row.suggestions[row.index]) acceptSuggestion(row,row.suggestions[row.index])
    else apply(row)
  } else if (['ArrowDown','ArrowUp'].includes(event.key) && row.suggestions.length) {
    event.preventDefault()
    row.index = pickerIndex(row.index,event.key,row.suggestions.length)
  } else if (event.key === 'Escape') {
    event.preventDefault()
    cancelLookup(row)
  }
}
async function suggest(row, value, input) {
  row.index = -1
  row.input = input
  cancelLookup(row)
  const request = row.pending
  if (!props.suggest || typeof value !== 'string' || !value.trim()) return
  await new Promise(resolve => setTimeout(resolve, 220))
  if (request !== row.pending) return
  const controller = new AbortController()
  requests.set(row.id,controller)
  try {
    const suggestions = await props.suggest(row.field,value,row.applied,row.op,controller.signal,rowPath(row))
    if (request !== row.pending || suggestions == null) return
    if (suggestions.minimum) {
      row.minimum = suggestions.minimum
      row.lookupStatus = 'short'
      return
    }
    row.suggestions = suggestions.map(option => typeof option === 'string' ? { value: option, label: option } : option)
    if (!row.suggestions.length) row.lookupStatus = 'empty'
  } catch (error) {
    if (request === row.pending && error?.name !== 'AbortError') row.lookupStatus = 'error'
  }
  finally { if (requests.get(row.id) === controller) requests.delete(row.id) }
}
</script>
<template>
  <div ref="root" class="catalogue-rule-builder" @keydown.enter.stop>
    <label v-if="path.length || active.length || rows.length > 1">{{ t('library','Match') }}
      <select v-model="match" @change="publish"><option value="all">{{ t('library','Match all') }}</option><option value="any">{{ t('library','Match any') }}</option></select>
    </label>
    <template v-for="row in rows" :key="row.id">
      <fieldset v-if="row.group" class="catalogue-filter-group" :data-row="row.id">
        <legend>{{ t('library','Filter group') }}</legend>
        <CatalogueFilterBuilder :group="row.group" :path="rowPath(row)" :choices="choices" :scope="scope" :suggest="props.suggest" @apply="updateGroup(row,$event)" />
        <button type="button" class="secondary" @click="remove(row)">{{ t('library','Remove group') }}</button>
      </fieldset>
      <div v-else :data-row="row.id" class="catalogue-rule">
        <template v-if="!row.editing">
          <button type="button" class="secondary" @click="edit(row)">{{ summary(row.applied) }}</button>
          <button type="button" :aria-label="t('library','Remove filter') + ': ' + summary(row.applied)" @click="remove(row)">×</button>
        </template>
        <template v-else>
          <label>{{ t('library','Find a field') }}<input v-model="row.search" type="search" @keydown.enter.prevent></label>
          <label>{{ t('library','Field') }}<select class="rule-field" v-model="row.field" @change="selectField(row)">
            <option value="" disabled>{{ t('library','Choose a field') }}</option>
            <option v-for="[key,[label]] in fieldChoices(row)" :key="key" :value="key">{{ t('library',label) }}</option>
          </select></label>
          <template v-if="row.field">
            <label>{{ t('library','Operator') }}<select class="rule-operator" v-model="row.op" @change="changeOp(row)">
              <option v-for="op in availableOps(row)" :key="op" :value="op">{{ t('library',labels[op]) }}</option>
            </select></label>
            <template v-if="!emptyOps.includes(row.op)">
              <label v-for="(_,i) in row.values" :key="i">{{ row.op === 'between' ? (i ? t('library','To') : t('library','From')) : t('library','Value') }}
                <select class="rule-value" v-if="choices?.[row.field]?.length" v-model="row.values[i]" @change="!multiple.includes(row.op) && apply(row)">
                  <option disabled value="">{{ t('library','Choose a value') }}</option>
                  <option v-for="value in choices[row.field]" :key="value" :value="value">{{ displayValue(row.field,value) }}</option>
                </select>
                <input class="rule-value" v-else v-model="row.values[i]" maxlength="512" :type="row.field === 'publicationDate' ? 'date' : row.field === 'fileSize' ? 'number' : 'text'" role="combobox" aria-autocomplete="list" :aria-controls="uid+row.id" :aria-expanded="row.input === i && row.suggestions.length > 0" :aria-activedescendant="row.index < 0 ? undefined : uid+row.id+'-'+row.index" @input="suggest(row,row.values[i],i)" @keydown="handleKey(row,$event)">
                <button v-if="multiple.includes(row.op) && row.values.length > 1" type="button" @click="row.values.splice(i,1)">{{ t('library','Remove value') }}</button>
              </label>
              <ul v-if="row.suggestions.length" :id="uid+row.id" role="listbox">
                <li v-for="(option,index) in row.suggestions" :id="uid+row.id+'-'+index" :key="option.value" role="option" :aria-selected="row.index === index" @mousedown.prevent @click="acceptSuggestion(row,option)">
                  <button type="button">{{ option.label }}</button>
                </li>
              </ul>
              <p v-if="row.lookupStatus === 'short'" role="status">{{ t('library', 'Enter at least {count} characters for suggestions, or apply the typed value.', { count: row.minimum }) }}</p>
              <p v-else-if="row.lookupStatus === 'empty'" role="status">{{ t('library', 'No matches found.') }}</p>
              <p v-else-if="row.lookupStatus === 'error'" role="alert">
                {{ t('library', 'Could not load suggestions. Try again.') }}
                <button type="button" @click="suggest(row,row.values[row.input],row.input)">{{ t('library', 'Retry') }}</button>
              </p>
              <label v-if="row.field === 'fileSize'">{{ t('library','Unit') }}<select v-model.number="row.unit"><option :value="1">{{ 'B' }}</option><option :value="1000000">{{ 'MB' }}</option><option :value="1000000000">{{ 'GB' }}</option></select></label>
              <button v-if="multiple.includes(row.op) && row.values.length < 32" type="button" @click="row.values.push('')">{{ t('library','Add value') }}</button>
            </template>
            <button type="button" class="primary" @click="apply(row)">{{ t('library','Apply filter') }}</button>
          </template>
          <button type="button" @click="cancel(row)">{{ t('library','Cancel') }}</button>
        </template>
      </div>
    </template>
    <button v-if="retryGroup" type="button" @click="retryGrouping">{{ t('library','Retry') }}</button>
    <button v-if="drafts.length > 1" type="button" class="primary" @click="applyDrafts">{{ t('library', 'Apply filters') }}</button>
    <p v-if="message" role="alert">{{ message }}</p>
    <button ref="addButton" class="rule-add" type="button" :disabled="full" @click="add">{{ t('library','Add filter') }}</button>
    <button v-if="path.length < 4" type="button" class="secondary rule-add-group" :disabled="full" @click="addGroup">{{ t('library','Add group') }}</button>
  </div>
</template>
<style scoped>
.catalogue-rule-builder { display: grid; gap: .5rem; min-width: 0; }
.catalogue-filter-group { margin: 0; min-width: 0; padding: .4rem; border: 1px solid var(--color-border); border-inline-start: 3px solid var(--color-primary-element); }
.catalogue-rule { display: flex; flex-wrap: wrap; align-items: center; gap: .35rem; padding-block: .4rem; border-bottom: 1px solid var(--color-border); }
.catalogue-rule label { flex: 1 1 100%; }
.catalogue-rule :is(input,select) { width: 100%; min-width: 0; }
.catalogue-rule button { white-space: normal; overflow-wrap: anywhere; max-width: 100%; }
</style>
