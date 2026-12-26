document.documentElement.classList.add('js')
const $ = (selector, root = document) => root.querySelector(selector)
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)]

// Menu on small screens
const menu = $('.menu')
menu.addEventListener('click', () => {
  menu.setAttribute('aria-expanded', $('.nav').classList.toggle('open'))
  if ($('.nav').classList.contains('open')) window.scrollTo(0, $('.nav').offsetTop - 80)
})

// Copy buttons
for (const block of $$('.code')) {
  const button = document.createElement('button')
  button.type = 'button'
  button.className = 'copy'
  button.textContent = 'Copy'
  button.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText($('code', block).textContent)
      button.textContent = 'Copied'
    } catch {
      button.textContent = 'Press Ctrl+C'
      getSelection().selectAllChildren($('code', block))
    }
    setTimeout(() => (button.textContent = 'Copy'), 2000)
  })
  block.append(button)
}

// Search
const input = $('#q')
const results = $('#results')
const find = (query) => {
  const words = query.toLowerCase().split(/\s+/).filter(Boolean)
  return window.SEARCH.map((entry) => {
    const title = `${entry.page} ${entry.title}`.toLowerCase()
    const text = entry.text.toLowerCase()
    let score = 0
    for (const word of words) {
      if (!title.includes(word) && !text.includes(word)) return { score: 0 }
      score += (entry.title.toLowerCase().includes(word) ? 8 : 0) + (entry.page.toLowerCase().includes(word) ? 5 : 0)
        + Math.min(text.split(word).length - 1, 4)
    }
    return { entry, score }
  }).filter((hit) => hit.score > 0).sort((a, b) => b.score - a.score).slice(0, 8)
}
const show = () => {
  const query = input.value.trim()
  results.hidden = query === ''
  results.replaceChildren(...find(query).map(({ entry }) => {
    const link = document.createElement('a')
    link.href = entry.url
    const title = document.createElement('strong')
    title.textContent = entry.title || entry.page
    const context = document.createElement('span')
    const at = Math.max(0, entry.text.toLowerCase().indexOf(query.toLowerCase().split(/\s+/)[0]) - 40)
    context.textContent = (entry.title ? `${entry.page}: ` : '') + (at > 0 ? '…' : '') + entry.text.slice(at, at + 110) + '…'
    link.append(title, context)
    return link
  }))
  if (query !== '' && !results.children.length) {
    const none = document.createElement('p')
    none.textContent = `Nothing found for "${query}". Try a single word, such as "cookie".`
    results.append(none)
  }
}
input.addEventListener('input', show)
input.addEventListener('focus', show)
document.addEventListener('click', (event) => { if (!event.target.closest('.search')) results.hidden = true })
document.addEventListener('keydown', (event) => {
  const links = $$('a', results)
  const position = links.indexOf(document.activeElement)
  if (event.key === '/' && !/input|textarea/i.test(document.activeElement.tagName)) {
    event.preventDefault()
    input.focus()
  } else if (event.key === 'Escape' && !results.hidden) {
    input.focus()
    results.hidden = true
  } else if (document.activeElement === input && event.key === 'Enter' && links.length) {
    links[0].click()
  } else if (!results.hidden && (event.key === 'ArrowDown' || event.key === 'ArrowUp') && (position >= 0 || document.activeElement === input)) {
    event.preventDefault()
    const next = position + (event.key === 'ArrowDown' ? 1 : -1)
    ;(next < 0 ? input : links[Math.min(next, links.length - 1)])?.focus()
  }
})

// Home: point at a parameter to see where it comes from
const demo = $('.demo')
if (demo) {
  let pinned = null
  const focus = (source) => {
    demo.toggleAttribute('data-focus', source !== null)
    $$('[data-src]', demo).forEach((part) => part.classList.toggle('on', part.dataset.src === source))
  }
  demo.addEventListener('pointerover', (event) => focus(event.target.closest('[data-src]')?.dataset.src ?? pinned))
  demo.addEventListener('pointerleave', () => focus(pinned))
  $$('.legend button').forEach((button) => button.addEventListener('click', () => {
    pinned = pinned === button.dataset.src ? null : button.dataset.src
    $$('.legend button').forEach((other) => other.setAttribute('aria-pressed', other.dataset.src === pinned))
    focus(pinned)
  }))
  $$('.switch button').forEach((button) => button.addEventListener('click', () => {
    $$('.switch button').forEach((other) => other.setAttribute('aria-pressed', other === button))
    $$('[data-request]').forEach((part) => (part.hidden = part.dataset.request !== button.dataset.show))
  }))
}

// Keep the current page in view in the long navigation
const current = $('.nav [aria-current]')
if (current && current.offsetTop > innerHeight - 200) $('.nav').scrollTop = current.offsetTop - innerHeight / 3
