<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { applyLookupFields, metadataDraftForItem, metadataFilingSelection } from '../metadata-draft.js'
import InlineFileChange from './InlineFileChange.vue'

const props = defineProps({
  item: Object, fields: Object, requestToken: String, comicVine: Boolean,
  disabled: Boolean, fileOption: Boolean, preferFile: Boolean,
})
const emit = defineEmits(['save'])
const preview = ref(null)
const writeFile = ref(props.preferFile)
watch(() => props.preferFile, value => { writeFile.value = value })
const draft = computed(() => {
  const value = metadataDraftForItem(props.item)
  applyLookupFields(value, props.fields, props.comicVine)
  return value
})
const selection = computed(() => metadataFilingSelection(props.item, draft.value))
const destination = computed(() => props.fileOption && writeFile.value ? 'file' : 'catalogue')
</script>

<template>
  <div v-if="selection">
    <InlineFileChange v-model="preview" :item="item" :draft="draft" :selection="selection" :request-token="requestToken" :disabled="disabled" />
    <label v-if="fileOption"><input v-model="writeFile" type="checkbox" :disabled="disabled"> {{ t('library', 'Also write approved metadata to eligible files') }}</label>
    <div class="library-metadata-lookup-actions">
      <button type="button" class="button primary" :disabled="disabled" @click="emit('save', destination)">{{ t('library', 'Save metadata') }}</button>
      <button type="button" class="button secondary" :disabled="disabled || preview?.state !== 'ready'" @click="emit('save', destination, preview)">{{ t('library', 'Save and refile') }}</button>
    </div>
  </div>
  <div v-else class="library-metadata-lookup-actions">
    <button type="button" class="button" :class="fileOption && preferFile ? 'secondary' : 'primary'" :disabled="disabled" @click="emit('save', 'catalogue')">{{ fileOption || comicVine ? t('library', 'Save to catalogue') : t('library', 'Save selected details') }}</button>
    <button v-if="fileOption" type="button" class="button" :class="preferFile ? 'primary' : 'secondary'" :disabled="disabled" @click="emit('save', 'file')">{{ t('library', 'Save and write to file') }}</button>
  </div>
</template>

<style scoped>
.library-metadata-lookup-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
</style>
