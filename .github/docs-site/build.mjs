// Static documentation for GitHub Pages. Build from the same sources that readers see on GitHub.
import { readFileSync, writeFileSync, mkdirSync, existsSync, lstatSync, readdirSync } from 'node:fs'
import { dirname, join, relative, resolve, posix } from 'node:path'
import { fileURLToPath } from 'node:url'
import assert from 'node:assert/strict'
import { marked } from 'marked'
import Slugger from 'github-slugger'
import { parse as parseYAML } from 'yaml'

const here = dirname(fileURLToPath(import.meta.url))
const docs = resolve(here, '../../docs')
assert(process.argv[2], 'Usage: node build.mjs <empty output directory>')
const out = resolve(process.argv[2])
assert(!existsSync(out) || readdirSync(out).length === 0, 'Use an empty output directory')
const read = (file) => {
  const stat = lstatSync(file)
  assert(stat.isFile() && stat.size, file)
  return readFileSync(file, 'utf8')
}
const emit = (file, data) => {
  const dest = resolve(out, file)
  assert(!relative(out, dest).startsWith('..'))
  mkdirSync(dirname(dest), { recursive: true })
  writeFileSync(dest, data, { flag: 'wx' })
}
const languages = ['ru', 'en']
const products = ['dvr', 'portal']
const titles = { dvr: 'SesameDVR API', portal: 'SesamePortal API' }
const other = (lang) => (lang === 'ru' ? 'en' : 'ru')
const name = (product, lang) => (product === 'dvr' ? 'sesame-dvr-api.' : 'SESAME-PORTAL-API.') + lang + '.md'
const spec = (product, lang) => 'openapi/sesame-' + product + (lang === 'ru' ? '.ru' : '') + '.openapi.yaml'
const page = (section, lang, swagger = false) =>
  (section ? section + '/' : '') + (lang === 'en' ? 'en/' : '') + (swagger ? 'swagger' : 'index') + '.html'
const api = (product, lang, swagger = false) => page('api/' + product, lang, swagger)
const link = (from, to) => posix.relative(posix.dirname(from), to)
const esc = (s) =>
  s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;')
const json = (obj) => JSON.stringify(obj).replaceAll('<', '\\u003c')
const plain = (html) =>
  html
    .replace(/<[^>]*>/g, ' ')
    .replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/\s+/g, ' ')
    .trim()
const sources = {},
  search = { ru: [], en: [] }
const host = 'https://rosteleset.github.io/SesamePortal/'
const repository = 'https://github.com/rosteleset/SesamePortal/blob/main/docs/'
const siteNames = { ru: 'Документация', en: 'Documentation' }
const guideNames = { ru: 'Руководство', en: 'User guide' }
const swagger = join(here, 'node_modules/swagger-ui-dist')
for (const file of [
  'swagger-ui-bundle.js',
  'swagger-ui.css',
  'swagger-ui-bundle.js.LICENSE.txt',
  'LICENSE',
  'NOTICE',
]) {
  emit('assets/swagger/' + file, read(join(swagger, file)))
}
for (const file of ['docs.css', 'docs.js']) emit('assets/' + file, read(join(here, file)))
emit('assets/brand.svg', read(join(docs, '../public/assets/brand-mark.svg')))

for (const lang of languages) {
  const en = lang === 'en'
  const manual = page('user-manual', lang)
  let html = read(join(docs, 'user-manual', en ? 'index.en.html' : 'index.html'))
  // The standalone guide links to Pages. Use the bundled references when browsing offline.
  for (const product of products) {
    const target = api(product, lang)
    const online = host + posix.dirname(target) + '/'
    html = html.replaceAll('href="' + online + '"', 'href="' + link(manual, target) + '"')
  }
  const header = '<header class="masthead">'
  assert(html.includes(header))
  const nav =
    '<p style="display:flex;flex-wrap:wrap;gap:.4em 1em;font-size:.92em">' +
    ['', 'dvr', 'portal']
      .map(
        (key) =>
          '<a href="' +
          link(manual, key ? api(key, lang) : page('', lang)) +
          '">' +
          (titles[key] || siteNames[lang]) +
          '</a>',
      )
      .join('') +
    '</p>'
  const old = 'href="index' + (en ? '' : '.en') + '.html" data-pages='
  assert(html.includes(old))
  emit(
    manual,
    html
      .replace(header, header + nav)
      .replace(old, 'href="' + link(manual, page('user-manual', other(lang))) + '" data-pages='),
  )
  // Keep the text for local search, without embedding a second copy of the screenshots.
  const readable = html.split('</main>')[0].replace(/<img\b[^>]*>/gi, ' ')
  const chapters = [...readable.matchAll(/<section id="([^"]+)"[^>]*>\s*<h[2-5][^>]*>([\s\S]*?)<\/h[2-5]>/g)]
  for (const [i, match] of chapters.entries()) {
    const [, id, heading] = match
    const excerpt = readable.slice(match.index + match[0].length, chapters[i + 1]?.index ?? readable.length)
    search[lang].push([manual + '#' + id, guideNames[lang], plain(heading), plain(excerpt)])
  }
  assert(search[lang].length > 100, 'Manual headings missing')
  for (const product of products) {
    const path = api(product, lang)
    const yaml = read(join(docs, spec(product, lang)))
    const schema = parseYAML(yaml, { maxAliasCount: 0 })
    assert(schema.openapi.startsWith('3.') && Object.keys(schema.paths).length)
    emit(spec(product, lang), yaml)
    // The top Markdown links already appear in the navigation and sidebar.
    const md = read(join(docs, name(product, lang)))
      .replace(/^\[(?:English|Русский)\].*$/m, '')
      .replace(/^\[(?:Первый запрос|First request|Быстрый старт|Quick start)\].*$/m, '')
    const slugger = new Slugger()
    const headings = []
    const renderer = new marked.Renderer()
    renderer.heading = function ({ tokens, depth }) {
      const content = this.parser.parseInline(tokens)
      const title = plain(content)
      const id = slugger.slug(title)
      if (depth > 1) headings.push({ id, title, depth })
      return '<h' + depth + ' id="' + esc(id) + '">' + content + '</h' + depth + '>\n'
    }
    renderer.html = ({ text }) => esc(text)
    let body = marked.parse(md, { renderer, gfm: true })
    const ids = [...body.matchAll(/<h\d id="([^"]+)"/g)].map((m) => m[1])
    assert.equal(ids.length, headings.length + 1)
    body = body
      .replace(/<table>/g, '<div class="table" tabindex="0"><table>')
      .replace(/<\/table>/g, '</table></div>')
    body = body.replace(/href="([^"]+)"/g, (_, raw) => {
      let url = raw.replaceAll('&amp;', '&')
      if (url.startsWith(host)) {
        url = url.slice(host.length)
        if (url.split('#')[0].endsWith('/')) url = url.replace(/\/(#|$)/, '/index.html$1')
        return 'href="' + esc(link(path, url)) + '"'
      }
      if (/^(https?:|#)/.test(url)) return 'href="' + esc(url) + '"'
      const [file, hash] = url.split('#')
      let dest = null
      for (const l of languages) {
        if (file === 'user-manual/index' + (l === 'ru' ? '' : '.en') + '.html') dest = page('user-manual', l)
        for (const p of products) {
          if (file === name(p, l)) dest = api(p, l)
          if (file === spec(p, l)) dest = file
        }
      }
      if (!dest) {
        assert(/^[a-zA-Z0-9._-]+\.md$/.test(file) && existsSync(join(docs, file)), url)
        return 'href="' + esc(repository + url) + '"'
      }
      return 'href="' + esc(link(path, dest) + (hash ? '#' + hash : '')) + '"'
    })
    // Link each verb in the endpoint index to its own operation in Swagger UI.
    const indexStart = body.lastIndexOf('<h2 ')
    const summary = body
      .slice(indexStart)
      .replace(
        '<th>' + (en ? 'Methods' : 'Методы') + '</th>',
        '<th>' + (en ? 'Methods in Swagger UI' : 'Методы в Swagger UI') + '</th>',
      )
      .replace(/<td><code>(\/[^<]+)<\/code><\/td>\s*<td>([A-Z, ]+)<\/td>/g, (row, route, methods) => {
        if (product === 'portal' && route === '/api/sesamedvr/auth') return row
        return row.replace(
          '>' + methods + '<',
          '>' +
            methods
              .split(', ')
              .map((method) => {
                const op = schema.paths[route][method.toLowerCase()]
                const hash = '#/' + encodeURIComponent(op.tags[0]) + '/' + encodeURIComponent(op.operationId)
                return '<a class="verb ' + method + '" href="swagger.html' + hash + '">' + method + '</a>'
              })
              .join(' ') +
            '<',
        )
      })
    body = body.slice(0, indexStart) + summary
    for (const [i, h] of headings.entries()) {
      const start = body.indexOf('<h' + h.depth + ' id="' + h.id + '"')
      const next = headings[i + 1]
      const end = next ? body.indexOf('<h' + next.depth + ' id="' + next.id + '"') : body.length
      assert(start >= 0 && end > start, h.id)
      search[lang].push([path + '#' + h.id, titles[product], h.title, plain(body.slice(start, end))])
    }
    sources[path] = { headings, body, schema }
  }
  emit('assets/search.' + lang + '.js', 'window.docIndex=' + json(search[lang]) + '\n')
}

// Inline local references only for the viewer. This allows deep links to work
// when a file URL with a fragment is used as the base by Swagger UI.
function viewerSpec(schema) {
  function expand(value, stack = []) {
    if (Array.isArray(value)) return value.map((item) => expand(item, stack))
    if (value === null || typeof value !== 'object') return value
    if (Object.hasOwn(value, '$ref')) {
      const { $ref, ...extra } = value
      assert($ref.startsWith('#/components/') && !stack.includes($ref), $ref)
      let target = schema
      for (const field of $ref.slice(2).split('/')) {
        const key = field.replaceAll('~1', '/').replaceAll('~0', '~')
        assert(Object.hasOwn(target, key), $ref)
        target = target[key]
      }
      return expand({ ...target, ...extra }, [...stack, $ref])
    }
    return Object.fromEntries(Object.entries(value).map(([field, item]) => [field, expand(item, stack)]))
  }
  return expand(schema)
}

function layout(path, lang, title, product, contents, alt, extra = '') {
  const en = lang === 'en'
  const base = '../'.repeat(path.split('/').length - 1)
  const anchor = (to, text, active) =>
    '<a href="' + link(path, to) + '"' + (active ? ' aria-current="page"' : '') + '>' + text + '</a>'
  const tabs = [
    anchor(page('user-manual', lang), guideNames[lang]),
    ...products.map((p) => anchor(api(p, lang), titles[p], product === p)),
  ].join('')
  const label = en ? 'Search documentation' : 'Поиск по документации'
  const langs = languages
    .map((l) =>
      l === lang
        ? '<span aria-current="true">' + l.toUpperCase() + '</span>'
        : '<a id="language" hreflang="' +
          l +
          '" href="' +
          link(path, alt) +
          '" title="' +
          (en ? 'Русский' : 'English') +
          '">' +
          l.toUpperCase() +
          '</a>',
    )
    .join('')
  const find =
    '<button class="find" data-search aria-label="' +
    label +
    '"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><circle cx="10" cy="10" r="7"/><path d="M15 15l6 6"/></svg><span>' +
    (en ? 'Search' : 'Поиск') +
    '</span><kbd>/</kbd></button>'
  const top =
    '<div class="top"><div class="bar"><a class="brand" href="' +
    link(path, page('', lang)) +
    '"><img src="' +
    base +
    'assets/brand.svg" alt="" width="31" height="31">Sesame</a><nav>' +
    tabs +
    '</nav>' +
    find +
    '<div class="languages">' +
    langs +
    '</div></div></div>'
  const dialog =
    '<dialog id="searchBox" aria-label="' +
    label +
    '"><form method="dialog"><input id="query" type="search" autocomplete="off" placeholder="' +
    label +
    '" aria-label="' +
    label +
    '"><button aria-label="' +
    (en ? 'Close' : 'Закрыть') +
    '">×</button></form><div id="results" aria-live="polite"></div></dialog>'
  emit(
    path,
    '<!doctype html>\n<html lang="' +
      lang +
      '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title>' +
      esc(title) +
      ' · Sesame</title><link rel="icon" href="' +
      base +
      'assets/brand.svg"><link rel="stylesheet" href="' +
      base +
      'assets/docs.css"></head>\n<body data-base="' +
      base +
      '">' +
      top +
      contents +
      dialog +
      '<script src="' +
      base +
      'assets/search.' +
      lang +
      '.js"></script><script src="' +
      base +
      'assets/docs.js"></script>' +
      extra +
      '</body></html>\n',
  )
}
for (const lang of languages) {
  const en = lang === 'en'
  const alt = other(lang)
  const home = page('', lang)
  const entries = [
    [
      page('user-manual', lang),
      en ? 'User and administrator guide' : 'Руководство пользователя',
      en
        ? 'Set up a server, connect a camera, manage storage and work with video in the browser.'
        : 'Настройте сервер, подключите камеры, выберите хранилище и откройте архив в браузере.',
      'M12 6C8 3 4 4 2 5v14c3-1 6-1 10 1 4-2 7-2 10-1V5c-3-1-6-2-10 1v14',
    ],
    [
      api('dvr', lang),
      titles.dvr,
      en
        ? 'Embed video, find a recording by time, download MP4 and manage streams over HTTP.'
        : 'Встройте видео в приложение, найдите запись по времени, скачайте MP4 и управляйте потоками по HTTP.',
      'M8 5L2 12l6 7M16 5l6 7-6 7M14 3l-4 18',
    ],
    [
      api('portal', lang),
      titles.portal,
      en
        ? 'Get playback links, set camera permissions and integrate users, groups and video walls.'
        : 'Получите ссылки на видео, настройте права на камеры, управляйте пользователями, группами и видеостенами.',
      'M3 4h7v7H3zM14 4h7v7h-7zM3 15h7v6H3zM14 15h7v6h-7z',
    ],
  ]
  let cards = entries
    .map(
      ([url, label, desc, icon]) =>
        '<a class="card" href="' +
        link(home, url) +
        '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"><path d="' +
        icon +
        '"/></svg><h2>' +
        label +
        '</h2><p>' +
        desc +
        '</p><span>' +
        (en ? 'Open' : 'Открыть') +
        ' &nbsp;→</span></a>',
    )
    .join('')
  let topics = [
    [
      api('dvr', lang),
      en ? 'get-a-single-frame-from-the-archive' : 'как-получить-один-кадр-из-архива',
      en ? 'Get a frame by time' : 'Получить кадр по времени',
    ],
    [api('dvr', lang), en ? 'export-mp4' : 'выгрузка-mp4', en ? 'Export MP4' : 'Скачать MP4'],
    [
      api('portal', lang),
      'get-apiportalv1camerasidplayback',
      en ? 'Get camera URLs' : 'Получить ссылки на камеру',
    ],
    [page('user-manual', lang), 'history', en ? 'Feature history' : 'Хронология'],
  ]
  const landing =
    '<main class="home"><div class="eyebrow">SesameDVR &nbsp;/&nbsp; SesamePortal</div><h1>' +
    siteNames[lang] +
    '</h1><div class="cards">' +
    cards +
    '</div><h3>' +
    (en ? 'Quick links' : 'Быстрые ссылки') +
    '</h3><div class="shortcuts">' +
    topics
      .map(
        ([to, id, label]) => '<a href="' + link(home, to) + '#' + id + '">' + label + ' <span>↗</span></a>',
      )
      .join('') +
    '</div></main>'
  layout(home, lang, siteNames[lang], null, landing, page('', alt), '')
  for (const product of products) {
    const path = api(product, lang)
    const { headings, body, schema } = sources[path]
    const paired = sources[api(product, alt)]
    assert.deepEqual(
      headings.map((h) => h.depth),
      paired.headings.map((h) => h.depth),
      'RU/EN structure: ' + product,
    )
    const toc = headings
      .map(
        ({ id, title, depth }, i) =>
          '<a href="#' +
          esc(id) +
          '" data-pair="' +
          esc(paired.headings[i].id) +
          '" class="level' +
          depth +
          '">' +
          esc(title) +
          '</a>',
      )
      .join('')
    const actions =
      '<div class="actions"><a href="' +
      link(path, api(product, lang, true)) +
      '">Swagger UI ↗</a><a href="' +
      link(path, spec(product, lang)) +
      '" download>OpenAPI ↓</a><a href="' +
      repository +
      name(product, lang) +
      '">Markdown ↗</a></div>'
    const menu =
      '<aside><details id="contents" open><summary>' +
      (en ? 'Contents' : 'Оглавление') +
      '</summary><div class="toc">' +
      toc +
      '</div></details></aside>'
    layout(
      path,
      lang,
      titles[product],
      product,
      '<main class="reader">' + menu + '<article>' + actions + body + '</article></main>',
      api(product, alt),
    )
    const ui = api(product, lang, true)
    const assets = link(ui, 'assets/swagger')
    const note = en
      ? 'Reference only. Swagger UI does not send requests to your server.'
      : 'Справочный режим. Swagger UI не отправляет запросы на ваш сервер.'
    const tagPairs = {}
    for (const [route, methods] of Object.entries(schema.paths)) {
      for (const [method, operation] of Object.entries(methods)) {
        if (!operation.tags) continue
        const tag = operation.tags[0]
        const otherTag = paired.schema.paths[route][method].tags[0]
        tagPairs[tag] = otherTag
      }
    }
    const container =
      '<main class="swagger"><p><a href="index.html">← ' +
      titles[product] +
      '</a> · <a href="swagger.html">' +
      (en ? 'All operations' : 'Все методы') +
      '</a> · <a href="' +
      link(ui, spec(product, lang)) +
      '" download>OpenAPI ↓</a></p><p>' +
      note +
      '</p><div id="swagger-ui"></div></main>'
    const uiScript =
      '<link rel="stylesheet" href="' +
      assets +
      '/swagger-ui.css"><script src="' +
      assets +
      '/swagger-ui-bundle.js"></script><script type="application/json" id="tag-pairs">' +
      json(tagPairs) +
      '</script><script>SwaggerUIBundle({spec:' +
      json(viewerSpec(schema)) +
      ',dom_id:"#swagger-ui",validatorUrl:null,deepLinking:true,filter:window.swaggerFilter,defaultModelsExpandDepth:-1,supportedSubmitMethods:[],presets:[SwaggerUIBundle.presets.apis]})</script>'
    layout(ui, lang, 'Swagger UI · ' + titles[product], product, container, api(product, alt, true), uiScript)
    console.log(path, headings.length, 'headings,', Object.keys(schema.paths).length, 'OpenAPI paths')
  }
}
