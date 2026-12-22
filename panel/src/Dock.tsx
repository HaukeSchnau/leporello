import { type ReactNode, type RefObject, useEffect, useRef, useState, useSyncExternalStore } from "react"

// Where the fields card sits (spec: Panel, Layout). Below about 900 px it always opens in the flow,
// under its Section. On a wide screen the person chooses, and this browser remembers it: the choice
// belongs to the screen, so it is no part of the account.

const NARROW = "(max-width: 899px)"
const KEY = "leporello.card"

const subscribeNarrow = (onChange: () => void) => {
  const query = window.matchMedia(NARROW)
  query.addEventListener("change", onChange)
  return () => query.removeEventListener("change", onChange)
}
export const useNarrow = () => useSyncExternalStore(subscribeNarrow, () => window.matchMedia(NARROW).matches)

const readDocked = () => {
  try {
    return localStorage.getItem(KEY) !== "flow"
  } catch {
    return true
  }
}

export interface Dock {
  readonly docked: boolean
  readonly toggle: () => void
  readonly button: RefObject<HTMLButtonElement | null>
}

/** Whether the card is docked beside the page, and what switches that. */
export const useDock = (): Dock => {
  const [docked, setDocked] = useState(readDocked)
  const button = useRef<HTMLButtonElement>(null)
  const pressed = useRef(false)
  useEffect(() => {
    if (!pressed.current) return
    pressed.current = false
    // The card moved to another place, where the button is a new element and takes the focus over. In
    // the flow it shows only once its place is measured.
    const next = requestAnimationFrame(() => button.current?.focus())
    return () => cancelAnimationFrame(next)
  }, [docked])
  const toggle = () => {
    pressed.current = true
    setDocked(!docked)
    try {
      localStorage.setItem(KEY, docked ? "flow" : "docked")
    } catch {
      // The choice holds until the panel is loaded again.
    }
  }
  return { docked, toggle, button }
}

/** The card with the dock button in its corner. */
export function Dockable({ dock, children }: { readonly dock: Dock; readonly children: ReactNode }) {
  return (
    <div className="dock">
      <button ref={dock.button} className="dock-btn" type="button" onClick={dock.toggle}>
        <svg viewBox="0 0 16 16" aria-hidden="true">
          <path d={dock.docked ? "M2.5 2.5h11v5h-11zM4.5 10.5h7v3h-7z" : "M2.5 2.5h11v11h-11zM9.5 2.5v11"} fill="none" stroke="currentColor" strokeWidth="1.3" />
        </svg>
        {dock.docked ? "Unter den Abschnitt" : "Neben die Seite"}
      </button>
      {children}
    </div>
  )
}
