<script setup>
import { useEditedFileSync } from '../edited-file-sync.js'

const props = defineProps({ ids: Array, filters: Object, requestToken: String, disabled: Boolean })
const emit = defineEmits(['started'])
const { busy, error, start } = useEditedFileSync(id => emit('started', id))
</script>
<template>
  <button type="button" :disabled="disabled || busy" @click="start(requestToken, { ids, filters })"><slot /></button>
  <span v-if="error" role="alert">{{error}}</span>
</template>
