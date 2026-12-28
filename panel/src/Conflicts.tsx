import { type ReactNode, useState } from "react"
import type { Api } from "./Api.ts"
import { Press } from "./Press.tsx"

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
  /** Shows a version of the value, so that the person can tell it from the other. */
  readonly show: (value: unknown) => ReactNode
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
  readonly onConfirm: (choices: ReadonlyArray<Api.Choice>) => Promise<unknown>
  readonly onCancel?: (() => unknown) | undefined
}) {
  const [choices, setChoices] = useState<Readonly<Record<string, "theirs" | "mine">>>({})
  const open = props.rows.filter((row) => choices[keyOf(row)] === undefined)

  const confirm = () => {
    const picked = props.rows.flatMap((row) => {
      const keep = choices[keyOf(row)]
      return keep === undefined ? [] : [{ ...(row.page === undefined ? {} : { page: row.page }), field: row.field, ...(row.lang === undefined ? {} : { lang: row.lang }), keep }]
    })
    return props.onConfirm(picked)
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
              <Option label={props.theirs.label} value={row.show(row.now)} cta={props.theirs.cta} checked={choices[key] === "theirs"} onPick={() => pick("theirs")} />
              <Option label={props.mine.label} value={row.show(row.mine)} cta={props.mine.cta} checked={choices[key] === "mine"} onPick={() => pick("mine")} />
            </div>
          </div>
        )
      })}
      {props.footnote !== undefined && <p className="cf-note">{props.footnote}</p>}
      {open.length > 0 && <p className="cf-need">Wähl zuerst bei jedem Feld, welche Fassung gilt.</p>}
      <div className="cf-acts">
        <Press className="btn-pri" disabled={open.length > 0} onPress={confirm}>
          {props.confirm}
        </Press>
        {props.onCancel !== undefined && (
          <Press className="btn-sec" onPress={props.onCancel}>
            Abbrechen
          </Press>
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
