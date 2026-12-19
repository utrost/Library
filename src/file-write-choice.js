import { loadState } from '@nextcloud/initial-state'
import { ref } from 'vue'

export function useFileWriteChoice() {
  const preferred = loadState('library', 'writeFiles', false)
  const writeFiles = ref(preferred)
  return { writeFiles, resetWriteChoice: () => { writeFiles.value = preferred } }
}
