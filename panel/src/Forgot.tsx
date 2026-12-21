import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, useState } from "react"
import { Api } from "./Api.ts"

type State = { readonly kind: "asking" } | { readonly kind: "busy" } | { readonly kind: "sent"; readonly email: string } | { readonly kind: "failed"; readonly message: string }

/** Asks for a reset mail. It says the same whether an account has the address or not, as the server does. */
export function Forgot() {
  const [state, setState] = useState<State>({ kind: "asking" })

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const email = String(new FormData(event.currentTarget).get("email"))
    setState({ kind: "busy" })
    const result = await Effect.runPromise(Effect.result(Api.requestReset(email)))
    if (Result.isSuccess(result)) return setState({ kind: "sent", email })
    switch (result.failure._tag) {
      case "Api.Refused":
        return setState({ kind: "failed", message: result.failure.message })
      case "Api.Unauthorized":
      case "Api.Invalid":
      case "Api.Stale":
      case "Api.Offline":
        return setState({ kind: "failed", message: "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal." })
    }
  }

  return (
    <main className="mat mat-login">
      {state.kind === "sent" ? (
        <section className="card login" role="status">
          <h1 className="card-t">Schau in dein Postfach</h1>
          <p className="card-lead">
            Wenn es für {state.email} ein Konto gibt, ist eine E-Mail mit einem Link unterwegs. Mit ihm legst du ein neues Passwort fest. Er gilt 30 Minuten und nur einmal.
          </p>
          <a className="login-x" href="#/">
            Zur Anmeldung
          </a>
        </section>
      ) : (
        <form className="card login" onSubmit={submit}>
          <h1 className="card-t">Passwort vergessen</h1>
          <p className="card-lead">Gib die E-Mail-Adresse deines Kontos ein. Du bekommst einen Link, mit dem du ein neues Passwort festlegst.</p>
          <label className="fld">
            <span className="fld-l">E-Mail-Adresse</span>
            <input className="in" name="email" type="email" autoComplete="username" required />
          </label>
          {state.kind === "failed" && (
            <p className="problem" role="alert">
              <span className="problem-mk" aria-hidden="true">!</span> {state.message}
            </p>
          )}
          <button className="btn-pri" type="submit" disabled={state.kind === "busy"}>
            Link anfordern
          </button>
          <a className="login-x" href="#/">
            Zur Anmeldung
          </a>
        </form>
      )}
    </main>
  )
}
