<script setup>
import { computed, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import InferenceApply from './InferenceApply.vue'
const props = defineProps({ items:Array, scope:String, requestToken:String, disabled:Boolean })
defineEmits(['changed'])
const convention = ref('literal')
const opened = ref(false)
const labels = {
  printedIssue:t('library','Printed issue'), publicationDate:t('library','Cover date'),
  coverDateEnd:t('library','Cover date end'), coverDateLabel:t('library','Cover date wording'),
}
const results = computed(() => props.items.map(item => {
  const match = item.magazine?.[convention.value] ?? {values:{}, ambiguous:''}
  const changes = Object.entries(match.values).map(([field,value]) => {
    const before = item.current[field] || ''
    return {field, value, before, status:before === value ? 'unchanged' : before ? 'conflict' : 'ready'}
  })
  return {...item, changes, ambiguity:match.ambiguous, status:changes.some(c=>c.status==='conflict')?'conflict':changes.some(c=>c.status==='ready')?'ready':'unchanged'}
}))
</script>
<template>
  <details class="library-inference-step" @toggle="opened = $event.target.open">
    <summary>{{ t('library','Magazine issues and dates') }}</summary>
    <label>{{ t('library','Number/year convention for this folder') }}
      <select v-model="convention">
        <option value="literal">{{ t('library','Leave ambiguous labels for review') }}</option>
        <option value="month">{{ t('library','Month/year (11/2006 means November 2006)') }}</option>
        <option value="issue">{{ t('library','Issue/year (11/2006 means issue 11 of 2006)') }}</option>
      </select>
    </label>
    <ul><li v-for="row in results" :key="row.id">
      <strong>{{ row.path }}</strong>
      <span v-for="change in row.changes" :key="change.field"> · {{ labels[change.field] }} {{ change.value }}</span>
      <span v-if="row.ambiguity"> · {{ t('library','Needs review') }} · {{ row.ambiguity }}</span>
      <span v-else-if="!row.changes.length"> · {{ t('library','Unmatched paths') }}</span>
    </li></ul>
    <InferenceApply v-if="opened" :results="results" :labels="labels" :context="scope + ' · ' + convention" :request-token="requestToken" :disabled="disabled" @changed="$emit('changed')" />
  </details>
</template>
