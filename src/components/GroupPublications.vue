<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { n, t } from '@nextcloud/l10n'
import { detailsUrlWithReturn } from '../details-return.js'
import BookCollectionItem from './BookCollectionItem.vue'

const props = defineProps({ label: String, resultsUrl: String, catalogueUrl: String, backLabel: String })
const emit = defineEmits(['back'])
const heading = ref(null)
defineExpose({ focus: () => heading.value?.focus() })

// The parent keys the preview by its full filter URL. A new scope starts a new request.
const controller = new AbortController()
const previewSize = 12
const endpoint = generateUrl('/apps/library/catalogue')
const results = new URL(props.resultsUrl, location.href)
const filters = results.searchParams
let pageParams = new URLSearchParams(filters)
pageParams.set('limit', String(previewSize))
const books = ref([])
const seen = new Set()
const verified = ref(0)
const total = ref(null)
const more = ref(false)
const busy = ref(false)
const error = ref(false)

async function read(params) {
  const response = await fetch(endpoint + '?' + params, {
    credentials: 'same-origin', cache: 'no-store', signal: controller.signal, headers: { Accept: 'application/json' },
  })
  if (!response.ok) throw new Error('catalogue')
  return response.json()
}

async function load() {
  if (busy.value) return
  busy.value = true
  error.value = false
  try {
    if (!pageParams.has('hydrate')) {
      const page = await read(pageParams)
      if (controller.signal.aborted) return
      for (const book of page.items) {
        if (seen.has(book.id)) continue
        seen.add(book.id)
        if (books.value.length < previewSize) books.value.push(book)
      }
      verified.value = seen.size
      const pagination = page.cataloguePagination
      total.value = pagination.total
      more.value = false
      if (total.value == null && !page.sharedCatalogue) {
        pageParams = new URLSearchParams(filters)
        pageParams.set('hydrate', 'total')
      } else {
        if (pagination.nextUrl && total.value == null) {
          pageParams = new URL(pagination.nextUrl, results).searchParams
          more.value = true
        } else if (total.value == null) {
          total.value = verified.value
        }
        return
      }
    }
    const result = await read(pageParams)
    if (!controller.signal.aborted) total.value = result.total
  } catch {
    if (!controller.signal.aborted) error.value = true
  } finally {
    busy.value = false
  }
}

function details(book) {
  return detailsUrlWithReturn(book.detailsUrl, props.catalogueUrl, window.location.href)
}
onMounted(load)
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <section class="subject-publications">
    <header>
      <h1 ref="heading" tabindex="-1"><bdi>{{ label }}</bdi></h1>
      <span role="status">
        <template v-if="total != null">{{ n('library', '%n publication', '%n publications', total) }}</template>
        <template v-else-if="more">{{ t('library', 'Verified so far: {count}', { count: verified }) }}</template>
        <template v-else-if="busy">{{ t('library', 'Loading…') }}</template>
      </span>
      <button type="button" @click="emit('back')">{{ backLabel }}</button>
      <slot />
    </header>
    <ul v-if="books.length" class="subject-books">
      <BookCollectionItem v-for="book in books" :key="book.id" :book="book" :href="details(book)">
        <span dir="auto">{{ book.canonicalAuthors?.map(author => author.name).join('; ') || book.displayCreators || book.creators }}</span>
      </BookCollectionItem>
    </ul>
    <p v-else-if="total === 0">{{ t('library', 'No matching publications.') }}</p>
    <p v-if="error" role="alert">{{ t('library', 'Could not load matching publications.') }}
      <button type="button" @click="load">{{ t('library', 'Retry') }}</button>
    </p>
    <button v-else-if="more" type="button" :disabled="busy" @click="load">{{ t('library', 'Continue counting') }}</button>
    <a class="button primary" :href="resultsUrl">{{ t('library', 'Show publications') }}</a>
  </section>
</template>

<style scoped>
header { display: flex; flex-wrap: wrap; align-items: baseline; gap: .75rem; }
h1 { min-width: 0; overflow-wrap: anywhere; }
.subject-books { list-style: none; margin: .5rem 0; padding: 0; }
</style>
