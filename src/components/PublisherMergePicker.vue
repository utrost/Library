<script setup>
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import EntityPicker from './EntityPicker.vue'

const props = defineProps({ url: String, initialSources: String, initialTarget: String })
const emit = defineEmits(['selection'])
const sources = ref(props.initialSources.split(/\r?\n/).filter(Boolean))
const target = ref(props.initialTarget)
const sourceQuery = ref(''), targetQuery = ref('')

async function suggestions(query, signal) {
  const url = new URL(props.url, window.location.href)
  url.searchParams.set('search', query)
  const response = await fetch(url, { signal, cache: 'no-store', credentials: 'same-origin' })
  if (!response.ok) throw new Error('publisher_lookup')
  return (await response.json()).filter(name => !sources.value.includes(name) && name !== target.value)
    .map(label => ({ label }))
}

function addSource({ label }) {
  if (sources.value.length >= 7 || sources.value.includes(label) || target.value === label) return
  sources.value = [...sources.value, label]
  sourceQuery.value = ''
}

defineExpose({ addSource })

function chooseTarget({ label }) {
  if (sources.value.includes(label)) return
  target.value = label
  targetQuery.value = ''
}
watch([sources, target], () => emit('selection', sources.value, target.value), { immediate: true })
</script>
<template>
  <div class="publisher-selection">
    <EntityPicker v-if="sources.length < 7" :key="target" v-model="sourceQuery" :minimum="1" :label="t('library', 'Publishers to merge')" :search="suggestions" @choose="addSource" />
    <ul v-if="sources.length" :aria-label="t('library', 'Publishers to merge')">
      <li v-for="name in sources" :key="name"><bdi>{{ name }}</bdi> <button type="button" :aria-label="t('library', 'Remove') + ' ' + name" @click="sources = sources.filter(source => source !== name)">×</button></li>
    </ul>
    <EntityPicker v-if="!target" :key="JSON.stringify(sources)" v-model="targetQuery" :minimum="1" :label="t('library', 'Publisher to keep')" :search="suggestions" @choose="chooseTarget" />
    <p v-else>{{ t('library', 'Publisher to keep') }} · <bdi>{{ target }}</bdi> <button type="button" :aria-label="t('library', 'Remove') + ' ' + target" @click="target = ''">×</button></p>
  </div>
</template>
<style scoped>
.publisher-selection { display: grid; gap: .75rem; min-width: 0; }
.publisher-selection li, .publisher-selection p { overflow-wrap: anywhere; }
</style>
