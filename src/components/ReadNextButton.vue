<script setup>
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { curationRequest } from '../curation-api.js'

const props = defineProps({ itemId: Number, requestToken: String })
const emit = defineEmits(['queued'])
const state = ref('')
watch(() => props.itemId, () => { state.value = '' })
async function add() {
  const id = props.itemId
  state.value = 'saving'
  try {
    await curationRequest('/read-next/' + id, props.requestToken)
    if (props.itemId === id) { state.value = 'saved'; emit('queued', id) }
  } catch { if (props.itemId === id) state.value = 'error' }
}
</script>
<template>
  <button type="button" class="button secondary" :disabled="state === 'saving' || state === 'saved'" @click.stop="add">{{ state === 'saved' ? t('library', 'Added to Up next') : t('library', 'Read next') }}</button>
  <small v-if="state === 'error'" role="alert">{{ t('library', 'Could not add this book. Try again.') }}</small>
</template>
