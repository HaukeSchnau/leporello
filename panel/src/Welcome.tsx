import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, useContext, useState } from "react"
import { Api } from "./Api.ts"
import { Panel } from "./Panel.ts"

/** Where a password link lands: its person sets a password and is logged in. */
export function Welcome({ token }: { readonly token: string }) {
  const registry = useContext(RegistryContext)
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const password = String(new FormData(event.currentTarget).get("password"))
    setBusy(true)
    const result = await Effect.runPromise(Effect.result(Api.setPassword({ token, password })))
    setBusy(false)
    if (Result.isSuccess(result)) {
      await Panel.entered(registry, result.success)
      // Replacing the entry keeps the used token out of the back button's history.
      return window.location.replace("#/")
    }
    switch (result.failure._tag) {
      case "Api.Unauthorized":
      case "Api.Refused":
        return setProblem(result.failure.message)
      case "Api.Invalid":
      case "Api.Stale":
      case "Api.Conflicted":
      case "Api.Offline":
        return setProblem("Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal.")
    }
  }

  return (
    <main className="mat mat-login">
      <form className="card login" onSubmit={submit}>
        <h1 className="card-t">Willkommen bei Leporello</h1>
        <p className="card-lead">Leg ein Passwort fest, mit dem du dich ab jetzt anmeldest. Es braucht mindestens 12 Zeichen.</p>
        <label className="fld">
          <span className="fld-l">Neues Passwort</span>
          <input className="in" name="password" type="password" autoComplete="new-password" minLength={12} required />
        </label>
        {problem !== null && (
          <p className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {problem}
          </p>
        )}
        <button className="btn-pri" type="submit" disabled={busy}>
          Passwort speichern
        </button>
      </form>
    </main>
  )
}
