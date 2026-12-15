<script setup>
import { ref, onBeforeUnmount } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { notebookFile } from '../notebook-export.js'
const formats = { md: 'Markdown', csv: 'CSV', json: 'JSON' }
const props = defineProps({ requestToken: String })
const text = ref(''), book = ref(''), kind = ref(''), format = ref('md')
const rows = ref([]), next = ref(null), busy = ref(false), searched = ref(false), error = ref('')
let controller
onBeforeUnmount(() => controller?.abort())
async function search(mode = 'search') {
  if (busy.value) return
  const filter = { query: text.value.trim(), book: book.value.trim(), kind: kind.value }
  busy.value = true
  error.value = ''
  controller = new AbortController()
  let cursor = mode === 'more' ? next.value : 0
  if (mode === 'search') { rows.value = []; next.value = null }
  const collected = []
  try {
    do {
      const response = await fetch(generateUrl('/apps/library/reading-apps/notebook'), {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
        headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken },
        body: JSON.stringify({ ...filter, after: cursor }),
      })
      if (!response.ok) throw Error()
      const page = await response.json()
      collected.push(...page.rows)
      cursor = page.next
    } while (cursor !== null && (mode === 'export' || collected.length === 0))
    if (mode === 'export') {
      const file = notebookFile(collected, format.value)
      const url = URL.createObjectURL(file)
      const link = document.createElement('a')
      link.href = url
      link.download = 'library-notes.' + format.value
      link.click()
      setTimeout(() => URL.revokeObjectURL(url), 1000)
    } else {
      rows.value = mode === 'more' ? [...rows.value, ...collected] : collected
      next.value = cursor
      searched.value = true
    }
  } catch (e) {
    if (e.name !== 'AbortError') error.value = t('library', 'Request failed')
  } finally { busy.value = false }
}
function reset() { rows.value = []; next.value = null; searched.value = false }
</script>
<template>
  <form @submit.prevent="search()">
    <fieldset :disabled="busy" @input="reset">
      <label>{{ t('library', 'Search notes and quotations') }} <input v-model="text" type="search" maxlength="240" /></label>
      <label>{{ t('library', 'Book title') }} <input v-model="book" type="search" maxlength="240" /></label>
      <label>{{ t('library', 'Type') }} <select v-model="kind"><option value="">{{ t('library', 'All') }}</option><option value="bookmark">{{ t('library', 'Bookmark') }}</option><option value="highlight">{{ t('library', 'Highlight') }}</option><option value="note">{{ t('library', 'Note') }}</option></select></label>
      <button type="submit">{{ t('library', 'Search') }}</button>
    </fieldset>
    <label>{{ t('library', 'Export format') }} <select v-model="format" :disabled="busy"><option v-for="(label, ext) in formats" :key="ext" :value="ext">{{ label }}</option></select></label>
    <button type="button" :disabled="busy" @click="search('export')">{{ t('library', 'Export matching notes') }}</button>
    <p v-if="error" role="alert">{{ error }}</p>
    <p v-if="busy" role="status">{{ t('library', 'Loading…') }}</p>
    <p v-else-if="searched && !rows.length">{{ t('library', 'No matching annotations') }}</p>
    <ul><li v-for="row in rows" :key="row.item + ':' + row.id">
      <a v-if="row.url" :href="row.url">{{ row.title }} · {{ row.passage }}</a>
      <span v-else>{{ row.title }} · {{ row.passage }} · {{ row.external ? t('library', 'RustReader citation') : t('library', 'Earlier edition') }}</span>
      <blockquote v-if="row.quote">{{ row.quote }}</blockquote><p v-if="row.note">{{ row.note }}</p>
    </li></ul>
    <button v-if="next !== null" type="button" :disabled="busy" @click="search('more')">{{ t('library', 'Load more') }}</button>
  </form>
</template>
