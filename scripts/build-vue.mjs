import { copyFileSync, cpSync, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { spawnSync } from 'node:child_process'
import { parse } from '@babel/parser'
import { buildSync } from 'esbuild'
import { MAX_RUNTIME_BYTES, MAX_RUNTIME_CHUNKS } from './runtime-budget.mjs'

const buildDir = 'build/vue'
const jsDir = 'js'
const cssDir = 'css'
const packageVersion = JSON.parse(readFileSync('package.json', 'utf8')).version
const assetBasename = `${packageVersion.replace(/[^a-zA-Z0-9]+/g, '-')}-imported-credits-v80`
const versionedJsAssetName = `library-main-${assetBasename}.mjs`
const versionedCssAssetName = `library-vue-${assetBasename}.css`
rmSync(buildDir, { recursive: true, force: true })

const vite = spawnSync('vite', ['--mode', 'production', 'build'], {
  stdio: 'inherit',
  shell: process.platform === 'win32',
})

if (vite.status !== 0) {
  process.exit(vite.status ?? 1)
}

// Third-party preserved comments can contain space-before-tab indentation that
// makes git's release-asset hygiene check fail. Normalizing comment indentation
// does not change executable tokens and keeps generated diffs deterministic.
const builtEntry = join(buildDir, 'library-main.mjs')
// This is the final browser entry, not a published library consumed by another
// bundler. Drop unused declarations from the final module and keep dynamic chunks separate.
// Vue repeats string arguments and common static DOM attributes for each control.
// Pool those strings before final minification, keeping the data attributes literal.
function poolStrings(source) {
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
    if (occurrences.length < 2 || (occurrences.length - 1) * (value.length - 2) < 20) continue
    const name = prefix + parts.length
    parts.push('var ' + name + '=' + JSON.stringify(value) + ';\n')
    for (const arg of occurrences) replacements.push({ start: arg.start, end: arg.end, name })
  }
  let end = 0
  for (const arg of replacements.sort((a, b) => a.start - b.start)) {
    parts.push(source.slice(end, arg.start), arg.name)
    end = arg.end
  }
  return parts.join('') + source.slice(end)
}
const optimizedEntry = buildSync({
  stdin: { contents: poolStrings(readFileSync(builtEntry, 'utf8')), resolveDir: buildDir }, bundle: true, format: 'esm', external: ['./*.chunk.mjs'],
  charset: 'utf8', minify: true, legalComments: 'inline', write: false,
}).outputFiles[0].text
writeFileSync(builtEntry, optimizedEntry.replace(/^ +\t/gm, '\t'))

mkdirSync(jsDir, { recursive: true })
mkdirSync(cssDir, { recursive: true })

for (const file of readdirSync(jsDir)) {
  if (/^library-.*\.chunk\.mjs(\.map)?$/.test(file) || file.endsWith('.map')) {
    rmSync(join(jsDir, file), { force: true })
  }
}

const assets = readdirSync(buildDir)
for (const file of assets) {
  if (file === 'library-main.mjs') {
    cpSync(join(buildDir, file), join(jsDir, file))
  } else if (file === 'library-vue.css') {
    cpSync(join(buildDir, file), join(cssDir, file))
  } else if (/^library-.*\.chunk\.mjs(\.map)?$/.test(file)) {
    cpSync(join(buildDir, file), join(jsDir, file))
  }
}

copyFileSync('src/detail-star.js', join(jsDir, 'library-detail.js'))

const cssAsset = join(cssDir, 'library-vue.css')
try {
  writeFileSync(cssAsset, '/* No Vue component CSS emitted for this build. */\n', { flag: 'wx' })
} catch (error) {
  if (error.code !== 'EEXIST') throw error
}
copyFileSync(join(jsDir, 'library-main.mjs'), join(jsDir, versionedJsAssetName))
copyFileSync(cssAsset, join(cssDir, versionedCssAssetName))

// A cached browser only needs the current versioned pair. Previous pairs remain
// available in Git history and must not accumulate in the source checkout.
for (const [directory, pattern, active] of [
  [jsDir, /^library-main-[0-9][\w-]*\.mjs$/, versionedJsAssetName],
  [cssDir, /^library-vue-[0-9][\w-]*\.css$/, versionedCssAssetName],
]) {
  for (const file of readdirSync(directory)) {
    if (pattern.test(file) && file !== active) rmSync(join(directory, file), { force: true })
  }
}

const required = [join(jsDir, 'library-main.mjs'), join(jsDir, 'library-detail.js'), join(jsDir, versionedJsAssetName), cssAsset, join(cssDir, versionedCssAssetName)]
for (const file of required) {
  if (!existsSync(file)) {
    console.error(`Missing expected build asset: ${file}`)
    process.exit(1)
  }
}

const runtimeChunks = readdirSync(jsDir).filter((file) => /^library-.*\.chunk\.mjs$/.test(file)).sort()
const runtimeFiles = [versionedJsAssetName, ...runtimeChunks]
const runtimeBytes = runtimeFiles.reduce((total, file) => total + readFileSync(join(jsDir, file)).byteLength, 0)
if (runtimeChunks.length > MAX_RUNTIME_CHUNKS || runtimeBytes > MAX_RUNTIME_BYTES) {
  console.error(`Bundle budget exceeded: chunks=${runtimeChunks.length}/${MAX_RUNTIME_CHUNKS} bytes=${runtimeBytes}/${MAX_RUNTIME_BYTES}`)
  process.exit(1)
}
const closure = spawnSync(process.execPath, ['scripts/validate-module-closure.mjs', '--directory', jsDir, '--entry', versionedJsAssetName, '--reject-orphans'], { stdio: 'inherit' })
if (closure.status !== 0) process.exit(closure.status ?? 1)

console.log('copied_nextcloud_vue_assets=true')
console.log(`runtime_chunk_count=${runtimeChunks.length}`)
console.log(`runtime_bundle_bytes=${runtimeBytes}`)

writeFileSync('lib/Service/FrontendAssets.php', `<?php
declare(strict_types=1);

namespace OCA\\Library\\Service;

// Generated by scripts/build-vue.mjs.
final class FrontendAssets {
    public const APP_VERSION = '${packageVersion}';
    public const VUE_SCRIPT_ASSET = '${versionedJsAssetName.slice(0, -4)}';
    public const VUE_STYLE_ASSET = '${versionedCssAssetName.slice(0, -4)}';
}
`)
