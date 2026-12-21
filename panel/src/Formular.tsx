import { closestCenter, DndContext, type DragEndEvent, KeyboardSensor, PointerSensor, type UniqueIdentifier, useSensor, useSensors } from "@dnd-kit/core"
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Predicate from "effect/Predicate"
import * as Result from "effect/Result"
import { type ReactNode, useEffect, useId, useState } from "react"
import { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { Deleting, PageSettings } from "./PageSettings.tsx"
import { RichText } from "./RichText.ts"
import { RichTextInput } from "./RichTextInput.tsx"
import { Sections } from "./Sections.ts"

/**
 * The Formular Surface, the fields card: one editor per Field of what is selected, the selected
 * Section's or else the Page's own, in the Schema's order. The outline rail edits the sections Fields.
 */
export function Formular(props: {
  readonly editing: Editor.Editing
  readonly controller: Editor.Controller
  readonly title: string | null
  readonly pages: ReadonlyArray<Api.PageSummary>
}) {
  const { editing, controller } = props
  const pageChange = useAtomValue(Editor.pageChangeAtom)
  const selected = useAtomValue(Editor.selectedAtom)
  if (selected !== null && pageChange !== "delete") return <SectionCard editing={editing} controller={controller} path={selected} />
  return (
    <section className="card formular" aria-label="Formular">
      <header className="card-h">
        <h1 className="card-t">{props.title ?? editing.path}</h1>
        <span className="card-sub">{editing.created ? "Neue Seite, noch nicht online" : `/${editing.path}/`}</span>
      </header>
      {pageChange === "delete" ? (
        <Deleting controller={controller} />
      ) : (
        <>
          <PageSettings editing={editing} controller={controller} pages={props.pages} />
          {editing.fields.map((field) => (
            <FieldEditor key={field.name} field={field} path={field.name} controller={controller} />
          ))}
        </>
      )}
    </section>
  )
}

/** The fields card for one Section: its type, its place, and its Fields at paths through its ID. */
function SectionCard(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly path: string }) {
  const field = FieldPath.field(props.path)
  const sections = Sections.of(useAtomValue(Editor.valueAtom(field)))
  const index = sections.findIndex((section) => `${field}/${section.id}` === props.path)
  const section = sections[index]
  if (section === undefined) return null
  const type = props.editing.kit[section.type]
  const variant = section.variant === null ? undefined : type?.variants[section.variant]
  const tone = section.tone === null ? undefined : props.editing.tones[section.tone]?.label
  return (
    <section className="card formular" aria-label="Formular">
      <header className="card-h">
        <h1 className="card-t">{type?.label ?? section.type}</h1>
        <span className="card-sub">
          Abschnitt {index + 1} von {sections.length}
          {variant !== undefined && ` · ${variant}`}
          {tone !== undefined && ` · Hintergrund ${tone}`}
        </span>
      </header>
      {type === undefined ? (
        <p className="hint">Diesen Abschnitt kennt der Baukasten nicht mehr. Du kannst ihn entfernen.</p>
      ) : (
        type.fields.map((sub) => <FieldEditor key={sub.name} field={sub} path={`${props.path}/${sub.name}`} controller={props.controller} />)
      )}
    </section>
  )
}

interface EditorProps<F extends Dump.Field> {
  readonly field: F
  /** The Field path, which names a list item's Field by the item's ID. */
  readonly path: string
  readonly controller: Editor.Controller
}

function FieldEditor({ field, path, controller }: EditorProps<Dump.Field>) {
  switch (field.type) {
    case "text":
      return <TextInput field={field} path={path} controller={controller} />
    case "link":
      return <StringInput field={field} path={path} controller={controller} type="text" inputMode="url" />
    case "tel":
      return <StringInput field={field} path={path} controller={controller} type="tel" />
    case "email":
      return <StringInput field={field} path={path} controller={controller} type="email" />
    case "time":
      return <StringInput field={field} path={path} controller={controller} type="time" />
    case "date":
      return <StringInput field={field} path={path} controller={controller} type={field.withTime === true ? "datetime-local" : "date"} />
    case "number":
      return <NumberInput field={field} path={path} controller={controller} />
    case "select":
      return <SelectInput field={field} path={path} controller={controller} />
    case "toggle":
      return <ToggleInput field={field} path={path} controller={controller} />
    case "richtext":
      return <RichTextField field={field} path={path} controller={controller} />
    case "list":
      return <ListInput field={field} path={path} controller={controller} />
    case "sections":
      // The outline rail edits the Sections, and the card each Section's Fields.
      return null
    case "other":
      return field.of === "image" ? <ImageInput field={field} path={path} controller={controller} /> : <ReadOnly field={field} />
  }
}

/** A Field's label, its input, and below it the problem, or else the help. */
function Labeled(props: {
  readonly id: string
  readonly field: Dump.EditableField
  readonly path: string
  readonly extra?: ReactNode
  readonly children: ReactNode
}) {
  return (
    <div className="fld">
      <label className="fld-l" htmlFor={props.id}>
        {props.field.label}
        {props.field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </label>
      {props.children}
      <About id={props.id} field={props.field} path={props.path} extra={props.extra} />
    </div>
  )
}

function About(props: { readonly id: string; readonly field: Dump.EditableField; readonly path: string; readonly extra?: ReactNode }) {
  const problem = useAtomValue(Editor.problemAtom(props.path))
  return (
    <div className="fld-about" id={`${props.id}-about`}>
      {problem === undefined ? (
        props.field.help !== undefined && <span className="hint">{props.field.help}</span>
      ) : (
        <span className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </span>
      )}
      {props.extra}
    </div>
  )
}

/** The props every input shares: an emptied input is stored as null, as the server stores every empty value. */
const useInput = (path: string, controller: Editor.Controller) => {
  const id = useId()
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const problem = useAtomValue(Editor.problemAtom(path))
  return {
    value,
    setValue,
    props: {
      id,
      className: problem === undefined ? "in" : "in bad",
      "aria-invalid": problem !== undefined,
      "aria-describedby": `${id}-about`,
      onBlur: controller.settle,
    },
    write: (text: string) => {
      setValue(text === "" ? null : text)
      controller.schedule()
    },
  }
}

function TextInput({ field, path, controller }: EditorProps<Dump.TextField>) {
  const { value, props, write } = useInput(path, controller)
  const text = Predicate.isString(value) ? value : ""
  const inputProps = { ...props, value: text, onChange: (event: { readonly currentTarget: { readonly value: string } }) => write(event.currentTarget.value) }
  return (
    <Labeled
      id={props.id}
      field={field}
      path={path}
      extra={
        field.maxLength !== undefined && (
          <span className="count">
            {[...text].length}/{field.maxLength}
          </span>
        )
      }
    >
      {field.multiline === true ? <textarea rows={3} {...inputProps} /> : <input type="text" {...inputProps} />}
    </Labeled>
  )
}

function StringInput(props: EditorProps<Dump.EditableField> & { readonly type: string; readonly inputMode?: "url" }) {
  const { value, props: input, write } = useInput(props.path, props.controller)
  return (
    <Labeled id={input.id} field={props.field} path={props.path}>
      <input
        type={props.type}
        inputMode={props.inputMode}
        {...input}
        value={Predicate.isString(value) ? value : ""}
        onChange={(event) => write(event.currentTarget.value)}
      />
    </Labeled>
  )
}

// A number as people type it in German, with a decimal comma. Text that reads as no number stays a
// string, so its problem shows and autosave leaves it out.
const parseNumber = (text: string): unknown => {
  const trimmed = text.trim()
  if (trimmed === "") return null
  return /^-?\d+(?:[.,]\d*)?$/.test(trimmed) ? Number(trimmed.replace(",", ".")) : text
}

const showNumber = (value: unknown, decimals: number | undefined) =>
  Predicate.isNumber(value) ? (decimals === undefined ? String(value) : value.toFixed(decimals)).replace(".", ",") : Predicate.isString(value) ? value : ""

function NumberInput({ field, path, controller }: EditorProps<Dump.NumberField>) {
  const { value, setValue, props } = useInput(path, controller)
  const [text, setText] = useState(() => showNumber(value, field.decimals))
  const [shown, setShown] = useState(value)
  // An undo changes the value from outside; what was typed stays while it still reads as the value.
  if (shown !== value) {
    setShown(value)
    if (parseNumber(text) !== value) setText(showNumber(value, field.decimals))
  }
  return (
    <Labeled id={props.id} field={field} path={path}>
      <span className="unit-wrap">
        <input
          type="text"
          inputMode={field.decimals === undefined ? "numeric" : "decimal"}
          {...props}
          value={text}
          onChange={(event) => {
            const next = event.currentTarget.value
            const parsed = parseNumber(next)
            setText(next)
            setShown(parsed)
            setValue(parsed)
            controller.schedule()
          }}
        />
        {field.unit !== undefined && <span className="unit">{field.unit}</span>}
      </span>
    </Labeled>
  )
}

function SelectInput({ field, path, controller }: EditorProps<Dump.SelectField>) {
  const { value, setValue, props } = useInput(path, controller)
  return (
    <Labeled id={props.id} field={field} path={path}>
      <select
        {...props}
        value={Predicate.isString(value) ? value : ""}
        onChange={(event) => {
          // Each choice is its own undo step.
          setValue(event.currentTarget.value === "" ? null : event.currentTarget.value)
          controller.settle()
        }}
      >
        <option value="">Keine Auswahl</option>
        {field.options.map((option) => (
          <option key={option.value} value={option.value}>
            {option.label}
          </option>
        ))}
      </select>
    </Labeled>
  )
}

function ToggleInput({ field, path, controller }: EditorProps<Dump.PlainField>) {
  const { value, setValue, props } = useInput(path, controller)
  return (
    <div className="fld">
      <label className="tgl">
        <input
          type="checkbox"
          role="switch"
          id={props.id}
          aria-describedby={`${props.id}-about`}
          checked={value === true}
          onChange={(event) => {
            setValue(event.currentTarget.checked)
            controller.settle()
          }}
        />
        <span className="tgl-l">{field.label}</span>
      </label>
      <About id={props.id} field={field} path={path} />
    </div>
  )
}

const itemLabel = (position: number) => `Eintrag ${position}`

function ListInput({ field, path, controller }: EditorProps<Dump.ListField>) {
  const id = useId()
  const items = FieldPath.items(useAtomValue(Editor.valueAtom(path)))
  const ids = items.map((item) => item.id)
  const position = (item: UniqueIdentifier) => ids.indexOf(String(item)) + 1
  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 4 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
  )
  const onDragEnd = ({ active, over }: DragEndEvent) => {
    if (over === null || active.id === over.id) return
    controller.changeItems(path, (now) => {
      const at = (item: UniqueIdentifier) => now.findIndex((candidate) => candidate.id === item)
      return arrayMove([...now], at(active.id), at(over.id))
    })
  }

  return (
    <fieldset className="fld lst" aria-describedby={`${id}-about`}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      <DndContext
        sensors={sensors}
        collisionDetection={closestCenter}
        onDragEnd={onDragEnd}
        accessibility={{
          screenReaderInstructions: { draggable: "Mit der Leertaste nimmst du den Eintrag auf, mit den Pfeiltasten verschiebst du ihn, mit der Leertaste legst du ihn ab. Escape bricht ab." },
          announcements: {
            onDragStart: ({ active }) => `${itemLabel(position(active.id))} aufgenommen.`,
            onDragOver: ({ active, over }) => (over === null ? `${itemLabel(position(active.id))} ist über keiner Stelle.` : `${itemLabel(position(active.id))} ist jetzt an Stelle ${position(over.id)}.`),
            onDragEnd: ({ active, over }) => (over === null ? `${itemLabel(position(active.id))} abgelegt.` : `${itemLabel(position(active.id))} an Stelle ${position(over.id)} abgelegt.`),
            onDragCancel: ({ active }) => `Verschieben abgebrochen. ${itemLabel(position(active.id))} bleibt, wo er war.`,
          },
        }}
      >
        <SortableContext items={ids} strategy={verticalListSortingStrategy}>
          <ol className="lst-items">
            {items.map((item, index) => (
              <ItemCard key={item.id} list={field} path={path} item={item} position={index + 1} controller={controller} />
            ))}
          </ol>
        </SortableContext>
      </DndContext>
      <button className="btn-sm" type="button" onClick={() => controller.changeItems(path, (now) => [...now, FieldPath.newItem(field)])}>
        Eintrag hinzufügen
      </button>
      <About id={id} field={field} path={path} />
    </fieldset>
  )
}

function ItemCard(props: {
  readonly list: Dump.ListField
  readonly path: string
  readonly item: FieldPath.Item
  readonly position: number
  readonly controller: Editor.Controller
}) {
  const sortable = useSortable({ id: props.item.id })
  const label = itemLabel(props.position)
  return (
    <li
      ref={sortable.setNodeRef}
      className={sortable.isDragging ? "li dragging" : "li"}
      role="group"
      aria-label={label}
      style={{ transform: CSS.Translate.toString(sortable.transform), transition: sortable.transition }}
    >
      <div className="li-h">
        <button className="handle" type="button" aria-label={`${label} verschieben`} {...sortable.attributes} {...sortable.listeners}>
          <svg viewBox="0 0 10 16" aria-hidden="true">
            <path d="M3 3h.01M7 3h.01M3 8h.01M7 8h.01M3 13h.01M7 13h.01" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" />
          </svg>
        </button>
        <span className="li-n">{label}</span>
        <button
          className="li-x"
          type="button"
          aria-label={`${label} entfernen`}
          onClick={() => props.controller.changeItems(props.path, (now) => now.filter((candidate) => candidate.id !== props.item.id))}
        >
          Entfernen
        </button>
      </div>
      <div className="li-fs">
        {props.list.fields.map((sub) => (
          <FieldEditor key={sub.name} field={sub} path={FieldPath.join(props.path, props.item.id, sub.name)} controller={props.controller} />
        ))}
      </div>
    </li>
  )
}

function RichTextField({ field, path, controller }: EditorProps<Dump.RichTextField>) {
  const id = useId()
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const problem = useAtomValue(Editor.problemAtom(path))
  const embeds = useAtomValue(Editor.embedsAtom)
  return (
    <div className="fld">
      <span className="fld-l" id={`${id}-l`}>
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </span>
      <RichTextInput
        field={field}
        embeds={embeds}
        value={value}
        labelledBy={`${id}-l`}
        describedBy={`${id}-about`}
        invalid={problem !== undefined}
        onChange={(next) => {
          setValue(next)
          controller.schedule()
        }}
        onSettle={controller.settle}
        embedFields={(embed, definition) =>
          definition?.fields.map((sub) => <FieldEditor key={sub.name} field={sub} path={FieldPath.join(path, embed, sub.name)} controller={controller} />)
        }
      />
      <About
        id={id}
        field={field}
        path={path}
        extra={
          field.maxLength !== undefined && (
            <span className="count">
              {RichText.length(value)}/{field.maxLength}
            </span>
          )
        }
      />
    </div>
  )
}

type Media = { readonly kind: "loading" } | { readonly kind: "failed" } | { readonly kind: "loaded"; readonly files: ReadonlyArray<Api.MediaFile> }

let library: Promise<Media> | undefined

/** The media library's files, read once per panel load. */
const useMedia = (): Media => {
  const [media, setMedia] = useState<Media>({ kind: "loading" })
  useEffect(() => {
    library ??= Effect.runPromise(Effect.result(Api.media)).then((result) => {
      if (Result.isSuccess(result)) return { kind: "loaded", files: result.success }
      library = undefined
      return { kind: "failed" }
    })
    let current = true
    void library.then((loaded) => current && setMedia(loaded))
    return () => {
      current = false
    }
  }, [])
  return media
}

/** An image Field picks one of the library's images by its media ID. */
function ImageInput({ field, path, controller }: EditorProps<Dump.OtherField>) {
  const { value, setValue, props } = useInput(path, controller)
  const media = useMedia()
  const images = media.kind === "loaded" ? media.files.filter((file) => file.type.startsWith("image/")) : []
  const chosen = images.find((file) => file.id === value)
  const problem = useAtomValue(Editor.problemAtom(path))
  return (
    <div className="fld">
      <label className="fld-l" htmlFor={props.id}>
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </label>
      <span className="pick">
        {chosen?.url !== undefined && chosen.url !== null && <img className="pick-img" src={chosen.url} alt="" />}
        <select
          {...props}
          value={Predicate.isString(value) ? value : ""}
          onChange={(event) => {
            setValue(event.currentTarget.value === "" ? null : event.currentTarget.value)
            controller.settle()
          }}
        >
          <option value="">Kein Bild</option>
          {/* A file that is no longer in the library still shows as chosen. */}
          {Predicate.isString(value) && chosen === undefined && <option value={value}>{value}</option>}
          {images.map((file) => (
            <option key={file.id} value={file.id}>
              {file.title ?? file.alt ?? file.id}
            </option>
          ))}
        </select>
      </span>
      <div className="fld-about" id={`${props.id}-about`}>
        {problem !== undefined ? (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        ) : (
          <span className="hint">{media.kind === "failed" ? "Die Bilder ließen sich gerade nicht laden." : "Neue Bilder lädst du bald hier hoch."}</span>
        )}
      </div>
    </div>
  )
}

function ReadOnly({ field }: { readonly field: Dump.OtherField }) {
  return (
    <div className="fld">
      <span className="fld-l">{field.label}</span>
      <p className="hint">{field.of === "image" ? "Bilder wählst du hier bald aus." : "Dieses Feld bearbeitest du hier bald."}</p>
    </div>
  )
}
