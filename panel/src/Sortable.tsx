import { closestCenter, DndContext, type DragEndEvent, KeyboardSensor, PointerSensor, type UniqueIdentifier, useSensor, useSensors } from "@dnd-kit/core"
import { rectSortingStrategy, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import type { ReactNode } from "react"

// The entries of a list, sorted by their handle with a mouse, a finger or the keyboard, each step announced.

export function Sortable(props: {
  readonly ids: ReadonlyArray<string>
  readonly isGrid: boolean
  /** What the entry at a place is called, from 1 on. */
  readonly nth: (position: number) => string
  readonly onMove: (id: string, over: string) => void
  readonly children: ReactNode
}) {
  const { ids, isGrid } = props
  const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 4 } }), useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }))
  const position = (item: UniqueIdentifier) => ids.indexOf(String(item)) + 1
  const name = (item: UniqueIdentifier) => props.nth(position(item))
  return (
    <DndContext
      sensors={sensors}
      collisionDetection={closestCenter}
      onDragEnd={({ active, over }: DragEndEvent) => over !== null && active.id !== over.id && props.onMove(String(active.id), String(over.id))}
      accessibility={{
        screenReaderInstructions: { draggable: "Mit der Leertaste nimmst du den Eintrag auf, mit den Pfeiltasten verschiebst du ihn, mit der Leertaste legst du ihn ab. Escape bricht ab." },
        announcements: {
          onDragStart: ({ active }) => `${name(active.id)} aufgenommen.`,
          onDragOver: ({ active, over }) => (over === null ? `${name(active.id)} ist über keiner Stelle.` : `${name(active.id)} ist jetzt an Stelle ${position(over.id)}.`),
          onDragEnd: ({ active, over }) => (over === null ? `${name(active.id)} abgelegt.` : `${name(active.id)} an Stelle ${position(over.id)} abgelegt.`),
          onDragCancel: ({ active }) => `Verschieben abgebrochen. ${name(active.id)} bleibt an seiner Stelle.`,
        },
      }}
    >
      <SortableContext items={[...ids]} strategy={isGrid ? rectSortingStrategy : verticalListSortingStrategy}>
        {props.children}
      </SortableContext>
    </DndContext>
  )
}

/** What an entry needs to be sorted: the props of its element, and those of what drags it. */
export const useEntry = (id: string) => {
  const sortable = useSortable({ id })
  return {
    ref: sortable.setNodeRef,
    isDragging: sortable.isDragging,
    style: { transform: CSS.Translate.toString(sortable.transform), transition: sortable.transition },
    drags: { ...sortable.attributes, ...sortable.listeners },
    onPointerDown: sortable.listeners?.onPointerDown,
  }
}

export function Handle(props: { readonly label: string; readonly drags: ReturnType<typeof useEntry>["drags"] }) {
  return (
    <button className="handle" type="button" aria-label={`${props.label} verschieben`} {...props.drags}>
      <svg viewBox="0 0 10 16" aria-hidden="true">
        <path d="M3 3h.01M7 3h.01M3 8h.01M7 8h.01M3 13h.01M7 13h.01" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" />
      </svg>
    </button>
  )
}
