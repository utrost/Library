<script setup>
defineProps({ parts: { type: Array, required: true } })
</script>

<template>
  <small class="library-search-excerpt">
    <template v-for="(part, index) in parts" :key="index"><mark v-if="part.match">{{ part.text }}</mark><template v-else>{{ part.text }}</template></template>
  </small>
</template>

<style scoped>
.library-search-excerpt { display: block; overflow-wrap: anywhere; }
mark { background: var(--color-primary-element-light); color: var(--color-main-text); }
</style>
