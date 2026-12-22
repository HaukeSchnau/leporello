import { useAtomValue } from "@effect/atom-react"
import { type ReactNode, useEffect, useLayoutEffect, useRef, useState } from "react"
import { Editor } from "./Editor.ts"

// The page preview: the Site's own render of the Page with the saved draft applied
// (GET pages/<id>/preview). It is read-only until phase 4 makes it the Auf der Seite Surface. The
// frame runs no script, and the panel reaches into it only to select and mark Sections.

/** Marks drawn into the preview: the panel's ink outline, never the Site's colours. */
const MARKS = `
[data-section] { cursor: pointer; }
[data-section]:hover { outline: 1px dashed #5f6267; outline-offset: -1px; }
[data-section][data-selected] { outline: 2px solid #18191b; outline-offset: -2px; }
`

/** The path of the Section a click landed in, or null outside every Section. The frame's nodes are of its own window. */
const sectionOf = (view: Window & typeof globalThis, target: EventTarget | null): string | null =>
  target instanceof view.Element ? (target.closest("[data-section]")?.getAttribute("data-section") ?? null) : null

export function Seite(props: {
  readonly page: string
  readonly controller: Editor.Controller
  /** The card to open in the flow under the selected Section, on a narrow screen. */
  readonly anchored?: ReactNode
  /** What sits above the page, such as sharing it. */
  readonly header?: ReactNode
}) {
  const saves = useAtomValue(Editor.savesAtom)
  const selected = useAtomValue(Editor.selectedAtom)
  const frame = useRef<HTMLIFrameElement>(null)
  const card = useRef<HTMLDivElement>(null)
  // The frame's document once it is parsed. A click must select before images finish loading.
  const [document, setDocument] = useState<Document | null>(null)
  const [anchor, setAnchor] = useState<number | null>(null)
  // The first render's URL stays until a save asks for another, so a re-render never reloads the frame.
  const [src, setSrc] = useState(() => `/panel/api/pages/${props.page}/preview`)
  const { controller } = props

  useEffect(() => {
    if (saves > 0) setSrc(`/panel/api/pages/${props.page}/preview?v=${saves}`)
  }, [saves, props.page])

  // A frame fires no event when its document is parsed, so the panel looks each frame until it is. A
  // load that a newer save cut short can leave a document without a head, which is no preview.
  useEffect(() => {
    let next = 0
    const look = () => {
      const parsed = frame.current?.contentDocument
      if (parsed !== null && parsed !== undefined && parsed.readyState !== "loading" && parsed.URL.endsWith(src) && parsed.querySelector("head") !== null) setDocument(parsed)
      else next = requestAnimationFrame(look)
    }
    look()
    return () => cancelAnimationFrame(next)
  }, [src])

  // Each document: fit the frame to the page, so the panel scrolls one page, and take clicks for selection.
  useEffect(() => {
    const element = frame.current
    const view = document?.defaultView
    const head = document?.querySelector("head")
    // By now the frame may have moved on to a newer preview, which the next look picks up.
    if (element === null || document === null || element.contentDocument !== document || head === null || head === undefined || view === null || view === undefined) return
    const style = document.createElement("style")
    style.textContent = MARKS
    head.append(style)
    const fit = () => {
      element.style.height = `${document.documentElement.scrollHeight}px`
    }
    fit()
    const observer = new ResizeObserver(fit)
    observer.observe(document.documentElement)
    const onClick = (event: MouseEvent) => {
      // Links and forms stay inert: the preview is not the live Site.
      event.preventDefault()
      controller.select(sectionOf(view, event.target))
    }
    document.addEventListener("click", onClick, { capture: true })
    return () => {
      observer.disconnect()
      document.removeEventListener("click", onClick, { capture: true })
    }
  }, [document, controller])

  // Marks the selected Section and keeps it in view.
  useEffect(() => {
    if (document === null) return
    for (const marked of document.querySelectorAll("[data-selected]")) marked.removeAttribute("data-selected")
    const element = selected === null ? null : document.querySelector(`[data-section="${CSS.escape(selected)}"]`)
    element?.setAttribute("data-selected", "")
    element?.scrollIntoView({ block: "nearest" })
  }, [selected, document])

  // On a narrow screen the card sits under its Section, and the Section makes room for it.
  const anchored = props.anchored !== undefined && selected !== null
  useLayoutEffect(() => {
    if (!anchored || document === null || card.current === null) {
      setAnchor(null)
      return
    }
    const element = document.querySelector<HTMLElement>(`[data-section="${CSS.escape(selected)}"]`)
    // A hidden Section, or one whose Variant breaks the render, is not on the page: its card goes below the page.
    if (element === null) {
      setAnchor(document.documentElement.getBoundingClientRect().bottom + (frame.current?.offsetTop ?? 0))
      return
    }
    const place = () => {
      element.style.marginBottom = `${card.current?.getBoundingClientRect().height ?? 0}px`
      // The frame is as tall as its page and never scrolls, so its viewport is the page; the header sits above it.
      setAnchor(element.getBoundingClientRect().bottom + (frame.current?.offsetTop ?? 0))
    }
    place()
    const observer = new ResizeObserver(place)
    observer.observe(card.current)
    return () => {
      observer.disconnect()
      element.style.marginBottom = ""
    }
  }, [anchored, selected, document])

  return (
    <div className="seite">
      {props.header}
      <iframe ref={frame} className="seite-frame" title="Vorschau der Seite" src={src} sandbox="allow-same-origin" />
      {anchored && (
        <div ref={card} className="seite-card" style={{ top: anchor ?? 0, visibility: anchor === null ? "hidden" : undefined }}>
          {props.anchored}
        </div>
      )}
    </div>
  )
}
