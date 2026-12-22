import { useCallback, useEffect, useRef } from "react"

// Scrolls the panel makes on its own.

/**
 * Runs a scroll of the panel, during a press once it is over: scrolling moves the card until it is
 * pinned, and a button that moves away under the pointer gets no click. Scrolls keep their order.
 */
export const useScrollAfterPress = () => {
  const pressed = useRef(false)
  const waiting = useRef<Array<() => void>>([])
  useEffect(() => {
    let over = 0
    const down = () => {
      clearTimeout(over)
      pressed.current = true
    }
    // The click follows the release in the same task, so the press is over only after it.
    const up = () => {
      over = window.setTimeout(() => {
        pressed.current = false
        for (const scroll of waiting.current.splice(0)) scroll()
      })
    }
    window.addEventListener("pointerdown", down, true)
    window.addEventListener("pointerup", up, true)
    window.addEventListener("pointercancel", up, true)
    return () => {
      clearTimeout(over)
      window.removeEventListener("pointerdown", down, true)
      window.removeEventListener("pointerup", up, true)
      window.removeEventListener("pointercancel", up, true)
    }
  }, [])
  return useCallback((scroll: () => void) => {
    if (pressed.current) waiting.current.push(scroll)
    else scroll()
  }, [])
}

/** Brings the reason why the live Site stayed as it was onto the screen: it stands above the page. */
export const useShowWhyNot = () => {
  const afterPress = useScrollAfterPress()
  return useCallback(
    // The reason shows with the next frame.
    () => requestAnimationFrame(() => afterPress(() => document.querySelector(".mat > .conflicts, .mat > .notice-now")?.scrollIntoView({ block: "nearest" }))),
    [afterPress],
  )
}
