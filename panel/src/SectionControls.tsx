import { type CollisionDetection, DndContext, type KeyboardCoordinateGetter, KeyboardSensor, PointerSensor, type UniqueIdentifier, useDndContext, useDraggable, useDroppable, useSensor, useSensors } from "@dnd-kit/core"
import { CSS } from "@dnd-kit/utilities"
import { useAtomValue } from "@effect/atom-react"
import { useEffect, useId, useLayoutEffect, useRef, useState } from "react"
import { Grip, KitMenu, moveSection, movesAloud, sectionLabel } from "./Abschnitte.tsx"
import { Canvas } from "./Canvas.ts"
import { useNarrow } from "./Dock.tsx"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Sections } from "./Sections.ts"

// Inserts and moves Sections on the page canvas. The controls lie over the frame, in the panel's own
// document: the next render of the page would remove anything added inside the frame. Only the stand-in
// for a Section the page can't show yet lies in the frame, and Canvas.arrange puts it back each time.

/** Where a Section stands on the canvas, measured from the top of `.seite`. */
interface Box {
  readonly top: number
  readonly bottom: number
}

/** A Section on the canvas, with its place in the draft, which also counts Sections the page does not show. */
interface Placed {
  readonly id: string
  readonly path: string
  readonly name: string
  /** Counts from 1. */
  readonly position: number
  readonly box: Box
}

interface Props {
  readonly document: Document
  readonly frame: { readonly current: HTMLIFrameElement | null }
  readonly controller: Editor.Controller
}

export function SectionControls(props: Props) {
  const open = useAtomValue(Editor.openAtom)
  const lang = useAtomValue(Editor.languageAtom)
  const change = useAtomValue(Editor.pageChangeAtom)
  // The Sections are the same in every language, so they are inserted and moved in German.
  if (open.kind !== "editing" || lang !== null || change === "delete") return null
  return <Controls {...props} editing={open} />
}

function Controls(props: Props & { readonly editing: Editor.Editing }) {
  const { document, editing } = props
  const stacks = editing.fields
    .filter((field): field is Dump.SectionsField => field.type === "sections")
    .map((field) => ({ field, sections: Sections.of(editing.draft.values[field.name]) }))
  const nameOf = (section: Sections.Section) => editing.kit[section.type]?.label ?? section.type
  const boxes = useBoxes(
    props,
    stacks.map(({ field, sections }) => {
      const live = new Set(Sections.of(editing.draft.stacks[field.name]).map((section) => section.id))
      return sections.map((section) => ({
        path: `${field.name}/${section.id}`,
        standIn: live.has(section.id) || section.hidden === true ? null : nameOf(section),
        lacks: !Editor.isComplete(editing, field.name, section),
      }))
    }),
  )
  const hovered = useHovered(document)
  const selected = useAtomValue(Editor.selectedAtom)
  const cardAt = useNarrow() ? selected : null
  // The last Section of each stack has room below it for the button that adds one, unless the card is there.
  const ends = stacks.flatMap(({ field, sections }) => sections.map((section) => `${field.name}/${section.id}`).findLast((path) => boxes.has(path)) ?? []).filter((path) => path !== cardAt).join(" ")
  useLayoutEffect(() => {
    Canvas.keepEnds(document, ends === "" ? [] : ends.split(" "))
    return () => Canvas.keepEnds(document, [])
  }, [document, ends])
  return (
    <div className="sc" role="group" aria-label="Abschnitte auf der Seite">
      {stacks.map(({ field, sections }) => (
        <Stack
          key={field.name}
          field={field}
          kit={editing.kit}
          controller={props.controller}
          near={[hovered, selected]}
          cardAt={cardAt}
          position={(id) => sections.findIndex((section) => section.id === id) + 1}
          placed={sections.flatMap((section, index) => {
            const path = `${field.name}/${section.id}`
            const box = boxes.get(path)
            return box === undefined ? [] : [{ id: section.id, path, name: nameOf(section), position: index + 1, box }]
          })}
        />
      ))}
    </div>
  )
}

/** Arranges the page as the draft has it, and tells where each Section stands, again whenever the page or what is above it changes. */
function useBoxes({ document, frame }: Props, stacks: ReadonlyArray<ReadonlyArray<Canvas.Drafted>>): ReadonlyMap<string, Box> {
  const [boxes, setBoxes] = useState<ReadonlyMap<string, Box>>(new Map())
  // The draft is a new value after every key press, while its Sections mostly stay the same.
  const key = JSON.stringify(stacks)
  useLayoutEffect(() => {
    const drafted: ReadonlyArray<ReadonlyArray<Canvas.Drafted>> = JSON.parse(key)
    const seen = new Set<Element>()
    const measure = () => {
      Canvas.arrange(document, drafted)
      const above = frame.current?.offsetTop ?? 0
      const next = new Map<string, Box>()
      for (const { path } of drafted.flat()) {
        const element = Canvas.sectionElement(document, path)
        if (element === null) continue
        // Observing an element again reports it again, without end.
        if (!seen.has(element)) resized.observe(element)
        seen.add(element)
        const { top, bottom } = element.getBoundingClientRect()
        next.set(path, { top: above + top, bottom: above + bottom })
      }
      setBoxes(next)
    }
    const resized = new ResizeObserver(measure)
    resized.observe(document.documentElement)
    if (frame.current?.parentElement) resized.observe(frame.current.parentElement)
    // Heard before the browser paints. A new render, and the room kept for the card, move Sections without resizing any.
    const changed = new MutationObserver(measure)
    changed.observe(document, { childList: true, characterData: true, subtree: true })
    measure()
    return () => {
      resized.disconnect()
      changed.disconnect()
    }
  }, [document, frame, key])
  return boxes
}

/** The path of the Section under the pointer. It stays while the pointer is on the controls over the frame. */
function useHovered(page: Document): string | null {
  const [hovered, setHovered] = useState<string | null>(null)
  useEffect(() => {
    const onPage = (event: Event) => setHovered(Canvas.sectionAt(event.target))
    const onPanel = (event: Event) => {
      if (event.target instanceof Element && event.target.closest(".seite") === null) setHovered(null)
    }
    page.addEventListener("pointerover", onPage)
    window.document.addEventListener("pointerover", onPanel)
    return () => {
      page.removeEventListener("pointerover", onPage)
      window.document.removeEventListener("pointerover", onPanel)
    }
  }, [page])
  return hovered
}

/** The edge of the Section `over` where a Section lands that takes its place, coming from `from` places away. */
const landing = (over: Box, from: number) => (from > 0 ? over.bottom : over.top)

/** The handle's middle decides: the Section lands below every other Section whose middle lies above it. */
const byMiddle =
  (ids: ReadonlyArray<UniqueIdentifier>): CollisionDetection =>
  ({ active, collisionRect, droppableRects }) => {
    const at = collisionRect.top + collisionRect.height / 2
    const above = ids.filter((id) => {
      const rect = droppableRects.get(id)
      return id !== active.id && rect !== undefined && rect.top + rect.height / 2 < at
    })
    const over = ids[above.length]
    return over === undefined ? [] : [{ id: over }]
  }

/** An arrow key moves the handle to where the Section lands one place further. */
const byPlace =
  (ids: ReadonlyArray<UniqueIdentifier>): KeyboardCoordinateGetter =>
  (event, { active, currentCoordinates, context: { over, collisionRect, droppableRects } }) => {
    const by = event.code === "ArrowDown" ? 1 : event.code === "ArrowUp" ? -1 : 0
    if (by === 0) return undefined
    event.preventDefault()
    const target = ids.indexOf(over?.id ?? active) + by
    const id = ids[target]
    const rect = id === undefined ? undefined : droppableRects.get(id)
    if (rect === undefined || collisionRect === null) return undefined
    return { x: currentCoordinates.x, y: landing(rect, target - ids.indexOf(active)) - collisionRect.height / 2 }
  }

function Stack(props: {
  readonly field: Dump.SectionsField
  readonly kit: Dump.Kit
  readonly controller: Editor.Controller
  /** The Sections whose controls show without a hover on them. */
  readonly near: ReadonlyArray<string | null>
  readonly position: (id: UniqueIdentifier) => number
  readonly placed: ReadonlyArray<Placed>
  /** The Section right below which the card lies, on a narrow screen. */
  readonly cardAt: string | null
}) {
  const { field, controller, near, placed } = props
  const ids = placed.map((section) => section.id)
  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 4 } }),
    useSensor(KeyboardSensor, { coordinateGetter: byPlace(ids), scrollBehavior: "auto" }),
  )
  const isNear = (section: Placed | undefined) => section !== undefined && near.includes(section.path)
  const insert = (position: number) => (name: string, type: Dump.SectionType) => controller.addSection(field.name, name, type, position - 1)
  const last = placed.at(-1)
  return (
    <DndContext sensors={sensors} collisionDetection={byMiddle(ids)} onDragEnd={(event) => moveSection(controller, field.name, event)} accessibility={movesAloud(props.position)}>
      {placed.map((section, index) => [
        <Insert
          key={`before ${section.id}`}
          position={section.position}
          top={section.box.top}
          near={isNear(section) || isNear(placed[index - 1])}
          field={field}
          kit={props.kit}
          onAdd={insert(section.position)}
        />,
        <Movable key={section.id} section={section} near={isNear(section)} />,
      ])}
      {last !== undefined && (
        <Insert key="end" position={last.position + 1} top={last.box.bottom} end={props.cardAt === last.path ? "card" : "room"} near={isNear(last)} field={field} kit={props.kit} onAdd={insert(last.position + 1)} />
      )}
      <Landing placed={placed} />
    </DndContext>
  )
}

/** A Section's place on the canvas, with the handle that moves it. */
function Movable({ section, near }: { readonly section: Placed; readonly near: boolean }) {
  const { setNodeRef: setPlace } = useDroppable({ id: section.id })
  const { setNodeRef: setHandle, attributes, listeners, transform, isDragging } = useDraggable({ id: section.id })
  return (
    <div ref={setPlace} className="sc-section" data-dragging={isDragging ? "" : undefined} style={{ top: section.box.top, height: section.box.bottom - section.box.top }}>
      <button
        ref={setHandle}
        className="sc-handle"
        type="button"
        data-near={near ? "" : undefined}
        aria-label={`${sectionLabel(section.position)} verschieben`}
        style={{ transform: CSS.Translate.toString(transform) }}
        {...attributes}
        {...listeners}
        // Without the capture, the frame would swallow the pointer as soon as it leaves the handle.
        onPointerDownCapture={(event) => event.currentTarget.setPointerCapture(event.pointerId)}
      >
        {isDragging && section.name}
        <Grip />
      </button>
    </div>
  )
}

/** The line where the Section being moved lands. */
function Landing({ placed }: { readonly placed: ReadonlyArray<Placed> }) {
  const { active, over } = useDndContext()
  const at = placed.findIndex((section) => section.id === over?.id)
  const from = placed.findIndex((section) => section.id === active?.id)
  const target = placed[at]
  return active === null || target === undefined || at === from ? null : <div className="sc-line" style={{ top: landing(target.box, at - from) }} />
}

/** The control between two Sections, which opens the Kit. */
function Insert(props: {
  readonly position: number
  readonly top: number
  /** After the last Section: with room below it, or with the card there. */
  readonly end?: "room" | "card"
  readonly near: boolean
  readonly field: Dump.SectionsField
  readonly kit: Dump.Kit
  readonly onAdd: (name: string, type: Dump.SectionType) => void
}) {
  const [open, setOpen] = useState(false)
  const id = useId()
  const button = useRef<HTMLButtonElement>(null)
  const close = () => {
    setOpen(false)
    button.current?.focus()
  }
  return (
    <div className="sc-insert" data-end={props.end} style={{ top: props.top }}>
      <button
        ref={button}
        className="sc-plus"
        type="button"
        data-near={props.near ? "" : undefined}
        aria-label={props.end === "room" ? undefined : `Abschnitt an Stelle ${props.position} einfügen`}
        title={props.end === "room" ? undefined : "Abschnitt einfügen"}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-controls={id}
        onClick={() => setOpen(true)}
      >
        <svg viewBox="0 0 16 16" aria-hidden="true">
          <path d="M8 3v10M3 8h10" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />
        </svg>
        {props.end === "room" && "Abschnitt hinzufügen"}
      </button>
      {open && (
        <>
          {/* Over the frame too, whose presses the panel's document never hears. */}
          <div className="sc-beside" onPointerDown={close} />
          <KitMenu
            id={id}
            label="Abschnitt einfügen"
            field={props.field}
            kit={props.kit}
            onAdd={(name, type) => {
              close()
              props.onAdd(name, type)
            }}
            onClose={close}
          />
        </>
      )}
    </div>
  )
}
