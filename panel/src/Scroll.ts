import { useCallback } from "react"

// Scrolls the panel makes on its own, and other changes that move the page.

/** How long a finger's click may take after the release. A press without a click, such as a long one, ends with it. */
const CLICK = 350

let pressed = false
let over: ReturnType<typeof setTimeout> | undefined
const waiting: Array<() => void> = []

const end = (after: number) => {
  clearTimeout(over)
  over = setTimeout(() => {
    pressed = false
    for (const run of waiting.splice(0)) run()
  }, after)
}

// From the start, since a press may be under way when something first asks.
if (typeof window !== "undefined") {
  const now = () => pressed && end(0)
  window.addEventListener(
    "pointerdown",
    () => {
      clearTimeout(over)
      pressed = true
    },
    true,
  )
  // A mouse's click follows the release in the same task, a finger's in a later one.
  window.addEventListener("pointerup", (event) => end(event.pointerType === "mouse" ? 0 : CLICK), true)
  window.addEventListener("pointercancel", now, true)
  window.addEventListener("click", now, true)
}

/**
 * Runs what moves the page, during a press once it is over: what moves away under the pointer gets no
 * click, and what comes there instead gets it. Everything keeps its order.
 */
export const afterPress = (run: () => void) => {
  if (pressed) waiting.push(run)
  else run()
}

/** Opens a window. The page behind it doesn't scroll meanwhile and loses its scroll bar, whose room stays when it had one (still.css). */
export const showModal = (dialog: HTMLDialogElement | null) => {
  const { documentElement } = document
  if (document.querySelector("dialog:modal") === null) documentElement.toggleAttribute("data-bar", window.innerWidth > documentElement.clientWidth)
  dialog?.showModal()
}

/** Brings the reason why the live Site stayed as it was onto the screen: it stands above the page. */
export const useShowWhyNot = () =>
  useCallback(
    // The reason shows with the next frame.
    () => requestAnimationFrame(() => afterPress(() => document.querySelector(".mat > .conflicts, .mat > .notice-now")?.scrollIntoView({ block: "nearest" }))),
    [],
  )
