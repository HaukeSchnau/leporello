import { useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { useId, useState } from "react"
import { isHex, parseColour } from "./Colour.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { About, useInput } from "./Formular.tsx"

/** A colour at a glance; a stroke across it says there is none. */
export function ColourSwatch({ colour }: { readonly colour: unknown }) {
  return <span className="col-sw" aria-hidden="true" data-none={isHex(colour) ? undefined : ""} style={isHex(colour) ? { background: colour } : undefined} />
}

/**
 * A colour Field: the Site's colours it offers, and for a free choice the browser's own picker beside a text field
 * that takes a pasted code. Both write one value, so a colour of the Site and a free one never stand at once.
 */
export function ColourInput(props: { readonly field: Dump.ColourField; readonly path: string; readonly controller: Editor.Controller }) {
  const { field, path, controller } = props
  const { value, setValue, props: input, write } = useInput(path, controller)
  const named = useAtomValue(Editor.coloursAtom)
  const group = useId()
  const options = field.options ?? []
  const typed = (now: unknown) => (Predicate.isString(now) && !options.some((option) => option.value === now) ? now : "")
  const [text, setText] = useState(() => typed(value))
  const [shown, setShown] = useState(value)
  // An undo or a choice changes the value from outside; what was typed stays while it still reads as the value.
  if (shown !== value) {
    setShown(value)
    if (parseColour(text) !== value) setText(typed(value))
  }
  const type = (next: string) => {
    const parsed = parseColour(next)
    setText(next)
    setShown(parsed)
    write(parsed ?? "")
  }
  const choose = (next: string | null) => {
    // Each choice is its own undo step.
    setValue(next)
    controller.settle()
  }
  const choices = [...(field.required === true ? [] : [{ value: null, label: "Keine Farbe" }]), ...options]
  const legend = (
    <>
      {field.label}
      {field.required === true && <span className="req"> (Pflichtfeld)</span>}
    </>
  )
  const free = field.free === true && (
    <div className="col-free">
      <span className="col-pick">
        <ColourSwatch colour={text === "" ? null : value} />
        <input type="color" aria-label={`${field.label} auswählen`} value={isHex(value) ? value : "#ffffff"} onChange={(event) => type(event.currentTarget.value)} onBlur={controller.settle} />
      </span>
      <input type="text" {...input} spellCheck={false} autoCapitalize="off" autoComplete="off" placeholder="#3a7bd5" value={text} onChange={(event) => type(event.currentTarget.value)} />
    </div>
  )
  if (options.length === 0)
    return (
      <div className="fld">
        <label className="fld-l" htmlFor={input.id}>
          {legend}
        </label>
        {free}
        <About id={input.id} field={field} path={path} />
      </div>
    )
  return (
    <fieldset className="fld col" aria-describedby={`${input.id}-about`}>
      <legend className="fld-l">{legend}</legend>
      <div className="vt-opts" role="radiogroup" aria-label={field.label}>
        {choices.map((option) => (
          <label className="vt-opt" key={option.value ?? ""}>
            <input type="radio" name={group} checked={option.value === value} onChange={() => choose(option.value)} />
            <ColourSwatch colour={option.value === null ? null : named[option.value]} />
            <span className="vt-name">{option.label}</span>
          </label>
        ))}
      </div>
      {free !== false && (
        <div className="col-own">
          <label className="fld-l" htmlFor={input.id}>
            Eigene Farbe
          </label>
          {free}
        </div>
      )}
      <About id={input.id} field={field} path={path} />
    </fieldset>
  )
}
