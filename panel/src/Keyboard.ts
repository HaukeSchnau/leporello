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
      const text = host.getBoundingClientRect()
      // An empty text has a caret without a box.
      const caret = (selection === null || selection.rangeCount === 0 ? undefined : selection.getRangeAt(0).getClientRects()[0]) ?? text
      const at = frame.current.getBoundingClientRect().top
      const bar = covered()
      const from = Math.max(screen.offsetTop + ABOVE, bar === 0 ? 0 : bar + GAP)
      const under = at + caret.bottom + BELOW - screen.offsetTop - screen.height
      const start = at + text.top - from
      const over = at + caret.top - from
      if (under > 0) window.scrollBy({ top: under, behavior: "instant" })
      // The whole text from its first line, when the caret stays on the screen with it.
      else if (bar > 0 && start < 0 && under - start <= 0) window.scrollBy({ top: start, behavior: "instant" })
      else if (over < 0) window.scrollBy({ top: over, behavior: "instant" })
    }
    // The bar's toolbar came with the text and may lie where the text starts. A wide screen has it over the text.
    const opened = requestAnimationFrame(() => covered() > 0 && afterPress(show))
    screen.addEventListener("resize", show)
    return () => {
      cancelAnimationFrame(opened)
      screen.removeEventListener("resize", show)
    }
  }, [frame, editing, afterPress])
}
