/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {button, json, node} from './reading-tools.mjs?v=8'

const tr = message => globalThis.t?.('library', message) ?? message

// IDs identify RustReader's mark files; the original digest survives local note edits.
export function compareRustReader(entries, incoming) {
    const known = new Map(entries.map(mark => [mark.id, mark]))
    const added = []
    let unchanged = 0, conflicts = 0
    for (const mark of incoming) {
        const previous = known.get(mark.id)
        if (!previous) added.push(mark)
        else if (previous.external?.digest === mark.external.digest) unchanged++
        else conflicts++
    }
    return {added, unchanged, conflicts}
}

export function importRustReader(area, endpoint, getEntries, ready, write, citation) {
    const input = node('input')
    input.type = 'file'
    input.accept = '.json'
    input.multiple = true
    input.setAttribute('aria-label', tr('RustReader bookmark files'))
    const status = node('p')
    status.setAttribute('role', 'status')
    const summary = node('ul')
    const list = node('ol')
    let selection = [], turn = 0, committing = false
    const action = button(tr('Import new annotations'), async () => {
        if (committing || !ready()) return
        const review = compareRustReader(getEntries(), selection)
        if (!review.added.length) return
        committing = action.disabled = input.disabled = true
        try {
            if (await write([...getEntries(), ...review.added])) {
                selection = []
                render()
                input.value = ''
                status.textContent = tr('RustReader annotations saved.')
            }
        } finally {
            committing = input.disabled = false
            action.disabled = !compareRustReader(getEntries(), selection).added.length
        }
    })
    action.disabled = true

    function render() {
        const result = compareRustReader(getEntries(), selection)
        summary.replaceChildren(
            node('li', tr('Ready to import') + ' · ' + result.added.length),
            node('li', tr('Already imported') + ' · ' + result.unchanged),
            node('li', tr('Changed in RustReader: saved copy kept') + ' · ' + result.conflicts),
        )
        summary.hidden = !selection.length
        list.replaceChildren(...result.added.map(mark => node('li', citation(mark) + ' · ' + (mark.quote || mark.note || mark.external.label).slice(0, 120))))
        action.disabled = !result.added.length
    }
    render()
    input.onchange = async () => {
        const generation = ++turn, files = [...input.files]
        selection = []
        render()
        status.textContent = ''
        if (!files.length) return
        try {
            if (files.length > 32 || files.reduce((total, file) => total + file.size, 0) > 48000) throw Error()
            const records = await Promise.all(files.map(async file => ({file: file.name, mark: JSON.parse(await file.text())})))
            const result = await json(endpoint, {records})
            if (generation !== turn) return
            selection = result.entries
            render()
        } catch {
            if (generation === turn) status.textContent = tr('Could not read these RustReader bookmark files. Check the files and your access to this edition.')
        }
    }
    area.append(node('p', tr('Choose RustReader bookmark files for this book. Imported positions are citations. Existing annotations stay in place.')), input, status, summary, list, action)
    return render
}
