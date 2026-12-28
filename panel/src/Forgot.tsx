import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, type ReactNode, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"

type State =
  /** Whether the Site mails links is still to come. */
  | { readonly kind: "looking" }
  | { readonly kind: "noMail" }
  | { readonly kind: "asking"; readonly problem: string | null }
  | { readonly kind: "busy" }
  | { readonly kind: "sent"; readonly email: string }

const OFFLINE = "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal."

/**
 * The way to a new password: by mail, or on a Site that sends none, by whoever looks after the accounts.
 * Neither says whether an account has an address, as the server does not.
 */
export function Forgot() {
  const [state, setState] = useState<State>({ kind: "looking" })
  useEffect(() => {
    void Effect.runPromise(Effect.result(Api.mailsResets)).then((result) =>
      setState(Result.isSuccess(result) ? (result.success ? { kind: "asking", problem: null } : { kind: "noMail" }) : { kind: "asking", problem: OFFLINE }),
    )
  }, [])

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const email = String(new FormData(event.currentTarget).get("email"))
    setState({ kind: "busy" })
    const result = await Effect.runPromise(Effect.result(Api.requestReset(email)))
    if (Result.isSuccess(result)) return setState({ kind: "sent", email })
    setState({ kind: "asking", problem: result.failure._tag === "Api.Refused" ? result.failure.message : OFFLINE })
  }

  const back = (
    <a className="login-x" href="#/">
      Zur Anmeldung
    </a>
  )
  const card = (title: string, children: ReactNode, status = false) => (
    <main className="mat mat-login">
      <section className="card login" role={status ? "status" : undefined}>
        <h1 className="card-t">{title}</h1>
        {children}
        {back}
      </section>
    </main>
  )
  switch (state.kind) {
    case "looking":
      return <main className="mat mat-login" aria-busy="true" />
    case "noMail":
      return card(
        "Passwort vergessen",
        <>
          <p className="card-lead">Frag jemanden, der bei euch die Zugänge verwaltet. Du bekommst ein Blatt mit einem QR-Code, und damit legst du ein neues Passwort fest.</p>
          <p className="card-lead">Für die Person, die dir hilft: anmelden, dann „Team und Zugang“, „Team“ und neben dem Namen „Passwort zurücksetzen“.</p>
        </>,
      )
    case "sent":
      return card(
        "Schau in dein Postfach",
        <p className="card-lead">
          Wenn es für {state.email} ein Konto gibt, ist eine E-Mail mit einem Link unterwegs. Mit ihm legst du ein neues Passwort fest. Er gilt 30 Minuten und nur einmal.
        </p>,
        true,
      )
    case "asking":
    case "busy":
      return card(
        "Passwort vergessen",
        <form className="login" onSubmit={submit}>
          <p className="card-lead">Gib die E-Mail-Adresse ein, mit der du dich anmeldest. Du bekommst einen Link, mit dem du ein neues Passwort festlegst.</p>
          <label className="fld">
            <span className="fld-l">E-Mail-Adresse</span>
            <input className="in" name="email" type="email" autoComplete="username" required />
          </label>
          <Problem problem={state.kind === "asking" ? state.problem : null} />
          <Press className="btn-pri" type="submit" running={state.kind === "busy"}>
            Link anfordern
          </Press>
        </form>,
      )
  }
}
