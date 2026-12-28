import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, useContext, useState } from "react"
import { Api } from "./Api.ts"
import { NameField } from "./OwnName.tsx"
import { Panel } from "./Panel.ts"

const wording = {
  welcome: { title: "Willkommen bei Leporello", lead: "Leg ein Passwort fest, mit dem du dich ab jetzt anmeldest. Es braucht mindestens 12 Zeichen." },
  reset: { title: "Neues Passwort", lead: "Leg ein neues Passwort fest. Es braucht mindestens 12 Zeichen. Danach bist du überall sonst abgemeldet." },
} as const

/** Where a password link lands, an admin's invitation or a reset mail's: its person sets a password and is logged in. */
export function Welcome({ token, kind }: { readonly token: string; readonly kind: keyof typeof wording }) {
  const registry = useContext(RegistryContext)
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    const password = String(form.get("password"))
    const name = String(form.get("name") ?? "")
    setBusy(true)
    const result = await Effect.runPromise(Effect.result(Api.setPassword({ token, password, name })))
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
        <h1 className="card-t">{wording[kind].title}</h1>
        {kind === "welcome" && <NameField />}
        <p className="card-lead">{wording[kind].lead}</p>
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
