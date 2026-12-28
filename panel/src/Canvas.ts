// The page canvas: the frame that shows the Site's own render of the Page (GET pages/<id>/preview).
//
// The Site's scripts never run in it: the response's CSP is `script-src 'none'`, and nothing else in
// the frame may run one. The panel's own code reaches in from outside, because the frame shares its
// origin. The renderer tags what the canvas edits (src/Render/FieldTags.php):
//
//     data-section="inhalt/se_…"                 a Section
//     data-leporello-field="inhalt/se_…/titel"   the element that shows this Field's value and nothing else
//     <!--leporello:em_…-->…<!--/leporello:em_…-->   an Embed inside rich text
//
// After each autosave the canvas takes the new render over without loading the frame again. `patch`
// changes only what differs, and never touches or moves the element being edited, so the caret, the
// focus, a composition and the scroll position stay where they are.

export const FIELD = "data-leporello-field"
const SECTION = "data-section"
/** What the path of a Site Field starts with on a Page, which the Page's own Fields never do. */
export const SITE = "$site/"
/** On the element being edited. */
export const EDITING = "data-leporello-editing"
/** On the selected Section, and on what shows the selected Field. The panel sets them, so no render has them. */
export const SELECTED = "data-selected"
export const CURRENT = "data-current"
/** On the stand-in for a Section the page can't show yet. */
const NEW = "data-leporello-new"
/** On what a click leads from while the pointer is over it, and what shows the value of no element of its own. */
export const HIT = "data-leporello-hit"
const OURS: ReadonlySet<string> = new Set([SELECTED, CURRENT, HIT])
const OWN_STYLE = "data-leporello-style"

/** What shows where one is: a grey that lets the page through, on light and on dark. A thin black frame looked like one of the Site's own. */
const HALO = "rgb(128 128 128 / 0.4)"
const TINT = "rgb(128 128 128 / 0.24)"

/** Marks drawn into the page: the panel's ink outline, never the Site's colours. */
const MARKS = `
body, body * { cursor: default !important; }
[${SECTION}]:hover { outline: 1px dashed #5f6267; outline-offset: -1px; }
[${SECTION}][${SELECTED}]:not(:has([${CURRENT}])) { outline: 4px solid ${HALO}; outline-offset: -4px; }
[${FIELD}], [${FIELD}] * { cursor: text !important; }
img[${FIELD}], [${FIELD}^="${SITE}"], [${HIT}], [${HIT}] * { cursor: pointer !important; }
[${HIT}] { outline: 1px dashed #5f6267; outline-offset: 3px; }
[${FIELD}]:hover { outline: 1px dashed #5f6267; outline-offset: 3px; }
[${FIELD}][${CURRENT}="block"] { outline: 4px solid ${HALO}; outline-offset: 2px; }
[${CURRENT}="words"]:not([${EDITING}]) { box-shadow: inset 0 0 0 100vmax ${TINT} !important; }
[${FIELD}][${CURRENT}="words"]:not([${EDITING}]) { box-shadow: inset 0 0 0 100vmax ${TINT}, 0 0 0 4px ${TINT} !important; }
[${EDITING}], [${EDITING}]:hover { outline: 2px solid #18191b !important; outline-offset: 3px; cursor: text !important; white-space: pre-wrap; overflow-wrap: anywhere; user-select: text; -webkit-user-select: text; }
[${EDITING}]:empty { min-width: 4em; min-height: 1lh; }
span[${EDITING}]:empty, a[${EDITING}]:empty { display: inline-block; }
[${EDITING}]:empty::before { content: attr(aria-label); opacity: 0.5; }
[${EDITING}] [contenteditable="false"] { white-space: normal; cursor: pointer !important; }
[${EDITING}] .ProseMirror-selectednode { outline: 2px solid #18191b; outline-offset: 2px; }
.leporello-embed-new { margin: 1em 0; padding: 0.75em 1em; border: 1px dashed currentColor; }
[${NEW}] { margin: 0; padding: 1.5em 1em; border: 1px dashed currentColor; }
[${NEW}] small { display: block; margin-top: 0.25em; }
.ProseMirror-gapcursor { display: none; pointer-events: none; position: absolute; margin: 0; }
.ProseMirror-gapcursor::after { content: ""; display: block; position: absolute; top: -2px; width: 20px; border-top: 1px solid currentColor; }
.ProseMirror-focused .ProseMirror-gapcursor { display: block; }
img.ProseMirror-separator { display: inline !important; border: 0 !important; margin: 0 !important; width: 0 !important; height: 0 !important; }
`

let sandboxed: string | undefined

/**
 * The frame's sandbox. WebKit calls no listener in a frame that may not run scripts, not even the
 * panel's own, so there the frame needs `allow-scripts`; its CSP still lets no script of the Site
 * run, and the panel's CSP lets the frame show nothing but previews. Other browsers stay without it.
 */
export const sandbox = (): string => {
  if (sandboxed !== undefined) return sandboxed
  const probe = document.createElement("iframe")
  probe.setAttribute("sandbox", "allow-same-origin")
  probe.hidden = true
  document.body.append(probe)
  let heard = false
  probe.contentDocument?.addEventListener("probe", () => {
    heard = true
  })
  probe.contentDocument?.dispatchEvent(new Event("probe"))
  probe.remove()
  sandboxed = heard ? "allow-same-origin" : "allow-same-origin allow-scripts"
  return sandboxed
}

const ownStyle = (page: Document, name: string): Element => {
  const found = page.head.querySelector(`[${OWN_STYLE}="${name}"]`)
  if (found !== null) return found
  const style = page.createElement("style")
  style.setAttribute(OWN_STYLE, name)
  page.head.append(style)
  return style
}

/** Draws the panel's marks into a freshly loaded page. */
export const dress = (page: Document) => {
  ownStyle(page, "marks").textContent = MARKS
}

/**
 * Gives the frame the height of its page, so that the panel scrolls and not the frame. The page measures
 * the visitor's screen in `--leporello-vh` (src/Design/ScreenUnits.php): that of the panel's window, as it
 * is before a phone's bars or keyboard take from it. A document is never shorter than its frame, so the frame
 * closes for the measure, and its height never depends on the one it had. Meanwhile what is around it
 * keeps its height, or the panel would scroll up.
 */
export const fit = (frame: HTMLIFrameElement) => {
  const [page, around] = [frame.contentDocument, frame.parentElement]
  if (page === null || around === null) return
  const screen = ownStyle(page, "screen")
  const css = `:root { --leporello-vh: ${window.document.documentElement.clientHeight / 100}px; scrollbar-width: none; }`
  if (screen.textContent !== css) screen.textContent = css
  around.style.minHeight = `${around.getBoundingClientRect().height}px`
  frame.style.height = "0"
  const { scrollHeight } = page.documentElement
  frame.style.height = `${scrollHeight}px`
  const { scrollY, innerHeight } = window
  around.style.minHeight = ""
  // A page that got shorter would pull the panel down where someone is at its end, so what they see of it stays.
  const lacks = scrollY + innerHeight - window.document.documentElement.scrollHeight
  if (lacks <= 0) return
  around.style.minHeight = `${around.getBoundingClientRect().height + lacks}px`
  window.scrollTo({ top: scrollY, behavior: "instant" })
}

/** What changes its size when the page in a frame gets longer or shorter. A root as tall as the screen doesn't. */
export const measured = (page: Document): ReadonlyArray<Element> => [page.documentElement, page.body, ...page.body.children, ...page.querySelectorAll(`[${SECTION}]`)]

/**
 * Gives the element being edited the focus. iOS zooms the whole panel in when a text under 16 px takes
 * the focus, and reads the size only after the task that focused it. So a smaller text has 16 px until
 * the next frame, which paints it in its own size again.
 */
export const focus = (host: HTMLElement) => {
  const [size, priority] = [host.style.getPropertyValue("font-size"), host.style.getPropertyPriority("font-size")]
  const small = Number.parseFloat(host.ownerDocument.defaultView?.getComputedStyle(host).fontSize ?? "16") < 16
  if (small) host.style.setProperty("font-size", "16px", "important")
  host.focus({ preventScroll: true })
  if (small) requestAnimationFrame(() => host.style.setProperty("font-size", size, priority))
}

/** Keeps room free below the last Section of each stack, for the button that adds one there. */
export const keepEnds = (page: Document, sections: ReadonlyArray<string>) => {
  const css = sections.length === 0 ? "" : `${sections.map((section) => `[${SECTION}="${CSS.escape(section)}"]`).join(", ")} { margin-bottom: 60px !important; }`
  const style = ownStyle(page, "ends")
  if (style.textContent !== css) style.textContent = css
}

/** Keeps room free below a Section for the card, or below none. */
export const keepRoom = (page: Document, room: { readonly section: string; readonly height: number } | null) => {
  ownStyle(page, "room").textContent = room === null ? "" : `[${SECTION}][${SECTION}="${CSS.escape(room.section)}"] { margin-bottom: ${room.height}px !important; }`
}

/** An event's target as an element. The frame's nodes are of its own window, so `instanceof Element` would miss them. */
export const elementOf = (target: EventTarget | null): Element | null => {
  const node = target as Node | null
  return node === null || node.nodeType === undefined ? null : node.nodeType === 1 ? (node as Element) : node.parentElement
}

/** The path of the Section around an event's target, or null outside every Section. */
export const sectionAt = (target: EventTarget | null): string | null => elementOf(target)?.closest(`[${SECTION}]`)?.getAttribute(SECTION) ?? null

/** The innermost element around an event's target that shows one Field, with that Field's path. */
export const fieldAt = (target: EventTarget | null): { readonly element: HTMLElement; readonly path: string } | null => {
  const element = elementOf(target)?.closest<HTMLElement>(`[${FIELD}]`) ?? null
  const path = element?.getAttribute(FIELD) ?? null
  return element === null || path === null ? null : { element, path }
}

export const sectionElement = (page: Document, path: string): HTMLElement | null => page.querySelector(`[${SECTION}="${CSS.escape(path)}"]`)

/** Every Section on the page with its path, in the page's order. */
export const sections = (page: Document): ReadonlyArray<{ readonly path: string; readonly element: Element }> =>
  [...page.querySelectorAll(`[${SECTION}]`)].map((element) => ({ path: element.getAttribute(SECTION) ?? "", element }))

export const fieldElements = (page: Document, path: string): ReadonlyArray<HTMLElement> => [...page.querySelectorAll<HTMLElement>(`[${FIELD}="${CSS.escape(path)}"]`)]

/** The elements that show a Field, and in place of several that make up all of one part of the page, such as the day and the month on a leaf of a calendar, that part. */
const partsOf = (page: Document, path: string): ReadonlySet<HTMLElement> => {
  const pieces = fieldElements(page, path)
  const isAllOf = (around: HTMLElement) => {
    const walk = page.createTreeWalker(around, NodeFilter.SHOW_TEXT)
    while (walk.nextNode()) if (walk.currentNode.nodeValue?.trim() !== "" && !pieces.some((piece) => piece.contains(walk.currentNode))) return false
    return pieces.filter((piece) => around.contains(piece)).length > 1
  }
  return new Set(pieces.map((piece) => [piece.parentElement, piece.parentElement?.parentElement].findLast((around) => around != null && !around.contains(page.body) && isAllOf(around)) ?? piece))
}

/** Up to this height a tint shows where one is. A whole text would look switched off with it, so it gets a ring. */
const WORDS = 120

/** Marks what shows a Field. */
export const markCurrent = (page: Document, path: string) => {
  for (const part of partsOf(page, path)) part.setAttribute(CURRENT, part.localName === "img" || part.getBoundingClientRect().height > WORDS ? "block" : "words")
}

/** Each Embed's rendered nodes inside `root`, by the Embed's ID. */
export const embedsIn = (root: Node): ReadonlyMap<string, ReadonlyArray<Node>> => {
  const found = new Map<string, ReadonlyArray<Node>>()
  const comments = (root.ownerDocument ?? (root as Document)).createTreeWalker(root, NodeFilter.SHOW_COMMENT)
  while (comments.nextNode()) {
    const start = comments.currentNode as Comment
    if (!start.data.startsWith("leporello:")) continue
    const nodes: Array<Node> = []
    for (let node = start.nextSibling; node !== null && !(node.nodeType === 8 && (node as Comment).data === `/${start.data}`); node = node.nextSibling) nodes.push(node)
    found.set(start.data.slice("leporello:".length), nodes)
  }
  return found
}

/** Gives `element` exactly the attributes of `like`, but for the panel's marks. */
export const copyAttributes = (element: Element, like: Element) => {
  for (const { name } of [...element.attributes]) if (!like.hasAttribute(name) && !OURS.has(name) && !(name === "open" && element.nodeName === "DETAILS")) element.removeAttribute(name)
  for (const { name, value } of like.attributes) if (element.getAttribute(name) !== value) element.setAttribute(name, value)
}

/**
 * Which old node each new one continues, for the element being edited and everything around it.
 * Undefined when the new render has no place for that element, such as a heading its template
 * leaves out while it is empty.
 */
const pinned = (page: Document, next: Document, active: HTMLElement | null): ReadonlyMap<Node, Node> | undefined => {
  const pins = new Map<Node, Node>()
  if (active === null) return pins
  const path = active.getAttribute(FIELD) ?? ""
  let old: Element | null = active
  let now: Element | null = fieldElements(next, path)[fieldElements(page, path).indexOf(active)] ?? null
  while (old !== null && now !== null && old.nodeName === now.nodeName) {
    pins.set(now, old)
    old = old.parentElement
    now = now.parentElement
  }
  return old === null && now === null ? pins : undefined
}

/**
 * Takes over a new render of the page. Sections keep their elements when they move, and the element
 * being edited stays as it is. Answers the new render, or null when it can't be taken over while
 * `active` is edited.
 */
export const patch = (page: Document, html: string, active: HTMLElement | null): Document | null => {
  const next = new DOMParser().parseFromString(html, "text/html")
  const pins = pinned(page, next, active)
  if (pins === undefined) return null
  const pinnedOld = new Set(pins.values())

  const sectionKey = (node: Node) => (node.nodeType === 1 ? (node as Element).getAttribute(SECTION) : null)

  const patchNode = (old: Node, now: Node) => {
    if (old === active) return
    if (old.nodeType !== 1) {
      if (old.nodeValue !== now.nodeValue) old.nodeValue = now.nodeValue
      return
    }
    if (old.isEqualNode(now)) return
    copyAttributes(old as Element, now as Element)
    patchChildren(old, now)
  }

  const patchChildren = (parent: Node, now: Node) => {
    const left = [...parent.childNodes].filter((node) => node.nodeType !== 1 || !(node as Element).hasAttribute(OWN_STYLE))
    const take = (node: Node): Node | undefined => {
      const pin = pins.get(node)
      const key = sectionKey(node)
      const at = left.findIndex((old) =>
        pin !== undefined ? old === pin : !pinnedOld.has(old) && old.nodeName === node.nodeName && sectionKey(old) === key,
      )
      return at === -1 ? undefined : left.splice(at, 1)[0]
    }
    let cursor = parent.firstChild
    for (const node of [...now.childNodes]) {
      const old = take(node)
      if (old === undefined) {
        parent.insertBefore(page.importNode(node, true), cursor)
        continue
      }
      // Moving the element being edited would take its focus, so what stands before it moves instead.
      if (pinnedOld.has(old))
        while (cursor !== null && cursor !== old) {
          const following: ChildNode | null = cursor.nextSibling
          parent.appendChild(cursor)
          cursor = following
        }
      if (old === cursor) cursor = cursor.nextSibling
      else parent.insertBefore(old, cursor)
      patchNode(old, node)
    }
    for (const old of left) parent.removeChild(old)
  }

  patchNode(page.documentElement, next.documentElement)
  return next
}

/** A Section as the draft holds it, for `arrange`. */
export interface Drafted {
  readonly path: string
  /** The name on its stand-in while the page can't show it, or null for a Section that gets none. */
  readonly standIn: string | null
  /** Whether it still lacks something it needs. */
  readonly lacks: boolean
}

const LACKS = "Neuer Abschnitt. Er erscheint, sobald seine Pflichtfelder ausgefüllt sind."
const COMES = "Neuer Abschnitt. Er erscheint gleich."

const standIn = (page: Document, path: string, name: string): HTMLElement => {
  const element = page.createElement("section")
  element.setAttribute(SECTION, path)
  element.setAttribute(NEW, "")
  const about = page.createElement("small")
  element.append(name, about)
  return element
}

/**
 * Puts each stack's Sections in the draft's order, ahead of the render that follows the autosave. No
 * render shows a new Section before its required Fields are filled in, since autosave holds the whole
 * stack back until then, so a stand-in marks its place. The next `patch` turns that into the Section
 * or removes it, and this puts it back.
 */
export const arrange = (page: Document, stacks: ReadonlyArray<ReadonlyArray<Drafted>>) => {
  const drafted = new Set(stacks.flat().map((section) => section.path))
  for (const old of page.querySelectorAll(`[${NEW}]`)) if (!drafted.has(old.getAttribute(SECTION) ?? "")) old.remove()
  // Moving the element being edited would take its focus.
  const edited = page.querySelector(`[${EDITING}]`) !== null
  for (const stack of stacks) {
    const elements = stack.flatMap(({ path, standIn: name, lacks }) => {
      const element = sectionElement(page, path) ?? (name === null ? null : standIn(page, path, name))
      const about = element?.hasAttribute(NEW) === true ? element.querySelector("small") : null
      const says = lacks ? LACKS : COMES
      if (about !== null && about.textContent !== says) about.textContent = says
      return element ?? []
    })
    const here = elements.filter((element) => element.isConnected)
    // A template may wrap each Section in markup of its own, which only a render can move.
    const movable = !edited && here.every((element) => element.parentNode === here[0]?.parentNode)
    let last: HTMLElement | undefined
    for (const element of elements) {
      if (!element.isConnected) {
        if (last !== undefined) last.after(element)
        else here[0]?.before(element)
      } else if (movable && last !== undefined && (last.compareDocumentPosition(element) & Node.DOCUMENT_POSITION_PRECEDING) !== 0) last.after(element)
      last = element
    }
  }
}

export * as Canvas from "./Canvas.ts"
