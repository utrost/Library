import { describe, expect, it } from 'vitest'
import { useFileWriteChoice } from './file-write-choice.js'

const preferred = false

describe('when the shelf decides the default', () => {
  it('distinguishes the shelf default from each explicit operation and restores inheritance', () => {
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
