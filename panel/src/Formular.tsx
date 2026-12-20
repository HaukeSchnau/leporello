import { useAtom, useAtomValue } from "@effect/atom-react"
import { useId } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"

/** The Formular Surface: one input per text Field of the open Page. */
export function Formular(props: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly title: string | null }) {
  const { editing, controller } = props
  return (
    <section className="card formular" aria-label="Formular">
      <header className="card-h">
        <h1 className="card-t">{props.title ?? editing.path}</h1>
        <span className="card-sub">/{editing.path}/</span>
      </header>
      {editing.fields.map((field) => (
        <TextInput key={field.name} field={field} controller={controller} />
      ))}
    </section>
  )
}

function TextInput({ field, controller }: { readonly field: Dump.TextField; readonly controller: Editor.Controller }) {
  const id = useId()
  const [value, setValue] = useAtom(Editor.valueAtom(field.name))
  const problem = useAtomValue(Editor.problemAtom(field.name))
  const text = typeof value === "string" ? value : ""
  const props = {
    id,
    className: problem === undefined ? "in" : "in bad",
    value: text,
    "aria-invalid": problem !== undefined,
    "aria-describedby": `${id}-about`,
    // An emptied Field is stored as null, as the server stores every empty value.
    onChange: (event: { readonly currentTarget: { readonly value: string } }) => {
      setValue(event.currentTarget.value === "" ? null : event.currentTarget.value)
      controller.schedule()
    },
    onBlur: controller.settle,
  }

  return (
    <div className="fld">
      <label className="fld-l" htmlFor={id}>
        {field.label}
        {field.required === true && <span className="req"> (Pflichtfeld)</span>}
      </label>
      {field.multiline === true ? <textarea rows={3} {...props} /> : <input type="text" {...props} />}
      <div className="fld-about" id={`${id}-about`}>
        {problem === undefined ? (
          field.help !== undefined && <span className="hint">{field.help}</span>
        ) : (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </span>
        )}
        {field.maxLength !== undefined && (
          <span className="count">
            {[...text].length}/{field.maxLength}
          </span>
        )}
      </div>
    </div>
  )
}
