// What one is about to press doesn't move. While someone types, the box they type in keeps its height: it has room
// for what comes next, shows the line they are at once that is full, and grows when they leave it. Then what lies
// where the hand is stays there, and what is above it makes the room. Hints and windows keep their own room (still.css).

import { Card } from "./Card.ts"
import { afterPress } from "./Scroll.ts"

interface Held {
  /** The Field around the box, whose height is what others lie below. */
  readonly field: HTMLElement
  /** What would grow: the text behind a box, or the rich text itself. */
  readonly box: HTMLElement
}

let held: Held | null = null

const aboutOf = (field: HTMLElement) => field.querySelector<HTMLElement>(":scope > .fld-about")
const heightOf = (of: Element | Range) => of.getBoundingClientRect().height
const saidIn = (about: HTMLElement) => {
  const said = document.createRange()
  said.selectNodeContents(about)
  return heightOf(said)
}

/** What a Field has left below its hint, which a longer text may take without moving anything. */
const roomIn = (field: HTMLElement): number => {
  const about = aboutOf(field)
  return about === null ? 0 : Math.max(0, heightOf(about) - saidIn(about)) + Number.parseFloat(getComputedStyle(field).marginBottom)
}

const boxAround = (element: Element): HTMLElement | null => element.closest<HTMLElement>(".rt-body") ?? (element instanceof HTMLTextAreaElement ? element.closest<HTMLElement>(".grow") : null)

const hold = (box: HTMLElement) => {
  const field = box.closest<HTMLElement>(".fld, .cap, .ln")
  if (field === null) return
  const [height, room, own] = [heightOf(field), roomIn(field), heightOf(box)]
  field.style.height = `${height}px`
  box.style.maxHeight = `${own + room}px`
  box.dataset["held"] = ""
  held = { field, box }
}

/** What scrolls the Field: the card beside the page, a window, or the panel itself. */
const scrollBy = (field: HTMLElement, by: number) => {
  const around = field.closest<HTMLElement>(".dlg-scroll") ?? Card.around(field)
  if (around === null) window.scrollBy({ top: by, behavior: "instant" })
  else around.scrollTop += by
}

const release = ({ field, box }: Held) => {
  const hand = document.activeElement
  const isAbove = hand !== null && hand !== document.body && (hand.compareDocumentPosition(field) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
  const before = heightOf(field)
  field.style.removeProperty("height")
  box.style.removeProperty("max-height")
  delete box.dataset["held"]
  box.scrollTop = 0
  // A line or two more take the room below the box for good.
  const about = aboutOf(field)
  const over = heightOf(field) - before
  if (about !== null && over > 0) about.style.minHeight = `${Math.max(saidIn(about), heightOf(about) - over)}px`
  const grown = heightOf(field) - before
  // Whoever went back up has the longer text below them.
  if (grown !== 0 && !isAbove) scrollBy(field, grown)
}

export const watch = () => {
  const letGo = (next: HTMLElement | null) => {
    if (held === null || held.box === next) return
    const last = held
    held = null
    if (last.field.isConnected) release(last)
  }
  document.addEventListener("focusin", (event) => {
    const box = event.target instanceof Element ? boxAround(event.target) : null
    // A window opened from a text leaves the text as it is.
    if (box === null && event.target instanceof Element && held !== null && (held.field.contains(event.target) || (event.target.closest("dialog") !== null && held.field.closest("dialog") === null))) return
    if (box === held?.box) return
    if (box === null) return afterPress(() => letGo(document.activeElement === null ? null : boxAround(document.activeElement)))
    // The other box holds its height from now on, and the one before it grows once the press is over.
    const last = held
    hold(box)
    if (last !== null) afterPress(() => last.field.isConnected && release(last))
  })
  document.addEventListener("focusout", (event) => {
    // The window lost the focus and gives it back, or a focusin tells where it went.
    if (event.relatedTarget !== null || !document.hasFocus()) return
    afterPress(() => requestAnimationFrame(() => document.activeElement === document.body && letGo(null)))
  })
}

export * as Still from "./Still.ts"
