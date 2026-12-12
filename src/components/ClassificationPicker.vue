<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue'
import IdentityAction from './IdentityAction.vue'
import { t } from '@nextcloud/l10n'
import { curationRequest } from '../curation-api.js'
const props = defineProps({ modelValue: { type: String, default: '' }, requestToken: String, disabled: Boolean })
const emit = defineEmits(['update:modelValue'])
const scheme = ref(''), notation = ref(''), description = ref(''), matches = ref([]), busy = ref(false), error = ref('')
const schemes = { '': t('library', 'Unspecified / custom'), LCC: t('library', 'Library of Congress Classification'), DDC: t('library', 'Dewey Decimal Classification'), UDC: t('library', 'Universal Decimal Classification'), RVK: t('library', 'Regensburg Classification'), BK: t('library', 'Basic Classification'), ASB: t('library', 'General Classification for Public Libraries') }
const references = { LCC: 'https://www.loc.gov/catdir/cpso/lcco/', DDC: 'https://www.oclc.org/en/dewey.html', UDC: 'https://udcc.org/', RVK: 'https://rvk.uni-regensburg.de/', BK: 'https://uri.gbv.de/terminology/bk/', ASB: 'https://www.asb-kab-online.de/' }
const selected = computed(() => props.modelValue.split('\n').filter(v => v.trim()))
const editing = ref(null)
const notationInput = ref(null)
const addButton = ref(null)
const candidate = computed(() => `${scheme.value ? `${scheme.value}: ` : ''}${notation.value.trim()}${description.value.trim() ? ` — ${description.value.trim()}` : ''}`)
let timer, controller, generation = 0
function cancel() { clearTimeout(timer); controller?.abort(); generation++ }
onBeforeUnmount(cancel)
watch([notation, scheme], () => {
  cancel(); matches.value = []; busy.value = false; error.value = ''
  if (editing.value === null || notation.value.trim().length < 2) return
  const token = generation; busy.value = true
  timer = setTimeout(async () => {
    controller = new AbortController()
    try { const data = await curationRequest('/classifications', props.requestToken, { scheme: scheme.value, query: notation.value.trim() }, controller.signal); if (token === generation) matches.value = data.values }
    catch (e) { if (token === generation && e.name !== 'AbortError') error.value = e.message }
    finally { if (token === generation) busy.value = false }
  }, 250)
})
watch(() => props.modelValue, resetPicker)
async function openPicker(index = -1) {
  editing.value = index
  const [code = '', ...details] = (selected.value[index] || '').split(' — ')
  const qualified = /^([A-Z]+): (.+)$/.exec(code)
  scheme.value = qualified && Object.hasOwn(schemes, qualified[1]) ? qualified[1] : ''
  notation.value = scheme.value ? qualified[2] : code
  description.value = details.join(' — ')
  await nextTick()
  notationInput.value?.focus()
}
function resetPicker() {
  cancel()
  editing.value = null
  matches.value = []
  busy.value = false
  error.value = ''
}
async function closePicker() {
  resetPicker()
  await nextTick()
  if (editing.value === null) addButton.value?.focus()
}
function save(value = candidate.value) {
  if (props.disabled || editing.value === null || !notation.value.trim() || value.length > 255) return
  const updated = [...selected.value]
  if (!updated.includes(value)) {
    if (editing.value === -1) updated.push(value)
    else updated[editing.value] = value
    emit('update:modelValue', updated.join('\n'))
  }
  closePicker()
}
</script>
<template>
  <fieldset class="classifications"><legend>{{ t('library', 'Classifications') }}</legend>
    <ul v-if="selected.length" class="classification-entries">
      <li v-for="(value, index) in selected" :key="index">
        <span>{{ value }}</span>
        <IdentityAction icon="edit" :disabled="disabled" :label="`${t('library', 'Edit classification')}: ${value}`" @click="openPicker(index)" />
        <IdentityAction :disabled="disabled" :label="`${t('library', 'Remove classification')}: ${value}`" @click="emit('update:modelValue', selected.filter((_, i) => i !== index).join('\n'))" />
      </li>
    </ul>
    <button v-if="editing === null" ref="addButton" type="button" class="button secondary" :disabled="disabled" @click="openPicker()">{{ t('library', 'Add classification') }}</button>
    <div v-else>
      <label>{{ t('library', 'Classification scheme') }}<select :aria-label="t('library', 'Classification scheme')" v-model="scheme" :disabled="disabled"><option v-for="(label, key) in schemes" :key="key" :value="key">{{ label }}</option></select></label>
      <label>{{ t('library', 'Notation') }}<input ref="notationInput" v-model="notation" maxlength="220" :disabled="disabled" @keydown.enter.prevent="save()"></label>
      <label>{{ t('library', 'Description (optional)') }}<input v-model="description" maxlength="150" :disabled="disabled" @keydown.enter.prevent="save()"></label>
      <button type="button" :disabled="disabled || !notation.trim() || candidate.length > 255" @click="save()">{{ editing === -1 ? t('library', 'Add classification') : t('library', 'Save classification') }}</button>
      <button type="button" :disabled="disabled" @click="closePicker">{{ t('library', 'Cancel') }}</button>
      <p v-if="busy" role="status">{{ t('library', 'Searching…') }}</p><p v-if="error" role="alert">{{ error }}</p>
      <ul v-if="matches.length"><li v-for="value in matches" :key="value"><button type="button" :disabled="disabled" @click="save(value)">{{ value }}</button></li></ul>
      <small>{{ t('library', 'Suggestions come from your catalogue. A scheme is never inferred for existing values; notation is not checked against a licensed schedule.') }} <a v-if="references[scheme]" :href="references[scheme]" target="_blank" rel="noopener noreferrer">{{ t('library', 'Official classification reference') }}</a></small>
    </div>
    <details><summary>{{ t('library', 'Edit raw values') }}</summary><label>{{ t('library', 'One classification per line.') }}<textarea :value="modelValue" :disabled="disabled" rows="3" @input="emit('update:modelValue', $event.target.value)"></textarea></label></details>
  </fieldset>
</template>
<style scoped>
.classifications { min-width:0; border:1px solid var(--color-border); border-radius:8px; padding:.75rem; } legend { font-weight:600; } label { display:grid; gap:.25rem; margin-block:.5rem; } input, select, textarea { width:100%; min-width:0; max-width:100%; } ul { list-style:none; padding:0; } li { display:flex; align-items:center; gap:.5rem; overflow-wrap:anywhere; } li span { flex:1; min-width:0; } small { display:block; margin-block:.5rem; } a { text-decoration:underline; } button { white-space:normal; }
.classification-entries { display:flex; flex-wrap:wrap; gap:.35rem; margin:0 0 .4rem; }
.classification-entries li { background:var(--color-background-dark); border-radius:18px; padding:2px 6px 2px 10px; max-width:100%; gap:2px; }
details { margin-top:.5rem; }
</style>
