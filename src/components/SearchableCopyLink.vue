<script setup>
import { ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

const props=defineProps({ item:Object, requestToken:String, revision:Number })
const fileId=ref(null)
watch(()=>[props.item?.id,props.item?.extension,props.revision],async (_,previous,onCleanup)=>{
  fileId.value=null
  if (props.item?.extension?.toLowerCase()!=='pdf' || props.item?.shared) return
  const controller=new AbortController()
  onCleanup(()=>controller.abort())
  try {
    const response=await fetch(generateUrl('/apps/library/api/ocr/copy'),{
      method:'POST',signal:controller.signal,headers:{requesttoken:props.requestToken,'Content-Type':'application/json'},
      body:JSON.stringify({item:Number(props.item.id)}),
    })
    if(response.ok) {
      const result=await response.json()
      if (!controller.signal.aborted) fileId.value=result.fileId
    }
  } catch { /* The original remains accessible when the optional copy is unavailable. */ }
},{immediate:true})
</script>
<template>
  <span v-if="fileId"><a class="button secondary" :href="generateUrl('/f/{id}',{id:fileId})" target="_blank" rel="noopener">{{ t('library','Open searchable copy') }}</a> <small>{{ t('library','Earlier reading places and notes stay with the original book.') }}</small></span>
</template>
