// The search box a Site's layout writes: a hidden `<form data-search="/search/<lang>">` with a search
// input and an element marked `data-search-results`. Without JavaScript the form stays hidden. The form's
// data attributes hold the words the results show, in the Page's language; `{query}` and `{total}` are
// filled in.
import { searchIndex } from "./index.js"

/** Hits shown at once. Each one costs its fragment, so a visitor loads more only on request. */
const PAGE = 5

const DEFAULTS = {
  none: "No results for “{query}”",
  one: "1 result",
  count: "{total} results",
  more: "More results",
  pdf: "PDF",
  audio: "Audio",
  video: "Video",
}

const element = (name, attributes = {}, ...children) => {
  const node = document.createElement(name)
  for (const [key, value] of Object.entries(attributes)) node.setAttribute(key, value)
  node.append(...children)
  return node
}

export function mount(form) {
  const input = form.querySelector('input[type="search"]')
  const results = form.querySelector("[data-search-results]")
  const words = { ...DEFAULTS, ...form.dataset }
  const say = (key, values) => words[key].replace(/\{(\w+)\}/g, (_, name) => String(values[name] ?? ""))
  const lang = form.dataset.search.split("/").filter(Boolean).at(-1)
  const index = searchIndex({ base: form.dataset.search.replace(/\/$/, ""), lang })
  // Each search counts up, so an answer to an older one, which can arrive later, is dropped.
  let latest = 0

  const hitItem = async (hit, terms) => {
    const [{ url, title }, text] = await Promise.all([index.page(hit), index.text(hit)])
    // A file is a hit by its own URL. Its kind goes before its title.
    const kind = url.startsWith("/media/") ? (/\.mp4$/.test(url) ? "video" : /\.(mp3|m4a|wav)$/.test(url) ? "audio" : "pdf") : null
    const link = element("a", { href: url }, title || url.split("/").at(-1))
    if (kind !== null) link.prepend(element("span", { "data-search-kind": kind }, words[kind]), " ")
    const excerpt = element("p")
    // A fragment holds one Field or line of a PDF per line, which would run together in a paragraph.
    for (const [part, marked] of index.excerpt(text, terms)) excerpt.append(marked ? element("mark", {}, part) : part.replace(/\s*\n\s*/g, " · "))
    return element("li", {}, link, excerpt)
  }

  // Hits of an index version that is gone by now have no text to fetch, so the search starts over on
  // the new one, unless the visitor has typed on since.
  const show = async (query, typing, again = true) => {
    const run = ++latest
    const startOver = (error) => {
      if (run !== latest) return
      if (!again || error.versionGone !== true) throw error
      return show(query, typing, false)
    }
    await fill(run, query, typing, startOver).catch(startOver)
  }

  const fill = async (run, query, typing, startOver) => {
    if (query.trim() === "") {
      results.replaceChildren()
      results.hidden = true
      return
    }
    const { total, hits, terms } = await index.search(query, { typing })
    if (run !== latest) return
    const status = element("p", { role: "status" }, total === 0 ? say("none", { query: query.trim() }) : say(total === 1 ? "one" : "count", { total }))
    const list = element("ol")
    const more = element("button", { type: "button" }, words.more)
    const next = async () => {
      const shown = list.children.length
      const items = await Promise.all(hits.slice(shown, shown + PAGE).map((hit) => hitItem(hit, terms)))
      if (run !== latest) return
      list.append(...items)
      more.hidden = list.children.length >= total
    }
    more.addEventListener("click", () => next().catch(startOver))
    await next()
    if (run !== latest) return
    results.replaceChildren(status, ...(total === 0 ? [] : [list, more]))
    results.hidden = false
  }

  // The last word may be half typed until a space or Enter ends it.
  input.addEventListener("input", () => show(input.value, !/\s$/.test(input.value)))
  form.addEventListener("submit", (event) => {
    event.preventDefault()
    show(input.value, false)
  })
  results.hidden = true
  form.hidden = false
}
