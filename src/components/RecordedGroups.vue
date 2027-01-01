<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { n, t } from '@nextcloud/l10n'
import RecordedGroupActions from './RecordedGroupActions.vue'
import GroupPublications from './GroupPublications.vue'
import DirectoryPagination from './DirectoryPagination.vue'
import DirectoryRow from './DirectoryRow.vue'
import DirectorySearchForm from './DirectorySearchForm.vue'

const props = defineProps({ field: String, catalogueUrl: String, filters: Object, mayEdit: Boolean, requestToken: String })
const field = props.field
const isPublisher = field === 'publisher'
const title = isPublisher ? t('library', 'Publishers') : t('library', 'Periodicals')
const findKey = isPublisher ? 'findPublisher' : 'findPublication'
const sortKey = field + 'Sort', pageKey = field + 'Page', windowsKey = field + 'Windows'
const params = new URLSearchParams(location.search)
const focus = params.get('groupName') || ''
const query = ref(params.get(findKey) || '')
const search = ref(query.value)
const sort = ref(params.get(sortKey) === 'name_desc' ? 'name_desc' : 'name')
const page = ref(Math.max(1, Math.min(1000000, Number.parseInt(params.get(pageKey), 10) || 1)))
const scope = new URLSearchParams(Object.entries(props.filters || {}).filter(([key, value]) => value && key !== field))
const mappings = generateUrl('/apps/library/value-mappings') + '?field=publisher'
const endpoint = generateUrl('/apps/library/catalogue/' + field + 's')
const ownedRows = ref([])
const ownedNext = ref(false)
const shared = ref(false)
const loading = ref(false)
const failed = ref(false)
const cursor = ref('')
const labels = ref(new Map())
const counts = ref(new Map())
const credits = ref(new Map())
let grantScope = ''
let windows = 0
const restoreWindows = Math.max(1, Number(history.state?.[windowsKey]) || 1)
let request

const matches = computed(() => {
  const term = search.value.toLocaleLowerCase()
  return Array.from(labels.value, ([id, label]) => ({ label, credits: credits.value.get(id), publications: counts.value.get(id) || 0 }))
    .filter(row => row.label.toLocaleLowerCase().includes(term))
    .sort((a, b) => (sort.value === 'name_desc' ? -1 : 1) * a.label.localeCompare(b.label))
})
const rows = computed(() => shared.value ? matches.value.slice((page.value - 1) * 40, page.value * 40) : ownedRows.value)
const hasNext = computed(() => shared.value ? matches.value.length > page.value * 40 : ownedNext.value)

function directoryParams() {
  const result = new URLSearchParams(location.search)
  for (const [key, value] of [[findKey, search.value], [sortKey, sort.value === 'name_desc' ? sort.value : ''], [pageKey, page.value > 1 ? page.value : '']]) {
    if (value) result.set(key, value)
    else result.delete(key)
  }
  return result
}
const focusedRow = computed(() => (shared.value ? Array.from(labels.value, ([id, label]) => ({label, credits: credits.value.get(id)})) : ownedRows.value)
  .find(row => row.label === focus))
function groupUrl(label = '') {
  const url = new URL(location.href)
  if (label) url.searchParams.set('groupName', label)
  else url.searchParams.delete('groupName')
  return url.href
}
function publications(label) {
  const filters = new URLSearchParams(scope)
  filters.set(field, label)
  if (!isPublisher) {
    filters.set('periodicalOnly', '1')
    filters.set('sort', 'publicationIssue')
  }
  return props.catalogueUrl + '?' + filters
}
function backToDirectory() { location.assign(groupUrl()) }
function navigate(number) {
  page.value = number
  history.replaceState(history.state, '', '?' + directoryParams())
  if (!shared.value) load()
}
function submit() {
  search.value = query.value.trim()
  navigate(1)
}
async function load() {
  request?.abort()
  const controller = new AbortController()
  request = controller
  loading.value = true
  failed.value = false
  try {
    const params = directoryParams()
    if (focus) { params.delete(findKey); params.delete(pageKey) }
    if (cursor.value) params.set(field + 'Cursor', cursor.value)
    const response = await fetch(endpoint + '?' + params, { signal: controller.signal, cache: 'no-store' })
    if (!response.ok) throw new Error('group directory')
    const data = await response.json()
    if (controller.signal.aborted) return
    if (data.labels) {
      if (grantScope && grantScope !== data.scope) {
        labels.value.clear()
        counts.value.clear()
        credits.value.clear()
        windows = 0
      }
      grantScope = data.scope
      shared.value = true
      for (const [id, label] of Object.entries(data.labels)) labels.value.set(id, label)
      for (const [id, count] of Object.entries(data.counts)) counts.value.set(id, (counts.value.get(id) || 0) + count)
      for (const [id, names] of Object.entries(data.credits || {})) {
        credits.value.set(id, [...new Set([...(credits.value.get(id) || []), ...names])])
      }
      cursor.value = data.nextCursor
      windows++
      history.replaceState({ ...history.state, [windowsKey]: windows }, '', location.href)
      if (cursor.value && windows < restoreWindows) await load()
    } else {
      shared.value = false
      ownedRows.value = data.rows
      ownedNext.value = data.hasNext
    }
  } catch (error) {
    if (!controller.signal.aborted) failed.value = true
  } finally {
    if (!controller.signal.aborted) loading.value = false
  }
}
onMounted(load)
onBeforeUnmount(() => request?.abort())
</script>

<template>
  <section :class="['library-panel', 'library-' + field + '-directory']">
    <GroupPublications v-if="focus" :label="focus" :back-label="title" :results-url="publications(focus)" :catalogue-url="catalogueUrl" @back="backToDirectory">
      <RecordedGroupActions v-if="mayEdit && focusedRow?.credits?.length" :row="focusedRow" :field="field" :request-token="requestToken" />
      <a v-if="!isPublisher && focusedRow && !shared" :href="generateUrl('/apps/library/publications/' + encodeURIComponent(focus)) + '?' + scope + '&amp;periodicalOnly=1'">{{ t('library', 'Browse issues') }}</a>
    </GroupPublications>
    <header v-else class="directory-heading"><h1>{{ title }}</h1></header>
    <p v-if="!focus && !isPublisher">{{ t('library', 'Periodicals shelves can group issues by folder. Mixed and Comics shelves include named magazines and journals. Comics shelves also include comics with a publication name and a printed issue.') }}</p>
    <a v-if="!focus && !isPublisher && (scope.has('folder') || scope.has('shelf'))" :href="catalogueUrl + '?' + scope">{{ t('library', 'All publications') }}</a>
    <DirectorySearchForm v-if="!focus" :kind="field" :label="isPublisher ? t('library', 'Search publishers') : t('library', 'Search periodicals')" v-model:query="query" v-model:sort="sort" @search="submit" />
    <p v-if="mayEdit && isPublisher && !focus" class="directory-toolbar">
      <a :href="mappings">{{ t('library', 'Group spellings and translations') }}</a>
      <a :href="mappings + '&merge=1'">{{ t('library', 'Merge publishers') }}</a>
    </p>
    <p v-if="loading" role="status">{{ t('library', 'Loading…') }}</p>
    <p v-if="failed" role="alert">{{ t('library', 'Could not load directory entries.') }} <button type="button" @click="load">{{ t('library', 'Retry') }}</button></p>
    <p v-if="cursor" role="status">{{ t('library', 'Counts include the publications checked so far. Continue to count more of this shared catalogue.') }}
      <button type="button" :disabled="loading" @click="load">{{ t('library', 'Continue counting') }}</button>
    </p>
    <ul v-if="!focus" class="directory-rows">
      <DirectoryRow v-for="row in rows" :key="row.label">
        <template #name><a class="directory-name" :href="groupUrl(row.label)"><bdi>{{ row.label }}</bdi></a></template>
        <template #count><a class="directory-count" :href="publications(row.label)">{{ n('library', '%n publication', '%n publications', Number(row.publications)) }}</a></template>
        <template v-if="mayEdit && row.credits?.length" #controls>
          <RecordedGroupActions :field="field" :row="row" :request-token="requestToken" />
        </template>
      </DirectoryRow>
    </ul>
    <p v-if="!focus && !loading && !failed && !cursor && !rows.length">{{ t('library', 'No matches found.') }}</p>
    <DirectoryPagination v-if="!focus && (page > 1 || hasNext)" :page="page" :has-next="hasNext" :disabled="loading" @change="navigate" />
  </section>
</template>
