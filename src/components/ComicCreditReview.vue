<script setup>
import { ref } from 'vue'
import { t } from '@nextcloud/l10n'

const props = defineProps({ destination: Object, authors: Array, busy: Boolean })
const emit = defineEmits(['review'])
const roles = ['Writer', 'Penciller', 'Inker', 'Colorist', 'Letterer', 'CoverArtist']
const draft = ref(Object.fromEntries(roles.map(role => [role, props.destination.before[role].join('; ')])))
function review() {
  const values = Object.fromEntries(roles.map(role => [role, draft.value[role].split(';').map(name => name.trim()).filter(Boolean)]))
  emit('review', values)
}
</script>
<template>
  <form @submit.prevent="review">
    <fieldset>
      <legend>{{ t('library', 'Review ComicInfo credits') }}</legend>
      <p>{{ t('library', 'Catalogue authors') }} · {{ authors.join('; ') || '—' }}</p>
      <p>{{ t('library', 'Assign each author to a role. Separate names with semicolons.') }}</p>
      <label v-for="role in roles" :key="role">{{ role }} <input v-model="draft[role]"></label>
    </fieldset>
    <button :disabled="busy">{{ t('library', 'Preview credit changes') }}</button>
  </form>
</template>
