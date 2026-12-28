import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { type FormEvent, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { OwnName } from "./OwnName.tsx"
import { Panel } from "./Panel.ts"
import { Passkey } from "./Passkey.ts"
import { TotpSetup } from "./TotpSetup.tsx"

/** Registers a passkey on this device for whoever is logged in. */
export const addPasskey = (csrf: string) =>
  Api.passkeyRegistrationOptions(csrf).pipe(
    Effect.flatMap(Passkey.create),
    Effect.flatMap((credential) => Api.addPasskey({ csrf, credential })),
  )

function Problem({ problem }: { readonly problem: string | null }) {
  return (
    problem !== null && (
      <p className="problem" role="alert">
        <span className="problem-mk" aria-hidden="true">!</span> {problem}
      </p>
    )
  )
}

/** The step after the password: the code from the authenticator app, or the passkey. */
export function SecondFactor({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const methods = session.methods ?? []

  const run = async (effect: Effect.Effect<Api.Session, Attempt.Failure>) => {
    setBusy(true)
    // A wrong code answers 401 like a wrong password, and the session at the second factor stays.
    const worded = effect.pipe(Effect.catchTag("Api.Unauthorized", (failure) => Effect.fail(new Api.Refused({ status: 401, message: failure.message }))))
    await Attempt.run(worded, (done) => Panel.entered(registry, done), (shown) => setProblem(typeof shown === "string" ? shown : "Der Code stimmt nicht."))
    setBusy(false)
  }

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = event.currentTarget
    const code = String(new FormData(form).get("code"))
    form.reset()
    void run(Api.logInWithCode({ csrf: session.csrf, code }))
  }

  return (
    <main className="mat mat-login">
      <div className="card login">
        <h1 className="card-t">Anmeldung bestätigen</h1>
        {methods.includes("totp") && (
          <form className="login" onSubmit={submit}>
            <label className="fld">
              <span className="fld-l">Code aus der Authenticator-App</span>
              <input className="in" name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9 ]*" required autoFocus />
            </label>
            <button className="btn-pri" type="submit" disabled={busy}>
              Bestätigen
            </button>
          </form>
        )}
        {methods.includes("passkey") && Passkey.supported() && (
          <button
            className="btn-sec"
            type="button"
            disabled={busy}
            onClick={() => void run(Api.passkeyLoginOptions.pipe(Effect.flatMap(Passkey.get), Effect.flatMap(Api.logInWithPasskey)))}
          >
            Mit Passkey bestätigen
          </button>
        )}
        <Problem problem={problem} />
        <button className="login-x" type="button" onClick={() => void Panel.logOut(registry, session.csrf)}>
          Abbrechen
        </button>
      </div>
    </main>
  )
}

/** An admin's first login: no privilege until a second factor is set up. */
export function Enrol({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const done = (full: Api.Session) => Panel.entered(registry, full)
  const signedOut = (failure: Api.Unauthorized) => Panel.signedOut(registry, failure)

  const passkey = async () => {
    setBusy(true)
    await Attempt.run(addPasskey(session.csrf), done, (shown) => (typeof shown === "string" ? setProblem(shown) : signedOut(shown)))
    setBusy(false)
  }

  return (
    <main className="mat mat-login">
      <div className="card login">
        <h1 className="card-t">Zweiten Faktor einrichten</h1>
        <p className="card-lead">Als Admin meldest du dich mit deinem Passwort und einem zweiten Faktor an. Richte jetzt einen ein, danach geht es weiter.</p>
        <TotpSetup csrf={session.csrf} onDone={done} onSignedOut={signedOut} />
        {Passkey.supported() && (
          <button className="btn-sec" type="button" disabled={busy} onClick={() => void passkey()}>
            Passkey hinzufügen
          </button>
        )}
        <Problem problem={problem} />
        <button className="login-x" type="button" onClick={() => void Panel.logOut(registry, session.csrf)}>
          Abmelden
        </button>
      </div>
    </main>
  )
}

const day = (iso: string | null) => (iso === null ? "noch nie" : new Date(iso).toLocaleDateString("de-DE", { day: "numeric", month: "long", year: "numeric" }))

/** The Anmeldung screen: passkeys and the authenticator app of whoever is logged in. */
export function Security({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [security, setSecurity] = useState<Api.Security | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const { csrf } = session
  const signedOut = (failure: Api.Unauthorized) => Panel.signedOut(registry, failure)

  const run = async <A,>(effect: Effect.Effect<A, Attempt.Failure>, then: (value: A) => unknown) => {
    setBusy(true)
    await Attempt.run(
      effect,
      (value) => {
        setProblem(null)
        return then(value)
      },
      (shown) => (typeof shown === "string" ? setProblem(shown) : signedOut(shown)),
    )
    setBusy(false)
  }
  const reload = () => run(Api.security, setSecurity)

  // The list loads once, when the screen opens; each change answers with the new one.
  useEffect(() => void reload(), [])

  return (
    <section className="card" aria-labelledby="anmeldung-h">
      <header className="card-h">
        <h1 className="card-t" id="anmeldung-h">
          Name und Anmeldung
        </h1>
        <span className="card-sub">{session.account.email}</span>
      </header>
      <OwnName session={session} />
      <h2 className="card-t">Passkeys</h2>
      <p className="card-lead">Mit einem Passkey meldest du dich ohne Passwort an, mit Fingerabdruck, Gesicht oder der PIN deines Geräts.</p>
      {security !== null && security.passkeys.length > 0 && (
        <ul className="acc-list" aria-label="Passkeys">
          {security.passkeys.map((passkey) => (
            <li className="acc" key={passkey.id}>
              <span className="acc-mail">Passkey für {passkey.host}</span>
              <span className="acc-meta">
                Hinzugefügt am {day(passkey.createdAt)}, zuletzt benutzt: {day(passkey.lastUsedAt)}
              </span>
              <span className="acc-acts">
                <button className="btn-sm" type="button" disabled={busy} onClick={() => void run(Api.removePasskey({ csrf, id: passkey.id }), setSecurity)}>
                  Entfernen
                </button>
              </span>
            </li>
          ))}
        </ul>
      )}
      {Passkey.supported() && (
        <button className="btn-sec" type="button" disabled={busy} onClick={() => void run(addPasskey(csrf), reload)}>
          Passkey hinzufügen
        </button>
      )}
      <h2 className="card-t">Authenticator-App</h2>
      {security?.totp === true ? (
        <p className="card-lead">
          Eingerichtet. Nach dem Passwort fragt die Anmeldung nach einem Code aus der App.{" "}
          <button className="btn-sm" type="button" disabled={busy} onClick={() => void run(Api.removeTotp(csrf), setSecurity)}>
            Entfernen
          </button>
        </p>
      ) : (
        security !== null && <TotpSetup csrf={csrf} onDone={() => void reload()} onSignedOut={signedOut} />
      )}
      <Problem problem={problem} />
    </section>
  )
}
