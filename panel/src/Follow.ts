import { useEffect, useRef } from "react"
import { covered } from "./Bar.tsx"
import type { Origin } from "./Origin.ts"

// The page follows the form: whoever works on a Field there sees where it shows, without scrolling. It moves
// once when the Field changes, and once more when an entry just added comes onto the page, never while someone types.

const GAP = 12

const isThere = (element: Element) => {
  const { width, height } = element.getBoundingClientRect()
  return width > 0 && height > 0
}

/** What shows the Field, or else its entry, or the last entry of its list, beside which a new one will stand. */
const nearestShown = (origins: Origin.Origins, field: string): { readonly elements: ReadonlyArray<Element>; readonly isIt: boolean } => {
  const parts = field.split("/")
  for (let end = parts.length; end > 0; end--) {
    const path = parts.slice(0, end).join("/")
    if (/^(?:se|em)_/.test(parts[end - 1] ?? "")) break
    const elements = origins.shown(path).filter(isThere)
    if (elements.length > 0) return { elements: end === parts.length || /^it_/.test(parts[end - 1] ?? "") ? elements : elements.slice(-1), isIt: end === parts.length || /^it_/.test(parts[end - 1] ?? "") }
  }
  return { elements: [], isIt: false }
}

/** Scrolls the panel so that one of the elements in its frame is in sight, unless one is already. */
export const show = (frame: HTMLIFrameElement, elements: ReadonlyArray<Element>) => {
  const from = Math.max(covered(), 0) + GAP
  const to = window.innerHeight - GAP
  const top = frame.getBoundingClientRect().top
  const boxes = elements.map((element) => element.getBoundingClientRect()).map((box) => ({ top: top + box.top, bottom: top + box.bottom }))
  if (boxes.some((box) => (box.top >= from && box.bottom <= to) || (box.top <= from && box.bottom >= to))) return
  const [first] = boxes
  if (first === undefined) return
  const room = to - from - (first.bottom - first.top)
  window.scrollBy({ top: first.top - from - Math.max(0, room / 3), behavior: "instant" })
}

export const useFollow = (options: {
  /** The page, once it is there. */
  readonly origins: Origin.Origins | null
  readonly frame: { readonly current: HTMLIFrameElement | null }
  /** The Field someone works on. */
  readonly field: string | null
  /** Whether the page stands beside the form. Below it, following would take the form away. */
  readonly beside: boolean
  /** Changes with each render of the page. */
  readonly render: unknown
  /** The Field someone chose on the page itself, where they are looking already. */
  readonly chosen: { current: string | null }
  readonly afterPress: (run: () => void) => void
}) => {
  const { origins, frame, field, beside, render, chosen, afterPress } = options
  const awaited = useRef<string | null>(null)
  // Another list of Pages or another width brings no other Field.
  const followed = useRef<string | null>(null)
  useEffect(() => {
    if (origins === null || followed.current === field) return
    followed.current = field
    const isChosen = chosen.current === field
    chosen.current = null
    awaited.current = null
    if (field === null || !beside || isChosen) return
    const { elements, isIt } = nearestShown(origins, field)
    if (!isIt) awaited.current = field
    afterPress(() => frame.current !== null && show(frame.current, elements))
  }, [origins, field, beside, frame, chosen, afterPress])
  useEffect(() => {
    if (origins === null || awaited.current === null) return
    const { elements, isIt } = nearestShown(origins, awaited.current)
    if (!isIt) return
    awaited.current = null
    // The frame has the height of the new page with the next one.
    requestAnimationFrame(() => afterPress(() => frame.current !== null && show(frame.current, elements)))
  }, [origins, render, frame, afterPress])
}
