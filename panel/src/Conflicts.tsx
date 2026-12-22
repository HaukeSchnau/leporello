import * as Predicate from "effect/Predicate"
import { type ReactNode, useState } from "react"
import type { Api } from "./Api.ts"

// A conflict, resolved Field by Field: a colleague changed these Fields on the live Site since, and
// the editor keeps the live value ("theirs") or their own ("mine") for each before anything goes on.

export interface Row {
  /** The media file the Field is on, when it is not the record the set edits. */
  readonly page?: string | undefined
  readonly field: string
  readonly lang?: string | undefined
  readonly label: string
  readonly now: unknown
  readonly mine: unknown
  /** Shows a value of the Field, where one line of text is not enough. */
  readonly show?: ((value: unknown) => ReactNode) | undefined
}

/** A value as one line of text, for comparing two versions of a Field. */
export const shown = (value: unknown): string => {
  if (value === null || value === "") return "(leer)"
  if (typeof value === "string") return value
  if (typeof value === "number" || typeof value === "boolean") return String(value)
  // A Translation shows as its text; the source it was made from says nothing to a person.
  if (Predicate.hasProperty(value, "value") && Predicate.hasProperty(value, "source")) return shown(value.value)
  if (Array.isArray(value)) return value.length === 1 ? "1 Eintrag" : `${value.length} Einträge`
  return JSON.stringify(value)
}

const keyOf = (row: { readonly page?: string | undefined; readonly field: string; readonly lang?: string | undefined }) => `${row.page ?? ""} ${row.lang ?? ""} ${row.field}`

export function Conflicts(props: {
  readonly heading: string
  readonly intro: string
  readonly rows: ReadonlyArray<Row>
  readonly theirs: { readonly label: string; readonly cta: string }
  readonly mine: { readonly label: string; readonly cta: string }
  /** What happens anyway, such as the Fields a revert resets without asking. */
  readonly footnote?: string | undefined
  readonly confirm: string
  readonly onConfirm: (resolutions: ReadonlyArray<Api.Resolution>) => Promise<void>
  readonly onCancel?: (() => void) | undefined
}) {
  const [choices, setChoices] = useState<Readonly<Record<string, "theirs" | "mine">>>({})
  const [busy, setBusy] = useState(false)
  const open = props.rows.filter((row) => choices[keyOf(row)] === undefined)

  const confirm = () => {
    setBusy(true)
    const resolutions = props.rows.flatMap((row) => {
      const keep = choices[keyOf(row)]
      return keep === undefined ? [] : [{ ...(row.page === undefined ? {} : { page: row.page }), field: row.field, ...(row.lang === undefined ? {} : { lang: row.lang }), keep }]
    })
    void props.onConfirm(resolutions).finally(() => setBusy(false))
  }

  return (
    <section className="card conflicts" aria-label={props.heading}>
      <p className="cf-tag">
        <span className="cf-mk" aria-hidden="true">!</span> Konflikt
      </p>
      <h2 className="cf-h">{props.heading}</h2>
      <p className="cf-p">{props.intro}</p>
      {props.rows.map((row) => {
        const key = keyOf(row)
        const pick = (keep: "theirs" | "mine") => setChoices((now) => ({ ...now, [key]: keep }))
        return (
          <div className="cf-row" key={key} role="radiogroup" aria-label={row.label}>
            <div className="cf-l">{row.label}</div>
            <div className="cf-opts">
              <Option label={props.theirs.label} value={(row.show ?? shown)(row.now)} cta={props.theirs.cta} checked={choices[key] === "theirs"} onPick={() => pick("theirs")} />
              <Option label={props.mine.label} value={(row.show ?? shown)(row.mine)} cta={props.mine.cta} checked={choices[key] === "mine"} onPick={() => pick("mine")} />
            </div>
          </div>
        )
      })}
      {props.footnote !== undefined && <p className="cf-note">{props.footnote}</p>}
      {open.length > 0 && <p className="cf-need">Wähl zuerst bei jedem Feld, welche Fassung gilt.</p>}
      <div className="cf-acts">
        <button className="btn-pri" type="button" disabled={open.length > 0 || busy} onClick={confirm}>
          {props.confirm}
        </button>
        {props.onCancel !== undefined && (
          <button className="btn-sec" type="button" disabled={busy} onClick={props.onCancel}>
            Abbrechen
          </button>
        )}
      </div>
    </section>
  )
}

function Option(props: { readonly label: string; readonly value: ReactNode; readonly cta: string; readonly checked: boolean; readonly onPick: () => void }) {
  return (
    <button className="opt" type="button" role="radio" aria-checked={props.checked} onClick={props.onPick}>
      <span className="opt-l">{props.label}</span>
      <span className="opt-v">{props.value}</span>
      <span className="opt-cta">{props.cta}</span>
    </button>
  )
}
