import { useEffect } from "react"

// The on-screen keyboard covers the lower part of the panel without telling the page canvas, whose
// frame is as tall as its page. So the panel scrolls the text being edited there above the keyboard.

/** Room above the caret for the toolbar over a rich text, and below it for the next line. */
const ABOVE = 72
const BELOW = 24

/** Keeps the caret of the text edited in `frame` in the part of the screen that no keyboard covers. */
export const useAboveKeyboard = (frame: { readonly current: HTMLIFrameElement | null }, editing: boolean) => {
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
      const top = frame.current.getBoundingClientRect().top + caret.top - screen.offsetTop
      const [over, under] = [top - ABOVE, top + caret.height + BELOW - screen.height]
      if (under > 0) window.scrollBy({ top: under, behavior: "instant" })
      else if (over < 0) window.scrollBy({ top: over, behavior: "instant" })
    }
    screen.addEventListener("resize", show)
    return () => screen.removeEventListener("resize", show)
  }, [frame, editing])
}
