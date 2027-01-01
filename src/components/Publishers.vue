<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { n, t } from '@nextcloud/l10n'
import PublisherActions from './PublisherActions.vue'
import DirectoryPagination from './DirectoryPagination.vue'
import DirectoryRow from './DirectoryRow.vue'
import DirectorySearchForm from './DirectorySearchForm.vue'

const props = defineProps({ catalogueUrl: String, filters: Object, mayEdit: Boolean, requestToken: String })
const params = new URLSearchParams(location.search)
const query = ref(params.get('findPublisher') || '')
const search = ref(query.value)
const sort = ref(params.get('publisherSort') === 'name_desc' ? 'name_desc' : 'name')
const page = ref(Math.max(1, Math.min(1000000, Number.parseInt(params.get('publisherPage'), 10) || 1)))
const scope = new URLSearchParams(Object.entries(props.filters || {}).filter(([key, value]) => value && key !== 'publisher'))
const mappings = generateUrl('/apps/library/value-mappings') + '?field=publisher'
const endpoint = generateUrl('/apps/library/catalogue/publishers')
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
const restoreWindows = Math.max(1, Number(history.state?.publisherWindows) || 1)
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
  for (const [key, value] of [['findPublisher', search.value], ['publisherSort', sort.value === 'name_desc' ? sort.value : ''], ['publisherPage', page.value > 1 ? page.value : '']]) {
    if (value) result.set(key, value)
    else result.delete(key)
  }
  return result
}
function publications(label) {
  const filters = new URLSearchParams(scope)
  filters.set('publisher', label)
  return props.catalogueUrl + '?' + filters
}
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
    if (cursor.value) params.set('publisherCursor', cursor.value)
    const response = await fetch(endpoint + '?' + params, { signal: controller.signal, cache: 'no-store' })
    if (!response.ok) throw new Error('publisher directory')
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
      history.replaceState({ ...history.state, publisherWindows: windows }, '', location.href)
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
  <section class="library-panel library-publisher-directory">
    <header class="directory-heading"><h1>{{ t('library', 'Publishers') }}</h1></header>
    <DirectorySearchForm kind="publisher" :label="t('library', 'Search publishers')" v-model:query="query" v-model:sort="sort" @search="submit" />
    <p v-if="mayEdit" class="directory-toolbar">
      <a :href="mappings">{{ t('library', 'Group spellings and translations') }}</a>
      <a :href="mappings + '&merge=1'">{{ t('library', 'Merge publishers') }}</a>
    </p>
    <p v-if="loading" role="status">{{ t('library', 'Loading…') }}</p>
    <p v-if="failed" role="alert">{{ t('library', 'Could not load publishers. Try again.') }} <button type="button" @click="load">{{ t('library', 'Retry') }}</button></p>
    <p v-if="cursor" role="status">{{ t('library', 'Shared publisher counts are partial.') }}
      <button type="button" :disabled="loading" @click="load">{{ t('library', 'Continue counting') }}</button>
    </p>
    <ul class="directory-rows">
      <DirectoryRow v-for="row in rows" :key="row.label">
        <template #name><a class="directory-name" :href="publications(row.label)"><bdi>{{ row.label }}</bdi></a></template>
        <template #count><span>{{ n('library', '%n publication', '%n publications', Number(row.publications)) }}</span></template>
        <template v-if="mayEdit && row.credits?.length" #controls>
          <PublisherActions :row="row" :request-token="requestToken" :catalogue-url="catalogueUrl" :mappings-url="mappings" />
        </template>
      </DirectoryRow>
    </ul>
    <p v-if="!loading && !failed && !cursor && !rows.length">{{ t('library', 'No matches found.') }}</p>
    <DirectoryPagination v-if="page > 1 || hasNext" :page="page" :has-next="hasNext" :disabled="loading" @change="navigate" />
  </section>
</template>
