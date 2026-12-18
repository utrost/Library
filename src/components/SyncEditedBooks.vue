<script setup>
import { useEditedFileSync } from '../edited-file-sync.js'

const props = defineProps({ ids: Array, fields: Array, convertCbr: Boolean, filters: Object, requestToken: String, disabled: Boolean })
const emit = defineEmits(['started'])
const { busy, error, start } = useEditedFileSync(id => emit('started', id))
</script>
<template>
  <button type="button" :disabled="disabled || busy" @click="start(requestToken, { ids, filters, fields, convertCbr })"><slot /></button>
  <span v-if="error" role="alert">{{error}}</span>
</template>
