import { RegistryContext } from "@effect/atom-react"
import * as Atom from "effect/reactivity/Atom"
import { type ReactNode, useCallback, useContext, useLayoutEffect, useRef } from "react"
import { useNarrow } from "./Dock.tsx"

// The bar at the top. On a narrow screen its row with the status, the step back and Publish stays on
// the screen while the page scrolls under it, and the row with the names goes. At the top rather than
// the bottom: Safari's own bar and the on-screen keyboard cover the bottom, and Safari takes the first
// tap down there to bring its bar back.

/** Under the bar on a narrow screen: where the page canvas puts the format toolbar, so it never lies on the text. */
export const slotAtom = Atom.make<HTMLElement | null>(null).pipe(Atom.keepAlive)

/** The bar's last row on a narrow screen, where the page view puts the way between the form and the page. */
export const jumpSlotAtom = Atom.make<HTMLElement | null>(null).pipe(Atom.keepAlive)

/** How far down the window the bar and its toolbar reach now: what lies above that is out of sight. */
export const covered = (): number => {
  const bar = document.querySelector<HTMLElement>(".bar")
  return Math.max(0, (bar?.getBoundingClientRect().bottom ?? 0) + (bar?.querySelector<HTMLElement>(".bar-tools")?.offsetHeight ?? 0))
}

export function Bar(props: { readonly children: ReactNode }) {
  const registry = useContext(RegistryContext)
  const narrow = useNarrow()
  const bar = useRef<HTMLElement>(null)
  const tools = useRef<HTMLDivElement | null>(null)
  const slot = useCallback(
    (element: HTMLDivElement | null) => {
      tools.current = element
      registry.set(slotAtom, element)
    },
    [registry],
  )

  const jumpSlot = useCallback((element: HTMLDivElement | null) => registry.set(jumpSlotAtom, element), [registry])

  // `--bar` is what the bar covers once it is stuck: the outline rail and whatever scrolls into view stay below it.
  // `--pan` is how far iOS has moved what the screen shows down the window, which it does for the on-screen
  // keyboard and which nothing sticky follows. A zoomed-in page moves it too, and there the bar stays with the page.
  useLayoutEffect(() => {
    const element = bar.current
    if (element === null) return
    const root = document.documentElement
    const screen = window.visualViewport
    const measure = () => {
      root.style.setProperty("--pan", `${screen === null || screen.scale > 1 ? 0 : screen.offsetTop}px`)
      const { position, top } = getComputedStyle(element)
      const height = position === "sticky" ? element.offsetHeight + Number.parseFloat(top) + (tools.current?.offsetHeight ?? 0) : 0
      root.style.setProperty("--bar", `${height}px`)
    }
    measure()
    const observer = new ResizeObserver(measure)
    observer.observe(element)
    if (tools.current !== null) observer.observe(tools.current)
    screen?.addEventListener("scroll", measure)
    return () => {
      observer.disconnect()
      screen?.removeEventListener("scroll", measure)
      root.style.removeProperty("--pan")
      root.style.removeProperty("--bar")
    }
  }, [narrow])

  return (
    <header className="bar" ref={bar}>
      {props.children}
      {narrow && <div className="bar-jump" ref={jumpSlot} />}
      {narrow && <div className="bar-tools" ref={slot} />}
    </header>
  )
}
