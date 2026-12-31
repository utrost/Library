<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { n, t } from '@nextcloud/l10n'

const props = defineProps({ catalogueUrl: String, filters: Object })
const here = new URLSearchParams(location.search)
const edition = here.get('edition') || ''
const term = ref(here.get('findClass') || '')
const page = Math.max(1, Number.parseInt(here.get('classPage'), 10) || 1)
const data = ref(null), counts = ref({}), busy = ref(false), error = ref(false)
const controller = new AbortController()
const coverage = {
  exact: t('library', 'Exact outline notation'),
  broader: t('library', 'Broader heading only'),
  unmatched: t('library', 'Unmatched recorded codes'),
}
const scope = new URLSearchParams(Object.entries(props.filters || {}).filter(([, value]) => value))
const hidden = computed(() => [...scope.entries(), ['classifications', '1'], ['edition', edition]])
function link(node = '', version = edition, search = '', number = 1) {
  const params = new URLSearchParams(scope)
  params.set('classifications', '1')
  if (version) params.set('edition', version)
  if (node) params.set('classNode', node)
  if (search) params.set('findClass', search)
  if (number > 1) params.set('classPage', number)
  return props.catalogueUrl + '?' + params
}
function books(key) {
  const params = new URLSearchParams(scope)
  params.set('classificationBranch', edition + '/' + key)
  return props.catalogueUrl + '?' + params
}
function count(key) {
  const value = counts.value[key] || 0
  return data.value.nextCursor ? t('library', 'Verified so far: {count}', { count: value })
    : n('library', '%n publication', '%n publications', value)
}
async function load(reset = false) {
  if (busy.value) return
  const params = new URLSearchParams(here)
  if (!reset && data.value?.nextCursor) params.set('classCursor', data.value.nextCursor)
  busy.value = true
  error.value = false
  try {
    const response = await fetch(generateUrl('/apps/library/catalogue/classifications') + '?' + params, { signal: controller.signal, cache: 'no-store' })
    if (!response.ok) throw new Error('outline')
    const result = await response.json()
    const totals = reset || !result.scope || data.value?.scope !== result.scope ? {} : { ...counts.value }
    for (const [key, value] of Object.entries(result.counts || {})) totals[key] = (totals[key] || 0) + value
    counts.value = totals
    data.value = result
  } catch {
    if (!controller.signal.aborted) error.value = true
  } finally { busy.value = false }
}
function restore(event) { if (event.persisted) { data.value = null; counts.value = {}; load(true) } }
onMounted(() => { window.addEventListener('pageshow', restore); load(true) })
onBeforeUnmount(() => { window.removeEventListener('pageshow', restore); controller.abort() })
</script>
<template>
  <section class="library-panel library-classification-directory">
    <h1>{{ t('library', 'Classifications') }}</h1>
    <p v-if="busy" role="status">{{ t('library', 'Loading…') }}</p>
    <p v-if="error" role="alert">{{ t('library', 'Could not load the classification outline.') }}
      <button @click="load()">{{ t('library', 'Retry') }}</button>
    </p>
    <p v-if="data && !data.available" role="status">{{ t('library', 'The classification outline is not available yet.') }}</p>
    <template v-else-if="data?.available">
      <a v-if="!edition" :href="link('', data.edition)">{{ t('library', 'Library of Congress Classification') }} · {{ data.edition }}</a>
      <template v-else>
        <a :href="data.focus ? link(data.focus.parent) : link('', '')">← {{ data.focus?.parent || (data.focus ? t('library', 'Library of Congress Classification') : t('library', 'Classifications')) }}</a>
        <h2>{{ data.focus ? data.focus.notation + ' · ' + data.focus.caption : t('library', 'Library of Congress Classification') }}</h2>
        <p><a :href="data.source" >{{ t('library', 'Library of Congress · Class Q') }}</a> · {{ data.edition }}</p>
        <form class="directory-toolbar" method="get" :action="catalogueUrl">
          <input v-for="field in hidden" :key="field[0]" type="hidden" :name="field[0]" :value="field[1]">
          <div class="directory-search-field"><label for="library-class-search">{{ t('library', 'Search the outline') }}</label>
            <input id="library-class-search" type="search" name="findClass" maxlength="255" v-model="term"></div>
          <button type="submit">{{ t('library', 'Search') }}</button>
        </form>
        <p v-if="data.focus"><a :href="books(data.focus.notation)">{{ t('library', 'Show publications') }}</a> · {{ count(data.focus.notation) }}</p>
        <ul class="directory-rows">
          <li v-for="node in data.nodes" :key="node.notation" class="directory-row">
            <a class="directory-name" :href="link(node.notation)"><bdi>{{ node.notation }}</bdi> · <span lang="en">{{ node.caption }}</span></a>
            <span>{{ count(node.notation) }}</span>
          </li>
        </ul>
        <p v-if="here.get('findClass') && !data.nodes.length">{{ t('library', 'No matches found.') }}</p>
        <nav v-if="page > 1 || data.hasNext" class="directory-pagination" :aria-label="t('library', 'Pagination')">
          <a v-if="page > 1" :href="link(data.focus?.notation, edition, here.get('findClass'), page - 1)">{{ t('library', 'Previous') }}</a>
          <span>{{ t('library', 'Page {page}', {page}) }}</span>
          <a v-if="data.hasNext" :href="link(data.focus?.notation, edition, here.get('findClass'), page + 1)">{{ t('library', 'Next') }}</a>
        </nav>
        <ul v-if="data.coverage.length" class="directory-rows">
          <li v-for="key in data.coverage" :key="key" class="directory-row"><a :href="books(key)">{{ coverage[key] }}</a> · {{ count(key) }}</li>
        </ul>
        <button v-if="data.nextCursor" :disabled="busy" @click="load()">{{ t('library', 'Continue counting') }}</button>
      </template>
    </template>
  </section>
</template>
