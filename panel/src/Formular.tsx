import { closestCenter, DndContext, type DragEndEvent, KeyboardSensor, PointerSensor, type UniqueIdentifier, useSensor, useSensors } from "@dnd-kit/core"
import { arrayMove, rectSortingStrategy, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type ReactNode, useContext, useEffect, useId, useMemo, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { ColourInput } from "./ColourInput.tsx"
import { CustomInput } from "./CustomField.tsx"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { parseNumber, showNumber } from "./GermanNumber.ts"
import { ImageDescription } from "./ImageDescription.tsx"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { LinkPicker } from "./LinkPicker.tsx"
import { PagesInput } from "./PagesInput.tsx"
import { Deleting, PageSettings } from "./PageSettings.tsx"
import { Player, Thumb } from "./Player.tsx"
import { RichText } from "./RichText.ts"
import { RichTextInput } from "./RichTextInput.tsx"
import { Sections } from "./Sections.ts"
import { Shelf, START } from "./Shelf.tsx"
import { TranslationCard, useFocus } from "./Uebersetzung.tsx"
import { UploadList } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"
import { VariantAndTone } from "./VariantAndTone.tsx"
import { Address } from "./Website.tsx"
import { Worded } from "./Worded.tsx"

/**
 * The Formular Surface, the fields card: one editor per Field of what is selected, the selected
 * Section's or else the Page's own, in the Schema's order. The outline rail edits the sections Fields.
 */
export function Formular(props: {
  readonly editing: Editor.Editing
  readonly controller: Editor.Controller
  readonly title: string | null
  readonly pages: ReadonlyArray<Api.PageSummary>
  readonly dump: Dump.Shape
}) {
  const { editing, controller } = props
  const pageChange = useAtomValue(Editor.pageChangeAtom)
  const selected = useAtomValue(Editor.selectedAtom)
  const lang = useAtomValue(Editor.languageAtom)
  if (lang !== null && pageChange !== "delete") return <TranslationCard editing={editing} controller={controller} lang={lang} title={props.title} />
  if (selected !== null && pageChange !== "delete") return <SectionCard editing={editing} controller={controller} path={selected} />
  return (
    <section className="card formular" aria-label="Formular">
      <header className="card-h">
        <h1 className="card-t">{props.title ?? editing.path}</h1>
        {editing.page === Api.SITE ? (
          <span className="card-sub">Gilt für die ganze Website. Die Vorschau zeigt die Startseite.</span>
        ) : editing.created ? <span className="card-sub">Neue Seite, noch nicht online</span> : <Address page={props.pages.find((page) => page.id === editing.page)} path={editing.path} />}
      </header>
      {pageChange === "delete" ? (
        <Deleting editing={editing} controller={controller} />
      ) : (
        <>
          <PageSettings editing={editing} controller={controller} pages={props.pages} dump={props.dump} />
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
  return (
    <section className="card formular" aria-label="Formular">
      <header className="card-h">
        <h1 className="card-t">{type?.label ?? section.type}</h1>
        <span className="card-sub">
          Abschnitt {index + 1} von {sections.length}
        </span>
      </header>
      {type === undefined ? (
        <p className="hint">Diesen Abschnitt kennt der Baukasten nicht mehr. Du kannst ihn entfernen.</p>
      ) : (
        <>
          <VariantAndTone type={type} tones={props.editing.tones} path={props.path} controller={props.controller} />
          {type.fields.map((sub) => (
            <FieldEditor key={sub.name} field={sub} path={`${props.path}/${sub.name}`} controller={props.controller} />
          ))}
        </>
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

/** A Field's editor, or nothing while another Field's value hides it. It marks the selected Field and brings it into view in the docked card, and focusing it selects the Field. */
export function FieldEditor(props: EditorProps<Dump.Field>) {
  const { path, controller } = props
  const at = useAtomValue(Editor.selectedFieldAtom)
  const hidden = useAtomValue(Editor.hiddenAtom(path))
  // An Embed's Fields have no inputs in the card but in the dialog of the rich text that holds it.
  const selected = at === path || (props.field.type === "richtext" && at?.startsWith(`${path}/`) === true)
  const ref = useRef<HTMLDivElement>(null)
  useEffect(() => {
    const field = ref.current
    const card = field?.closest(".ws-card")
    // The person is already in the Field: scrolling now would move a button from under the press that focused it.
    if (!selected || field === null || card === null || card === undefined || field.contains(document.activeElement)) return
    const [top, bottom] = [field.getBoundingClientRect().top - card.getBoundingClientRect().top, field.getBoundingClientRect().bottom - card.getBoundingClientRect().bottom]
    // Only the card scrolls, so the page beside it stays where the person clicked.
    if (top < 0 || bottom > 0) card.scrollTop += top - 24
  }, [selected])
  // A Translation's own box takes its cursor, with the German below it in view, and the outline that of a sections Field.
  useFocus((FieldPath.translation(path)?.inner ?? "") !== FieldPath.VALUE && props.field.type !== "sections" ? path : null, ref)
  if (hidden || props.field.type === "sections") return null
  return (
    <div
      ref={ref}
      className="fe"
      data-selected={selected ? "" : undefined}
      onFocus={(event) => {
        // A list's item and an Embed hold Field editors of their own.
        if (event.target.closest(".fe") === event.currentTarget) controller.selectField(path)
      }}
    >
      <FieldInput {...props} />
    </div>
  )
}

function FieldInput({ field, path, controller }: EditorProps<Dump.Field>) {
  switch (field.type) {
    case "text":
      return <TextInput field={field} path={path} controller={controller} />
    case "pages":
      return <PagesInput field={field} path={path} controller={controller} />
    case "link":
      return <LinkInput field={field} path={path} controller={controller} />
    case "tel":
      return <StringInput field={field} path={path} controller={controller} type="tel" />
    case "email":
      return <StringInput field={field} path={path} controller={controller} type="email" />
    case "time":
      return <StringInput field={field} path={path} controller={controller} type="time" />
    case "date":
      return field.withTime === "optional" ? (
        <DayInput key={path} field={field} path={path} controller={controller} />
      ) : (
        <StringInput field={field} path={path} controller={controller} type={field.withTime === true ? "datetime-local" : "date"} />
      )
    case "number":
      return <NumberInput field={field} path={path} controller={controller} />
    case "select":
      return field.multiple === true ? <SeveralInput field={field} path={path} controller={controller} /> : <SelectInput field={field} path={path} controller={controller} />
    case "colour":
      return <ColourInput field={field} path={path} controller={controller} />
    case "toggle":
      return <ToggleInput field={field} path={path} controller={controller} />
    case "richtext":
      return <RichTextField field={field} path={path} controller={controller} />
    case "list":
      return <ListInput field={field} path={path} controller={controller} />
    case "sections":
      // The outline rail edits the Sections, and the card each Section's Fields.
      return null
    case "custom":
      return <CustomInput field={field} path={path} controller={controller} />
    case "other":
      return Dump.picks(field) === undefined ? <ReadOnly field={field} /> : <MediaInput field={field} path={path} controller={controller} />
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

export function About(props: { readonly id: string; readonly field: Dump.EditableField; readonly path: string; readonly extra?: ReactNode }) {
  const problem = useAtomValue(Editor.problemAtom(props.path))
  return (
    <div className="fld-about" id={`${props.id}-about`}>
      {problem === undefined ? (
        props.field.help !== undefined && <span className="hint">{props.field.help}</span>
      ) : (
        <span className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> <Worded text={problem} />
        </span>
      )}
      {props.extra}
    </div>
  )
}

/** The props every input shares: an emptied input is stored as null, as the server stores every empty value. */
export const useInput = (path: string, controller: Editor.Controller) => {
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

function StringInput(props: EditorProps<Dump.EditableField> & { readonly type: string }) {
  const { value, props: input, write } = useInput(props.path, props.controller)
  return (
    <Labeled id={input.id} field={props.field} path={props.path}>
      <input
        type={props.type}
        {...input}
        value={Predicate.isString(value) ? value : ""}
        onChange={(event) => write(event.currentTarget.value)}
      />
    </Labeled>
  )
}

/** The two boxes of a date whose time may be left out. The time is null while none is wanted. */
const dayAndTime = (value: unknown): { readonly day: string; readonly time: string | null } => {
  const [day = "", time = null] = Predicate.isString(value) ? value.split("T") : []
  return { day, time }
}

/** A date with a time of day only when the person wants one: a browser's own box for both can't leave the time out. */
function DayInput({ field, path, controller }: EditorProps<Dump.DateField>) {
  const { value, setValue, props } = useInput(path, controller)
  // What the boxes hold is more than the value: a day that is being typed anew is none for a moment, and keeps its time.
  const [typed, setTyped] = useState(() => dayAndTime(value))
  const [shown, setShown] = useState(value)
  if (shown !== value) {
    setShown(value)
    setTyped(dayAndTime(value))
  }
  const write = (next: typeof typed) => {
    const joined = next.day === "" ? null : next.time ? `${next.day}T${next.time}` : next.day
    setTyped(next)
    setShown(joined)
    setValue(joined)
    controller.schedule()
  }
  const { id, ...box } = props
  return (
    <Labeled id={id} field={field} path={path}>
      <input type="date" id={id} {...box} value={typed.day} onChange={(event) => write({ ...typed, day: event.currentTarget.value })} />
      <div className="day-time" role="group" aria-label={`Uhrzeit für „${field.label}“`}>
        <label className="chk">
          <input
            type="checkbox"
            checked={typed.time !== null}
            onChange={(event) => {
              write({ ...typed, time: event.currentTarget.checked ? "" : null })
              controller.settle()
            }}
          />
          Mit Uhrzeit
        </label>
        {typed.time !== null && <input type="time" {...box} aria-label="Uhrzeit" value={typed.time} onChange={(event) => write({ ...typed, time: event.currentTarget.value })} />}
      </div>
    </Labeled>
  )
}

/** A link Field: where it leads, picked by name or typed, never as an ID. */
function LinkInput({ field, path, controller }: EditorProps<Dump.PlainField>) {
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const problem = useAtomValue(Editor.problemAtom(path))
  return (
    <fieldset className="fld lk-f">
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      <LinkPicker
        value={Predicate.isString(value) ? value : null}
        none={field.required === true ? undefined : "Kein Link"}
        problem={problem}
        help={field.help}
        onChange={(next) => {
          setValue(next)
          controller.schedule()
        }}
        onSettle={controller.settle}
      />
    </fieldset>
  )
}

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

/** A select that takes several options: a checkbox for each, stored in the Schema's order. */
function SeveralInput({ field, path, controller }: EditorProps<Dump.SelectField>) {
  const { value, setValue, props } = useInput(path, controller)
  const chosen: ReadonlyArray<unknown> = Array.isArray(value) ? value : []
  return (
    <fieldset className="fld chks" aria-describedby={`${props.id}-about`} aria-invalid={props["aria-invalid"]}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      <div className="chk-opts">
        {field.options.map((option) => (
          <label className="chk" key={option.value}>
            <input
              type="checkbox"
              checked={chosen.includes(option.value)}
              onChange={(event) => {
                const on = event.currentTarget.checked
                const next = field.options.map((other) => other.value).filter((other) => (other === option.value ? on : chosen.includes(other)))
                // Each tick is its own undo step.
                setValue(next.length === 0 ? null : next)
                controller.settle()
              }}
            />
            {option.label}
          </label>
        ))}
      </div>
      <About id={props.id} field={field} path={path} />
    </fieldset>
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

/** From how many entries on a list is long, so that what adds to it also stands above it. */
const LONG = 8

/** Whether a list's items show folded until the person opens one: tall ones as a line, those of a grid as a picture. */
const folds = (list: Dump.ListField) => Dump.pictureOf(list) !== undefined || list.fields.length > 2 || list.fields.some((sub) => sub.type === "richtext" || sub.type === "list")

/** What an item is called: its first text, or undefined while it has none. */
const itemName = (list: Dump.ListField, item: FieldPath.Item) =>
  list.fields.filter((sub) => sub.type === "text").map((sub) => item.fields[sub.name]).find((value): value is string => Predicate.isString(value) && value.trim() !== "")

function ListInput({ field, path, controller }: EditorProps<Dump.ListField>) {
  const registry = useContext(RegistryContext)
  const id = useId()
  const items = FieldPath.items(useAtomValue(Editor.valueAtom(path)))
  const picture = Dump.pictureOf(field)
  const isGrid = picture !== undefined
  useEffect(() => {
    if (isGrid) Library.load(registry)
  }, [registry, isGrid])
  const ids = items.map((item) => item.id)
  const position = (item: UniqueIdentifier) => ids.indexOf(String(item)) + 1
  // The item just added, which opens and takes the focus.
  const [added, setAdded] = useState<string | null>(null)
  const add = (place: (now: ReadonlyArray<FieldPath.Item>, item: FieldPath.Item) => ReadonlyArray<FieldPath.Item>) => {
    const item = FieldPath.newItem(field)
    setAdded(item.id)
    controller.changeItems(path, (now) => place(now, item))
  }
  // The Field of an entry that several files at once fill, an entry each.
  const filled = field.fields.find((sub) => Dump.picks(sub) !== undefined)
  const kinds = (filled === undefined ? undefined : Dump.picks(filled)) ?? []
  const place = Uploads.at(useAtomValue(Editor.recordAtom), path)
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

  const addSeveral = filled !== undefined && (
    <label className="btn-sm img-up">
      <input
        type="file"
        multiple
        accept={kinds.map((kind) => Kind.ACCEPT[kind]).join(",")}
        onChange={(event) => {
          const chosen = [...(event.currentTarget.files ?? [])]
          event.currentTarget.value = ""
          controller.addFiles(path, field, filled.name, kinds, chosen)
        }}
      />
      Mehrere hinzufügen
    </label>
  )
  const addLast = (
    <div className="lst-add">
      <button className="btn-sm" type="button" onClick={() => add((now, item) => [...now, item])}>
        Eintrag hinzufügen
      </button>
      {addSeveral}
    </div>
  )

  return (
    <fieldset className="fld lst" aria-describedby={`${id}-about`}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      {isGrid
        ? addLast
        : items.length > (folds(field) ? 0 : LONG) && (
            <div className="lst-add">
              <button className="btn-sm" type="button" onClick={() => add((now, item) => [item, ...now])}>
                Oben hinzufügen
              </button>
              {items.length > LONG && addSeveral}
            </div>
          )}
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
        <SortableContext items={ids} strategy={isGrid ? rectSortingStrategy : verticalListSortingStrategy}>
          <ol className={isGrid ? "lst-items lst-grid" : "lst-items"}>
            {items.map((item, index) => (
              <ItemCard key={item.id} list={field} path={path} item={item} position={index + 1} added={item.id === added} controller={controller} />
            ))}
          </ol>
        </SortableContext>
      </DndContext>
      {!isGrid && addLast}
      <UploadList uploads={controller.uploads} place={place} />
      <About id={id} field={field} path={path} />
    </fieldset>
  )
}

/** The file an entry of a grid shows, or undefined while it has none or the library is not there yet. */
const useFile = (id: unknown) => {
  const library = useAtomValue(Library.libraryAtom)
  return library.kind === "loaded" ? library.files.find((file) => file.id === id) : undefined
}

/** One entry of a list. One that folds is a line, or in a grid a picture, until it is opened. */
function ItemCard(props: {
  readonly list: Dump.ListField
  readonly path: string
  readonly item: FieldPath.Item
  readonly position: number
  readonly added: boolean
  readonly controller: Editor.Controller
}) {
  const sortable = useSortable({ id: props.item.id })
  const label = itemLabel(props.position)
  const picture = Dump.pictureOf(props.list)
  const file = useFile(picture === undefined ? null : props.item.fields[picture.name])
  const name = itemName(props.list, props.item) ?? file?.title ?? undefined
  const at = FieldPath.item(props.path, props.item.id)
  const selected = useAtomValue(Editor.itemSelectedAtom(at))
  const incomplete = useAtomValue(Editor.itemIncompleteAtom(at))
  // Many pictures added at once may all lack a title, so in a grid each only says so.
  const wanted = selected || (incomplete && picture === undefined)
  const [opened, setOpened] = useState(props.added || wanted)
  // Opening follows what the person selects on the page, and stays when they select something else.
  const [seen, setSeen] = useState(wanted)
  if (wanted !== seen) {
    setSeen(wanted)
    if (wanted) setOpened(true)
  }
  const open = opened || !folds(props.list)
  const isTile = picture !== undefined && !open
  const fields = useRef<HTMLDivElement>(null)
  useEffect(() => {
    if (props.added) fields.current?.querySelector<HTMLElement>("input, textarea, select, [contenteditable=true]")?.focus()
  }, [props.added])
  return (
    <li
      ref={sortable.setNodeRef}
      className={`li${isTile ? " tile" : ""}${sortable.isDragging ? " dragging" : ""}`}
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
        {folds(props.list) ? (
          <button
            className="li-n li-t"
            type="button"
            aria-expanded={open}
            onClick={() => setOpened(!open)}
            // A mouse drags a picture by the picture itself. A finger there scrolls, so it takes the handle.
            onPointerDown={(event) => isTile && event.pointerType === "mouse" && sortable.listeners?.onPointerDown?.(event)}
          >
            {isTile && (file?.thumbnail == null ? <span className="tile-pic">Kein Bild</span> : <img className="tile-pic" data-type={file.type} src={file.thumbnail} alt="" loading="lazy" draggable={false} />)}
            <span className="li-name">{name ?? label}</span>
            {!open && incomplete && <span className="li-bad"> (unvollständig)</span>}
          </button>
        ) : (
          <span className="li-n">{label}</span>
        )}
        {!isTile && (
          <button
            className="li-x"
            type="button"
            aria-label={`${label} entfernen`}
            onClick={() => props.controller.changeItems(props.path, (now) => now.filter((candidate) => candidate.id !== props.item.id))}
          >
            Entfernen
          </button>
        )}
      </div>
      {open && (
        <div className="li-fs" ref={fields}>
          {props.list.fields.map((sub) => (
            <FieldEditor key={sub.name} field={sub} path={FieldPath.join(props.path, props.item.id, sub.name)} controller={props.controller} />
          ))}
        </div>
      )}
    </li>
  )
}

/** What an item is called where it stands alone: its first text, else the title of its file, else its place. */
export function ItemName({ list, item, position }: { readonly list: Dump.ListField; readonly item: FieldPath.Item; readonly position: number }) {
  const picture = Dump.pictureOf(list)
  const file = useFile(picture === undefined ? null : item.fields[picture.name])
  return itemName(list, item) ?? file?.title ?? itemLabel(position)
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

/** How the panel names a file: by its title, else its alt text. */
const nameOf = (file: Api.MediaFile) => file.title ?? file.alt ?? `${Kind.short(file.type)} ohne Titel`

/**
 * An image or a file Field: the file it holds, a new one uploaded from this device, or one picked from
 * the library, of the kinds it takes. The browser shrinks a photo before it goes to the server.
 */
function MediaInput({ field, path, controller }: EditorProps<Dump.OtherField>) {
  const registry = useContext(RegistryContext)
  const id = useId()
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const problem = useAtomValue(Editor.problemAtom(path))
  const library = useAtomValue(Library.libraryAtom)
  const [picking, setPicking] = useState(false)
  const [view, setView] = useState(START)
  const place = Uploads.at(useAtomValue(Editor.recordAtom), path)
  const busy = useAtomValue(Uploads.uploadsAtom).some((upload) => upload.place === place && Uploads.isActive(upload))
  useEffect(() => Library.load(registry), [registry])
  const kinds = Dump.picks(field) ?? []
  const files = useMemo(() => (library.kind === "loaded" ? library.files.filter((file) => (Dump.picks(field) ?? []).includes(Kind.of(file.type))) : []), [library, field])
  const chosen = files.find((file) => file.id === value)
  const onlyImages = field.of === "image"

  const choose = (next: string | null) => {
    setValue(next)
    controller.settle()
    setPicking(false)
  }
  const send = (file: File) => {
    const record = registry.get(Editor.recordAtom)
    controller.uploads.toLibrary([file], {
      place,
      kinds,
      done: ({ id: next }) => {
        // Another record may have a Field at the same path, and the person may have picked another file by now.
        if (!controller.holds(record, path) || registry.get(Editor.valueAtom(path)) !== value) return registry.set(Editor.noticeAtom, Editor.IN_LIBRARY)
        choose(next)
      },
    })
  }
  const shown = chosen === undefined ? null : nameOf(chosen)
  const alt = useAtomValue(Editor.altAtom(chosen?.id ?? ""))
  // The server refuses a file without alt text here, and the description below it says so.
  const needsAlt = field.requireAlt === true && chosen !== undefined && alt === null
  const message = needsAlt ? undefined : problem

  return (
    <fieldset className="fld img" aria-describedby={`${id}-about`}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      <div className="img-now">
        {chosen?.thumbnail != null ? <img className="img-thumb" src={chosen.thumbnail} alt="" /> : onlyImages && <span className="img-thumb" />}
        <span className="img-name">
          {shown ??
            (Predicate.isString(value)
              ? library.kind === "loaded"
                ? `${onlyImages ? "Dieses Bild" : "Diese Datei"} ist nicht mehr in der Mediathek.`
                : ""
              : onlyImages
                ? "Kein Bild"
                : "Keine Datei")}
          {chosen !== undefined && !onlyImages && <small className="hint"> {Kind.measures(chosen.record.file)}</small>}
        </span>
      </div>
      {chosen?.url != null && <Player type={chosen.type} url={chosen.url} name={nameOf(chosen)} />}
      <div className="img-acts">
        <label className="btn-sm img-up" data-busy={busy ? "" : undefined}>
          <input
            type="file"
            accept={kinds.map((kind) => Kind.ACCEPT[kind]).join(",")}
            disabled={busy}
            onChange={(event) => {
              const file = event.currentTarget.files?.[0]
              event.currentTarget.value = ""
              if (file !== undefined) send(file)
            }}
          />
          {onlyImages ? "Bild hochladen" : "Datei hochladen"}
        </label>
        <button className="btn-sm" type="button" aria-expanded={picking} aria-controls={`${id}-library`} onClick={() => setPicking(!picking)}>
          Aus der Mediathek
        </button>
        {value !== null && (
          <button className="btn-sm" type="button" onClick={() => choose(null)}>
            Entfernen
          </button>
        )}
      </div>
      <UploadList uploads={controller.uploads} place={place} />
      {picking && (
        <div className="img-shelf" id={`${id}-library`} role="radiogroup" aria-label="Mediathek">
          {library.kind === "loading" && <span className="hint">Die {onlyImages ? "Bilder" : "Dateien"} werden geladen …</span>}
          {library.kind === "loaded" && files.length === 0 && (
            <span className="hint">In der Mediathek sind noch keine {onlyImages ? "Bilder" : "Dateien, die hierher passen"}.</span>
          )}
          <Shelf files={files} view={view} onView={setView}>
            {(shown) => (
              <div className={onlyImages ? "img-lib" : "img-lib img-rows"}>
                {shown.map((file) => (
                  <div className="img-row" key={file.id}>
                    <label className="img-pick">
                      <input type="radio" name={`${id}-library`} checked={file.id === value} onChange={() => choose(file.id)} />
                      <Thumb type={file.type} src={file.thumbnail} />
                      <span>
                        {nameOf(file)}
                        {!onlyImages && <small> {Kind.measures(file.record.file)}</small>}
                      </span>
                    </label>
                    {file.url !== null && <Player type={file.type} url={file.url} name={nameOf(file)} inList />}
                  </div>
                ))}
              </div>
            )}
          </Shelf>
        </div>
      )}
      {/* Below the buttons: it comes with the library, and must not push them away from under a press. */}
      {field.requireAlt === true && chosen !== undefined && <ImageDescription key={chosen.id} file={chosen} controller={controller} />}
      <div className="fld-about" id={`${id}-about`}>
        {message !== undefined ? (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> <Worded text={message} />
          </span>
        ) : (
          <>
            {library.kind === "failed" && <span className="hint">Die Mediathek ließ sich gerade nicht laden.</span>}
            {library.kind === "loaded" && !onlyImages && (
              <span className="hint">
                {field.help} {Kind.limits(kinds, library.maxBytes)}.
              </span>
            )}
          </>
        )}
      </div>
    </fieldset>
  )
}

function ReadOnly({ field }: { readonly field: Dump.OtherField }) {
  return (
    <div className="fld">
      <span className="fld-l">{field.label}</span>
      <p className="hint">{field.refused ?? "Dieses Feld bearbeitest du hier bald."}</p>
    </div>
  )
}
