<script setup>
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'

const props = defineProps({ status: Object, root: String })
const emit = defineEmits(['open'])
const label = computed(() => {
  switch (props.status?.state) {
    case 'queued': return t('library', 'Move queued')
    case 'moving': return t('library', 'Moving')
    case 'attention':
    case 'cleanup': return t('library', 'Move needs attention')
    default: return ''
  }
})
function open(event) {
  if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  emit('open', props.status.job)
}
</script>

<template>
  <a v-if="label" class="library-filing-status" :class="{ 'library-filing-status--attention': status.state === 'attention' || status.state === 'cleanup' }"
    :href="`${root}?moves=1&filing=${encodeURIComponent(status.job)}`" @click="open">{{ label }}</a>
</template>

<style scoped>
.library-filing-status {
  align-self: flex-start;
  background: var(--color-primary-element-light);
  border-radius: var(--border-radius, 4px);
  color: var(--color-main-text);
  display: inline-block;
  font-size: .85em;
  line-height: 1.3;
  margin-block: .2rem;
  max-inline-size: 100%;
  overflow-wrap: anywhere;
  padding: .2rem .4rem;
  text-decoration: underline;
}
.library-filing-status--attention { border-inline-start: 3px solid var(--color-warning); }
</style>
