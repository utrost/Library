import { loadState } from '@nextcloud/initial-state'
import { ref, computed } from 'vue'

export function useFileWriteChoice() {
  const preferred = loadState('library', 'writeFiles', false)
  const choice = ref(preferred)
  const explicitChoice = ref(false)
  const writeFiles = computed({ get: () => choice.value, set(value) { choice.value = value; explicitChoice.value = true } })
  const fileMode = computed({
    get: () => !explicitChoice.value ? 'inherit' : choice.value ? 'write' : 'catalogue',
    set(mode) {
      explicitChoice.value = mode !== 'inherit'
      choice.value = mode === 'inherit' ? preferred : mode === 'write'
    },
  })
  return { writeFiles, explicitChoice, fileMode, resetWriteChoice: (initial = preferred) => { choice.value = initial; explicitChoice.value = false } }
}
