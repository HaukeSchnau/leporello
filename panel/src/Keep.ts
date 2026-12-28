// The page beside the form keeps its place while the rest of it still comes. A font that arrives breaks the lines anew,
// and a photo without its size takes its room only once it is there: both push what lies below them, and the press of
// someone who was about to click meets another sentence. So the panel scrolls along, in the same frame, and the words
// one was brought to stay where they are.

import { covered } from "./Bar.tsx"
import { Canvas } from "./Canvas.ts"

/** How far above the screen a photo may begin to load. Browsers start with those up to about here. */
const AHEAD = 3000

interface Place {
  readonly element: Element
  /** How far down the page it stands, which only the page itself changes. */
  readonly top: number
}

/** Whether something is on its way that may still move the page. */
const isComing = (page: Document): boolean =>
  page.readyState !== "complete" ||
  page.fonts.status === "loading" ||
  [...page.images].some((image) => {
    if (image.complete || (image.hasAttribute("width") && image.hasAttribute("height"))) return false
    const top = (page.defaultView?.frameElement?.getBoundingClientRect().top ?? 0) + image.getBoundingClientRect().top
    return top < window.innerHeight && top > -AHEAD
  })

/** The words in the middle of what someone looks at: of the Field they are on, or else of the screen. */
const placeIn = (page: Document, frame: HTMLIFrameElement): Place | null => {
  const outer = frame.getBoundingClientRect()
  const [from, to] = [Math.max(0, covered() - outer.top), window.innerHeight - outer.top]
  const field = [...page.querySelectorAll(`[${Canvas.CURRENT}]`)].map((element) => element.getBoundingClientRect()).find((box) => box.height > 0 && box.bottom > from && box.top < to)
  const [top, bottom] = field === undefined ? [from, to] : [Math.max(from, field.top), Math.min(to, field.bottom)]
  const [x, y] = [field === undefined ? frame.clientWidth / 2 : field.left + field.width / 2, (top + bottom) / 2]
  for (let by = 0; by < (bottom - top) / 2 + 1; by += 12)
    for (const at of by === 0 ? [y] : [y - by, y + by]) {
      const element = page.elementFromPoint(x, at)
      if (element !== null && (element.localName === "img" || [...element.childNodes].some((node) => node.nodeType === 3 && node.nodeValue?.trim() !== ""))) return { element, top: element.getBoundingClientRect().top }
    }
  return null
}

/** Watches from now on, and again whenever someone scrolls to where something still comes. `isHeld` says that something else keeps the place. */
export const keep = (page: Document, frame: HTMLIFrameElement, isHeld: () => boolean): (() => void) => {
  let next = 0
  let place: Place | null = null
  let scrolled = Number.NaN
  // A font counts as there a frame before its lines are broken anew.
  let rest = 0
  const look = () => {
    if (window.scrollY !== scrolled || place === null || !place.element.isConnected) place = placeIn(page, frame)
    else {
      const by = place.element.getBoundingClientRect().top - place.top
      // While the page's own top is in sight, what stands above it is too, and would move instead.
      if (Math.abs(by) >= 0.5 && !isHeld() && frame.getBoundingClientRect().top < covered()) {
        const before = window.scrollY
        window.scrollBy({ top: by, behavior: "instant" })
        // The frame may have to grow before the panel can scroll all the way.
        place = { element: place.element, top: place.top + window.scrollY - before }
      } else place = { element: place.element, top: place.top + by }
    }
    scrolled = window.scrollY
    rest = isComing(page) ? 3 : rest - 1
    next = rest > 0 ? requestAnimationFrame(look) : 0
  }
  const start = () => {
    if (next === 0 && isComing(page)) look()
  }
  start()
  window.addEventListener("scroll", start, { passive: true })
  return () => {
    cancelAnimationFrame(next)
    window.removeEventListener("scroll", start)
  }
}

export * as Keep from "./Keep.ts"
