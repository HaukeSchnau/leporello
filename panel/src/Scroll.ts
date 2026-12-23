import { useCallback, useEffect, useRef } from "react"

// Scrolls the panel makes on its own, and other changes that move the page.

/** How long a finger's click may take after the release. A press without a click, such as a long one, ends with it. */
const CLICK = 350

/**
 * Runs what moves the page, during a press once it is over: what moves away under the pointer gets no
 * click, and what comes there instead gets it. Everything keeps its order.
 */
export const useAfterPress = () => {
  const pressed = useRef(false)
  const waiting = useRef<Array<() => void>>([])
  useEffect(() => {
    let over = 0
    const end = (after: number) => {
      clearTimeout(over)
      over = window.setTimeout(() => {
        pressed.current = false
        for (const run of waiting.current.splice(0)) run()
      }, after)
    }
    const down = () => {
      clearTimeout(over)
      pressed.current = true
    }
    // A mouse's click follows the release in the same task, a finger's in a later one.
    const up = (event: PointerEvent) => end(event.pointerType === "mouse" ? 0 : CLICK)
    const now = () => pressed.current && end(0)
    window.addEventListener("pointerdown", down, true)
    window.addEventListener("pointerup", up, true)
    window.addEventListener("pointercancel", now, true)
    window.addEventListener("click", now, true)
    return () => {
      clearTimeout(over)
      window.removeEventListener("pointerdown", down, true)
      window.removeEventListener("pointerup", up, true)
      window.removeEventListener("pointercancel", now, true)
      window.removeEventListener("click", now, true)
    }
  }, [])
  return useCallback((run: () => void) => {
    if (pressed.current) waiting.current.push(run)
    else run()
  }, [])
}

/** Brings the reason why the live Site stayed as it was onto the screen: it stands above the page. */
export const useShowWhyNot = () => {
  const afterPress = useAfterPress()
  return useCallback(
    // The reason shows with the next frame.
    () => requestAnimationFrame(() => afterPress(() => document.querySelector(".mat > .conflicts, .mat > .notice-now")?.scrollIntoView({ block: "nearest" }))),
    [afterPress],
  )
}
