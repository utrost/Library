<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'

const props = defineProps({
  disabled: Boolean, fileOption: Boolean, preferFile: Boolean, shelfPolicy: Boolean,
})
const emit = defineEmits(['save'])
const writeFile = ref(props.preferFile)
watch(() => props.preferFile, value => { writeFile.value = value })
const destination = computed(() => {
  if (props.shelfPolicy) return 'inherit'
  return props.fileOption && writeFile.value ? 'file' : 'catalogue'
})
</script>

<template>
  <div>
    <label v-if="!shelfPolicy && fileOption"><input v-model="writeFile" type="checkbox" :disabled="disabled"> {{ t('library', 'Also write approved metadata to eligible files') }}</label>
    <div class="library-metadata-lookup-actions">
      <button type="button" class="button primary" :disabled="disabled" @click="emit('save', destination)">{{ t('library', 'Save metadata') }}</button>
    </div>
  </div>
</template>

<style scoped>
.library-metadata-lookup-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
</style>
