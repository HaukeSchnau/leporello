import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import * as Atom from "effect/reactivity/Atom"
import { type KeyboardEvent, type ReactNode, useEffect, useId, useLayoutEffect, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Card } from "./Card.ts"
import { ColourInput } from "./ColourInput.tsx"
import { CustomInput } from "./CustomField.tsx"
import { DateInput } from "./DateInput.tsx"
import { useNarrow } from "./Dock.tsx"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { FixedParts } from "./FixedParts.tsx"
import { parseNumber, showNumber } from "./GermanNumber.ts"
import { WritesHere } from "./Kollegen.tsx"
import { Link } from "./Link.ts"
import { LinkPicker } from "./LinkPicker.tsx"
import { ListInput } from "./List.tsx"
import { MediaInput } from "./MediaInput.tsx"
import { PagesInput } from "./PagesInput.tsx"
import { DeletePage, Deleting, hasSettings, PageSettings } from "./PageSettings.tsx"
import { RichText } from "./RichText.ts"
import { RichTextInput } from "./RichTextInput.tsx"
import { afterPress } from "./Scroll.ts"
import { Sections } from "./Sections.ts"
import { TranslationCard, useFocus } from "./Uebersetzung.tsx"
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
  const lang = useAtomValue(Editor.languageAtom)
  if (lang !== null && pageChange !== "delete") return <TranslationCard editing={editing} controller={controller} lang={lang} title={props.title} />
  const summary = props.pages.find((page) => page.id === editing.page)
  return (
    <section className="card formular" aria-label="Formular">
      <header className="card-h">
        <h1 className="card-t">{props.title ?? editing.path}</h1>
        {editing.page === Api.SITE ? (
          <span className="card-sub">Gilt für die ganze Website. Die Vorschau zeigt die Startseite.</span>
        ) : (
          !editing.created && <Address page={summary} path={editing.path} live={editing.live} />
        )}
        <WritesHere />
      </header>
      {pageChange === "delete" ? <Deleting controller={controller} /> : <PageFields {...props} template={props.dump.templates[summary?.template ?? ""]} />}
    </section>
  )
}

type Tab = "page" | "settings"

/** The tab the card shows of a record, which stays when the card moves to another place. Every record opens at what it is about. */
const tabAtom = Atom.make<{ readonly record: string; readonly tab: Tab } | null>(null).pipe(Atom.keepAlive)

/**
 * What the Page is about, and beside it what is about the Page: two tabs, the first with the name of its
 * Template. They stay whatever is selected: a Section's Fields stand in the first one, and a press on it leads to the
 * Page's own. Whatever leads to a Field, such as the bar or a click on the page, opens the tab it is on.
 */
function PageFields(props: Parameters<typeof Formular>[0] & { readonly template: Dump.Template | undefined }) {
  const { editing, controller, template } = props
  const inMenu = template?.menuField?.field
  const fields = editing.fields.filter((field) => field.name !== inMenu)
  const settings = fields.filter((field) => field.setting === true)
  // What the Page is called comes first, wherever the Schema has it.
  const own = fields.filter((field) => field.setting !== true).toSorted((a, b) => Number(b.name === "title") - Number(a.name === "title"))
  const isTabbed = settings.length > 0 || hasSettings(editing)
  const section = useAtomValue(Editor.selectedAtom)
  const focused = useAtomValue(Editor.focusAtom)
  const selected = useAtomValue(Editor.selectedFieldAtom)
  const at = focused ?? selected ?? section
  const [shown, setShown] = useAtom(tabAtom)
  const tab = shown?.record === editing.page ? shown.tab : "page"
  const wanted = at === null ? null : at.startsWith("$") || at.endsWith(":$slug") || settings.some((field) => field.name === FieldPath.field(at)) ? "settings" : "page"
  useLayoutEffect(() => {
    if (at !== null && wanted !== null) setShown({ record: editing.page, tab: wanted })
  }, [at, wanted, editing.page, setShown])
  const narrow = useNarrow()
  const id = useId()
  const buttons = useRef<HTMLDivElement>(null)
  const page = (
    <>
      {section === null ? <FieldList fields={own} at={(name) => name} controller={controller} /> : <SectionFields editing={editing} controller={controller} path={section} />}
      <Undescribed controller={controller} />
      <FixedParts editing={editing} dump={props.dump} pages={props.pages} />
    </>
  )
  if (!isTabbed) return page
  const tabs = [
    { name: "page", label: template?.label ?? "Seite" },
    { name: "settings", label: "Einstellungen" },
  ] as const
  const go = (name: Tab) => {
    controller.select(null)
    setShown({ record: editing.page, tab: name })
    // The card of a Section lies far down the page on a narrow screen, and the Page's own above it.
    if (section !== null && narrow) requestAnimationFrame(() => afterPress(() => document.querySelector(".ws-card")?.scrollIntoView({ block: "start" })))
  }
  return (
    <>
      <div
        className="form-tabs"
        role="tablist"
        aria-label={tabs[0].label}
        ref={buttons}
        onKeyDown={(event) => {
          if (event.key !== "ArrowLeft" && event.key !== "ArrowRight") return
          go(tab === "page" ? "settings" : "page")
          buttons.current?.querySelector<HTMLElement>('[aria-selected="false"]')?.focus()
        }}
      >
        {tabs.map(({ name, label }) => (
          <button key={name} type="button" role="tab" id={`${id}-${name}`} aria-selected={tab === name} aria-controls={`${id}-panel`} tabIndex={tab === name ? 0 : -1} onClick={() => go(name)}>
            {label}
          </button>
        ))}
      </div>
      <div role="tabpanel" id={`${id}-panel`} aria-labelledby={`${id}-${tab}`}>
        {tab === "page" ? (
          <>
            {page}
            {template?.area !== undefined && !editing.created && section === null && (
              <div className="page-del page-end">
                <DeletePage editing={editing} controller={controller} pages={props.pages} template={template} />
              </div>
            )}
          </>
        ) : (
          <PageSettings editing={editing} controller={controller} pages={props.pages} template={template}>
            <FieldList fields={settings} at={(name) => name} controller={controller} />
          </PageSettings>
        )}
      </div>
    </>
  )
}

/** The photos nobody has described yet. It stands at the end of the form and not with what is saved, where it read like a mistake just made. */
function Undescribed({ controller }: { readonly controller: Editor.Controller }) {
  const count = useAtomValue(Editor.undescribedCountAtom)
  const first = useAtomValue(Editor.undescribedPathAtom)
  if (first === null) return null
  return (
    <p className="hint form-end">
      Wenn du Zeit hast:{" "}
      <button className="chipbtn" type="button" onClick={() => controller.describe(first)}>
        {count === 1 ? "1 Foto beschreiben" : `${count} Fotos beschreiben`}
      </button>
      , für alle, die {count === 1 ? "es" : "sie"} nicht sehen können.
    </p>
  )
}

/** Fields in the Schema's order, those of one group together under its heading. */
export function FieldList(props: { readonly fields: ReadonlyArray<Dump.Field>; /** The path of the Field a name says. */ readonly at: (name: string) => string; readonly controller: Editor.Controller }) {
  const groups: Array<{ readonly heading: string | undefined; readonly fields: Array<Dump.Field> }> = []
  for (const field of props.fields) {
    const last = groups.at(-1)
    if (last === undefined || last.heading !== field.group) groups.push({ heading: field.group, fields: [field] })
    else last.fields.push(field)
  }
  const show = (field: Dump.Field) => <FieldEditor key={field.name} field={field} path={props.at(field.name)} controller={props.controller} />
  return groups.map(({ heading, fields }) =>
    heading === undefined ? (
      fields.map(show)
    ) : (
      <div className="grp" role="group" aria-label={heading} key={`${heading} ${fields[0]?.name}`}>
        <h2 className="grp-h">{heading}</h2>
        {fields.map(show)}
      </div>
    ),
  )
}

/** The Fields of one Section, at paths through its ID, below its type and its place. */
function SectionFields(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly path: string }) {
  const field = FieldPath.field(props.path)
  const sections = Sections.of(useAtomValue(Editor.valueAtom(field)))
  const index = sections.findIndex((section) => `${field}/${section.id}` === props.path)
  const section = sections[index]
  if (section === undefined) return null
  const type = props.editing.kit[section.type]
  return (
    <>
      <div className="card-sec">
        <h2 className="card-t">{type?.label ?? section.type}</h2>
        <span className="card-sub">
          Abschnitt {index + 1} von {sections.length}
        </span>
      </div>
      {type === undefined ? (
        <p className="hint">Diesen Abschnitt kennt der Baukasten nicht mehr. Du kannst ihn entfernen.</p>
      ) : (
        <>
          <VariantAndTone type={type} tones={props.editing.tones} path={props.path} controller={props.controller} />
          <FieldList fields={type.fields} at={(name) => `${props.path}/${name}`} controller={props.controller} />
        </>
      )}
    </>
  )
}

interface EditorProps<F extends Dump.Field> {
  readonly field: F
  /** The Field path, which names a list item's Field by the item's ID. */
  readonly path: string
  readonly controller: Editor.Controller
}

/** A Field's editor, or nothing while another Field's value hides it. It marks the selected Field and brings it into view in the docked card, and focusing it selects the Field. */
export function FieldEditor(props: EditorProps<Dump.Field> & { /** An input of its own, such as one line of a list, in place of the Field's usual one. */ readonly children?: ReactNode }) {
  const { path, controller } = props
  const at = useAtomValue(Editor.selectedFieldAtom)
  const hidden = useAtomValue(Editor.hiddenAtom(path))
  // An Embed's Fields have no inputs in the card but in the dialog of the rich text that holds it.
  const selected = at === path || (props.field.type === "richtext" && at?.startsWith(`${path}/`) === true)
  const ref = useRef<HTMLDivElement>(null)
  useEffect(() => {
    const field = ref.current
    // The person is already in the Field: scrolling now would move a button from under the press that focused it.
    if (!selected || field === null || field.contains(document.activeElement)) return
    const card = Card.around(field)
    if (card !== null) Card.show(card, field.getBoundingClientRect())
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
      onBlur={(event) => {
        // Only now is what is missing or wrong here a mistake, and not the start of something. Saying so moves the page,
        // so it waits for the press that left the Field.
        if (event.target.closest(".fe") === event.currentTarget && !event.currentTarget.contains(event.relatedTarget)) afterPress(() => controller.leaveField(path))
      }}
    >
      {props.children ?? <FieldInput {...props} />}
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
      return field.website === true ? <WebsiteInput field={field} path={path} controller={controller} /> : <LinkInput field={field} path={path} controller={controller} />
    case "tel":
      return <StringInput field={field} path={path} controller={controller} type="tel" />
    case "email":
      return <StringInput field={field} path={path} controller={controller} type="email" />
    case "time":
      return <StringInput field={field} path={path} controller={controller} type="time" />
    case "date":
      return <DateField key={path} field={field} path={path} controller={controller} />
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
      {/* It grows with its text, so a long sentence is there whole while someone writes it. */}
      <span className="grow" data-text={text} data-lines={field.multiline === true ? "" : undefined}>
        <textarea
          rows={1}
          {...props}
          value={text}
          aria-multiline={field.multiline === true}
          onKeyDown={(event) => {
            if (event.key === "Enter" && field.multiline !== true) event.preventDefault()
          }}
          onChange={(event) => write(field.multiline === true ? event.currentTarget.value : event.currentTarget.value.replace(/\s*[\r\n]+\s*/g, " "))}
        />
      </span>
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

function DateField({ field, path, controller }: EditorProps<Dump.DateField>) {
  const { props } = useInput(path, controller)
  return (
    <DateInput
      field={field}
      path={path}
      controller={controller}
      box={props}
      labeled={(boxes) => (
        <Labeled id={props.id} field={field} path={path}>
          {boxes}
        </Labeled>
      )}
    />
  )
}

/** A link Field that takes another website alone: its address, with or without the https:// in front. */
function WebsiteInput({ field, path, controller }: EditorProps<Dump.LinkField>) {
  const { value, props, write } = useInput(path, controller)
  const stored = Predicate.isString(value) ? value : ""
  const [text, setText] = useState(stored)
  const [shown, setShown] = useState(stored)
  if (shown !== stored) {
    setShown(stored)
    setText(stored)
  }
  return (
    <Labeled id={props.id} field={field} path={path}>
      <input
        type="text"
        inputMode="url"
        autoCapitalize="none"
        autoComplete="off"
        spellCheck={false}
        placeholder="www.beispiel.de"
        {...props}
        value={text}
        onChange={(event) => {
          const next = Link.hrefFor("web", event.currentTarget.value, null) ?? ""
          setText(event.currentTarget.value)
          setShown(next)
          write(next)
        }}
        onBlur={() => {
          setText(stored)
          props.onBlur()
        }}
      />
    </Labeled>
  )
}

/** A link Field: where it leads, picked by name or typed, never as an ID. */
function LinkInput({ field, path, controller }: EditorProps<Dump.LinkField>) {
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const toWebsite = useAtomValue(Editor.besideWebsitesAtom(path))
  const problem = useAtomValue(Editor.problemAtom(path))
  return (
    <fieldset className="fld lk-f">
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      <LinkPicker
        value={Predicate.isString(value) ? value : null}
        toWebsite={toWebsite}
        none={field.required === true ? undefined : "Kein Link"}
        problem={problem}
        help={field.help}
        controller={controller}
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

const ARROWS: Readonly<Record<string, number>> = { ArrowLeft: -1, ArrowUp: -1, ArrowRight: 1, ArrowDown: 1 }

/**
 * A select that takes several options: a checkbox for each, stored in the Schema's order, as many beside each other
 * as fit. They are one stop of Tab, and the arrow keys go through them, so many options keep nobody from what follows.
 */
function SeveralInput({ field, path, controller }: EditorProps<Dump.SelectField>) {
  const { value, setValue, props } = useInput(path, controller)
  const chosen: ReadonlyArray<unknown> = Array.isArray(value) ? value : []
  const [at, setAt] = useState<string | null>(null)
  const stop = at ?? field.options.find((option) => chosen.includes(option.value))?.value ?? field.options[0]?.value
  const onKeyDown = (event: KeyboardEvent<HTMLElement>) => {
    const by = ARROWS[event.key]
    if (by === undefined) return
    event.preventDefault()
    const boxes = [...event.currentTarget.querySelectorAll("input")]
    boxes[(boxes.findIndex((box) => box === document.activeElement) + by + boxes.length) % boxes.length]?.focus()
  }
  return (
    <fieldset className="fld chks" aria-describedby={`${props.id}-about`} aria-invalid={props["aria-invalid"]}>
      <legend className="fld-l">
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </legend>
      <div className="chk-opts" onKeyDown={onKeyDown}>
        {field.options.map((option) => (
          <label className="chk" key={option.value}>
            <input
              type="checkbox"
              tabIndex={option.value === stop ? 0 : -1}
              onFocus={() => setAt(option.value)}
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
        onUndoTo={controller.undoTo}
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

function ReadOnly({ field }: { readonly field: Dump.OtherField }) {
  return (
    <div className="fld">
      <span className="fld-l">{field.label}</span>
      <p className="hint">{field.refused ?? "Dieses Feld bearbeitest du hier bald."}</p>
    </div>
  )
}
