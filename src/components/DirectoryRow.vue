<template>
  <li class="directory-row">
    <div class="directory-identity"><slot name="name" /><slot name="count" /></div>
    <div v-if="$slots.controls" class="directory-row-controls"><slot name="controls" /></div>
    <slot name="previews" />
  </li>
</template>
