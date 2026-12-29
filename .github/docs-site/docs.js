;(() => {
  const en = document.documentElement.lang === 'en'
  const base = document.body.dataset.base
  const get = (selector) => document.querySelector(selector)
  const list = (selector) => Array.from(document.querySelectorAll(selector))
  const switcher = get('#language')
  const alternate = switcher.getAttribute('href')
  const content = get('#contents')
  const narrow = matchMedia('(max-width:780px)')
  const decode = (fragment) => {
    try {
      return decodeURIComponent(fragment.slice(1))
    } catch {
      return ''
    }
  }

  // Old links to the site's root used to open the corresponding manual chapter.
  if (get('.home') && location.hash) {
    const manual = get('.cards a')
    location.replace(manual.href + location.search + location.hash)
    return
  }
  if (get('.swagger')) {
    const swagger = get('#swagger-ui')
    const [, group, operationId] = decode(location.hash).split('/')
    // An operation link opens its group first. Clear the filter to browse every group.
    window.swaggerFilter = operationId && group ? group.replaceAll('_', ' ') : true
    let pending = Boolean(operationId)
    let settle
    const stop = () => {
      pending = false
      clearTimeout(settle)
      observer.disconnect()
      window.removeEventListener('scroll', position)
    }
    // Lazy rendering can shift an expanded operation as earlier groups load.
    // Once the layout settles, keep its heading below the sticky navigation.
    const observer = new MutationObserver(() => {
      const filter = get('#swagger-ui .operation-filter-input')
      if (!filter) return
      filter.placeholder = en ? 'Filter by tag or path' : 'Фильтр по группе или пути'
      filter.setAttribute('aria-label', filter.placeholder)
      if (!pending) return stop()
      position()
    })
    function position() {
      clearTimeout(settle)
      settle = setTimeout(() => {
        const op = get('#swagger-ui .opblock.is-open')
        if (!op?.id.endsWith('-' + operationId)) return
        const top = parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop)
        if (Math.abs(op.getBoundingClientRect().top - top) > 3) {
          op.scrollIntoView({ block: 'start', behavior: 'instant' })
        }
      }, 120)
    }
    observer.observe(swagger, { subtree: true, childList: true })
    if (pending) {
      window.addEventListener('scroll', position, { passive: true })
      for (const event of ['pointerdown', 'wheel', 'touchstart', 'keydown'])
        window.addEventListener(event, stop, { once: true, passive: true })
      setTimeout(stop, 5000)
    }
    document.addEventListener('DOMContentLoaded', () => {
      const pairs = JSON.parse(get('#tag-pairs').textContent)
      const sync = () => {
        const parts = location.hash.split('/')
        if (parts[1]) {
          const tag = decode('#' + parts[1]).replaceAll('_', ' ')
          if (Object.hasOwn(pairs, tag)) parts[1] = encodeURIComponent(pairs[tag])
        }
        switcher.href = alternate + parts.join('/')
      }
      sync()
      window.addEventListener('hashchange', sync)
      // Swagger UI uses pushState when an operation is expanded.
      get('#swagger-ui').addEventListener('click', () => setTimeout(sync, 0))
      switcher.addEventListener('focus', sync)
      switcher.addEventListener('click', sync)
    })
  }
  if (content) {
    const menu = list('.toc a')
    const sections = menu.map((a) => document.getElementById(decode(a.hash)))
    const mode = () => {
      content.open = !narrow.matches
    }
    mode()
    narrow.addEventListener('change', mode)
    for (const [i, h] of sections.entries()) {
      const permalink = document.createElement('a')
      permalink.href = menu[i].hash
      permalink.className = 'perma'
      permalink.textContent = '#'
      permalink.setAttribute('aria-label', (en ? 'Link to ' : 'Ссылка на раздел ') + h.textContent)
      h.append(permalink)
      menu[i].addEventListener('click', () => {
        if (narrow.matches) content.open = false
      })
    }
    let previous = -2,
      scheduled = false
    function sync() {
      scheduled = false
      const threshold = parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop) + 10
      let i = -1
      for (let j = 0; j < sections.length; j++) {
        if (sections[j].getBoundingClientRect().top > threshold) break
        i = j
      }
      if (i === previous) return
      menu[previous]?.removeAttribute('aria-current')
      previous = i
      switcher.href = alternate + (i < 0 ? '' : '#' + menu[i].dataset.pair)
      if (i < 0) return
      const selected = menu[i]
      selected.setAttribute('aria-current', 'location')
      const panel = get('aside')
      const rect = panel.getBoundingClientRect()
      const current = selected.getBoundingClientRect()
      if (!narrow.matches && (current.bottom > rect.bottom || current.top < rect.top)) {
        panel.scrollTop += current.top - rect.top - rect.height * 0.35
      }
    }
    function onScroll() {
      if (!scheduled) {
        scheduled = true
        requestAnimationFrame(sync)
      }
    }
    window.addEventListener('scroll', onScroll, { passive: true })
    window.addEventListener('resize', onScroll)
    window.addEventListener('hashchange', onScroll)
    window.addEventListener('pageshow', onScroll)
    sync()
    for (const pre of list('article pre')) {
      const code = pre.querySelector('code')
      if (!code) continue
      pre.dataset.language = code.className.replace('language-', '')
      const copy = document.createElement('button')
      const label = en ? 'Copy' : 'Копировать'
      copy.textContent = label
      copy.addEventListener('click', async () => {
        try {
          await navigator.clipboard.writeText(code.textContent.trimEnd())
          copy.textContent = en ? 'Copied' : 'Скопировано'
        } catch {
          const range = document.createRange()
          range.selectNodeContents(code)
          const selection = window.getSelection()
          selection.removeAllRanges()
          selection.addRange(range)
          copy.textContent = en ? 'Selected' : 'Выделено'
        }
        setTimeout(() => (copy.textContent = label), 2000)
      })
      pre.append(copy)
    }
    for (const code of list('article td code')) {
      const verb = code.textContent.match(/^(GET|PUT|POST|DELETE|PATCH) /)
      if (!verb) continue
      const v = document.createElement('span')
      v.textContent = verb[1]
      v.className = 'verb ' + verb[1]
      code.replaceChildren(v, ' ' + code.textContent.slice(verb[0].length))
    }
  }

  const modal = get('#searchBox'),
    query = get('#query'),
    results = get('#results')
  const normal = (s) => s.toLowerCase().replaceAll('ё', 'е')
  const entries = window.docIndex.map(([path, area, title, text]) => ({
    path,
    area,
    title,
    text,
    head: normal(title),
    body: normal(text),
    section: normal(area),
  }))
  let cursor = -1
  function render() {
    const q = normal(query.value.trim())
    const words = q.split(/\s+/)
    results.replaceChildren()
    cursor = -1
    if (!q) {
      const help = document.createElement('p')
      help.textContent = en
        ? 'Search both APIs and the user guide. Try “preview.mp4” or “video walls”.'
        : 'Поиск по двум API и руководству. Например, «preview.mp4» или «видеостены».'
      results.append(help)
      return
    }
    const found = []
    for (const entry of entries) {
      if (!words.every((w) => entry.head.includes(w) || entry.body.includes(w) || entry.section.includes(w)))
        continue
      const pos = entry.body.indexOf(q)
      const pathMatch =
        entry.body.includes('/' + q.replace(/^\//, '')) &&
        /\b(?:get|put|post|patch|delete) \//.test(entry.body)
      const score =
        (pathMatch ? 24 : 0) +
        (entry.head.includes(q) ? 100 : 0) +
        (pos >= 0 ? 35 : 0) +
        words.filter((w) => entry.head.includes(w)).length * 5 -
        (entry.head === 'endpoint index' || entry.head === 'указатель методов' ? 18 : 0)
      found.push({ entry, score, pos })
    }
    for (const { entry: e, pos } of found.sort((a, b) => b.score - a.score).slice(0, 30)) {
      const a = document.createElement('a')
      a.href = base + e.path
      const category = document.createElement('small')
      category.textContent = e.area
      const title = document.createElement('strong')
      title.textContent = e.title
      a.append(category, title)
      if (e.text) {
        const center = pos >= 0 ? pos : Math.max(0, ...words.map((w) => e.body.indexOf(w)))
        const start = Math.max(0, center - 35)
        const snippet = document.createElement('span')
        snippet.textContent =
          (start ? '…' : '') + e.text.slice(start, start + 150) + (start + 150 < e.text.length ? '…' : '')
        a.append(snippet)
      }
      a.addEventListener('click', () => {
        modal.close()
        if (content && narrow.matches) content.open = false
      })
      results.append(a)
    }
    if (!found.length) {
      const p = document.createElement('p')
      p.textContent = en ? 'No matches. Try a shorter search.' : 'Ничего не найдено. Сократите запрос.'
      results.append(p)
    }
    results.scrollTop = 0
  }
  const open = () => {
    modal.showModal()
    query.focus()
    query.select()
    render()
  }
  get('[data-search]').addEventListener('click', open)
  query.addEventListener('input', render)
  modal.addEventListener('click', (event) => {
    if (event.target === modal) modal.close()
  })
  document.addEventListener('keydown', (e) => {
    if (
      e.key === '/' &&
      !modal.open &&
      !e.ctrlKey &&
      !e.metaKey &&
      !e.altKey &&
      !e.target.closest('input,textarea,select,[contenteditable]')
    ) {
      e.preventDefault()
      open()
    }
    if (!modal.open || e.target !== query) return
    const links = list('#results a')
    if (!links.length) return
    if (e.key === 'Enter') {
      e.preventDefault()
      links[Math.max(cursor, 0)].click()
    } else if (['ArrowDown', 'ArrowUp'].includes(e.key)) {
      e.preventDefault()
      links[cursor]?.classList.remove('selected')
      cursor =
        cursor < 0
          ? e.key === 'ArrowDown'
            ? 0
            : links.length - 1
          : (cursor + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length
      links[cursor].classList.add('selected')
      links[cursor].scrollIntoView({ block: 'nearest' })
    }
  })
})()
