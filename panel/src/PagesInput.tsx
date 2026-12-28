import { closestCenter, DndContext, PointerSensor, useSensor, useSensors } from "@dnd-kit/core"
import { arrayMove, rectSortingStrategy, SortableContext, useSortable } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useEffect, useId, useRef, useState } from "react"
import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import type { Editor } from "./Editor.ts"
import { About, useInput } from "./Formular.tsx"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import "./pages-input.css"

export function PagesInput({ field, path, controller }: { readonly field: Dump.PagesField; readonly path: string; readonly controller: Editor.Controller }) {
  const { value, setValue, props } = useInput(path, controller)
  const auth = useAtomValue(Panel.authAtom)
  const pages = auth.kind === "in" ? auth.pages : []
  const ids = Array.isArray(value) ? value.filter(Predicate.isString) : []
  const allowed = (page: Api.PageSummary) => field.of === undefined || field.of.includes(page.template)
  const offline = (page: Api.PageSummary) => page.status === "draft" || page.created === true
  const full = field.max !== undefined && ids.length >= field.max
  const [open, setOpen] = useState(false)
  const marked = useRef<string | undefined>(undefined)
  const take = (id: string) => {
    change([...ids, id])
    if (ids.length + 1 !== field.max) return
    setOpen(false)
    requestAnimationFrame(() => tokens.current?.querySelector<HTMLButtonElement>(".pg-token:last-of-type button")?.focus())
  }
  const add = useRef<HTMLButtonElement>(null)
  const tokens = useRef<HTMLDivElement>(null)
  const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 5 } }))
  const change = (next: string[]) => {
    setValue(next.length === 0 ? null : next)
    controller.settle()
  }
  const close = () => {
    setOpen(false)
    add.current?.focus()
  }

  return (
    <fieldset className="fld chks pg-field" aria-describedby={props["aria-describedby"]} aria-invalid={props["aria-invalid"]}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
        {field.max !== undefined && <span className="count"> · {ids.length} von {field.max}</span>}
      </legend>
      <div ref={tokens} className="pg-tokens">
        <DndContext
          sensors={sensors}
          accessibility={{ screenReaderInstructions: { draggable: "Mit den Pfeiltasten verschieben." } }}
          collisionDetection={closestCenter}
          onDragEnd={({ active, over }) => {
            if (over !== null && active.id !== over.id) change(arrayMove(ids, ids.indexOf(String(active.id)), ids.indexOf(String(over.id))))
          }}
        >
          <SortableContext items={ids} strategy={rectSortingStrategy}>
            {ids.map((id, index) => {
              const page = pages.find((candidate) => candidate.id === id)
              const title = page === undefined ? "Seite gelöscht" : page.title ?? page.path
              const status = page === undefined ? "" : offline(page) ? "Nicht online" : !allowed(page) ? "Nicht mehr erlaubt" : ""
              return (
                <Token
                  key={id}
                  id={id}
                  title={title}
                  status={status}
                  movable={ids.length > 1}
                  onRemove={() => change(ids.filter((other) => other !== id))}
                  onMove={(by) => {
                    if (index + by >= 0 && index + by < ids.length) change(arrayMove(ids, index, index + by))
                  }}
                />
              )
            })}
          </SortableContext>
        </DndContext>
        {!full && (
          <button ref={add} type="button" className="btn-sm" aria-expanded={open} onClick={() => {
              if (open && marked.current !== undefined) take(marked.current)
              setOpen(!open)
            }}>
            {open ? "Fertig" : "+ Seite hinzufügen"}
          </button>
        )}
      </div>
      {open && !full && (
        <Search
          pages={pages.filter((page) => allowed(page) && !offline(page) && !ids.includes(page.id))}
          onClose={close}
          onChoose={take}
          marked={marked}
        />
      )}
      <About id={props.id} field={field} path={path} />
    </fieldset>
  )
}

function Token(props: {
  readonly id: string
  readonly title: string
  readonly status: string
  readonly movable: boolean
  readonly onMove: (by: number) => void
  readonly onRemove: () => void
}) {
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({ id: props.id, disabled: !props.movable })
  return (
    <span ref={setNodeRef} className="pg-token" style={{ transform: CSS.Transform.toString(transform), transition, zIndex: isDragging ? 1 : undefined }}>
      {props.movable && (
        <button
          type="button"
          className="pg-move"
          {...attributes}
          {...listeners}
          aria-label={`${props.title} verschieben`}
          title="Ziehen oder mit den Pfeiltasten verschieben"
          onKeyDown={(event) => {
            if (!["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown"].includes(event.key)) return
            event.preventDefault()
            props.onMove(event.key === "ArrowLeft" || event.key === "ArrowUp" ? -1 : 1)
          }}
        >
          ⠿
        </button>
      )}
      <span>{props.title}{props.status !== "" && <small> · {props.status}</small>}</span>
      <button type="button" aria-label={`${props.title} entfernen`} onClick={props.onRemove}>×</button>
    </span>
  )
}

function Search(props: { readonly pages: ReadonlyArray<Api.PageSummary>; readonly onChoose: (id: string) => void; /** The Page the search has marked, which "Fertig" takes too. */ readonly marked: { current: string | undefined }; readonly onClose: () => void }) {
  const id = useId()
  const input = useRef<HTMLInputElement>(null)
  const [query, setQuery] = useState("")
  const [index, setIndex] = useState(0)
  const results = PageTree.search(props.pages, query)
  const [moved, setMoved] = useState(false)
  // Nothing is marked before the person has said what they look for.
  const active = query.trim() === "" && !moved ? undefined : results[index]
  const { marked } = props
  useEffect(() => {
    marked.current = active?.id
    return () => void (marked.current = undefined)
  }, [marked, active?.id])
  useEffect(() => {
    input.current?.parentElement?.scrollIntoView({ block: "nearest" })
  }, [props.pages.length])
  useEffect(() => {
    document.getElementById(`${id}-${index}`)?.scrollIntoView({ block: "nearest" })
  }, [id, index, query])
  const choose = (page: Api.PageSummary) => {
    props.onChoose(page.id)
    setQuery("")
    setIndex(0)
    setMoved(false)
    input.current?.focus()
  }
  return (
    <div className="pg-search">
      <input
        autoFocus
        ref={input}
        className="in"
        role="combobox"
        aria-label="Seite suchen"
        placeholder="Seite suchen"
        autoComplete="off"
        aria-expanded="true"
        aria-controls={id}
        aria-activedescendant={active === undefined ? undefined : `${id}-${index}`}
        value={query}
        onChange={(event) => {
          setQuery(event.currentTarget.value)
          setIndex(0)
        }}
        onKeyDown={(event) => {
          if (event.nativeEvent.isComposing) return
          if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            setMoved(true)
            if (active !== undefined) setIndex(event.key === "ArrowDown" ? Math.min(index + 1, results.length - 1) : Math.max(0, index - 1))
          }
          else if (event.key === "Enter" && active !== undefined) choose(active)
          else if (event.key === "Escape") props.onClose()
          else return
          event.preventDefault()
          event.stopPropagation()
        }}
      />
      <div id={id} role="listbox" aria-label="Seiten">
        {results.map((page, i) => (
          <button
            key={page.id}
            id={`${id}-${i}`}
            role="option"
            type="button"
            tabIndex={-1}
            aria-selected={page === active}
            onMouseDown={(event) => event.preventDefault()}
            onClick={() => choose(page)}
          >
            {page.title ?? page.path}
            <small>{PageTree.url(page.path)}</small>
          </button>
        ))}
      </div>
      {results.length === 0 && <span className="hint">Keine passende Seite</span>}
    </div>
  )
}
