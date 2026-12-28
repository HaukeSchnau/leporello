import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type ReactNode, useEffect, useId, useRef, useState } from "react"
import type { Dump } from "./Dump.ts"
import { Draft } from "./Draft.ts"
import { DayBox } from "./DateInput.tsx"
import { Editor } from "./Editor.ts"
import { parseNumber, showNumber } from "./GermanNumber.ts"
import { ValueShape } from "./ValueShape.ts"
import { Worded } from "./Worded.tsx"

// A Field of a custom type: the Site's editor module for the type when it ships one, otherwise a
// form built from the type's value shape. Problems show at the part of the value they are about.

interface Props {
  readonly field: Dump.CustomField
  /** The Field path. */
  readonly path: string
  readonly controller: Editor.Controller
}

export function CustomInput(props: Props) {
  const [failed, setFailed] = useState(false)
  if (props.field.editor !== undefined && !failed) return <ModuleEditor {...props} editor={props.field.editor} onFail={() => setFailed(true)} />
  const notice = failed ? "Der eigene Editor für dieses Feld ließ sich nicht laden. Du bearbeitest es hier im einfachen Formular." : undefined
  return props.field.formRefusal === undefined ? <ShapeForm {...props} notice={notice} /> : <Refused field={props.field} reason={props.field.formRefusal} />
}

function Refused(props: { readonly field: Dump.CustomField; readonly reason: string }) {
  return (
    <div className="fld">
      <span className="fld-l">{props.field.label}</span>
      <p className="hint">Dieses Feld kann das Formular nicht bearbeiten. {props.reason} Die Website braucht dafür einen eigenen Editor.</p>
    </div>
  )
}

/** A problem, or else a hint, under an input that names it with aria-describedby. */
function Note(props: { readonly id: string; readonly problems: ReadonlyArray<string>; readonly hint?: string | undefined }) {
  return (
    <div className="fld-about cst-about" id={props.id}>
      {props.problems.length === 0
        ? props.hint !== undefined && <span className="hint">{props.hint}</span>
        : props.problems.map((problem) => (
            <span key={problem} className="problem" role="alert">
              <span className="problem-mk" aria-hidden="true">!</span> <Worded text={problem} />
            </span>
          ))}
    </div>
  )
}

function Label(props: { readonly htmlFor?: string; readonly text: string; readonly required: boolean }) {
  const children = (
    <>
      {props.text}
      {props.required && <span className="req"> (Pflichtfeld)</span>}
    </>
  )
  return props.htmlFor === undefined ? <legend className="fld-l">{children}</legend> : <label className="fld-l" htmlFor={props.htmlFor}>{children}</label>
}

/** What every part of the generated form shares: the whole value, how to write a part, and each part's problems. */
interface Form {
  readonly value: unknown
  readonly write: (at: ValueShape.Path, next: unknown, step: "typing" | "done") => void
  readonly problems: (at: ValueShape.Path) => ReadonlyArray<string>
  readonly settle: () => void
}

function ShapeForm(props: Props & { readonly notice: string | undefined }) {
  const { field, path, controller } = props
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const own = useAtomValue(Editor.problemAtom(path))
  const parts = useAtomValue(Editor.partProblemsAtom(path))
  const form: Form = {
    value,
    write: (at, next, step) => {
      setValue(ValueShape.write(value, at, next))
      if (step === "done") controller.settle()
      else controller.schedule()
    },
    // The Field's own problem is the whole value's.
    problems: (at) =>
      at.length === 0 ? (own === undefined ? [] : [own]) : parts.filter((problem) => ValueShape.at(problem.path) === ValueShape.at(at)).map((problem) => problem.message),
    settle: controller.settle,
  }
  const notice = props.notice !== undefined && <p className="hint">{props.notice}</p>
  if (field.shape.type !== "object") {
    return (
      <div className="fld">
        {notice}
        <Part node={field.shape} at={[]} label={field.label} required={field.required === true} hint={field.help ?? field.shape.description} form={form} />
      </div>
    )
  }
  return (
    <Group label={field.label} required={field.required === true} hint={field.help ?? field.shape.description} problems={form.problems([])}>
      {notice}
      <Properties node={field.shape} at={[]} form={form} />
    </Group>
  )
}

function Group(props: { readonly label: string; readonly required: boolean; readonly hint: string | undefined; readonly problems: ReadonlyArray<string>; readonly children: ReactNode }) {
  const id = useId()
  return (
    <fieldset className="lst cst" aria-describedby={`${id}-about`}>
      <Label text={props.label} required={props.required} />
      {props.children}
      <Note id={`${id}-about`} problems={props.problems} hint={props.hint} />
    </fieldset>
  )
}

function Properties(props: { readonly node: ValueShape.ObjectNode; readonly at: ValueShape.Path; readonly form: Form }) {
  return (
    <div className="cst-parts">
      {Object.entries(props.node.properties ?? {}).map(([name, property]) => (
        <Part
          key={name}
          node={property}
          at={[...props.at, name]}
          label={ValueShape.label(property, name)}
          required={props.node.required?.includes(name) === true}
          hint={property.description}
          form={props.form}
        />
      ))}
    </div>
  )
}

interface PartProps<N extends ValueShape.Node> {
  readonly node: N
  readonly at: ValueShape.Path
  readonly label: string
  readonly required: boolean
  readonly hint: string | undefined
  readonly form: Form
}

function Part(props: PartProps<ValueShape.Node>) {
  const { node } = props
  switch (node.type) {
    case "object":
      return (
        <Group label={props.label} required={props.required} hint={props.hint} problems={props.form.problems(props.at)}>
          <Properties node={node} at={props.at} form={props.form} />
        </Group>
      )
    case "array":
      return <ListPart {...props} node={node} />
    case "boolean":
      return <BooleanPart {...props} node={node} />
    case "number":
    case "integer":
      return <NumberPart {...props} node={node} />
    case "string":
      return <StringPart {...props} node={node} />
  }
}

/** The props an input of one part shares. */
const useInputProps = (props: PartProps<ValueShape.Node>) => {
  const id = useId()
  const problems = props.form.problems(props.at)
  return {
    id,
    problems,
    input: {
      id,
      className: problems.length === 0 ? "in" : "in bad",
      "aria-invalid": problems.length > 0,
      "aria-describedby": `${id}-about`,
      onBlur: props.form.settle,
    },
  }
}

function Leaf(props: PartProps<ValueShape.Node> & { readonly id: string; readonly problems: ReadonlyArray<string>; readonly children: ReactNode }) {
  return (
    <div className="fld">
      <Label htmlFor={props.id} text={props.label} required={props.required} />
      {props.children}
      <Note id={`${props.id}-about`} problems={props.problems} hint={props.hint} />
    </div>
  )
}

function StringPart(props: PartProps<ValueShape.StringNode>) {
  const { id, problems, input } = useInputProps(props)
  const value = ValueShape.read(props.form.value, props.at)
  const text = Predicate.isString(value) ? value : ""
  const write = (next: string, step: "typing" | "done") => props.form.write(props.at, next === "" ? null : next, step)
  const options = props.node.enum
  return (
    <Leaf {...props} id={id} problems={problems}>
      {options !== undefined ? (
        <select {...input} value={text} onChange={(event) => write(event.currentTarget.value, "done")}>
          <option value="">Keine Auswahl</option>
          {/* A value outside the list still shows as chosen, with its problem. */}
          {text !== "" && !options.includes(text) && <option value={text}>{text}</option>}
          {options.map((option) => (
            <option key={option} value={option}>
              {option}
            </option>
          ))}
        </select>
      ) : ValueShape.isDay(props.node) ? (
        <DayBox box={input} value={text} onChange={(next) => write(next, "typing")} />
      ) : (
        <input {...input} type="text" value={text} onChange={(event) => write(event.currentTarget.value, "typing")} />
      )}
    </Leaf>
  )
}

function NumberPart(props: PartProps<ValueShape.NumberNode>) {
  const { id, problems, input } = useInputProps(props)
  const value = ValueShape.read(props.form.value, props.at)
  const [text, setText] = useState(() => showNumber(value, undefined))
  const [shown, setShown] = useState(value)
  // An undo changes the value from outside; what was typed stays while it still reads as the value.
  if (shown !== value) {
    setShown(value)
    if (parseNumber(text) !== value) setText(showNumber(value, undefined))
  }
  return (
    <Leaf {...props} id={id} problems={problems}>
      <input
        {...input}
        type="text"
        inputMode={props.node.type === "integer" ? "numeric" : "decimal"}
        value={text}
        onChange={(event) => {
          const parsed = parseNumber(event.currentTarget.value)
          setText(event.currentTarget.value)
          setShown(parsed)
          props.form.write(props.at, parsed, "typing")
        }}
      />
    </Leaf>
  )
}

function BooleanPart(props: PartProps<ValueShape.BooleanNode>) {
  const { id, problems } = useInputProps(props)
  return (
    <div className="fld">
      <label className="tgl">
        <input
          type="checkbox"
          role="switch"
          id={id}
          aria-describedby={`${id}-about`}
          checked={ValueShape.read(props.form.value, props.at) === true}
          onChange={(event) => props.form.write(props.at, event.currentTarget.checked, "done")}
        />
        <span className="tgl-l">{props.label}</span>
      </label>
      <Note id={`${id}-about`} problems={problems} hint={props.hint} />
    </div>
  )
}

function ListPart(props: PartProps<ValueShape.ArrayNode>) {
  const value = ValueShape.read(props.form.value, props.at)
  const items: ReadonlyArray<unknown> = Array.isArray(value) ? value : []
  const { node, at, form } = props
  const full = node.maxItems !== undefined && items.length >= node.maxItems
  return (
    <Group label={props.label} required={props.required} hint={props.hint} problems={form.problems(at)}>
      <ol className="lst-items">
        {items.map((_, index) => {
          const name = `${props.label}, Eintrag ${index + 1}`
          return (
            // Items have no IDs, so a removal re-renders the ones after it.
            <li key={index} className="li" role="group" aria-label={name}>
              <div className="li-h">
                <span className="li-n">Eintrag {index + 1}</span>
                <button
                  className="li-x"
                  type="button"
                  aria-label={`${name} entfernen`}
                  onClick={() =>
                    form.write(
                      at,
                      items.filter((__, other) => other !== index),
                      "done",
                    )
                  }
                >
                  Entfernen
                </button>
              </div>
              {node.items.type === "object" ? (
                <Properties node={node.items} at={[...at, index]} form={form} />
              ) : (
                <Part node={node.items} at={[...at, index]} label={ValueShape.label(node.items, index)} required hint={node.items.description} form={form} />
              )}
            </li>
          )
        })}
      </ol>
      <button className="btn-sm" type="button" disabled={full} onClick={() => form.write([...at, items.length], ValueShape.empty(node.items), "done")}>
        Eintrag hinzufügen
      </button>
    </Group>
  )
}

/** A custom element class a Site's editor module exports, with the two properties the panel sets. */
interface EditorElement extends HTMLElement {
  value: unknown
  config: unknown
}

const definitions = new Map<string, Promise<string>>()

/**
 * Loads a Site's editor module once per URL and defines its element, returning the tag name. The
 * module's default export is the element's class; the panel names it, so a module never needs to.
 */
const define = (type: string, url: string): Promise<string> => {
  const known = definitions.get(url)
  if (known !== undefined) return known
  const defined = import(/* @vite-ignore */ url).then((module: { readonly default?: unknown }) => {
    const element = module.default
    if (typeof element !== "function" || !(element.prototype instanceof HTMLElement)) throw new Error(`${url} exports no custom element class as its default.`)
    const constructor = element as CustomElementConstructor
    const named = customElements.getName(constructor)
    if (named !== null) return named
    const tag = `leporello-editor-${type}`
    customElements.define(tag, constructor)
    return tag
  })
  definitions.set(url, defined)
  return defined
}

/** A value from a Site's editor as JSON, which is what a page.json holds; an empty one is null. */
const asJson = (detail: unknown): unknown => {
  const json: unknown = detail === undefined ? null : JSON.parse(JSON.stringify(detail))
  return ValueShape.isEmpty(json) ? null : json
}

/**
 * Hosts the Site's editor element: it gets `config` and then `value` before it is connected, gets
 * `value` again whenever the Field's value changes other than through its own change event, and
 * sends each new value as the detail of a `change` CustomEvent fired on itself.
 */
function ModuleEditor(props: Props & { readonly editor: string; readonly onFail: () => void }) {
  const { field, path, controller } = props
  const id = useId()
  const host = useRef<HTMLDivElement>(null)
  const element = useRef<EditorElement | null>(null)
  const [value, setValue] = useAtom(Editor.valueAtom(path))
  const own = useAtomValue(Editor.problemAtom(path))
  const parts = useAtomValue(Editor.partProblemsAtom(path))
  const [loaded, setLoaded] = useState(false)
  // The element's listener outlives renders; these always hold the current ones.
  const latest = useRef({ value, setValue, controller, onFail: props.onFail })
  latest.current = { value, setValue, controller, onFail: props.onFail }
  const sent = useRef<unknown>(undefined)

  useEffect(() => {
    let current = true
    define(field.of, props.editor).then(
      (tag) => {
        if (!current || host.current === null) return
        const created = document.createElement(tag) as EditorElement
        created.config = Object.freeze({
          type: field.of,
          name: field.name,
          label: field.label,
          help: field.help ?? null,
          required: field.required === true,
          shape: structuredClone(field.shape),
        })
        created.value = structuredClone(latest.current.value)
        created.addEventListener("change", (event) => {
          if (!(event instanceof CustomEvent) || event.target !== created) return
          let next: unknown
          try {
            next = asJson(event.detail)
          } catch (error) {
            console.error(`The editor for ${field.of} sent a value that is not JSON.`, error)
            return
          }
          sent.current = next
          latest.current.setValue(next)
          latest.current.controller.schedule()
        })
        created.addEventListener("focusout", () => latest.current.controller.settle())
        host.current.replaceChildren(created)
        element.current = created
        setLoaded(true)
      },
      (error: unknown) => {
        console.error(`The editor module for ${field.of} did not load.`, error)
        if (current) latest.current.onFail()
      },
    )
    return () => {
      current = false
    }
  }, [field, props.editor])

  useEffect(() => {
    const created = element.current
    if (created !== null && !Draft.equal(value, sent.current)) created.value = structuredClone(value)
  }, [value])

  const problems = [...(own === undefined ? [] : [own]), ...parts.map((problem) => `${ValueShape.labels(field.shape, problem.path)}: ${problem.message}`)]
  return (
    <div className="fld">
      <span className="fld-l" id={`${id}-l`}>
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </span>
      <div ref={host} className="cst-host" role="group" aria-labelledby={`${id}-l`} aria-describedby={`${id}-about`} />
      {!loaded && <p className="hint">Der Editor lädt …</p>}
      <Note id={`${id}-about`} problems={problems} hint={field.help} />
    </div>
  )
}
