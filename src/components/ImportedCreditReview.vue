<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { bookDetailsUrl } from '../details-return.js'

const props = defineProps({ kind: String, catalogueUrl: String, requestToken: String })
const series = props.kind === 'series'
const params = new URLSearchParams(location.search)
const base = generateUrl('/apps/library/api/metadata-quality/imported-credits')
const result = ref(null), busy = ref(false), error = ref('')
const reason = {
  no_letters: t('library', 'The credit contains no letters.'),
  filename: t('library', 'The credit ends in a publication file extension.'),
}
const controller = new AbortController()

function pageUrl(cursor = {}) {
  const query = new URLSearchParams({ quality: '1', creditReview: props.kind, ...cursor })
  return props.catalogueUrl + '?' + query
}
function profileUrl(id) {
  const query = new URLSearchParams({ [props.kind]: '1', [series ? 'seriesId' : 'authorId']: id, returnTo: location.pathname + location.search })
  return props.catalogueUrl + '?' + query
}
async function request(path, values, post = false) {
  const args = { kind: props.kind, ...values }
  const response = await fetch(base + path + (post ? '' : '?' + new URLSearchParams(args)), {
    signal: controller.signal, credentials: 'same-origin', cache: 'no-store', method: post ? 'POST' : 'GET',
    headers: post ? { 'Content-Type': 'application/json', requesttoken: props.requestToken } : {},
    body: post ? JSON.stringify(args) : undefined,
  })
  if (!response.ok) throw Error([404,409].includes(response.status)
    ? t('library','The finding changed. Refresh and review it again.') : t('library','Request failed'))
  return response.json()
}
async function act(action, item) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    if (action === 'books') {
      const data = await request('/books', { id: item.id, credit: item.credit, after: item.books.at(-1).id })
      item.books.push(...data.books)
      item.moreBooks = data.moreBooks
    } else {
      if (action === 'keep') await request('/keep', { id: item.id, credit: item.credit, token: item.token }, true)
      result.value = await request('', { after: params.get('after') || 0, credit: params.get('credit') || '' })
    }
  } catch (e) { if (!controller.signal.aborted) error.value = e.message }
  finally { busy.value = false }
}
function onShow(event) { if (event.persisted) act('load') }
onMounted(() => { act('load'); window.addEventListener('pageshow',onShow) })
onBeforeUnmount(() => { controller.abort(); window.removeEventListener('pageshow',onShow) })
</script>
<template>
  <main class="imported-credit-review" :aria-busy="busy">
    <a :href="catalogueUrl + '?' + kind + '=1'">{{ series ? t('library','All series') : t('library','All authors') }}</a>
    <h2>{{ series ? t('library','Review imported series names') : t('library','Review imported author credits') }}</h2>
    <p v-if="busy" role="status">{{ t('library','Loading…') }}</p>
    <p v-if="error" role="alert">{{ error }} <button @click="act('load')">{{ t('library','Reload') }}</button></p>
    <template v-if="result">
      <p v-if="!result.items.length">{{ t('library','No matching imported credits.') }}</p>
      <article v-for="item in result.items" :key="item.token">
        <h3>{{ t('library','Imported credit') }} · <bdi>{{ item.credit }}</bdi></h3>
        <p>{{ reason[item.reason] }}</p>
        <p>{{ t('library','Preferred name') }} · <a :href="profileUrl(item.id)"><bdi>{{ item.display }}</bdi></a></p>
        <h4>{{ t('library','Linked books') }}</h4>
        <ul><li v-for="book in item.books" :key="book.id"><a :href="bookDetailsUrl(catalogueUrl, book.id)"><bdi>{{ book.title }}</bdi></a></li></ul>
        <button v-if="item.moreBooks" :disabled="busy" @click="act('books', item)">{{ t('library','Show more books') }}</button>
        <a class="button secondary" :href="profileUrl(item.id)">{{ series ? t('library','Review series') : t('library','Review author') }}</a>
        <button :disabled="busy" @click="act('keep', item)">{{ t('library','Keep as is') }}</button>
      </article>
      <nav :aria-label="t('library','Pages')">
        <a v-if="params.has('after')" :href="pageUrl()">{{ t('library','First page') }}</a>
        <a v-if="result.next" :href="pageUrl(result.next)">{{ t('library','Next') }}</a>
      </nav>
    </template>
  </main>
</template>
<style scoped>
.imported-credit-review { max-width: 72rem; margin: auto; padding: 1rem; overflow-wrap: anywhere; }
.imported-credit-review article { border-top: 1px solid var(--color-border); padding: 1rem 0; }
.imported-credit-review nav { display: flex; gap: 1rem; }
</style>
