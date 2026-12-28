import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Atom from "effect/reactivity/Atom"
import { type RefObject, useContext, useEffect, useLayoutEffect, useState } from "react"
import { useNarrow } from "./Dock.tsx"
import { Editor } from "./Editor.ts"

// How the page beside the form is shown: as wide as there is room while someone works on it, or as on a phone or a
// computer. On a phone the form and the page stand below each other, one press apart.

/** `work` is as wide as its column, `phone` as a phone, `desk` as a computer, with the form out of the way. */
export type View = "work" | "phone" | "desk"

export const viewAtom = Atom.make<View>("work").pipe(Atom.keepAlive)

/** The width a page has on a computer, which the frame gets however little room there is for it. */
const DESK = 1280

/** The two buttons above the page. Pressed again, each gives the working view back. */
export function ViewSwitch() {
  const [view, setView] = useAtom(viewAtom)
  const registry = useContext(RegistryContext)
  // Each Page opens as wide as there is room.
  useEffect(() => () => registry.set(viewAtom, "work"), [registry])
  if (useNarrow()) return null
  return (
    <div className="view" role="group" aria-label="So sieht die Seite aus">
      {([["phone", "Am Handy"], ["desk", "Am Computer"]] as const).map(([name, label]) => (
        <button key={name} className="btn-sm" type="button" aria-pressed={view === name} onClick={() => setView(view === name ? "work" : name)}>
          {label}
        </button>
      ))}
      {view === "desk" && <span className="hint">Ein Klick in die Seite bringt dich zurück zum Bearbeiten.</span>}
    </div>
  )
}

/** Gives the frame the width of a computer and scales it to the room there is. `render` changes when the page may be another height. */
export const useDesk = (view: View, frame: RefObject<HTMLIFrameElement | null>, document: Document | null, fit: () => void) => {
  useLayoutEffect(() => {
    const element = frame.current
    const around = element?.parentElement
    if (view !== "desk" || element === null || around === null || around === undefined || document === null) return
    const scale = () => {
      const by = Math.min(1, around.clientWidth / DESK)
      element.style.width = `${around.clientWidth / by}px`
      element.style.transform = `scale(${by})`
      element.style.marginBottom = `${element.offsetHeight * (by - 1)}px`
    }
    element.style.transformOrigin = "0 0"
    scale()
    fit()
    scale()
    const observer = new ResizeObserver(scale)
    observer.observe(around)
    observer.observe(element)
    return () => {
      observer.disconnect()
      for (const name of ["width", "transform", "transform-origin", "margin-bottom"]) element.style.removeProperty(name)
      fit()
    }
  }, [view, frame, document, fit])
}

/** On a phone: from the form to the page and back, in one press from wherever someone is. */
export function Jump(props: { readonly frame: RefObject<HTMLIFrameElement | null> }) {
  const { frame } = props
  const narrow = useNarrow()
  const selected = useAtomValue(Editor.selectedAtom)
  const [isAtPage, setIsAtPage] = useState(false)
  const [fits, setFits] = useState(false)
  useEffect(() => {
    if (!narrow) return
    const look = () => {
      setFits(document.documentElement.scrollHeight <= window.innerHeight + 2)
      // A short page never comes up that far, but the screen ends with it.
      const isAtEnd = window.scrollY > 0 && window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 2
      setIsAtPage(isAtEnd || (frame.current?.getBoundingClientRect().top ?? 0) < window.innerHeight / 2)
    }
    look()
    window.addEventListener("scroll", look, { passive: true })
    window.addEventListener("resize", look)
    const grown = new ResizeObserver(look)
    grown.observe(document.body)
    return () => {
      grown.disconnect()
      window.removeEventListener("scroll", look)
      window.removeEventListener("resize", look)
    }
  }, [narrow, frame])
  // What fits on the screen beside its form has nowhere to jump.
  if (!narrow || fits) return null
  const jump = () => {
    const card = document.querySelector(selected === null ? ".ws-card" : ".seite-card") ?? document.querySelector(".ws-card")
    ;(isAtPage ? card : frame.current)?.scrollIntoView({ block: "start", behavior: "instant" })
  }
  return (
    <button className="jump" type="button" onClick={jump}>
      {isAtPage ? "Zum Formular" : "Seite ansehen"}
    </button>
  )
}

const HINT = "leporello.hint.write"

const isKnown = () => {
  try {
    return localStorage.getItem(HINT) !== null
  } catch {
    return false
  }
}

/** Says once that one can write on the page itself, until someone closes the line or has done it on another Page. `writes` is whether they do. */
export function WriteHint(props: { readonly writes: boolean }) {
  const { writes } = props
  const narrow = useNarrow()
  const [known, setKnown] = useState(isKnown)
  const remember = () => {
    try {
      localStorage.setItem(HINT, "1")
    } catch {
      // It says so again on the next visit.
    }
  }
  // It goes with the next Page: taking it away now would move the text from under the finger that just hit it.
  useEffect(() => {
    if (writes) remember()
  }, [writes])
  if (known) return null
  return (
    <p className="view-hint hint">
      {narrow ? "Tipp in einen Text auf der Seite, dann schreibst du gleich dort." : "Klick in einen Text auf der Seite, dann schreibst du gleich dort."}{" "}
      <button
        className="chipbtn"
        type="button"
        onClick={() => {
          setKnown(true)
          remember()
        }}
      >
        Verstanden
      </button>
    </p>
  )
}
