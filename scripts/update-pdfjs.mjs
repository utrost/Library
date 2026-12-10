// Reproduce Library's PDF runtime from an authenticated upstream distribution.
import {createHash} from 'node:crypto'
import {execFileSync} from 'node:child_process'
import {mkdirSync, readFileSync, writeFileSync} from 'node:fs'
import {resolve} from 'node:path'
import {transform} from 'esbuild'

const archive = resolve(process.argv[2])
const digest = 'fcbe9ba21d9911843e3502adc178a7f549a524a4055f887bedc942e5490c6ba1'
if (createHash('sha256').update(readFileSync(archive)).digest('hex') !== digest) throw Error('Unexpected PDF.js release digest')
const root = new URL('../reader/pdfjs/', import.meta.url)
const names = execFileSync('unzip',['-Z1',archive],{encoding:'utf8'}).trim().split('\n')
for (const name of names) {
    if (!/^(?:LICENSE|build\/pdf(?:\.worker)?\.mjs|web\/(?:cmaps|standard_fonts|iccs|wasm)\/[^/]+)$/.test(name)) continue
    let bytes = execFileSync('unzip',['-p',archive,name],{maxBuffer:8 * 1024 * 1024})
    if (name.endsWith('.mjs')) {
        let source = bytes.toString('utf8')
        const notice = source.slice(0,source.indexOf('*/',source.indexOf('pdfjsVersion')) + 2)
        if (!notice.includes('@licend') || !notice.includes('6.5.438')) throw Error('Missing PDF.js attribution or version')
        if (name === 'build/pdf.worker.mjs') {
            const original = String.raw`return stringToPDFString(item, true).replaceAll("\\\\", "\\").replaceAll("\\/", "/").replaceAll("\\", "/");`
            const once = String.raw`return stringToPDFString(item, true).replace(/\\(?:\\|\/)?/g, "/");`
            if (!source.includes(original)) throw Error('Review the upstream FileSpec change')
            source = source.replace(original, () => once)
        }
        // The generic distribution retains unused print/scripting helpers with unbound webpack imports.
        // Remove unreachable declarations while preserving identifiers and readable, unminified source.
        const result = await transform(source,{format:'esm',target:'esnext',treeShaking:true,legalComments:'inline',
            banner:notice + '\n/* Library build: unused declarations removed; FileSpec separators normalized in the worker. */'})
        bytes = Buffer.from(result.code)
    }
    const target = new URL(name.replace(/^(build|web)\//,''),root)
    if (process.argv.includes('--check')) {
        if (!bytes.equals(readFileSync(target))) throw Error('PDF.js asset differs: ' + name)
    } else {
        mkdirSync(new URL('.', target),{recursive:true})
        writeFileSync(target,bytes)
    }
}
