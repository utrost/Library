<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { bookDetailsUrl } from '../details-return.js'

const props = defineProps({ catalogueUrl: String, requestToken: String })
const params = new URLSearchParams(location.search)
const search = ref(params.get('aqSearch') || '')
const result = ref(null)
const busy = ref(false)
const problem = ref('')
const reasonText = {
  different: t('library', 'The imported sort name shares no full words with the preferred name.'),
  qualifier: t('library', 'The imported sort name files this author under a parenthetical qualifier.'),
  quoted: t('library', 'The imported sort name files this author under a quoted phrase.'),
  title: t('library', 'The preferred name contains title wording or ends in a publication year.'),
}
let request
function pageUrl(after = 0, before = 0, term = search.value.trim()) {
  const url = new URL(props.catalogueUrl, location.origin)
  url.search = new URLSearchParams({ quality:'1', authorReview:'1' })
  if (term) url.searchParams.set('aqSearch', term)
  if (after) url.searchParams.set('aqAfter', after)
  if (before) url.searchParams.set('aqBefore', before)
  return url.pathname + url.search
}
function submitSearch() { window.location.assign(pageUrl()) }
function authorUrl(id) {
  const url = new URL(props.catalogueUrl, location.origin)
  url.search = new URLSearchParams({ authors:'1', authorId:id, returnTo:location.pathname + location.search })
  return url.pathname + url.search
}
function bookUrl(id) { return bookDetailsUrl(props.catalogueUrl, id) + '&edit=1' }
async function load(keep = null) {
  request?.abort()
  const controller = new AbortController()
  request = controller
  busy.value = true
  problem.value = ''
  const base = generateUrl('/apps/library/api/metadata-quality/authors')
  try {
    const options = {signal:controller.signal, credentials:'same-origin', cache:'no-store', headers:{requesttoken:props.requestToken}}
    if (keep) {
      const response = await fetch(base + '/keep', {...options, method:'POST', headers:{...options.headers,'Content-Type':'application/json'}, body:JSON.stringify({id:keep.id,token:keep.token})})
      if (!response.ok) throw Error(response.status === 409 ? t('library','The finding changed. Refresh and review it again.') : t('library','Could not save your decision.'))
    }
    const query = new URLSearchParams({search:params.get('aqSearch') || '', after:params.get('aqAfter') || '0', before:params.get('aqBefore') || '0'})
    const response = await fetch(base + '?' + query, options)
    if (!response.ok) throw Error(t('library','Could not load metadata quality.'))
    const data = await response.json()
    if (!controller.signal.aborted) result.value = data
  } catch (e) {
    if (!controller.signal.aborted) { problem.value = e.message; result.value = null }
  } finally { if (!controller.signal.aborted) busy.value = false }
}
function onShow(event) { if (event.persisted) load() }
onMounted(() => { load(); window.addEventListener('pageshow',onShow) })
onBeforeUnmount(() => { request?.abort(); window.removeEventListener('pageshow',onShow) })
</script>
<template>
  <main class="author-quality">
    <a :href="catalogueUrl+'?quality=1'">{{ t('library','Metadata quality') }}</a>
    <h2>{{ t('library','Suspicious author names') }}</h2>
    <p>{{ t('library','Review author records across all shelves, including authors without books.') }}</p>
    <form @submit.prevent="submitSearch">
      <label for="quality-author-search">{{ t('library','Search authors') }}</label>
      <input id="quality-author-search" v-model="search" type="search" maxlength="255">
      <button>{{ t('library','Search') }}</button>
    </form>
    <p v-if="busy" role="status">{{ t('library','Loading…') }}</p>
    <p v-if="problem" role="alert">{{ problem }} <button type="button" @click="load()">{{ t('library','Retry') }}</button></p>
    <section v-if="result" :aria-busy="busy">
      <p v-if="!result.items.length">{{ t('library','No matching author findings.') }}</p>
      <article v-for="author in result.items" :key="author.id">
        <dl>
          <div><dt>{{ t('library','Preferred name') }}</dt><dd><h3><a :href="authorUrl(author.id)" dir="auto">{{ author.display }}</a></h3></dd></div>
          <div><dt>{{ author.imported ? t('library','Imported sort name') : t('library','Sort name') }}</dt><dd dir="auto">{{ author.sort }}</dd></div>
          <div><dt>{{ t('library','Linked books') }}</dt><dd>
            <ul v-if="author.books.length"><li v-for="book in author.books" :key="book.id"><a :href="bookUrl(book.id)" dir="auto">{{ book.title }}</a></li></ul>
            <span v-else>{{ t('library','No linked books') }}</span>
          </dd></div>
        </dl>
        <ul><li v-for="reason in author.reasons" :key="reason">{{ reasonText[reason] }}</li></ul>
        <a class="button secondary" :href="authorUrl(author.id)">{{ t('library','Review author') }}</a>
        <button type="button" :disabled="busy" @click="load(author)">{{ t('library','Keep as is') }}</button>
      </article>
      <nav :aria-label="t('library','Pages')">
        <a v-if="result.previous" :href="pageUrl(0,result.previous,params.get('aqSearch') || '')">{{ t('library','Previous') }}</a>
        <a v-if="result.next" :href="pageUrl(result.next,0,params.get('aqSearch') || '')">{{ t('library','Next') }}</a>
        <a v-if="!result.items.length && (params.has('aqBefore') || params.has('aqAfter'))" :href="pageUrl(0,0,params.get('aqSearch') || '')">{{ t('library','First page') }}</a>
      </nav>
    </section>
  </main>
</template>
<style scoped>
.author-quality {max-width:72rem;margin:auto;padding:1rem clamp(.75rem,3vw,2rem);overflow-wrap:anywhere}
.author-quality form,.author-quality nav {display:flex;align-items:center;gap:.75rem;flex-wrap:wrap}
.author-quality article {border-top:1px solid var(--color-border);padding:1rem 0}
.author-quality dl {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(13rem,100%),1fr));gap:.75rem}
.author-quality h3 {margin:0}
.author-quality dt {color:var(--color-text-maxcontrast)}
.author-quality dd,.author-quality dd ul {margin:0;padding:0;list-style:none}
</style>
