import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, useContext, useState } from "react"
import { Api } from "./Api.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"

type State = { readonly kind: "editing"; readonly problem: string | null } | { readonly kind: "busy" } | { readonly kind: "changed" }

/** Changes the password of whoever is logged in. Every other device's session ends with it. */
export function ChangePassword({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [state, setState] = useState<State>({ kind: "editing", problem: null })

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    setState({ kind: "busy" })
    const result = await Effect.runPromise(
      Effect.result(Api.changePassword({ csrf: session.csrf, current: String(form.get("current")), password: String(form.get("password")) })),
    )
    if (Result.isSuccess(result)) {
      setState({ kind: "changed" })
      // The server rotated this device's session, and with it the CSRF token.
      return Panel.entered(registry, result.success)
    }
    switch (result.failure._tag) {
      case "Api.Unauthorized":
        return Panel.signedOut(registry, result.failure)
      case "Api.Refused":
        return setState({ kind: "editing", problem: result.failure.message })
      case "Api.Invalid":
      case "Api.Stale":
      case "Api.Offline":
        return setState({ kind: "editing", problem: "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal." })
    }
  }

  return state.kind === "changed" ? (
    <p className="card-lead" role="status">
      Dein Passwort ist geändert. Auf allen anderen Geräten bist du jetzt abgemeldet.
    </p>
  ) : (
    <form className="login" onSubmit={submit}>
      <label className="fld">
        <span className="fld-l">Bisheriges Passwort</span>
        <input className="in" name="current" type="password" autoComplete="current-password" required />
      </label>
      <label className="fld">
        <span className="fld-l">Neues Passwort</span>
        <input className="in" name="password" type="password" autoComplete="new-password" minLength={12} required />
      </label>
      <p className="card-lead">Mindestens 12 Zeichen. Danach bist du auf allen anderen Geräten abgemeldet.</p>
      <Problem problem={state.kind === "editing" ? state.problem : null} />
      <Press className="btn-pri" type="submit" running={state.kind === "busy"}>
        Passwort ändern
      </Press>
    </form>
  )
}
