<script setup>
import { ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

const props = defineProps({ requestToken: String })
const emit = defineEmits(['changed'])
const disclosure = ref(null)
const fileInput = ref(null)
function openDraft() {
  disclosure.value.open = true
  fileInput.value.focus()
}
defineExpose({ openDraft })
const rows = ref([])
const busy = ref(false)
const error = ref('')
const kinds = {
  broader: t('library','Broader subject'),
  equivalent: t('library','Equivalent label'),
  review: t('library','Review individual books'),
}
const status = {
  approve: t('library','Approved'), reject: t('library','Rejected'),
  already_linked: t('library','Already linked'), subject_cycle: t('library','This broader topic would create a cycle.'),
  no_recorded_subject: t('library','No matching subjects.'), mapped_label: t('library','Check existing spelling and translation mappings.'),
}
function publicationsUrl(subject) {
  return generateUrl('/apps/library/') + '?' + new URLSearchParams({subject})
}
async function request(payload) {
  const response = await fetch(generateUrl('/apps/library/catalogue/subjects/proposals'), {
    method:'POST', credentials:'same-origin', headers:{ Accept:'application/json','Content-Type':'application/json',requesttoken:props.requestToken },
    body:JSON.stringify(payload),
  })
  if (!response.ok) throw new Error()
  return response.json()
}
async function openFile(event) {
  const file = event.target.files[0]
  if (!file) return
  rows.value = []; error.value = ''; busy.value = true
  try {
    if (file.size > 65536) throw new Error()
    const draft = JSON.parse(await file.text())
    if (draft.version !== 1 || !Array.isArray(draft.proposals) || !draft.proposals.length || draft.proposals.length > 40) throw new Error()
    rows.value = (await request({ draft })).rows
  } catch { error.value = t('library','Could not preview this draft. Choose a version 1 subject draft with up to 40 proposals.') }
  finally { busy.value = false; event.target.value = '' }
}
async function decide(row,action) {
  busy.value = true; error.value = ''
  try {
    const data = await request({action,proposal:row,token:row.token})
    rows.value = rows.value.map(entry => entry.key === row.key ? data.row : entry)
    emit('changed')
  } catch { error.value = t('library','The proposal could not be applied. Reopen the draft to refresh its preview.') }
  finally { busy.value = false }
}
</script>
<template>
  <details ref="disclosure" class="subject-draft">
    <summary>{{ t('library','Review a subject draft') }}</summary>
    <label>{{ t('library','Choose a subject draft (JSON)') }}
      <input ref="fileInput" type="file" accept=".json,application/json" :disabled="busy" @change="openFile">
    </label>
    <p v-if="error" role="alert">{{ error }}</p>
    <ul><li v-for="row in rows" :key="row.key">
      <strong>{{ kinds[row.kind] }}</strong> · <bdi>{{ row.source }}</bdi> → <bdi>{{ row.target }}</bdi>
      <p><a :href="publicationsUrl(row.source)">{{ t('library','Show publications') }}</a> ({{ row.count }})</p>
      <ul><li v-for="book in row.books" :key="book.id"><a :href="generateUrl('/apps/library/')+'?details='+book.id">{{ book.title }}</a></li></ul>
      <ul v-if="row.impact?.length"><li v-for="edge in row.impact" :key="JSON.stringify(edge)">{{ edge.parent }} → {{ edge.child }} · {{ edge.reason === 'cycle' ? t('library','Cycle') : t('library','Duplicate link') }}</li></ul>
      <p v-if="row.decision || row.problem" role="status">{{ status[row.decision || row.problem] }}</p>
      <button v-if="row.decision" type="button" :disabled="busy" @click="decide(row,'undo')">{{ t('library','Undo') }}</button>
      <template v-else>
        <button type="button" :disabled="busy || Boolean(row.problem)" @click="decide(row,'approve')">{{ row.kind === 'review' ? t('library','Mark reviewed') : t('library','Approve') }}</button>
        <button type="button" :disabled="busy" @click="decide(row,'reject')">{{ t('library','Reject') }}</button>
      </template>
    </li></ul>
  </details>
</template>
