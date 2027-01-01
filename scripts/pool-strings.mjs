import { parse } from '@babel/parser'

// Vue repeats string arguments and common static DOM attributes for each control.
// Pool those strings before final minification, keeping the data attributes literal.
export function poolStrings(source) {
  const prefix = '__libraryPooledString'
  if (source.includes(prefix)) throw new Error('Generated binding already exists')
  const uses = new Map()
  const attributes = new Set(['class', 'role', 'type', 'name', 'dir', 'scope', 'aria-hidden', 'aria-live', 'viewBox', 'fill', 'd'])
  function record(node) {
    if (node.type !== 'StringLiteral') return
    if (!uses.has(node.value)) uses.set(node.value, [])
    uses.get(node.value).push(node)
  }
  function visit(node) {
    if (!node || typeof node !== 'object') return
    if (node.type === 'CallExpression') node.arguments.forEach(record)
    // Vue emits alternate class names and control labels as ternary branches.
    if (node.type === 'ConditionalExpression') {
      record(node.consequent)
      record(node.alternate)
    }
    if (node.type === 'BinaryExpression' && ['===', '!=='].includes(node.operator)) {
      record(node.left)
      record(node.right)
    }
    // Vue emits arrays of dynamic attribute names for each rendered element.
    if (node.type === 'ArrayExpression') node.elements.forEach(element => { if (element) record(element) })
    if (node.type === 'ObjectProperty' && !node.computed && attributes.has(node.key.name ?? node.key.value)) {
      record(node.value)
    }
    for (const child of Object.values(node)) visit(child)
  }
  visit(parse(source, { sourceType: 'module' }).program)
  const parts = []
  const replacements = []
  for (const [value, occurrences] of uses) {
    if (occurrences.length < 2 || (occurrences.length - 1) * (value.length - 2) < 12) continue
    const name = prefix + parts.length
    parts.push('var ' + name + '=' + JSON.stringify(value) + ';\n')
    for (const arg of occurrences) replacements.push({ start: arg.start, end: arg.end, name })
  }
  let end = 0
  for (const arg of replacements.sort((a, b) => a.start - b.start)) {
    // Quoted literals can touch a keyword in minified input. Identifiers need a separator.
    parts.push(source.slice(end, arg.start), ' ', arg.name, ' ')
    end = arg.end
  }
  return parts.join('') + source.slice(end)
}
