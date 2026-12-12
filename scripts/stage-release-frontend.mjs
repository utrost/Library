import { existsSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { transformSync } from 'esbuild'
import { MAX_PACKAGE_FRONTEND_BYTES } from './runtime-budget.mjs'
import { releaseFrontendFiles } from './release-frontend-manifest.mjs'

const [stage, version] = process.argv.slice(2)
if (!stage || !version) throw new Error('Usage: stage-release-frontend.mjs STAGE VERSION')
const allowed = new Set(releaseFrontendFiles(version))
for (const directory of ['js', 'css']) {
  for (const name of readdirSync(join(stage, directory))) {
    const relative = `${directory}/${name}`
    if (!allowed.has(relative)) rmSync(join(stage, relative), { recursive: true, force: true })
  }
}
const missing = [...allowed].filter((name) => !existsSync(join(stage, name)))
if (missing.length) throw new Error(`Missing release frontend assets: ${missing.join(', ')}`)
// Keep source styles readable. The versioned Vue stylesheet is already minified by Vite.
for (const name of readdirSync(join(stage, 'css'))) {
  if (!name.endsWith('.css') || name.startsWith('library-vue-')) continue
  const path = join(stage, 'css', name)
  const style = transformSync(readFileSync(path, 'utf8'), { loader: 'css', minify: true, legalComments: 'inline' })
  writeFileSync(path, style.code)
}

// Keep standalone scripts readable in source and minify them in the archive.
for (const name of ['reading-apps', 'library-shell', 'library-reader-v5', 'library-dashboard', 'library-help', 'background-jobs', 'scan-progress-worker', 'settings-operations', 'settings-folder-picker-dialog']) {
  const script = join(stage, 'js', name + '.js')
  const result = transformSync(readFileSync(script, 'utf8'), { loader: 'js', minify: true, legalComments: 'inline' })
  writeFileSync(script, result.code)
}

const bytes = [...allowed].reduce((total, name) => total + statSync(join(stage, name)).size, 0)
if (bytes > MAX_PACKAGE_FRONTEND_BYTES) throw new Error(`Package frontend budget exceeded: ${bytes}/${MAX_PACKAGE_FRONTEND_BYTES}`)
console.log(`package_frontend_bytes=${bytes}`)
console.log(`package_frontend_files=${allowed.size}`)
