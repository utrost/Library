<script setup>
import { t } from '@nextcloud/l10n'
defineProps({ quality: String, dispatch: String })
const emit = defineEmits(['update:quality','update:dispatch','change'])
function change(key,event) {
  emit('update:'+key,event.target.value)
  emit('change',event)
}
</script>
<template>
  <label>{{ t('library','OCR status') }}
    <select name="ocrQuality" :value="quality" @change="change('quality',$event)">
      <option value="">{{ t('library','All') }}</option>
      <option value="unchecked">{{ t('library','Unchecked') }}</option>
      <option value="needs_ocr">{{ t('library','Needs OCR') }}</option>
      <option value="needs_review">{{ t('library','Needs review') }}</option>
      <option value="looks_usable">{{ t('library','Looks usable') }}</option>
    </select>
  </label>
  <label>{{ t('library','FineReader batch') }}
    <select name="ocrDispatch" :value="dispatch" @change="change('dispatch',$event)">
      <option value="">{{ t('library','All') }}</option>
      <option value="unsent">{{ t('library','Not awaiting review') }}</option>
      <option value="sent">{{ t('library','Sent and awaiting review') }}</option>
    </select>
  </label>
</template>
