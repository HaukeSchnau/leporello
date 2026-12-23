import { RegistryContext } from "@effect/atom-react"
import { type FormEvent, useContext, useState } from "react"
import { Panel } from "./Panel.ts"
import { Passkey } from "./Passkey.ts"

export function Login({ message }: { readonly message: string | null }) {
  const registry = useContext(RegistryContext)
  const [busy, setBusy] = useState(false)

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    setBusy(true)
    await Panel.logIn(registry, { email: String(form.get("email")), password: String(form.get("password")) })
    setBusy(false)
  }

  const passkey = async () => {
    setBusy(true)
    await Panel.logInWithPasskey(registry)
    setBusy(false)
  }

  return (
    <main className="mat mat-login">
      <form className="card login" onSubmit={submit}>
        <h1 className="card-t">Anmelden</h1>
        <label className="fld">
          <span className="fld-l">E-Mail-Adresse</span>
          <input className="in" name="email" type="email" autoComplete="username" required />
        </label>
        <label className="fld">
          <span className="fld-l">Passwort</span>
          <input className="in" name="password" type="password" autoComplete="current-password" required />
        </label>
        {message !== null && (
          <p className="problem" role="alert">
            <span className="problem-mk" aria-hidden="true">!</span> {message}
          </p>
        )}
        <button className="btn-pri" type="submit" disabled={busy}>
          Anmelden
        </button>
        {Passkey.supported() && (
          <button className="btn-sec" type="button" disabled={busy} onClick={() => void passkey()}>
            Passkey statt Passwort
          </button>
        )}
        {Passkey.supported() && <p className="hint login-pk">Damit meldest du dich mit Fingerabdruck, Gesicht oder PIN an. Das geht nur, wenn du es vorher eingerichtet hast.</p>}
        <a className="login-x" href="#/passwort-vergessen">
          Passwort vergessen?
        </a>
      </form>
    </main>
  )
}
