import { describe, expect, it, vi } from 'vitest'
import { loadState } from '@nextcloud/initial-state'
import { useFileWriteChoice } from './file-write-choice.js'

vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn() }))

describe.each([true, false])('when the personal file-write preference is %s', preferred => {
  it('distinguishes the shelf default from each explicit operation and restores inheritance', () => {
    loadState.mockReturnValue(preferred)
    const { fileMode, explicitChoice, writeFiles, resetWriteChoice } = useFileWriteChoice()
    expect([fileMode.value, explicitChoice.value, writeFiles.value]).toEqual(['inherit', false, preferred])
    fileMode.value = 'catalogue'
    expect([explicitChoice.value, writeFiles.value]).toEqual([true, false])
    fileMode.value = 'write'
    expect([explicitChoice.value, writeFiles.value]).toEqual([true, true])
    fileMode.value = 'inherit'
    expect([explicitChoice.value, writeFiles.value]).toEqual([false, preferred])
    writeFiles.value = !preferred
    resetWriteChoice()
    expect([fileMode.value, explicitChoice.value, writeFiles.value]).toEqual(['inherit', false, preferred])
  })
})
