<script setup>
import { n, t } from '@nextcloud/l10n'

defineProps({ review: { type: Object, required: true } })
</script>
<template>
  <section :aria-label="t('library', 'Review change')">
    <h2><bdi>{{ review.source }}</bdi> → <bdi>{{ review.target }}</bdi></h2>
    <p>{{ t('library', 'Catalogue only') }} · {{ n('library', '%n book', '%n books', Number(review.bookCount)) }}</p>
    <slot name="scope" />
    <ul><li v-for="book in review.books" :key="book.id"><bdi>{{ book.title }}</bdi><slot name="detail" :book="book" /></li></ul>
    <slot />
  </section>
</template>
<style scoped>
ul { max-height: 240px; overflow: auto; }
</style>
