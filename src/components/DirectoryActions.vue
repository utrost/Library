<script setup>
import { t } from '@nextcloud/l10n'
defineProps({ name: String })
</script>
<template>
  <details class="directory-actions">
    <summary :aria-label="t('library', 'Actions for {name}', { name }, { escape: false })">{{ t('library', 'Actions') }}</summary>
    <slot />
  </details>
</template>
