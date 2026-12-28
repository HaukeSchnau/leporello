import { useEffect } from "react"
import { covered } from "./Bar.tsx"

// The on-screen keyboard covers the lower part of the panel without telling the page canvas, whose
// frame is as tall as its page. So the panel scrolls the text being edited there above the keyboard,
// and on a narrow screen below the bar with its toolbar.

/** Room above the caret for the toolbar over a rich text on a wide screen, and below it for the next line. */
const ABOVE = 72
const BELOW = 24
const GAP = 8

/** Keeps the caret of the text edited in `frame` in the part of the screen that nothing covers. */
export const useAboveKeyboard = (frame: { readonly current: HTMLIFrameElement | null }, editing: boolean, afterPress: (scroll: () => void) => void) => {
  useEffect(() => {
    const screen = window.visualViewport
    if (!editing || screen === null) return
    const show = () => {
      const page = frame.current?.contentDocument
      const host = page?.activeElement
      if (frame.current === null || page === null || page === undefined || host === null || host === undefined || host === page.body) return
      const selection = page.getSelection()
      // An empty text has a caret without a box.
      const caret = (selection === null || selection.rangeCount === 0 ? undefined : selection.getRangeAt(0).getClientRects()[0]) ?? host.getBoundingClientRect()
      const at = frame.current.getBoundingClientRect().top
      const bar = covered()
      const from = bar === 0 ? screen.offsetTop + ABOVE : bar + GAP
      const under = at + caret.bottom + BELOW - screen.offsetTop - screen.height
      const over = at + caret.top - from
      if (under > 0) window.scrollBy({ top: under, behavior: "instant" })
      else if (over < 0) window.scrollBy({ top: over, behavior: "instant" })
    }
    // The bar's toolbar came with the text and may lie on the line that was clicked. Nothing else moves the page:
    // the second click of a double click has to hit the same word.
    const opened = requestAnimationFrame(() => covered() > 0 && afterPress(show))
    screen.addEventListener("resize", show)
    return () => {
      cancelAnimationFrame(opened)
      screen.removeEventListener("resize", show)
    }
  }, [frame, editing, afterPress])
}
