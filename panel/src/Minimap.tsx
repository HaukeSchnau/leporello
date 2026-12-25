import { useAtomValue } from "@effect/atom-react"
import { useEffect, useLayoutEffect, useRef, useState } from "react"
import { Abschnitte } from "./Abschnitte.tsx"
import { covered } from "./Bar.tsx"
import { Canvas } from "./Canvas.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { useAfterPress } from "./Scroll.ts"
import { Sections } from "./Sections.ts"

// The outline rail on a narrow screen: one block per Section, as tall as the Section is on the page at
// the rail's scale but never smaller than a fingertip, and a frame around what the screen shows. The
// whole outline, which also adds, moves and removes Sections, opens over the page from its first button.

const RAIL = 44

export function Minimap(props: {
  readonly editing: Editor.Editing
  readonly controller: Editor.Controller
  /** The page in the canvas, once it is parsed. */
  readonly page: Document | null
}) {
  const { editing, controller, page } = props
  const selected = useAtomValue(Editor.selectedAtom)
  const [open, setOpen] = useState(false)
  const [heights, setHeights] = useState<ReadonlyMap<string, number>>(new Map())
  const list = useRef<HTMLDivElement>(null)
  const view = useRef<HTMLSpanElement>(null)
  const stacks = editing.fields.filter((field): field is Dump.SectionsField => field.type === "sections")
  // A Page that needs a first Section gets it in the outline, whose button then takes the focus.
  const wanted = useAtomValue(Editor.focusAtom)
  const wantsSection = stacks.some((field) => field.name === wanted)
  useEffect(() => {
    if (wantsSection) setOpen(true)
  }, [wantsSection])

  // The page's height changes with everything that changes a Section's.
  useEffect(() => {
    if (page === null) return
    const measure = () => {
      const scale = RAIL / Math.max(page.documentElement.clientWidth, 1)
      setHeights(new Map(Canvas.sections(page).map(({ path, element }) => [path, Math.round(element.getBoundingClientRect().height * scale)])))
    }
    measure()
    const observer = new ResizeObserver(measure)
    observer.observe(page.documentElement)
    return () => observer.disconnect()
  }, [page])

  // Draws the frame around the blocks of what the screen shows, and keeps it in view in a long rail.
  useLayoutEffect(() => {
    if (page === null) return
    const draw = () => {
      const [rail, mark, frame] = [list.current, view.current, page.defaultView?.frameElement]
      if (rail === null || mark === null || frame === null || frame === undefined) return
      const blocks = new Map([...rail.querySelectorAll<HTMLElement>("[data-block]")].map((block) => [block.dataset["block"], block]))
      const stops = Canvas.sections(page).flatMap(({ path, element }) => {
        const block = blocks.get(path)
        const at = element.getBoundingClientRect()
        return block === undefined ? [] : [[at.top, block.offsetTop] as const, [at.bottom, block.offsetTop + block.offsetHeight] as const]
      })
      const onRail = (y: number) => {
        const after = stops.findIndex(([at]) => at > y)
        const [to, from] = [stops[after], stops[after - 1]]
        if (after === -1) return stops.at(-1)?.[1] ?? 0
        if (to === undefined || from === undefined) return stops[0]?.[1] ?? 0
        return from[1] + ((to[1] - from[1]) * (y - from[0])) / (to[0] - from[0])
      }
      // The frame is as tall as its page, so the page's top is the frame's.
      const top = -frame.getBoundingClientRect().top
      const [start, end] = [onRail(top + covered()), onRail(top + window.innerHeight)]
      mark.hidden = end - start < 1
      mark.style.top = `${start}px`
      mark.style.height = `${end - start}px`
      if (rail.scrollHeight > rail.clientHeight) rail.scrollTop = (start + end - rail.clientHeight) / 2
    }
    draw()
    window.addEventListener("scroll", draw, { passive: true })
    window.addEventListener("resize", draw)
    return () => {
      window.removeEventListener("scroll", draw)
      window.removeEventListener("resize", draw)
    }
  }, [page, heights, editing, selected])

  // The Page's card opens above the page, which may be many screens up.
  const nav = useRef<HTMLElement>(null)
  const afterPress = useAfterPress()
  const showPage = () => {
    controller.select(null)
    requestAnimationFrame(() => afterPress(() => nav.current?.closest(".ws")?.scrollIntoView({ block: "start" })))
  }

  const goBack = (path: string) => {
    if (page !== null) Canvas.sectionElement(page, path)?.scrollIntoView({ block: "start" })
  }

  return (
    <>
      <nav className="mm" aria-label="Abschnitte" ref={nav}>
        <button className="mm-all" type="button" aria-label="Alle Abschnitte" aria-haspopup="dialog" onClick={() => setOpen(true)}>
          <svg viewBox="0 0 16 16" aria-hidden="true">
            <path d="M2.5 3.5h11M2.5 8h11M2.5 12.5h11" stroke="currentColor" strokeWidth="1.3" />
          </svg>
        </button>
        <button className="mm-page" type="button" aria-current={selected === null ? "true" : undefined} onClick={showPage}>
          Seite
        </button>
        <div className="mm-map" ref={list}>
          {stacks.map((field) => (
            <Blocks key={field.name} field={field} editing={editing} controller={controller} heights={heights} onAgain={goBack} />
          ))}
          <span className="mm-view" ref={view} aria-hidden="true" hidden />
        </div>
      </nav>
      {open && <Outline editing={editing} controller={controller} onPage={showPage} onClose={() => setOpen(false)} />}
    </>
  )
}

function Blocks(props: {
  readonly field: Dump.SectionsField
  readonly editing: Editor.Editing
  readonly controller: Editor.Controller
  readonly heights: ReadonlyMap<string, number>
  /** A tap on the block of the Section that is selected already goes back to it. */
  readonly onAgain: (path: string) => void
}) {
  const sections = Sections.of(useAtomValue(Editor.valueAtom(props.field.name)))
  const selected = useAtomValue(Editor.selectedAtom)
  return sections.map((section, index) => {
    const path = `${props.field.name}/${section.id}`
    const name = props.editing.kit[section.type]?.label ?? section.type
    return (
      <button
        key={section.id}
        className="mm-b"
        type="button"
        data-block={path}
        aria-label={`Abschnitt ${index + 1}: ${name}`}
        aria-current={selected === path ? "true" : undefined}
        style={{ flexBasis: `${props.heights.get(path) ?? 0}px` }}
        onClick={() => (selected === path ? props.onAgain(path) : props.controller.select(path))}
      >
        <span className="mm-n">{index + 1}</span>
        <span className="mm-t">{name}</span>
      </button>
    )
  })
}

/** The whole outline over the page. Choosing a Section, the Page or a new Section's type puts it away. */
function Outline(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly onPage: () => void; readonly onClose: () => void }) {
  const dialog = useRef<HTMLDialogElement>(null)
  useEffect(() => dialog.current?.showModal(), [])
  return (
    <dialog
      ref={dialog}
      className="mm-outline"
      aria-label="Abschnitte"
      onClose={props.onClose}
      onClick={(event) => {
        // A click on the dialog itself, outside what it holds, is one on the page behind it.
        if ((event.target as Element).closest(".ol-page") !== null) props.onPage()
        if (event.target === dialog.current || (event.target as Element).closest(".ol-page, .ol-pick, .menu-i") !== null) dialog.current?.close()
      }}
    >
      <div className="mm-sheet">
        <button className="btn-sm" type="button" onClick={() => dialog.current?.close()}>
          Schließen
        </button>
        <Abschnitte editing={props.editing} controller={props.controller} />
      </div>
    </dialog>
  )
}
