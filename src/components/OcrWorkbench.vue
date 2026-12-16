<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { n, t } from '@nextcloud/l10n'
import { confirmAction } from '../confirm-action.js'

const props=defineProps({ bookId:[String,Number], itemIds:{type:Array,default:()=>[]}, filters:Object, shelfDispatch:Boolean, lockedScope:Boolean, requestToken:String })
const emit=defineEmits(['close','copy-updated'])
const opened=ref(!props.bookId), busy=ref(false), error=ref(''), detail=ref(null), recent=ref([]), batch=ref(null)
const selection=ref(null), scope=ref(props.itemIds.length?'selected':'matching'), path=ref(''), language=ref('')
const review=ref(null), page=ref(1), shelfIds=ref(null)
const counts=computed(()=>{
  const {attention=0,review=0,...other}=batch.value?.counts || {}
  if (Number(attention)+Number(review)>0) other.review=Number(attention)+Number(review)
  return other
})
const readyCount=computed(()=>Object.keys(batch.value?.ready || {}).length)
const replaceLabel=computed(()=>n('library','Replace %n original PDF','Replace %n original PDFs',readyCount.value))
let timer
const labels={unchecked:t('library','Unchecked'),needs_ocr:t('library','Needs OCR'),needs_review:t('library','Needs review'),looks_usable:t('library','Looks usable'),
  pending:t('library','Pending'),sent:t('library','Waiting for FineReader'),ready:t('library','Ready to replace'),keeping:t('library','Saving copies'),replacing:t('library','Replacing originals'),attention:t('library','Needs review'),review:t('library','Needs review'),assessed:t('library','Checked'),failed:t('library','Failed'),kept:t('library','Copy kept'),replaced:t('library','Replaced'),restored:t('library','Restored'),applying:t('library','Applying'),recovery_required:t('library','Recovery required — download the original'),skipped:t('library','Skipped'),cancelled:t('library','Cancelled'),rejected:t('library','Rejected'),
  readable:t('library','Readable text'),image:t('library','Image with little text'),scan:t('library','Scanned text'),sparse:t('library','Sparse page'),damaged:t('library','Damaged text layer')}
const reasons = {
  ocr_protected: t('library', 'The original or returned PDF contains a signature or form.'),
  ocr_incomplete: t('library', 'Some metadata could not be compared.'),
  ocr_page_count: t('library', 'The returned PDF has a different page count.'),
  ocr_source_not_writable: t('library', 'The original cannot be safely overwritten.'),
  ocr_document_changed: t('library', 'The returned PDF changes metadata or document features.'),
  ocr_result_needs_review: t('library', 'The returned PDF needs a text-quality review.'),
  ocr_backup_budget: t('library', 'OCR recovery storage is full. Free space in retained backups before trying again.'),
  ocr_write_incomplete: t('library', 'Replacement did not complete. Review the current files before retrying.'),
}
const errorText = message => reasons[message] || message
async function api(command,data={}) {
  const url=generateUrl('/apps/library/api/'+(command==='matching'?'ocr-selection':'ocr/'+command))
  const res=await fetch(url,{method:'POST',credentials:'same-origin',headers:{requesttoken:props.requestToken,'Content-Type':'application/json'},body:JSON.stringify(data)})
  const result=await res.json()
  if(!res.ok) throw new Error(result.error || t('library','Request failed'))
  return result
}
async function run(action) {
  if(busy.value) return
  busy.value=true;error.value=''
  try {await action()} catch(e){error.value=errorText(e.message)} finally{busy.value=false}
}
async function refresh(){
  if(props.bookId) detail.value=await api('detail',{item:Number(props.bookId)})
  else recent.value=await api('recent')
  if(batch.value) {
    const previous=batch.value.counts
    batch.value=await api('show',{batch:batch.value.batch,page:page.value})
    if (props.bookId && (batch.value.counts.kept!==previous.kept || batch.value.counts.replaced!==previous.replaced)) emit('copy-updated')
  }
}
let initialized=false
async function initialize() {
  if (!initialized) {
    const defaults=await api('preferences')
    path.value=defaults.path
    language.value=defaults.language
    if (props.shelfDispatch) {
      shelfIds.value=(await api('matching',{...props.filters,ocrQuality:'needs_ocr',ocrDispatch:'new_export'})).ids
    }
    initialized=true
  }
  await refresh()
}
function toggle(e) {opened.value=e.target.open;if(opened.value) run(initialize)}
onMounted(()=>{if(opened.value)run(initialize);timer=setInterval(()=>{if(opened.value && !document.hidden && (batch.value?.counts.pending || batch.value?.counts.sent || batch.value?.counts.keeping || batch.value?.counts.replacing) && !busy.value)run(refresh)},5000)})
onBeforeUnmount(()=>clearInterval(timer))
async function prepare() {
  if (props.bookId) {
    selection.value = [Number(props.bookId)]
    return
  }
  selection.value = (await api('matching', scope.value === 'selected' ? { itemIds: props.itemIds } : props.filters)).ids
}
async function start(action){batch.value=await api('start',{action,ids:action==='export-needed'?shelfIds.value:selection.value,path:path.value,language:language.value});page.value=1;selection.value=null;shelfIds.value=null;review.value=null;await refresh()}
async function show(id,n=1){page.value=n;review.value=null;batch.value=await api('show',{batch:id,page:n})}
async function queueReady(action) {
  const { batch: id, ready } = batch.value
  if (action === 'replace-ready' && !await confirmAction(
    t('library', 'Replace the selected originals with the reviewed searchable PDFs? Each book keeps its catalogue details and a private recovery backup.'),
    replaceLabel.value,
  )) return
  await api(action,{batch:id,reviews:ready})
  review.value=null
  await refresh()
}
async function decide(row,action){
  if(['replace','restore'].includes(action) && !await confirmAction(action==='replace'?t('library','Replace the original PDF with this reviewed file?'):t('library','Restore the verified original PDF?'),action==='replace'?t('library','Replace original'):t('library','Restore')))return
  const result=await api(action,{task:row.id,reviewId:review.value?.data.reviewId || row.reviewId || ''})
  if(action==='review'){review.value={id:row.id,data:result};await refresh()}
  else {
    review.value=null
    await refresh()
    if (['keep','replace','restore'].includes(action)) emit('copy-updated')
    if (action==='replace' && batch.value.rows.find(candidate=>candidate.id===row.id)?.status==='replaced') {
      const {task,page: nextPage}=await api('next-review',{batch:batch.value.batch,item:Number(row.item_id)})
      if (task && nextPage!==page.value) await show(batch.value.batch,nextPage)
      if (task) await decide({id:task},'review')
    }
  }
}
</script>
<template>
<details class="library-full-details-card library-ocr" :open="opened" @toggle="toggle">
  <summary>{{ t('library','PDF OCR') }}</summary>
  <section v-if="opened" :aria-busy="busy">
    <slot name="scope" />
    <p v-if="error" role="alert">{{ error }}</p>
    <p v-if="busy" role="status">{{ t('library','Updating…') }}</p>
    <template v-if="detail">
      <strong>{{ labels[detail.quality] }}</strong> · {{ detail.manual?t('library','Manual decision'):t('library','Automatic assessment') }}
      <p v-if="detail.stale">{{ t('library','The source has changed since its assessment.') }}</p>
      <ul v-if="detail.evidence?.samples"><li v-for="s in detail.evidence.samples" :key="s.page">{{ s.page }} · {{ labels[s.reason] }} {{ s.snippet }}</li></ul>
      <button v-for="choice in ['needs_ocr','looks_usable']" :key="choice" type="button" :disabled="busy" @click="run(async()=>{ detail=await api('mark',{item:Number(bookId),etag:detail.etag,quality:choice}) })">{{ t('library','Mark as') }} {{ labels[choice] }}</button>
      <p v-for="r in detail.history" :key="r.id"><button type="button" @click="run(()=>show(r.batch))">{{ labels[r.status] }} · {{ new Date(Number(r.created)*1000).toLocaleString() }}</button></p>
    </template>
    <label v-if="!bookId && !shelfDispatch && !lockedScope">{{ t('library','Selection') }}
      <select v-model="scope" @change="selection=null"><option value="selected">{{ t('library','Selected books') }} ({{ itemIds.length }})</option><option value="matching">{{ t('library','All matching PDFs') }}</option></select>
    </label>
    <button v-if="!shelfDispatch && shelfIds===null" type="button" :disabled="busy" @click="run(prepare)">{{ t('library','Review selection') }}</button>
    <div v-if="selection || shelfIds">
      <p v-if="selection">{{ t('library','Books in selection') }}: {{ selection.length }}</p>
      <button v-if="selection" type="button" :disabled="busy || !selection.length" @click="run(()=>start('assess'))">{{ t('library','Check PDF text quality') }}</button>
      <label>{{ t('library','Existing working folder in Files, outside your shelves') }}<input v-model.trim="path" :placeholder="'/OCR'"></label>
      <label>{{ t('library','Language note (choose recognition languages in FineReader)') }}<input v-model.trim="language"></label>
      <button v-if="shelfIds" type="button" :disabled="busy || !shelfIds.length || !path" @click="run(()=>start('export-needed'))">{{ n('library','Send %n PDF needing OCR','Send %n PDFs needing OCR',shelfIds.length) }}</button>
      <button v-else type="button" :disabled="busy || !selection.length || !path" @click="run(()=>start('export'))">{{ t('library','Send copies to FineReader') }}</button>
    </div>
    <p v-for="r in recent" :key="r.batch"><button type="button" @click="run(()=>show(r.batch))">{{ r.action==='export'?'FineReader':t('library','Check PDF text quality') }} · {{ new Date(Number(r.started)*1000).toLocaleString() }} ({{ r.total }})</button></p>
    <section v-if="batch">
      <p role="status"><span v-for="(n,status) in counts" :key="status">{{ labels[status] }}: {{ n }} · </span></p>
      <p v-if="batch.rows[0]?.path">{{ batch.rows[0].path }} — {{ t('library','Open PDFs from {input}. Export separate searchable PDFs to {output} using their original filenames.', {input:'To process',output:'Results'}) }}</p>
      <p v-if="batch.folders?.input"><a :href="generateUrl('/f/{id}',{id:batch.folders.input})">{{ t('library','Open To process') }}</a> · <a :href="generateUrl('/f/{id}',{id:batch.folders.results})">{{ t('library','Open Results') }}</a></p>
      <template v-if="readyCount">
        <button type="button" class="primary" :disabled="busy" @click="run(()=>queueReady('replace-ready'))">{{ replaceLabel }}</button>
        <button type="button" :disabled="busy" @click="run(()=>queueReady('keep-ready'))">{{ n('library','Keep %n searchable copy','Keep %n searchable copies',readyCount) }}</button>
      </template>
      <button v-if="batch.counts.pending" type="button" @click="run(async()=>{await api('cancel',{batch:batch.batch});await refresh()})">{{ t('library','Cancel pending') }}</button>
      <ul><li v-for="row in batch.rows" :key="row.id">
        <strong>{{ row.name || row.item_id }}</strong> · {{ labels[row.status] }} {{ errorText(row.error) }}
        <small v-if="row.tool"> · {{ row.tool }} <span v-if="row.language">({{ row.language }})</span></small>
        <time v-if="row.decided" :datetime="new Date(Number(row.decided)*1000).toISOString()"> · {{ new Date(Number(row.decided)*1000).toLocaleString() }}</time>
        <small v-if="row.returnAs"> · {{ row.returnAs }}</small>
        <a v-if="row.returnedId" :href="generateUrl('/f/{id}',{id:row.returnedId})">{{ t('library','Open searchable copy') }}</a>
        <button v-if="['sent','review','ready','attention'].includes(row.status)" type="button" @click="run(()=>decide(row,'review'))">{{ t('library','Compare returned PDF') }}</button>
        <button v-if="['sent','review','ready','attention'].includes(row.status)" type="button" @click="run(()=>decide(row,'reject'))">{{ t('library','Reject') }}</button>
        <button v-if="['failed','cancelled'].includes(row.status)" type="button" @click="run(()=>decide(row,'retry'))">{{ t('library','Retry') }}</button>
        <a v-if="row.backupId" :href="generateUrl('/apps/library/api/writeback/{id}/backup',{id:row.backupId})">{{ t('library','Download original') }}</a>
        <button v-if="['replaced','recovery_required'].includes(row.status)" type="button" @click="run(()=>decide(row,'restore'))">{{ t('library','Restore') }}</button>
        <button v-if="row.status==='applying'" type="button" @click="run(()=>decide(row,'replace'))">{{ t('library','Resume replacement') }}</button>
        <div v-if="review?.id===row.id">
          <p>{{ t('library','Page count') }}: {{ review.data.before.pages }} → {{ review.data.after.pages }}</p>
          <p>{{ t('library','Changed metadata or document features') }}: {{ review.data.changed.join(', ') || '—' }}</p>
          <p v-if="review.data.removed.length"><strong>{{ t('library','Missing from the returned PDF') }}</strong> · {{ review.data.removed.join(', ') }}</p>
          <ul v-if="review.data.changed.some(k=>review.data.before.examples[k] || review.data.after.examples[k])">
            <li v-for="k in review.data.changed.filter(k=>review.data.before.examples[k] || review.data.after.examples[k])" :key="k">
              {{ k }} · {{ review.data.before.examples[k] || '—' }} → {{ review.data.after.examples[k] || '—' }}
            </li>
          </ul>
          <p v-if="review.data.before.incomplete || review.data.after.incomplete">{{ t('library','Some metadata could not be compared.') }}</p>
          <table><thead><tr><th>{{ t('library','Page') }}</th><th>{{ t('library','Original') }}</th><th>{{ t('library','Returned PDF') }}</th></tr></thead><tbody><tr v-for="s in review.data.before.samples" :key="s.page"><th>{{ s.page }}</th><td>{{ labels[s.reason] }} · {{ s.snippet }}</td><td>{{ review.data.after.samples.find(a=>a.page===s.page)?.snippet || '—' }}</td></tr></tbody></table>
          <button v-if="review.data.canReplace" type="button" class="primary" :disabled="busy" @click="run(()=>decide(row,'replace'))">{{ t('library','Replace original') }}</button>
          <button type="button" :class="{ primary: !review.data.canReplace }" :disabled="busy" @click="run(()=>decide(row,'keep'))">{{ t('library','Keep searchable copy') }}</button>
        </div>
      </li></ul>
      <button v-if="page>1" type="button" @click="run(()=>show(batch.batch,page-1))">{{ t('library','Previous') }}</button>
      <button v-if="page*50<Object.values(batch.counts).reduce((s,n)=>s+Number(n),0)" type="button" @click="run(()=>show(batch.batch,page+1))">{{ t('library','Next') }}</button>
    </section>
    <button v-if="!bookId" type="button" @click="emit('close')">{{ t('library','Close') }}</button>
  </section>
</details>
</template>
<style scoped>
.library-ocr { margin-block: .5rem; padding: .75rem; overflow-wrap: anywhere }
.library-ocr label,.library-ocr input {display:block;max-width:100%}
.library-ocr td {vertical-align:top;white-space:normal}
</style>
