import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Editor } from "./Editor.ts"

// What someone types while no box can take it, because the panel has moved the cursor or is about to. A press on "1 Foto
// ohne Beschreibung" leads to a box that may have to open first. After a Publish the record is read again, and the form
// takes nothing for that moment. The letters wait, and go into the box once it has the cursor; never to the button that
// was pressed last, which would take a space for another press.

/** Longer than this, the box won't come any more, and the keys are the page's again. */
const PATIENCE = 3000

const TEXT = "input:not([type=file], [type=checkbox], [type=radio]), textarea, [contenteditable=true]"

/** What waits for a box: since when, and what was typed. */
let waiting: { readonly since: number; typed: string } | null = null

const isText = (element: Element | null | undefined): element is HTMLElement => element?.matches(TEXT) === true

/** The element with the cursor, on the page in its frame too. */
const active = (): Element | null => {
  const at = document.activeElement
  return at instanceof HTMLIFrameElement ? (at.contentDocument?.activeElement ?? null) : at
}

/** The box has the cursor: it takes what was typed, as if it had been typed there. */
export const land = (box: Element | null | undefined) => {
  const typed = waiting?.typed ?? ""
  waiting = null
  if (typed !== "" && isText(box)) box.ownerDocument.execCommand("insertText", false, typed)
}

/** The way back into the box someone was writing in, once it takes the cursor again, unless they went elsewhere. */
const wayBack = (box: HTMLElement): (() => void) => {
  const isLines = box instanceof HTMLInputElement || box instanceof HTMLTextAreaElement
  // A box for a number or a date has no place of the cursor to put back.
  const [start, end] = isLines ? [box.selectionStart, box.selectionEnd] : [null, null]
  const isLast = isLines && start === box.value.length
  return () => {
    let tries = 0
    const put = () => {
      if (box.closest("[inert]") !== null || box.ownerDocument.defaultView?.frameElement?.closest("[inert]") != null) return ++tries < 60 ? void requestAnimationFrame(put) : land(null)
      const at = document.activeElement
      if (!box.isConnected || (at !== null && at !== document.body && !(at instanceof HTMLIFrameElement))) return land(null)
      box.focus({ preventScroll: true })
      if (isLines && start !== null) box.setSelectionRange(isLast ? box.value.length : start, isLast ? box.value.length : end)
      land(box)
    }
    requestAnimationFrame(put)
  }
}

/** Listens for as long as the panel shows. The answer ends it. */
export const listen = (registry: AtomRegistry.AtomRegistry): (() => void) => {
  const wait = () => {
    waiting = { since: Date.now(), typed: "" }
  }
  let back: (() => void) | null = null
  const stops = [
    registry.subscribe(Editor.focusAtom, (path) => path !== null && wait()),
    registry.subscribe(Editor.reopeningAtom, (isReopening) => {
      const at = active()
      if (isReopening) {
        back = isText(at) ? wayBack(at) : null
        if (back !== null) wait()
        return
      }
      back?.()
      back = null
    }),
  ]
  const onKey = (event: KeyboardEvent) => {
    const isLetter = event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey
    if (waiting === null || !isLetter || isText(active())) return
    if (Date.now() - waiting.since > PATIENCE) return void (waiting = null)
    waiting.typed += event.key
    event.preventDefault()
  }
  window.addEventListener("keydown", onKey, true)
  return () => {
    for (const stop of stops) stop()
    window.removeEventListener("keydown", onKey, true)
  }
}

export * as Ahead from "./Ahead.ts"
