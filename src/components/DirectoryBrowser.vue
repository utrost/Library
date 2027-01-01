<script setup>
import { onMounted, onBeforeUnmount, computed, ref, watch, nextTick } from 'vue'
import { t, n } from '@nextcloud/l10n'
import { bookDetailsUrl, bookCoverUrl as coverUrl } from '../details-return.js'
import CatalogueCover from './CatalogueCover.vue'
import DirectorySearchForm from './DirectorySearchForm.vue'
import DirectoryActions from './DirectoryActions.vue'
import DirectoryRow from './DirectoryRow.vue'
import DirectoryPagination from './DirectoryPagination.vue'
const props = defineProps({ kind: { type: String, required: true }, collection: { type: String, required: true }, request: { type: Function, required: true }, catalogueUrl: { type: String, required: true }, searchLabel: { type: String, required: true }, searchHelp: { type: String, required: true }, emptyLabel: { type: String, required: true }, surname: Boolean, showScope: Boolean, unusedEmptyLabel: String })
const emit = defineEmits(['loaded', 'busy'])
const query = new URLSearchParams(location.search)
const appliedSearch = ref((query.get(`${props.kind}Search`) || '').slice(0, 255))
const search = ref((query.get(`${props.kind}Draft`) ?? appliedSearch.value).slice(0, 255))
const requestedScope = query.get(`${props.kind}Scope`) ?? (query.get(`${props.kind}Unused`) === '1' ? 'unused' : 'linked')
const scope = ref(props.showScope && ['unused', 'all'].includes(requestedScope) ? requestedScope : 'linked')
const unused = computed(() => scope.value === 'unused')
const sorts = props.surname ? ['surname', 'name', 'name_desc'] : ['name', 'name_desc']
const defaultSort = sorts[0]
const sort = ref(sorts.includes(query.get(`${props.kind}Sort`)) ? query.get(`${props.kind}Sort`) : defaultSort)
const page = ref(Math.max(1, Math.min(100000, Math.trunc(Number(query.get(`${props.kind}Page`))) || 1)))
const data = ref(null), busy = ref(false), error = ref('')
const searchForm = ref(null)
let controller, sequence = 0
function stop() { controller?.abort(); sequence++ }
function remember() {
  const source = new URL(location.href)
  for (const [suffix, value, fallback] of [['Search', appliedSearch.value, ''], ['Sort', sort.value, defaultSort], ['Scope', scope.value, 'linked'], ['Page', String(page.value), '1']]) {
    if (value !== fallback) source.searchParams.set(props.kind + suffix, value)
    else source.searchParams.delete(props.kind + suffix)
  }
  source.searchParams.delete(props.kind + 'Unused')
  source.searchParams.delete(props.kind + 'Draft')
  window.history.replaceState(window.history.state, '', source)
}
async function reload(next = page.value) {
  stop(); const generation = sequence
  page.value = next; remember()
  controller = new AbortController(); busy.value = true; emit('busy', true); error.value = ''
  try {
    const linkedOnly = props.showScope && scope.value === 'linked' ? '&linkedOnly=1' : ''
    const result = await props.request(`?page=${next}&search=${encodeURIComponent(appliedSearch.value)}&unused=${unused.value ? 1 : 0}&sort=${sort.value}&previews=1${linkedOnly}&match=contains`, null, controller.signal)
    if (generation !== sequence) return
    if (next > 1 && !result[props.collection].length) return reload(1)
    data.value = result; emit('loaded', result)
  } catch (cause) { if (generation === sequence && cause.name !== 'AbortError') error.value = cause.message }
  finally { if (generation === sequence) { busy.value = false; emit('busy', false) } }
}
function submit() {
  appliedSearch.value = search.value.trim()
  return reload(1)
}
watch(scope, submit)
function entryUrl(entry) {
  if (props.kind === 'genre') return `${props.catalogueUrl}?genreId=${entry.id}`
  const source = new URL(location.href); source.searchParams.set(`${props.kind}Id`, entry.id)
  return source.pathname + source.search
}
const bookUrl = book => bookDetailsUrl(props.catalogueUrl, book.id)
async function turn(next) { await reload(next); await nextTick(); searchForm.value?.focus() }
onMounted(() => reload())
onBeforeUnmount(stop)
defineExpose({ reload })
</script>
<template>
  <section class="directory-browser" :aria-busy="busy">
    <DirectorySearchForm ref="searchForm" v-model:query="search" v-model:sort="sort" :kind="kind" :label="searchLabel"
      :help="searchHelp" :surname="surname" @search="submit">
      <label v-if="showScope" class="directory-scope">{{ t('library', 'Directory entries') }}
        <select v-model="scope">
          <option value="linked">{{ t('library', 'With books') }}</option>
          <option value="unused">{{ t('library', 'Unused') }}</option>
          <option value="all">{{ t('library', 'All') }}</option>
        </select>
      </label>
    </DirectorySearchForm>
    <p v-if="appliedSearch" role="status">{{ t('library', 'Showing results for “{query}”.', { query: appliedSearch }) }}</p>
    <p v-if="busy" role="status">{{ t('library', 'Loading') }}</p>
    <p v-if="error" role="alert">{{ error }} <button @click="reload()">{{ t('library', 'Retry') }}</button></p>
    <ul v-if="data && !error && !busy" class="directory-rows" :class="`${kind}-directory`">
      <DirectoryRow v-for="entry in data[collection]" :key="entry.id" :class="`${kind}-directory-row`">
        <template #name>
          <a class="directory-name" :class="`${kind}-directory-name`" :href="entryUrl(entry)" dir="auto">{{ sort === 'surname' ? (entry.sort_name || entry.display_name) : entry.display_name }}</a>
        </template>
        <template #count>
          <a class="directory-count" :class="`${kind}-directory-count`" :href="entryUrl(entry) + (kind === 'genre' ? '' : `#${kind}-books`)">{{ n('library', '%n book', '%n books', Number(entry.book_count)) }}</a>
        </template>
        <template v-if="kind === 'author' || kind === 'series'" #controls>
          <DirectoryActions :name="entry.display_name">
            <a :href="entryUrl(entry) + '#edit-' + kind">{{ t('library', 'Edit') }}</a>
            <a :href="entryUrl(entry) + '#merge-' + kind">{{ t('library', 'Merge') }}</a>
            <slot name="actions" :entry="entry" :unused="unused" />
          </DirectoryActions>
        </template>
        <template v-else-if="unused && $slots.actions" #controls><slot name="actions" :entry="entry" :unused="unused" :href="entryUrl(entry)" /></template>
        <template v-if="entry.books?.length" #previews>
          <div class="directory-previews" :style="{ '--preview-count': Math.min(3, entry.books.length) }">
            <a v-for="book in entry.books" :key="book.id" class="directory-book" :class="`${kind}-directory-book`" :href="bookUrl(book)" :title="book.title">
              <span class="directory-cover"><CatalogueCover :src="coverUrl(book)" /></span>
              <span class="directory-title" dir="auto">{{ book.title }}</span>
            </a>
          </div>
        </template>
      </DirectoryRow>
    </ul>
    <p v-if="data && !busy && !error && !data[collection].length">{{ appliedSearch ? t('library', 'No matches found.') : (unused && unusedEmptyLabel ? unusedEmptyLabel : emptyLabel) }}</p>
    <DirectoryPagination v-if="data" :page="page" :has-next="data.hasNext"
      :disabled="busy || !!error" @change="turn" />
  </section>
</template>
<style scoped>
.directory-scope { display: inline-flex; gap: 8px; align-self: center; align-items: center; min-height: 44px; }
.directory-previews { display: grid; grid-template-columns: repeat(var(--preview-count, 3), minmax(0, 1fr)); gap: 12px; min-width: 0; flex: 1 1 50%; }
.directory-book { display: flex; gap: 10px; align-items: center; min-width: 0; }
.directory-cover { flex: 0 0 36px; width: 36px; height: 54px; overflow: hidden; border-radius: 4px; }
.directory-title { display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; font-size: 13px; line-height: 1.4; }
a { text-decoration: underline; }
a:focus-visible { outline: 2px solid var(--color-primary-element); outline-offset: 3px; border-radius: 3px; }
@media (max-width: 700px) {
  .directory-book { flex-direction: column; align-items: start; gap: 6px; }
  .directory-cover { flex-basis: auto; }
  .directory-previews { flex-basis: 100%; }
}
</style>
