// Check the local Pages output without contacting a server.
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { dirname, join, relative, resolve } from 'node:path'
import { pathToFileURL, fileURLToPath } from 'node:url'
import assert from 'node:assert/strict'
import { parse } from 'yaml'

assert(process.argv[2], 'Usage: node check.mjs <built directory>')
const out = resolve(process.argv[2])
const read = (f) => readFileSync(f, 'utf8')
const anchors = new Map()
const files = readdirSync(out, { recursive: true })
  .map((name) => join(out, name))
  .filter((file) => file.endsWith('.html'))
assert.equal(files.length, 12)
const links = []
const swaggerLinks = new Set()
for (const file of files) {
  const html = read(file)
    .replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, '')
    .replace(/data:image\/[^;]+;base64,[A-Za-z0-9+/=]+/g, '')
  const ids = [...html.matchAll(/ id="([^"]+)"/g)].map((m) => m[1])
  assert.equal(new Set(ids).size, ids.length, file + ' duplicate anchor')
  anchors.set(file, new Set(ids))
  for (const [, value] of html.matchAll(/ (?:href|src)="([^"]+)"/g)) {
    const url = new URL(value.replaceAll('&amp;', '&'), pathToFileURL(file))
    if (url.protocol === 'https:') continue
    assert.equal(url.protocol, 'file:', value)
    links.push([file, fileURLToPath(url), decodeURIComponent(url.hash.slice(1))])
  }
}
for (const [file, to, hash] of links) {
  const info = relative(out, file) + ' → ' + relative(out, to) + '#' + hash
  assert(!relative(out, to).startsWith('..') && statSync(to).isFile(), info)
  if (to.endsWith('/swagger.html') && hash) {
    swaggerLinks.add(relative(out, to) + '#' + hash)
  } else assert(!hash || anchors.get(to)?.has(hash), info)
}
for (const item of ['dvr', 'portal']) {
  const operations = (lang) => {
    const data = parse(read(join(out, 'openapi/sesame-' + item + lang + '.openapi.yaml')), {
      maxAliasCount: 0,
    })
    const ui = 'api/' + item + '/' + (lang ? '' : 'en/') + 'swagger.html'
    for (const methods of Object.values(data.paths)) {
      for (const op of Object.values(methods)) {
        if (!op.operationId) continue
        const url = ui + '#/' + op.tags[0] + '/' + op.operationId
        assert(swaggerLinks.delete(url), url + ' not in endpoint index')
      }
    }
    return Object.entries(data.paths).flatMap(([path, defs]) =>
      Object.entries(defs)
        .filter(([m]) => ['get', 'put', 'patch', 'post', 'delete'].includes(m))
        .map(([m, def]) => [path, m, def.operationId]),
    )
  }
  const en = operations('')
  assert.deepEqual(en, operations('.ru'))
  assert(en.every(([, , id]) => id) && en.length === new Set(en.map((row) => row[2])).size)
  // Compare both Markdown indexes with the OpenAPI contract. The authorization
  // callback is documented for administrators and is called only by SesameDVR.
  const expected = en.map(([path, method]) => method.toUpperCase() + ' ' + path).sort()
  const docRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../../docs')
  const stem = item === 'dvr' ? 'sesame-dvr-api' : 'SESAME-PORTAL-API'
  const examples = []
  for (const lang of ['ru', 'en']) {
    const text = read(join(docRoot, stem + '.' + lang + '.md'))
    const index = text.split(/^## (?:Указатель методов|Endpoint index)$/m)
    assert.equal(index.length, 2, stem + ' ' + lang + ' endpoint index')
    const actual = [...index[1].matchAll(/^\| `(\S+)` \| ([A-Z, ]+) \|/gm)]
      .flatMap(([, path, verbs]) => verbs.split(', ').map((m) => m + ' ' + path))
      .sort()
    if (item === 'portal') {
      const callback = actual.indexOf('GET /api/sesamedvr/auth')
      assert(callback >= 0)
      actual.splice(callback, 1)
    }
    assert.deepEqual(actual, expected, stem + ' ' + lang + ' methods')
    const fences = [...text.matchAll(/^ *```(\w+)\n([\s\S]*?)^ *```$/gm)]
    for (const [, type, code] of fences) if (type === 'json') JSON.parse(code)
    examples.push(fences.map(([, type]) => type))
  }
  assert.deepEqual(...examples)
  console.log(
    item,
    en.length,
    'matched OpenAPI operations and index entries,',
    examples[0].length,
    'examples per language',
  )
}
assert.deepEqual([...swaggerLinks], [], 'Unresolved Swagger UI links')
console.log(files.length, 'HTML pages,', links.length, 'internal links and asset references checked')
