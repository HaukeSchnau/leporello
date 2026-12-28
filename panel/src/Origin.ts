import type { Api } from "./Api.ts"
import { Canvas } from "./Canvas.ts"
import { Words } from "./Words.ts"

// Where what a person clicked on the page canvas is stored. An element that shows a Field's value as it is
// names it (Canvas.FIELD). For everything else the page carries what its templates read, each text with its
// path (src/Render/FieldTags.php), and the clicked words are looked for in there. When the same words stand
// in several places, the link around them decides, or else what stands beside them.

/** Where something on the page is stored. */
export interface Found {
  /** The path as the page has it. */
  readonly path: string
  readonly element: HTMLElement
  /** The words that were hit and the place in them, for the cursor, or null for a picture or a word of the template. */
  readonly words: { readonly shown: string; readonly offset: number } | null
}

export interface Origins {
  /** Where what stands at a point of the page is stored, or null for what comes from no Field. */
  readonly at: (target: Element, x: number, y: number) => Found | null
  /** What shows a Field on the page, or what lies in it: the elements that name it, or the ones with its words or its picture. */
  readonly shown: (path: string) => ReadonlyArray<Element>
  /** The links that lead to an address, as the page has it. */
  readonly leading: (address: string) => ReadonlyArray<Element>
  /** The Page a link around an element leads to. */
  readonly linked: (element: Element) => string | null
}

const ID = /^(?:pg|md|se|it|em)_/
const SILENT = "script, style, template, noscript, title"
const HEADING = "h1, h2, h3, h4, h5, h6, dt, legend, caption, summary"
const PICTURE = "img, video, [style*='/media/']"
const LETTER = /[\p{L}\p{N}]/u

/** The record a path names, other than the open one: a Page's or a file's ID, or `$site`. */
export const recordOf = (path: string): string | null => {
  const [first = ""] = path.split("/", 1)
  return first === "$site" || /^(?:pg|md)_/.test(first) ? first : null
}

/** What a path's value belongs with: its whole Page or file elsewhere, and here its entry, its Section or the record itself. */
const ownerOf = (path: string): string => {
  const record = recordOf(path)
  if (record !== null && record !== "$site") return record
  const parts = path.split("/")
  return parts.slice(0, Math.max(record === null ? 0 : 1, parts.findLastIndex((part) => ID.test(part)) + 1)).join("/")
}

/** What paths have in common from their start. */
const shared = (paths: ReadonlyArray<string>): string => {
  const [first = [], ...others] = paths.map((path) => path.split("/"))
  const end = first.findIndex((part, index) => others.some((other) => other[index] !== part))
  return (end === -1 ? first : first.slice(0, end)).join("/")
}

const textsIn = (root: Element): ReadonlyArray<Text> => {
  const found: Array<Text> = []
  const walk = root.ownerDocument.createTreeWalker(root, NodeFilter.SHOW_TEXT)
  while (walk.nextNode()) {
    const node = walk.currentNode as Text
    if (LETTER.test(node.data) && node.parentElement?.closest(SILENT) === null) found.push(node)
  }
  return found
}

/** The text node under a point of the page, and the place in it. */
const textAt = (page: Document, target: Element, x: number, y: number): { readonly node: Text; readonly offset: number } | null => {
  const position = "caretPositionFromPoint" in page ? page.caretPositionFromPoint(x, y) : null
  const range = position === null && "caretRangeFromPoint" in page ? page.caretRangeFromPoint(x, y) : null
  const [node, offset] = position !== null ? [position.offsetNode, position.offset] : [range?.startContainer, range?.startOffset ?? 0]
  if (node?.nodeType === 3 && target.contains(node) && LETTER.test((node as Text).data)) return { node: node as Text, offset }
  // Beside the one text a button or a cell holds.
  const [only, ...more] = textsIn(target)
  return only !== undefined && more.length === 0 ? { node: only, offset: 0 } : null
}

const isPair = (value: unknown): value is readonly [string, string] => Array.isArray(value) && typeof value[0] === "string" && typeof value[1] === "string"

type Fitting = { readonly fit: Words.Fit; readonly paths: ReadonlyArray<string> } | null

export const make = (page: Document, pages: ReadonlyArray<Api.PageSummary>): Origins => {
  const urls = new Map(pages.flatMap(({ id, urls }) => Object.values(urls).map((url) => [url, id] as const)))

  // Each render brings other texts and keeps the document.
  let data: string | null = null
  let texts = Words.make([])
  // What is known of each part of this render, so that a long page is looked through once.
  let known = new WeakMap<Text, { readonly words: string; readonly fitting: Fitting; path?: string | null }>()
  let tallies = new WeakMap<Element, ReadonlyMap<string, number>>()
  const read = () => {
    const now = page.querySelector("script[data-leporello-texts]")?.textContent ?? "[]"
    if (now === data) return texts
    data = now
    const parsed: unknown = JSON.parse(now)
    texts = Words.make(Array.isArray(parsed) ? parsed.filter(isPair).map(([path, text]) => ({ path, text })) : [])
    known = new WeakMap()
    tallies = new WeakMap()
    return texts
  }

  const linked = (element: Element): string | null => {
    const href = element.closest("a[href]")?.getAttribute("href")?.split(/[?#]/, 1)[0] ?? ""
    return urls.get(href) ?? null
  }

  /** The texts that hold the words of a text node around `offset`. */
  const fitting = (node: Text, offset: number): Fitting => {
    const tag = Canvas.fieldAt(node)?.path
    if (tag !== undefined) return { fit: "whole", paths: [tag] }
    const alone = read().of(node.data, offset)
    if (alone?.fit === "whole") return { fit: "whole", paths: alone.origins.map(({ path }) => path) }
    // A line that markup takes apart, such as one with a bold word, or an address before its "@".
    let around = node.parentElement
    for (let up = 0; up < 2 && around !== null && around.childNodes.length < 8; up++, around = around.parentElement) {
      const words = around.textContent ?? ""
      if (words.length > 400 || words.trim() === node.data.trim()) continue
      const line = read().of(words, words.indexOf(node.data) + offset)
      if (line?.fit === "whole") return { fit: "whole", paths: line.origins.map(({ path }) => path) }
    }
    return alone === null ? null : { fit: alone.fit, paths: alone.origins.map(({ path }) => path) }
  }

  const about = (node: Text) => {
    const before = known.get(node)
    if (before?.words === node.data) return before
    const now: { readonly words: string; readonly fitting: Fitting; path?: string | null } = { words: node.data, fitting: fitting(node, 0) }
    known.set(node, now)
    return now
  }

  /** How many texts in an element surely belong with each owner. */
  const tally = (element: Element): ReadonlyMap<string, number> => {
    const before = tallies.get(element)
    if (before !== undefined) return before
    const counts = new Map<string, number>()
    const count = (owner: string, more: number) => counts.set(owner, (counts.get(owner) ?? 0) + more)
    for (const node of element.childNodes) {
      if (node.nodeType === 1 && !(node as Element).matches(SILENT)) for (const [owner, more] of tally(node as Element)) count(owner, more)
      if (node.nodeType !== 3 || !LETTER.test((node as Text).data)) continue
      const { fitting } = about(node as Text)
      const [owner, ...others] = new Set((fitting?.fit === "maybe" ? [] : (fitting?.paths ?? [])).map(ownerOf))
      if (owner !== undefined && others.length === 0) count(owner, 1)
    }
    tallies.set(element, counts)
    return counts
  }

  /** The one of several paths that the link around the text or its neighbours belong with too, or null when nothing tells them apart. */
  const decide = (node: Text, { fit, paths }: NonNullable<Fitting>): string | null => {
    const link = node.parentElement === null ? null : linked(node.parentElement)
    // A word that may be the template's own is that of the link.
    if (fit === "maybe" && link !== null) return null
    const [first] = link === null ? [] : paths.filter((path) => recordOf(path) === link)
    if (first !== undefined) return first
    const owners = new Set(paths.map(ownerOf))
    if (owners.size === 1 && fit !== "maybe") return paths[0] ?? null
    let around = node.parentElement
    for (let up = 0; around !== null && (fit !== "maybe" || up < 3); up++, around = around.parentElement) {
      const counts = [...tally(around)].filter(([owner]) => owners.has(owner))
      const best = Math.max(0, ...counts.map(([, count]) => count))
      const winners = counts.filter(([, count]) => count === best)
      if (best > 0 && winners.length === 1) return paths.find((path) => ownerOf(path) === winners[0]?.[0]) ?? null
    }
    // The same words twice on this very page: either is right. Elsewhere it would be a guess.
    return fit !== "maybe" && paths.every((path) => recordOf(path) === null) ? (paths[0] ?? null) : null
  }

  /** Where a text node comes from, whichever of its words is meant. */
  const pathOf = (node: Text): string | null => {
    read()
    const it = about(node)
    if (it.path === undefined) it.path = it.fitting === null ? null : decide(node, it.fitting)
    return it.path
  }

  /** The Field of a picture: its own tag, or the address it shows. */
  const pictureOf = (element: Element): string | null => {
    const tag = Canvas.fieldAt(element)?.path
    if (tag !== undefined) return tag
    const address = element.getAttribute("src") ?? element.getAttribute("poster")
    const style = element.getAttribute("style") ?? ""
    const paths = read().all.filter(({ text }) => text.startsWith("/media/") && (address === null ? style.includes(text) : text === address)).map(({ path }) => path)
    const link = linked(element)
    return paths.find((path) => link !== null && recordOf(path) === link) ?? paths[0] ?? null
  }

  /**
   * What a word of the template stands beside: the one Field, entry or Page that shows around it, or the
   * list it is the heading of. Null when it stands among several.
   */
  const beside = (word: Text, target: Element): string | null => {
    // A button that opens something stands for what it opens.
    const button = target.closest("[aria-controls]")
    const opened = button === null ? null : page.getElementById(button.getAttribute("aria-controls") ?? "")
    const said = button === null ? [] : textsIn(button).map(pathOf)
    let around: Element | null = opened ?? target
    for (let up = 0; up < 4 && around !== null && around !== page.body; up++, around = around.parentElement) {
      const all = [...textsIn(around).filter((node) => node !== word).map(pathOf), ...[...around.querySelectorAll("img")].map(pictureOf)].filter((path) => path !== null)
      // An entry shows the name of its file as well, and it is the entry that stands here.
      const entries = all.filter((path) => recordOf(path)?.startsWith("md_") !== true)
      const paths = entries.length > 0 ? entries : all
      const [first] = paths
      if (first === undefined) continue
      if (new Set(paths).size === 1) return first
      const owners = paths.map(ownerOf)
      const [most] = [...new Set(owners)].filter((owner) => owners.filter((other) => other === owner).length > owners.length / 2)
      if (most !== undefined && ID.test(most.split("/").at(-1) ?? "") && !/^se_/.test(most.split("/").at(-1) ?? "")) {
        const inIt = paths.filter((path) => ownerOf(path) === most)
        // A Page or a file elsewhere opens as a whole.
        return recordOf(most) === most ? most : (inIt.find((path) => !said.includes(path)) ?? first)
      }
      const together = shared(paths)
      const last = together.split("/").at(-1) ?? ""
      return last !== "" && last !== "$site" && !ID.test(last) && target.closest(HEADING) !== null ? together : null
    }
    return null
  }

  const at = (target: Element, x: number, y: number): Found | null => {
    const hit = textAt(page, target, x, y)
    if (hit === null) {
      const picture = target.closest<HTMLElement>(PICTURE)
      const path = picture === null ? null : pictureOf(picture)
      return picture === null || path === null ? null : { path, element: picture, words: null }
    }
    const element = hit.node.parentElement
    if (element === null) return null
    const found = fitting(hit.node, hit.offset)
    const path = found === null ? null : decide(hit.node, found)
    if (path !== null) return { path, element, words: { shown: hit.node.data, offset: hit.offset } }
    // A link says itself where it leads.
    if (linked(element) !== null) return null
    const near = beside(hit.node, element)
    return near === null ? null : { path: near, element, words: null }
  }

  const shown = (path: string): ReadonlyArray<Element> => {
    const named = Canvas.fieldElements(page, path)
    if (named.length > 0) return named
    const isIn = (other: string | null) => other === path || other?.startsWith(`${path}/`) === true
    return [
      ...textsIn(page.body).flatMap((node) => (isIn(pathOf(node)) && node.parentElement !== null ? [node.parentElement] : [])),
      ...[...page.querySelectorAll(PICTURE)].filter((picture) => isIn(pictureOf(picture))),
    ]
  }

  const leading = (address: string): ReadonlyArray<Element> => [...page.querySelectorAll(`a[href="${CSS.escape(address)}"]`)]

  return { at, shown, leading, linked }
}

export * as Origin from "./Origin.ts"
