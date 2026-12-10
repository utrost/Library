// Compare discovery, broad indexed search, selective search and an empty result.
import { execFileSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { performance } from 'node:perf_hooks'
import { createTemporaryAppPassword } from '../temporary-app-password.mjs'

const [container, output] = process.argv.slice(2)
const user = process.env.PW_USER
const origin = new URL(process.env.PW_BASE_URL)
const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8', maxBuffer: 8 * 1024 * 1024 }).trim()
if (origin.protocol !== 'http:' || origin.hostname !== '127.0.0.1' || !origin.port || user !== 'library-smoke'
    || docker('inspect', '--format', '{{index .Config.Labels "library.disposable"}}', container) !== 'personal-lists') {
  throw Error('Expected the disposable reader catalogue and loopback HTTP origin')
}
const run = 'opds-' + randomBytes(8).toString('hex')
const profile = readFileSync(join(output, 'profiler-key'), 'utf8').trim()
const occ = (...args) => docker('exec', '-u', 'www-data', container, 'php', 'occ', ...args)

function service(code, input) {
  return execFileSync('docker', ['exec', '-i', '-u', 'www-data', container, 'php', '-r',
    'require "lib/base.php"; $input=json_decode(stream_get_contents(STDIN),true);' + code],
  {input: JSON.stringify(input), encoding: 'utf8'}).trim()
}

const coverage = JSON.parse(service(String.raw`$db=\OCP\Server::get(\OCP\IDBConnection::class);
  $r=$db->executeQuery('SELECT COUNT(*) AS total, COUNT(search_index_version) AS indexed_rows,
      MIN(search_index_version) AS oldest_version, MAX(search_index_version) AS newest_version
      FROM *PREFIX*library_items WHERE user_id=?',[$input]);
  echo json_encode($r->fetch());`, user))
const count = Number(coverage.total)
if (![200, 250000].includes(count) || count !== Number(coverage.indexed_rows)
    || Number(coverage.oldest_version) < 1 || coverage.oldest_version !== coverage.newest_version) {
  throw Error('Expected a fully indexed small or scale catalogue. Seed with --index-search.')
}

const issued = createTemporaryAppPassword(container, user, run)
const secret = issued.trim().split(/\s+/).pop()
let login
try {
  login = service(String.raw`$connections=\OCP\Server::get(\OCA\Library\Reader\ReaderConnections::class);
    echo $connections->create($input[0],$input[1],'opds',$input[2])['login'];`, [user, run, secret])
  const headers = {authorization: 'Basic ' + Buffer.from(user + ':' + secret).toString('base64'), 'X-Library-Benchmark': profile}
  const matrix = {
    browse: {query: '', expected: 24},
    broad: {query: 'epub', expected: 24},
    path: {query: 'LibraryLists', expected: 24},
    selective: {query: 'Reader', expected: 24},
    mixed: {query: 'catalogue endneedle', expected: 2},
    empty: {query: 'AbsentFixtureTitleXYZ', expected: 0},
    absent: {query: 'catalogue absentxyz', expected: 0},
  }
  const samples = []
  for (let trial = 0; trial < 12; ++trial) {
    for (const [kind, {query, expected}] of Object.entries(matrix)) {
      const feed = new URL('/apps/library/opds', origin)
      feed.searchParams.set('view', 'books')
      if (query) feed.searchParams.set('q', query)
      const id = run + '-' + kind + '-' + trial + (trial === 0 ? '-plan' : '')
      const start = performance.now()
      const response = await fetch(feed, {
        headers: {...headers, 'X-Library-Benchmark-Id': id}, redirect: 'error', signal: AbortSignal.timeout(60000),
      })
      const xml = await response.text()
      const elapsed = performance.now() - start
      const entries = (xml.match(/<entry>/g) ?? []).length
      if (response.status !== 200 || !xml.includes('<feed') || entries !== expected) {
        throw Error(kind + ' returned HTTP ' + response.status + ', entries ' + entries)
      }
      samples.push({id, kind, elapsed, entries, bytes: Buffer.byteLength(xml)})
    }
  }

  const lines = docker('exec', container, 'grep', '-F', '"id":"' + run + '-', '/tmp/library-performance-http.jsonl')
  const rows = new Map(lines.split('\n').map(line => {
    const row = JSON.parse(line)
    return [row.id, row]
  }))
  if (samples.some(sample => !rows.has(sample.id))) throw Error('HTTP profiler missed a benchmark request')
  for (const kind of Object.keys(matrix)) {
    const data = samples.filter(sample => sample.kind === kind)
    const latency = data.map(sample => sample.elapsed).sort((a, b) => a - b)
    const counts = data.map(sample => rows.get(sample.id).sql.count)
    const peaks = data.map(sample => rows.get(sample.id).peakMemoryBytes)
    console.log(count, kind, 'p50/p95 ms', Math.round(latency[5]), Math.round(latency[11]),
      'SQL', Math.min(...counts), Math.max(...counts), 'peak bytes', Math.max(...peaks), 'entries', data[0].entries)
  }
  writeFileSync(join(output, run + '.json'), JSON.stringify({count, samples, requests: [...rows.values()]}), {mode: 0o600})
} finally {
  try {
    if (login) service(String.raw`\OCP\Server::get(\OCA\Library\Reader\ReaderConnections::class)->revoke($input[0],$input[1]);`, [user, login])
  } finally {
    for (const token of JSON.parse(occ('user:auth-tokens:list', user, '--output=json'))) {
      if (token.name === run) occ('user:auth-tokens:delete', user, String(token.id))
    }
  }
}
