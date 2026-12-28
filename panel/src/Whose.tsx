import { useAtomValue } from "@effect/atom-react"
import { useEffect, useLayoutEffect, useRef, useState } from "react"
import { Api } from "./Api.ts"
import type { Editor } from "./Editor.ts"
import type { Origin } from "./Origin.ts"
import { Library } from "./Library.ts"
import { Panel } from "./Panel.ts"
import { People } from "./People.ts"

// A text on the page that is kept elsewhere, such as an event in a list or the phone number in the footer: a
// click says at the text itself where that is, with the one button that goes there, or who may change it.

export type Whose =
  /** It is a value of another record: a Page, a file or the Site Fields. */
  | { readonly kind: "from"; readonly record: string; readonly field: string | null; readonly element: Element; readonly words: Origin.Found["words"] }
  /** It is a word of the template that leads visitors to a Page. */
  | { readonly kind: "to"; readonly record: string; readonly element: Element }

export function WhoseNote(props: { readonly whose: Whose; readonly frame: { readonly current: HTMLIFrameElement | null }; readonly controller: Editor.Controller; readonly onClose: () => void }) {
  const { whose, frame, controller, onClose } = props
  const auth = useAtomValue(Panel.authAtom)
  const library = useAtomValue(Library.libraryAtom)
  const box = useRef<HTMLDivElement>(null)
  const go = useRef<HTMLButtonElement>(null)
  const [place, setPlace] = useState<{ readonly top: number; readonly left: number } | null>(null)
  const { element } = whose

  useLayoutEffect(() => {
    const put = () => {
      if (!element.isConnected) return onClose()
      const text = element.getBoundingClientRect()
      const room = (frame.current?.clientWidth ?? 0) - (box.current?.offsetWidth ?? 0) - 8
      setPlace({ top: (frame.current?.offsetTop ?? 0) + text.bottom + 8, left: Math.max(8, Math.min(text.left, room)) })
    }
    put()
    const observer = new ResizeObserver(put)
    observer.observe(element.ownerDocument.documentElement)
    return () => observer.disconnect()
  }, [element, frame, onClose])

  const isPlaced = place !== null
  useEffect(() => {
    if (!isPlaced) return
    go.current?.focus({ preventScroll: true })
    const note = box.current?.getBoundingClientRect()
    // Below the last line of the screen it would seem that nothing happened.
    if (note !== undefined && note.bottom > window.innerHeight - 8) window.scrollBy({ top: note.bottom - window.innerHeight + 24, behavior: "instant" })
  }, [element, isPlaced])

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => event.key === "Escape" && onClose()
    // A click on the page itself says what comes next there.
    const onPress = (event: Event) => event.target instanceof Node && box.current?.contains(event.target) === false && onClose()
    const page = element.ownerDocument
    window.addEventListener("keydown", onKey)
    page.addEventListener("keydown", onKey)
    window.addEventListener("pointerup", onPress)
    return () => {
      window.removeEventListener("keydown", onKey)
      page.removeEventListener("keydown", onKey)
      window.removeEventListener("pointerup", onPress)
    }
  }, [element, onClose])

  if (auth.kind !== "in") return null
  const isSite = whose.record === "$site"
  const isFile = whose.record.startsWith("md_")
  const page = auth.pages.find(({ id }) => id === whose.record)
  if (!isSite && !isFile && page === undefined) return null
  const file = isFile && library.kind === "loaded" ? library.files.find(({ id }) => id === whose.record) : undefined
  const { ask } = auth.session
  const isTheirs = ask === undefined || (isFile ? file !== undefined && file.readOnly !== true : (isSite ? auth.site : page)?.readOnly !== true)
  const name = isSite ? (auth.dump.site?.label ?? "den Angaben für alle Seiten") : (page?.title ?? "ohne Titel")
  return (
    <div ref={box} className="whose" role="group" aria-label="Woher dieser Text kommt" style={place === null ? { visibility: "hidden" } : place}>
      <p>
        {whose.kind === "to" ? (
          <>
            Führt zur Seite <b>{name}</b>
          </>
        ) : isFile ? (
          "Steht bei der Datei"
        ) : isSite ? (
          <>
            Steht in <b>{name}</b>, für alle Seiten
          </>
        ) : (
          <>
            Steht auf der Seite <b>{name}</b>
          </>
        )}
      </p>
      {!isTheirs && ask !== undefined && <p className="whose-ask">Ändern kann das {People.whom(ask)}.</p>}
      {isTheirs && <button ref={go} className="btn-sec" type="button" onClick={() => controller.openAt(isSite ? Api.SITE : whose.record, whose.kind === "from" ? whose.field : null, whose.kind === "from" ? whose.words : null)}>
        {whose.kind === "to" ? "Seite öffnen" : "Dort ändern"}
      </button>}
    </div>
  )
}
