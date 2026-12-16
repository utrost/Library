<script setup>
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'

const props = defineProps({ url: String })
const failed = ref(false)
watch(() => props.url, () => { failed.value = false })
</script>

<template>
  <a v-if="url" class="comic-vine-cover" :href="url" target="_blank" rel="noreferrer">
    <img v-if="!failed" :src="url" alt="" width="56" height="84"
      loading="lazy" decoding="async" referrerpolicy="no-referrer" @error="failed = true">
    <span :class="{ 'hidden-visually': !failed }">{{ t('library', 'View cover') }}</span>
  </a>
</template>

<style scoped>
.comic-vine-cover { display: inline-flex; align-items: center; }
.comic-vine-cover img {
  display: block;
  inline-size: 56px;
  block-size: 84px;
  object-fit: contain;
  border-radius: var(--border-radius);
}
</style>
