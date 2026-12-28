import { Canvas } from "./Canvas.ts"

// What differs between a page as it was and as it is now, drawn into the one from then. The renderer tags
// each element that shows a Field, so the two pages are compared Field by Field: words that stand only in the old
// one are underlined, words that stand only in the new one are put in and struck through, and a Section or a
// picture that is another one gets a frame with a word on it. Nothing is told by colour alone.

const style = (only: string) => `
ins[data-then] { background: #d9efdd; color: #12351f; text-decoration: underline; text-decoration-thickness: 2px; text-underline-offset: 2px; }
del[data-now] { background: #f5ddd6; color: #5b2013; text-decoration: line-through; }
del[data-now] + ins[data-then], ins[data-then] + del[data-now] { margin-left: 0.2em; }
[data-only-then] { outline: 3px solid #2f7d4f; outline-offset: -3px; position: relative; }
[data-only-then]::before { content: "${only}"; position: absolute; z-index: 1; top: 0; left: 0; padding: 2px 8px; background: #2f7d4f; color: #ffffff; font: 600 13px/1.5 system-ui, sans-serif; letter-spacing: 0; text-transform: none; }
img[data-other] { outline: 3px dashed #2f7d4f; outline-offset: -3px; }
`

/** More pairs of words than these are not compared one by one: the whole stretch counts as another. */
const MOST = 1_000_000

const words = (text: string): ReadonlyArray<string> => text.match(/\s+|[^\s]+/g) ?? []

export interface Step {
  readonly kind: "same" | "then" | "now"
  readonly word: string
}

/** The words of `then` and `now` in one row: each in both, or in one of them. */
export const steps = (then: ReadonlyArray<string>, now: ReadonlyArray<string>): ReadonlyArray<Step> => {
  let start = 0
  while (start < then.length && start < now.length && then[start] === now[start]) start++
  let end = 0
  while (end < then.length - start && end < now.length - start && then[then.length - 1 - end] === now[now.length - 1 - end]) end++
  const [a, b] = [then.slice(start, then.length - end), now.slice(start, now.length - end)]
  const same = (list: ReadonlyArray<string>) => list.map((word): Step => ({ kind: "same", word }))
  return [...same(then.slice(0, start)), ...grouped(between(a, b)), ...same(then.slice(then.length - end))]
}

/** What changed without a word between it in one piece: first what stands only now, then what stood only then. A space alone keeps nothing apart. */
const grouped = (row: ReadonlyArray<Step>): ReadonlyArray<Step> => {
  const found: Array<Step> = []
  let run: Array<Step> = []
  const settle = () => {
    // Spaces at the end of a run belong to what follows it.
    const last = run.findLastIndex(({ kind }) => kind !== "same")
    const both = (kind: "now" | "then") => run.slice(0, last + 1).flatMap((step): ReadonlyArray<Step> => (step.kind === kind || step.kind === "same" ? [{ kind, word: step.word }] : []))
    found.push(...both("now"), ...both("then"), ...run.slice(last + 1))
    run = []
  }
  for (const step of row) {
    if (step.kind === "same" && (step.word.trim() !== "" || run.length === 0)) {
      settle()
      found.push(step)
    } else run.push(step)
  }
  settle()
  return found
}

const between = (a: ReadonlyArray<string>, b: ReadonlyArray<string>): ReadonlyArray<Step> => {
  const only = (list: ReadonlyArray<string>, kind: "then" | "now") => list.map((word): Step => ({ kind, word }))
  if (a.length === 0 || b.length === 0 || a.length * b.length > MOST) return [...only(b, "now"), ...only(a, "then")]
  // The longest row of words in both, from the end.
  const width = b.length + 1
  const table = new Uint32Array((a.length + 1) * width)
  const at = (i: number, j: number) => table[i * width + j] ?? 0
  for (let i = a.length - 1; i >= 0; i--) for (let j = b.length - 1; j >= 0; j--) table[i * width + j] = a[i] === b[j] ? at(i + 1, j + 1) + 1 : Math.max(at(i + 1, j), at(i, j + 1))
  const found: Array<Step> = []
  let [i, j] = [0, 0]
  while (i < a.length || j < b.length) {
    const [left, right] = [a[i], b[j]]
    if (left !== undefined && left === right) {
      found.push({ kind: "same", word: left })
      i++
      j++
    } else if (right !== undefined && (left === undefined || at(i, j + 1) >= at(i + 1, j))) {
      found.push({ kind: "now", word: right })
      j++
    } else if (left !== undefined) {
      found.push({ kind: "then", word: left })
      i++
    }
  }
  return found
}

/** The texts of an element, without those of the Fields inside it, such as a picture's caption within a text. */
const textsIn = (element: Element): ReadonlyArray<Text> => {
  const walker = element.ownerDocument.createTreeWalker(element, NodeFilter.SHOW_TEXT)
  const own = element.closest(`[${Canvas.FIELD}]`)
  const texts: Array<Text> = []
  while (walker.nextNode()) {
    const text = walker.currentNode as Text
    if (text.parentElement?.closest(`[${Canvas.FIELD}]`) === own) texts.push(text)
  }
  return texts
}

const textOf = (element: Element): string => textsIn(element).map(({ data }) => data).join("")

/** Everything that holds a text of its own. */
const HOLDERS = "h1, h2, h3, h4, h5, h6, p, li, dt, dd, th, td, figcaption, summary, blockquote, a, button"

/**
 * The texts no Field's tag says, in order: a template that alters a value, such as a title in two lines, prints it
 * without its tag.
 */
const untagged = (page: Document, isLeftOut: (element: Element) => boolean): ReadonlyArray<Element> =>
  [...page.body.querySelectorAll(HOLDERS)].filter(
    (element) => element.querySelector(`${HOLDERS}, [${Canvas.FIELD}]`) === null && element.closest(`[${Canvas.FIELD}]`) === null && (element.textContent ?? "").trim() !== "" && !isLeftOut(element),
  )

/** Marks those among them that are other now: each beside the next of its kind where the page changed, and one without any as a whole. */
const markUntagged = (then: ReadonlyArray<Element>, now: ReadonlyArray<Element>) => {
  const said = (elements: ReadonlyArray<Element>) => elements.map((element) => (element.textContent ?? "").replace(/\s+/g, " ").trim())
  let [i, j] = [0, 0]
  let [here, there]: [Array<Element>, Array<Element>] = [[], []]
  const settle = () => {
    let from = 0
    for (const element of here) {
      const at = there.findIndex((other, index) => index >= from && other.nodeName === element.nodeName)
      markTexts(element, there[at])
      from = at === -1 ? from : at + 1
    }
    ;[here, there] = [[], []]
  }
  for (const { kind } of steps(said(then), said(now))) {
    if (kind === "same") {
      settle()
      i++
      j++
    } else if (kind === "then") here.push(...then.slice(i, ++i))
    else there.push(...now.slice(j, ++j))
  }
  settle()
}

const markTexts = (then: Element, now: Element | undefined) => {
  const texts = textsIn(then).map((node) => ({ node, words: words(node.data) }))
  const row = steps(texts.flatMap((text) => text.words), now === undefined ? [] : textsIn(now).flatMap((node) => words(node.data)))
  const page = then.ownerDocument
  let next = 0
  for (const { node, words: own } of texts) {
    const parts: Array<Node> = []
    const add = (kind: Step["kind"], word: string) => {
      const name = kind === "same" ? "#text" : kind === "then" ? "INS" : "DEL"
      const last = parts.at(-1)
      if (last?.nodeName === name) {
        last.textContent += word
        return
      }
      const part = kind === "same" ? page.createTextNode(word) : page.createElement(kind === "then" ? "ins" : "del")
      if (kind !== "same") {
        ;(part as Element).setAttribute(kind === "then" ? "data-then" : "data-now", "")
        part.textContent = word
      }
      parts.push(part)
    }
    let taken = 0
    while (next < row.length && (taken < own.length || (node === texts.at(-1)?.node && row[next]?.kind === "now"))) {
      const step = row[next++]
      if (step === undefined) break
      add(step.kind, step.word)
      if (step.kind !== "now") taken++
    }
    if (parts.some(({ nodeName }) => nodeName !== "#text")) node.replaceWith(...parts)
  }
}

/** Marks in `then`, a page in a frame, what is other in `now`. A Section that stands only in `then` says `only`. */
export const draw = (then: Document, now: Document, only: string) => {
  const sheet = then.createElement("style")
  sheet.textContent = style(only)
  then.head.append(sheet)
  const sections = new Set(Canvas.sections(now).map(({ path }) => path))
  const gone = new Set<Element>()
  for (const { path, element } of Canvas.sections(then)) {
    if (sections.has(path)) continue
    element.setAttribute("data-only-then", "")
    gone.add(element)
  }
  // Before the Fields are marked, which puts words of the other page into this one.
  markUntagged(
    untagged(then, (element) => [...gone].some((section) => section.contains(element))),
    untagged(now, () => false),
  )
  const seen = new Map<string, number>()
  for (const element of then.querySelectorAll<HTMLElement>(`[${Canvas.FIELD}]`)) {
    const path = element.getAttribute(Canvas.FIELD) ?? ""
    const index = seen.get(path) ?? 0
    seen.set(path, index + 1)
    if ([...gone].some((section) => section.contains(element))) continue
    const other = Canvas.fieldElements(now, path)[index]
    // A Field that shows only here was empty there, so all of it is other.
    if (element.nodeName === "IMG") {
      if (element.getAttribute("src") !== other?.getAttribute("src")) element.setAttribute("data-other", "")
    } else if (textOf(element) !== (other === undefined ? "" : textOf(other))) markTexts(element, other)
  }
}

export * as Marks from "./Marks.ts"
