<script setup>
import { ref } from 'vue'
import { t } from '@nextcloud/l10n'
import LabelHelp from './LabelHelp.vue'

defineProps({ kind: String, label: String, help: String, surname: Boolean })
const query = defineModel('query', { type: String })
const sort = defineModel('sort', { type: String })
const emit = defineEmits(['search'])
const input = ref(null)
defineExpose({ focus: () => input.value?.focus() })
</script>
<template>
  <form class="directory-toolbar" @submit.prevent="emit('search')">
    <div class="directory-search-field">
      <label :for="kind + '-search'">{{ label }} <LabelHelp v-if="help" :text="help" /></label>
      <input :id="kind + '-search'" ref="input" v-model="query" type="search" maxlength="255">
    </div>
    <div class="directory-sort-field">
      <label :for="kind + '-directory-sort'">{{ t('library', 'Sort') }}</label>
      <select :id="kind + '-directory-sort'" v-model="sort" @change="emit('search')">
        <option v-if="surname" value="surname">{{ t('library', 'Surname / sort name A–Z') }}</option>
        <option value="name">{{ t('library', 'Name A–Z') }}</option>
        <option value="name_desc">{{ t('library', 'Name Z–A') }}</option>
      </select>
    </div>
    <button type="submit">{{ t('library', 'Search') }}</button>
    <slot />
  </form>
</template>
