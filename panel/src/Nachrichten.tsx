import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, useCallback, useContext, useEffect, useState } from "react"
import type { Api } from "./Api.ts"
import { Panel } from "./Panel.ts"
import { Submissions } from "./Submissions.ts"
import { Typed } from "./Typed.ts"

const when = new Intl.DateTimeFormat("de-DE", { dateStyle: "medium", timeStyle: "short" })
const at = (time: string) => when.format(new Date(time))
const count = (n: number) => (n === 1 ? "1 Nachricht" : `${n} Nachrichten`)

type Failure = Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline
type Change = (effect: Effect.Effect<ReadonlyArray<Submissions.Form>, Failure>, done: string) => void

/** What visitors sent through each of the Site's forms: read, export, delete, and how long they are kept. */
export function Nachrichten({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [forms, setForms] = useState<ReadonlyArray<Submissions.Form> | null>(null)
  const [done, setDone] = useState<string | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const run = useCallback(
    async (effect: Effect.Effect<ReadonlyArray<Submissions.Form>, Failure>, message: string | null) => {
      setBusy(true)
      const result = await Effect.runPromise(Effect.result(effect))
      setBusy(false)
      if (Result.isSuccess(result)) {
        setProblem(null)
        setDone(message)
        return setForms(result.success)
      }
      setDone(null)
      if (result.failure._tag === "Api.Unauthorized") return Panel.signedOut(registry, result.failure)
      setProblem(result.failure._tag === "Api.Refused" ? result.failure.message : "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal.")
    },
    [registry],
  )

  useEffect(() => void run(Submissions.all, null), [run])

  return (
    <section className="card sbm" aria-labelledby="nachrichten-h">
      <header className="card-h">
        <h1 className="card-t" id="nachrichten-h">
          Nachrichten
        </h1>
        <span className="card-sub">Was Besucher über die Formulare geschickt haben</span>
      </header>
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
      <p className="sbm-done" role="status">
        {done}
      </p>
      {forms === null && problem === null && (
        <p className="mat-empty" aria-busy="true">
          Die Nachrichten werden geladen …
        </p>
      )}
      {forms?.length === 0 && <p className="card-lead">Diese Website hat kein Formular.</p>}
      {forms?.map((form) => (
        <FormSubmissions key={form.name} form={form} csrf={session.csrf} busy={busy} change={(effect, message) => void run(effect, message)} />
      ))}
    </section>
  )
}

interface FormProps {
  readonly form: Submissions.Form
  readonly csrf: string
  readonly busy: boolean
  readonly change: Change
}

function FormSubmissions({ form, csrf, busy, change }: FormProps) {
  const unmailed = form.submissions.filter((submission) => !submission.notified).length
  return (
    <section className="sbm-form" aria-labelledby={`form-${form.name}`}>
      <header className="sbm-h">
        <h2 className="card-t" id={`form-${form.name}`}>
          {form.label}
        </h2>
        <span className="card-sub">{form.submissions.length === 0 ? "Noch keine Nachricht" : count(form.submissions.length)}</span>
        {form.submissions.length > 0 && (
          <a className="btn-sm sbm-csv" href={Submissions.exportUrl(form.name)} download>
            Als CSV herunterladen
          </a>
        )}
      </header>
      {unmailed > 0 && (
        <p className="sbm-warn">
          {count(unmailed)} {unmailed === 1 ? "kam" : "kamen"} nicht per Mail bei dir an. Du findest sie nur hier.
        </p>
      )}
      {form.submissions.length > 0 && (
        <ul className="sbm-list">
          {form.submissions.map((submission) => (
            <Entry key={submission.id} form={form.name} submission={submission} csrf={csrf} busy={busy} change={change} />
          ))}
        </ul>
      )}
      <Retention key={form.retentionDays} form={form} csrf={csrf} busy={busy} change={change} />
    </section>
  )
}

function Entry(props: { readonly form: string; readonly submission: Submissions.Submission; readonly csrf: string; readonly busy: boolean; readonly change: Change }) {
  const { form, submission, csrf, busy, change } = props
  const [asking, setAsking] = useState(false)
  return (
    <li>
      <details className="sbm-entry">
        <summary>
          <span className="sbm-from">{submission.answers.find((answer) => answer.value !== null)?.value ?? "Ohne Angaben"}</span>
          <time className="card-sub" dateTime={submission.receivedAt}>
            {at(submission.receivedAt)}
          </time>
          {!submission.notified && (
            <span className="sbm-state" data-state="conf">
              <i className="dot" aria-hidden="true" /> Nicht per Mail gesendet
            </span>
          )}
        </summary>
        <dl className="sbm-answers">
          {submission.answers.map((answer) => (
            <div key={answer.name}>
              <dt>{answer.label}</dt>
              <dd>
                <Value answer={answer} />
              </dd>
            </div>
          ))}
          <div>
            <dt>Gesendet auf der Seite</dt>
            <dd>{submission.path}</dd>
          </div>
        </dl>
        {asking ? (
          <p className="sbm-ask">
            Die Nachricht ist danach endgültig weg.{" "}
            <button
              className="btn-sm"
              type="button"
              autoFocus
              disabled={busy}
              onClick={() => change(Submissions.remove({ csrf, form, id: submission.id }), "Die Nachricht ist gelöscht.")}
            >
              Endgültig löschen
            </button>{" "}
            <button className="btn-sm" type="button" onClick={() => setAsking(false)}>
              Abbrechen
            </button>
          </p>
        ) : (
          <button className="btn-sm" type="button" onClick={() => setAsking(true)}>
            Löschen
          </button>
        )}
      </details>
    </li>
  )
}

function Value({ answer }: { readonly answer: Submissions.Answer }) {
  if (answer.value === null) return "–"
  // The server checked both when the visitor sent them.
  if (answer.type === "email") return <a href={`mailto:${answer.value}`}>{answer.value}</a>
  if (answer.type === "tel") return <a href={`tel:${answer.value.replace(/[^+\d]/g, "")}`}>{answer.value}</a>
  return answer.value
}

/** The form's retention period. A shorter one that deletes submissions at once asks first. */
function Retention({ form, csrf, busy, change }: FormProps) {
  const [text, setText] = Typed.useTyped(`nachrichten ${form.name}`, String(form.retentionDays))
  const [asking, setAsking] = useState(false)
  const days = Number(text)
  const valid = Number.isInteger(days) && days >= 1 && days <= Submissions.MAX_DAYS
  const deleted = valid ? Submissions.olderThan(form, days) : 0

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (deleted > 0 && !asking) return setAsking(true)
    change(Submissions.keepFor({ csrf, form: form.name, days }), `Gespeichert. Leporello bewahrt Nachrichten jetzt ${days === 1 ? "einen Tag" : `${days} Tage`} auf.`)
  }

  return (
    <form className="sbm-keep" onSubmit={submit}>
      <label className="sbm-days">
        <span>Aufbewahren für</span>
        <input
          className="in"
          type="number"
          inputMode="numeric"
          min={1}
          max={Submissions.MAX_DAYS}
          required
          value={text}
          onChange={(event) => {
            setText(event.currentTarget.value)
            setAsking(false)
          }}
        />
        <span>Tage</span>
      </label>
      {(!asking || deleted === 0) && (
        <button className="btn-sm" type="submit" disabled={busy || !valid || days === form.retentionDays}>
          Speichern
        </button>
      )}
      <p className="hint">Danach löscht Leporello jede Nachricht von selbst. Der Zeitraum muss zu deiner Datenschutzerklärung passen.</p>
      {asking && deleted > 0 && (
        <p className="sbm-ask" role="alert">
          {count(deleted)} {deleted === 1 ? "ist" : "sind"} schon älter und {deleted === 1 ? "wird" : "werden"} sofort gelöscht.{" "}
          <button className="btn-sm" type="submit" disabled={busy}>
            Speichern und löschen
          </button>{" "}
          <button className="btn-sm" type="button" onClick={() => setAsking(false)}>
            Abbrechen
          </button>
        </p>
      )}
    </form>
  )
}
