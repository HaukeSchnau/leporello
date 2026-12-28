import { useAtomValue } from "@effect/atom-react"
import { useEffect, useRef } from "react"
import { covered } from "./Bar.tsx"
import { Editor } from "./Editor.ts"
import type { Origin } from "./Origin.ts"

// The page follows the form: whoever works on a Field there sees where it shows, without scrolling. It moves
// once when the Field changes, once more when an entry just added comes onto the page, and again when someone types
// into a Field whose place they have scrolled away from.

const GAP = 12

/** Whether an element takes any room on the page. */
export const isThere = (element: Element) => {
  const { width, height } = element.getBoundingClientRect()
  return width > 0 && height > 0
}

interface Shown {
  readonly elements: ReadonlyArray<Element>
  readonly isIt: boolean
}

/** What shows the Field, or else its entry, or the last entry of its list, beside which a new one will stand. */
const nearestShown = (origins: Origin.Origins, field: string, valueOf: (path: string) => unknown): Shown => {
  const parts = field.split("/")
  for (let end = parts.length; end > 0; end--) {
    const path = parts.slice(0, end).join("/")
    if (/^(?:se|em)_/.test(parts[end - 1] ?? "")) break
    const isIt = end === parts.length || /^it_/.test(parts[end - 1] ?? "")
    const elements = origins.shown(path).filter(isThere)
    if (elements.length > 0) return { elements: isIt ? elements : elements.slice(-1), isIt }
    // A template may show an address only in a link, such as "Instagram".
    const value = end === parts.length ? valueOf(path) : null
    const links = typeof value === "string" && /^(?:https?|mailto|tel):/.test(value) ? origins.leading(value).filter(isThere) : []
    if (links.length > 0) return { elements: links, isIt: true }
  }
  return { elements: [], isIt: false }
}

/** Whether something of the elements is on the screen. */
const isInSight = (frame: HTMLIFrameElement, elements: ReadonlyArray<Element>) => {
  const top = frame.getBoundingClientRect().top
  return elements.map((element) => element.getBoundingClientRect()).some((box) => top + box.bottom > covered() + GAP && top + box.top < window.innerHeight - GAP)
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
  /** Whether the frame has the height of its page. */
  readonly fitted: boolean
  /** The Fields whose first place the page shows as it opens, in the form's order. None where a page starts at its top. */
  readonly opening: ReadonlyArray<string>
  /** The Field's value as the draft has it, which changes as someone types. */
  readonly typed: unknown
  readonly valueOf: (path: string) => unknown
  readonly afterPress: (run: () => void) => void
}) => {
  const { origins, frame, field, beside, render, chosen, fitted, opening, typed, valueOf, afterPress } = options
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
    const { elements, isIt } = nearestShown(origins, field, valueOf)
    if (!isIt) awaited.current = field
    afterPress(() => frame.current !== null && show(frame.current, elements))
  }, [origins, field, beside, frame, chosen, valueOf, afterPress])
  useEffect(() => {
    if (origins === null || awaited.current === null) return
    const { elements, isIt } = nearestShown(origins, awaited.current, valueOf)
    if (!isIt) return
    awaited.current = null
    // The frame has the height of the new page with the next one.
    requestAnimationFrame(() => afterPress(() => frame.current !== null && show(frame.current, elements)))
  }, [origins, render, frame, valueOf, afterPress])

  const opened = useRef(false)
  useEffect(() => {
    if (origins === null || !fitted || opened.current || opening.length === 0) return
    opened.current = true
    if (field !== null || !beside || frame.current === null) return
    const place = () => opening.map((name) => origins.shown(name).filter(isThere)).find((elements) => elements.length > 0)
    show(frame.current, place() ?? [])
    // Photos above it may still come, and move it.
    const [page, at] = [frame.current.contentWindow, window.scrollY]
    if (page === null || page.document.readyState === "complete") return
    const again = () => requestAnimationFrame(() => window.scrollY === at && frame.current !== null && show(frame.current, place() ?? []))
    page.addEventListener("load", again)
    return () => page.removeEventListener("load", again)
  }, [origins, fitted, opening, field, beside, frame])

  const before = useRef({ field, typed })
  useEffect(() => {
    const was = before.current
    before.current = { field, typed }
    // Someone who writes on the page itself is there.
    if (origins === null || field === null || !beside || was.field !== field || was.typed === typed || document.activeElement === frame.current) return
    const { elements, isIt } = nearestShown(origins, field, valueOf)
    if (isIt && frame.current !== null && !isInSight(frame.current, elements)) show(frame.current, elements)
  }, [origins, field, typed, beside, frame, valueOf])

  // An undo and a discarded draft change what may lie anywhere on the page.
  const changed = useAtomValue(Editor.broughtBackAtom)
  const seen = useRef(changed)
  useEffect(() => {
    if (changed === seen.current || origins === null) return
    seen.current = changed
    if (changed === null || !beside || frame.current === null || document.activeElement === frame.current) return
    const { elements } = nearestShown(origins, changed.path, valueOf)
    if (!isInSight(frame.current, elements)) show(frame.current, elements)
  }, [changed, origins, beside, frame, valueOf])
}
