/* SPDX-License-Identifier: AGPL-3.0-or-later */
export function notebookFile(rows, format) {
  if (format === 'json') return new Blob([JSON.stringify(rows, null, 2)], { type: 'application/json' })
  if (format === 'csv') {
    const keys = ['title', 'passage', 'kind', 'quote', 'note', 'url']
    const cell = value => {
      let text = String(value ?? '')
      if (/^\s*[=+@-]|^[\t\r\n]/u.test(text)) text = "'" + text
      return '"' + text.replaceAll('"', '""') + '"'
    }
    const lines = rows.map(row => keys.map(key => cell(row[key])).join(','))
    return new Blob([[keys.join(','), ...lines].join('\r\n')], { type: 'text/csv;charset=utf-8' })
  }
  const literal = value => String(value).replace(/[\\`*_{}\[\]()<>#!|~&]/gu, char => '\\' + char)
  const blocks = rows.map(row => [
    '## ' + literal(row.title) + ' · ' + literal(row.passage),
    row.quote && '> ' + literal(row.quote).replaceAll('\n', '\n> '),
    literal(row.note), row.url && '<' + row.url + '>',
  ].filter(Boolean).join('\n\n'))
  return new Blob([blocks.join('\n\n')], { type: 'text/markdown;charset=utf-8' })
}
