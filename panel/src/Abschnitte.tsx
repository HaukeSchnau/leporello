import { closestCenter, DndContext, type DndContextProps, type DragEndEvent, KeyboardSensor, PointerSensor, type UniqueIdentifier, useSensor, useSensors } from "@dnd-kit/core"
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { useAtomValue } from "@effect/atom-react"
import { useEffect, useId, useLayoutEffect, useRef, useState } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Sections } from "./Sections.ts"
import { SectionOpen } from "./Uebersetzung.tsx"

/**
 * The Abschnitte Surface: the outline rail. It lists the Page and each Section of its sections
 * Fields, selects what the card edits, and adds, moves, duplicates and removes Sections.
 */
export function Abschnitte(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller }) {
  const selected = useAtomValue(Editor.selectedAtom)
  const stacks = props.editing.fields.filter((field): field is Dump.SectionsField => field.type === "sections")
  return (
    <nav className="outline" aria-label="Abschnitte">
      <button className="ol-page" type="button" aria-current={selected === null ? "true" : undefined} onClick={() => props.controller.select(null)}>
        Seite
      </button>
      {stacks.map((field) => (
        <Stack key={field.name} field={field} editing={props.editing} controller={props.controller} showLabel={stacks.length > 1} />
      ))}
    </nav>
  )
}

export const sectionLabel = (position: number) => `Abschnitt ${position}`

/** What a screen reader hears while a Section moves, in the rail and on the page. `position` counts from 1. */
export const movesAloud = (position: (id: UniqueIdentifier) => number): NonNullable<DndContextProps["accessibility"]> => ({
  screenReaderInstructions: {
    draggable: "Mit der Leertaste nimmst du den Abschnitt auf, mit den Pfeiltasten verschiebst du ihn, mit der Leertaste legst du ihn ab. Escape bricht ab.",
  },
  announcements: {
    onDragStart: ({ active }) => `${sectionLabel(position(active.id))} aufgenommen.`,
    onDragOver: ({ active, over }) =>
      over === null ? `${sectionLabel(position(active.id))} ist über keiner Stelle.` : `${sectionLabel(position(active.id))} ist jetzt an Stelle ${position(over.id)}.`,
    onDragEnd: ({ active, over }) =>
      over === null ? `${sectionLabel(position(active.id))} abgelegt.` : `${sectionLabel(position(active.id))} an Stelle ${position(over.id)} abgelegt.`,
    onDragCancel: ({ active }) => `Verschieben abgebrochen. ${sectionLabel(position(active.id))} bleibt, wo er war.`,
  },
})

/** Puts the Section `active` where the Section `over` is, as one undo step. */
export const moveSection = (controller: Editor.Controller, field: string, { active, over }: DragEndEvent) => {
  if (over === null || active.id === over.id) return
  controller.changeSections(field, (now) => {
    const at = (id: UniqueIdentifier) => now.findIndex((section) => section.id === id)
    return arrayMove([...now], at(active.id), at(over.id))
  })
}

function Stack(props: { readonly field: Dump.SectionsField; readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly showLabel: boolean }) {
  const { field, controller } = props
  const sections = Sections.of(useAtomValue(Editor.valueAtom(field.name)))
  const lang = useAtomValue(Editor.languageAtom)
  const ids = sections.map((section) => section.id)
  const position = (id: UniqueIdentifier) => ids.indexOf(String(id)) + 1
  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 4 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
  )
  const add = (name: string, type: Dump.SectionType) => {
    const section = Sections.make(name, type)
    controller.changeSections(field.name, (now) => [...now, section])
    controller.select(`${field.name}/${section.id}`)
  }

  return (
    <div className="ol-stack">
      {props.showLabel && <h2 className="ol-h">{field.label}</h2>}
      <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={(event) => moveSection(controller, field.name, event)} accessibility={movesAloud(position)}>
        <SortableContext items={ids} strategy={verticalListSortingStrategy}>
          <ol className="ol-list">
            {sections.map((section, index) => (
              <Row key={section.id} field={field.name} section={section} position={index + 1} editing={props.editing} controller={controller} />
            ))}
          </ol>
        </SortableContext>
      </DndContext>
      {lang === null && <Kit field={field} kit={props.editing.kit} onAdd={add} />}
    </div>
  )
}

function Row(props: {
  readonly field: string
  readonly section: Sections.Section
  readonly position: number
  readonly editing: Editor.Editing
  readonly controller: Editor.Controller
}) {
  const { section, controller } = props
  const path = `${props.field}/${section.id}`
  const selected = useAtomValue(Editor.selectedAtom) === path
  // The Sections are the same in every language, so they are added, moved and removed in German.
  const lang = useAtomValue(Editor.languageAtom)
  const sortable = useSortable({ id: section.id })
  const type = props.editing.kit[section.type]
  const name = type?.label ?? section.type
  const variant = section.variant === null ? undefined : type?.variants[section.variant]
  const label = sectionLabel(props.position)
  return (
    <li
      ref={sortable.setNodeRef}
      className={sortable.isDragging ? "ol-row dragging" : "ol-row"}
      style={{ transform: CSS.Translate.toString(sortable.transform), transition: sortable.transition }}
    >
      <button className="handle" type="button" hidden={lang !== null} aria-label={`${label} verschieben`} {...sortable.attributes} {...sortable.listeners}>
        <Grip />
      </button>
      <button
        className="ol-pick"
        type="button"
        aria-label={`${label}: ${name}${variant === undefined ? "" : `, ${variant}`}`}
        aria-current={selected ? "true" : undefined}
        onClick={() => controller.select(path)}
      >
        <span className="ol-n">{props.position}</span>
        <span className="ol-t">
          {name}
          {variant !== undefined && <small>{variant}</small>}
          {lang !== null && <SectionOpen editing={props.editing} lang={lang} path={path} />}
        </span>
      </button>
      <span className="ol-acts" hidden={lang !== null}>
        <button
          className="ol-act"
          type="button"
          aria-label={`${label} duplizieren`}
          title="Duplizieren"
          onClick={() => {
            const copy = Sections.duplicate(section)
            controller.changeSections(props.field, (now) => now.flatMap((candidate) => (candidate.id === section.id ? [candidate, copy] : [candidate])))
            controller.select(`${props.field}/${copy.id}`)
          }}
        >
          <svg viewBox="0 0 16 16" aria-hidden="true">
            <path d="M5.5 5.5h8v8h-8zM2.5 10.5v-8h8" fill="none" stroke="currentColor" strokeWidth="1.3" />
          </svg>
        </button>
        <button
          className="ol-act"
          type="button"
          aria-label={`${label} entfernen`}
          title="Entfernen"
          onClick={() => controller.changeSections(props.field, (now) => now.filter((candidate) => candidate.id !== section.id))}
        >
          <svg viewBox="0 0 16 16" aria-hidden="true">
            <path d="M3 4.5h10M6.5 4.5V3h3v1.5M4.5 4.5l.7 9h5.6l.7-9" fill="none" stroke="currentColor" strokeWidth="1.3" />
          </svg>
        </button>
      </span>
    </li>
  )
}

export function Grip() {
  return (
    <svg viewBox="0 0 10 16" aria-hidden="true">
      <path d="M3 3h.01M7 3h.01M3 8h.01M7 8h.01M3 13h.01M7 13h.01" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" />
    </svg>
  )
}

interface KitProps {
  readonly field: Dump.SectionsField
  readonly kit: Dump.Kit
  readonly onAdd: (name: string, type: Dump.SectionType) => void
}

/** The button that opens the Kit at the end of the rail. */
function Kit(props: KitProps) {
  const [open, setOpen] = useState(false)
  const id = useId()
  const button = useRef<HTMLButtonElement>(null)
  return (
    <div className="ol-kit">
      <button ref={button} className="btn-sm" type="button" aria-expanded={open} aria-controls={id} onClick={() => setOpen(!open)}>
        Abschnitt hinzufügen
      </button>
      {open && (
        <KitMenu
          id={id}
          label="Abschnitt hinzufügen"
          field={props.field}
          kit={props.kit}
          onAdd={(name, type) => {
            setOpen(false)
            props.onAdd(name, type)
          }}
          onClose={() => {
            setOpen(false)
            button.current?.focus()
          }}
        />
      )}
    </div>
  )
}

/**
 * Opens a popover beside the button before it, below or above, wherever the window has more room, and
 * keeps it inside the window while the page scrolls. What does not fit scrolls in it.
 */
const useFitsWindow = (ref: { readonly current: HTMLElement | null }) => {
  useLayoutEffect(() => {
    const popover = ref.current
    const button = popover?.parentElement?.querySelector<HTMLElement>("[aria-expanded]")
    if (popover === null || popover === undefined || button === null || button === undefined) return
    const place = () => {
      const [edge, gap] = [8, 6]
      const [width, height] = [document.documentElement.clientWidth, window.innerHeight]
      const at = button.getBoundingClientRect()
      const below = height - at.bottom - gap - edge
      const above = at.top - gap - edge
      const up = below < Math.min(popover.scrollHeight, 320) && above > below
      const room = Math.min(Math.max(up ? above : below, 120), height - 2 * edge)
      popover.style.maxHeight = `${room}px`
      const size = Math.min(popover.scrollHeight, room)
      popover.style.top = `${Math.max(edge, Math.min(up ? at.top - gap - size : at.bottom + gap, height - edge - size))}px`
      popover.style.left = `${Math.max(edge, Math.min(at.left, width - edge - popover.offsetWidth))}px`
    }
    popover.showPopover()
    place()
    window.addEventListener("scroll", place, { capture: true, passive: true })
    window.addEventListener("resize", place)
    return () => {
      window.removeEventListener("scroll", place, { capture: true })
      window.removeEventListener("resize", place)
    }
  }, [ref])
}

/** The Kit's Section types, limited to those the sections Field allows. */
export function KitMenu(props: KitProps & { readonly id: string; readonly label: string; readonly onClose: () => void }) {
  const menu = useRef<HTMLDivElement>(null)
  const types = props.field.allow.flatMap((name) => {
    const type = props.kit[name]
    return type === undefined ? [] : [{ name, type }]
  })
  useFitsWindow(menu)
  useEffect(() => {
    menu.current?.querySelector<HTMLButtonElement>("[role=menuitem]")?.focus()
  }, [])
  return (
    <div
      ref={menu}
      id={props.id}
      className="ol-menu"
      popover="manual"
      role="menu"
      aria-label={props.label}
      onKeyDown={(event) => {
        const items = [...(menu.current?.querySelectorAll<HTMLButtonElement>("[role=menuitem]") ?? [])]
        const at = items.findIndex((item) => item === document.activeElement)
        if (event.key === "Escape") props.onClose()
        else if (event.key === "ArrowDown") items[(at + 1) % items.length]?.focus()
        else if (event.key === "ArrowUp") items[(at - 1 + items.length) % items.length]?.focus()
        else return
        event.preventDefault()
      }}
    >
      {types.map(({ name, type }) => (
        <button key={name} className="ol-type" type="button" role="menuitem" onClick={() => props.onAdd(name, type)}>
          {type.label}
          {type.description !== undefined && <small>{type.description}</small>}
        </button>
      ))}
    </div>
  )
}
