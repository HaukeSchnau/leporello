import { closestCenter, DndContext, type DndContextProps, type DragEndEvent, KeyboardSensor, PointerSensor, type UniqueIdentifier, useSensor, useSensors } from "@dnd-kit/core"
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { useAtomValue } from "@effect/atom-react"
import { useEffect, useId, useRef, useState } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Lost } from "./Lost.ts"
import { Menu, MenuItem } from "./Menu.tsx"
import { Names } from "./Names.ts"
import { Panel } from "./Panel.ts"
import { Sections } from "./Sections.ts"
import { SectionOpen, useFocus } from "./Uebersetzung.tsx"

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
      {lang === null && <Kit field={field} kit={props.editing.kit} isEmpty={sections.length === 0} onAdd={(name, type) => controller.addSection(field.name, name, type)} />}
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
  const variant = type === undefined || section.variant === null || Object.keys(type.variants).length < 2 ? undefined : type.variants[section.variant]
  const label = sectionLabel(props.position)
  const auth = useAtomValue(Panel.authAtom)
  const titleOf = (id: string) => (auth.kind === "in" ? (auth.pages.find((page) => page.id === id)?.title ?? undefined) : undefined)
  const words = type === undefined ? undefined : Names.ofSection(type.fields, section.fields, titleOf)
  const pick = useRef<HTMLButtonElement>(null)
  useEffect(() => {
    // Within the rail alone: the page beside it has its own way to the Section.
    const [button, rail] = [pick.current, pick.current?.closest(".outline")]
    if (!selected || button === null || rail == null) return
    const [box, frame] = [button.getBoundingClientRect(), rail.getBoundingClientRect()]
    if (box.top < frame.top || box.bottom > frame.bottom) rail.scrollBy({ top: box.top - frame.top - (frame.height - box.height) / 2, behavior: "instant" })
  }, [selected])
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
        ref={pick}
        className="ol-pick"
        type="button"
        aria-label={`${label}: ${name}${variant === undefined ? "" : `, ${variant}`}${words === undefined ? "" : `, „${words}“`}`}
        aria-current={selected ? "true" : undefined}
        onClick={() => controller.select(path)}
      >
        <span className="ol-n">{props.position}</span>
        <span className="ol-t">
          {words ?? name}
          {words !== undefined ? <small>{name}</small> : variant !== undefined && <small>{variant}</small>}
          {lang !== null && <SectionOpen editing={props.editing} lang={lang} path={path} />}
        </span>
      </button>
      <span className="ol-acts" hidden={lang !== null}>
        <button
          className="ol-act"
          type="button"
          aria-label={`${label} duplizieren`}
          title="Duplizieren"
          disabled={!(section.type in props.editing.kit)}
          onClick={() => {
            const copy = Lost.inCopy(props.editing, Sections.duplicate(section))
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
function Kit(props: KitProps & { readonly isEmpty: boolean }) {
  const [open, setOpen] = useState(false)
  const isAsked = useAtomValue(Editor.leftFieldsAtom).has(props.field.name)
  const lacks = isAsked && props.isEmpty && props.field.required === true
  const id = useId()
  const button = useRef<HTMLButtonElement>(null)
  const box = useRef<HTMLDivElement>(null)
  useFocus(props.field.name, box)
  return (
    <div className="ol-kit" ref={box}>
      <button ref={button} className="btn-sm" type="button" aria-expanded={open} aria-controls={id} aria-describedby={lacks ? `${id}-lacks` : undefined} onClick={() => setOpen(!open)}>
        Abschnitt hinzufügen
      </button>
      {lacks && (
        <p className="problem" role="alert" id={`${id}-lacks`}>
          <span className="problem-mk" aria-hidden="true">!</span> Hier fehlt noch der erste Abschnitt.
        </p>
      )}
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

/** The Kit's Section types, limited to those the sections Field allows. */
export function KitMenu(props: KitProps & { readonly id: string; readonly label: string; readonly onClose: () => void }) {
  const types = props.field.allow.flatMap((name) => {
    const type = props.kit[name]
    return type === undefined ? [] : [{ name, type }]
  })
  return (
    <Menu id={props.id} label={props.label} onClose={props.onClose}>
      {types.map(({ name, type }) => (
        <MenuItem key={name} onChoose={() => props.onAdd(name, type)}>
          {type.label}
          {type.description !== undefined && <small>{type.description}</small>}
        </MenuItem>
      ))}
    </Menu>
  )
}
