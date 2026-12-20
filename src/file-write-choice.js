import { loadState } from '@nextcloud/initial-state'
import { ref, computed } from 'vue'

export function useFileWriteChoice() {
  const preferred = loadState('library', 'writeFiles', false)
  const choice = ref(preferred)
  const explicitChoice = ref(false)
  const writeFiles = computed({ get: () => choice.value, set(value) { choice.value = value; explicitChoice.value = true } })
  return { writeFiles, explicitChoice, resetWriteChoice: () => { choice.value = preferred; explicitChoice.value = false } }
}
