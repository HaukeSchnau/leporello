import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import { type ReactNode, useId } from "react"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Sections } from "./Sections.ts"

/**
 * A Section's Variant and Tone in the fields card, limited to what its Section type offers. Each is a
 * group of native radio buttons, so the arrow keys choose and a screen reader hears the group, the
 * label and the state.
 */
export function VariantAndTone(props: {
  readonly type: Dump.SectionType
  readonly tones: Dump.Shape["tones"]
  /** The Section's path, such as `inhalt/se_…`. */
  readonly path: string
  readonly controller: Editor.Controller
}) {
  const { type, tones, controller } = props
  return (
    <>
      <Choice
        legend="Darstellung"
        path={`${props.path}/$variant`}
        options={Object.entries(type.variants).map(([name, label]) => ({ name, label }))}
        gone={(name) => (name === null ? "Wähl eine Darstellung." : `Die Darstellung „${name}“ gibt es für diesen Abschnitt nicht mehr. Wähl eine andere.`)}
        controller={controller}
      />
      {/* Without Tones of its own, a Section takes the Page's. */}
      {type.tones.length > 0 && <Choice
        legend="Hintergrund"
        path={`${props.path}/$tone`}
        options={type.tones.flatMap((name) => {
          const tone = tones[name]
          return tone === undefined ? [] : [{ name, label: tone.label, swatch: <Swatch tone={tone} /> }]
        })}
        gone={(name) => (name === null ? "Wähl einen Hintergrund." : `Den Hintergrund „${tones[name]?.label ?? name}“ gibt es für diesen Abschnitt nicht mehr. Wähl einen anderen.`)}
        controller={controller}
      />}
    </>
  )
}

/** One of a few choices, as a group of native radio buttons at a path of the draft. */
export function Choice(props: {
  readonly legend: string
  readonly path: string
  readonly options: ReadonlyArray<{ readonly name: string; readonly label: string; readonly swatch?: ReactNode }>
  /** What the person is told when the stored choice is none the type offers. */
  readonly gone: (name: string | null) => string
  /** What the choice made means. */
  readonly hint?: string | undefined
  readonly controller: Editor.Controller
}) {
  const id = useId()
  const [value, setValue] = useAtom(Editor.valueAtom(props.path))
  // The server refuses a choice the panel offers only when the Schema changed since the panel loaded it.
  const refused = useAtomValue(Editor.problemAtom(props.path)) !== undefined
  const invalid = refused || !props.options.some((option) => option.name === value)
  return (
    <fieldset className="vt" role="radiogroup" aria-labelledby={`${id}-l`} aria-describedby={`${id}-about`} aria-invalid={invalid}>
      <legend className="fld-l" id={`${id}-l`}>
        {props.legend}
      </legend>
      <div className="vt-opts">
        {props.options.map((option) => (
          <label className="vt-opt" key={option.name}>
            <input
              type="radio"
              name={id}
              checked={option.name === value}
              onChange={() => {
                // Each choice is its own undo step.
                setValue(option.name)
                props.controller.settle()
              }}
            />
            {option.swatch}
            <span className="vt-name">{option.label}</span>
          </label>
        ))}
      </div>
      <div className="fld-about" id={`${id}-about`}>
        {invalid ? (
          <span className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {props.gone(Predicate.isString(value) ? value : null)}
          </span>
        ) : (
          props.hint !== undefined && <span className="hint">{props.hint}</span>
        )}
      </div>
    </fieldset>
  )
}

/** A Tone's background, text, accent and line colours at a glance; the label beside it names the Tone. */
function Swatch({ tone }: { readonly tone: Dump.Tone }) {
  const { bg, fg, accent, line } = tone.tokens
  return (
    <span className="vt-swatch" aria-hidden="true" style={{ background: bg, color: fg, borderColor: line }}>
      <i style={{ background: accent }} />
    </span>
  )
}

/** How a conflict names the Variant or Tone at `path` and shows its values, or undefined at any other path. */
export const choiceAt = (editing: Editor.Editing, path: string): { readonly label: string; readonly shown: (value: unknown) => unknown } | undefined => {
  const [field = "", id, part] = path.split("/")
  if (part !== "$variant" && part !== "$tone") return undefined
  const section = Sections.of(editing.draft.values[field] ?? editing.content[field]).find((candidate) => candidate.id === id)
  const type = section === undefined ? undefined : editing.kit[section.type]
  const labelled = (name: string) => (part === "$variant" ? type?.variants[name] : editing.tones[name]?.label) ?? name
  return {
    label: `${type?.label ?? "Abschnitt"}: ${part === "$variant" ? "Darstellung" : "Hintergrund"}`,
    shown: (value) => (Predicate.isString(value) ? labelled(value) : value),
  }
}
