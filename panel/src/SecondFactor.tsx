import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { type FormEvent, type ReactNode, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Own } from "./Own.tsx"
import { Panel } from "./Panel.ts"
import { Passkey } from "./Passkey.ts"
import { Problem } from "./Problem.tsx"
import { TotpSetup } from "./TotpSetup.tsx"

// What someone proves themselves with besides the password. The panel names what a person sees of it, their
// face, fingerprint or an app, and calls it "zweiter Nachweis" where it needs one word.

/** Registers a passkey for whoever is logged in. */
const addPasskey = (csrf: string) =>
  Api.passkeyRegistrationOptions(csrf).pipe(
    Effect.flatMap(Passkey.create),
    Effect.flatMap((credential) => Api.addPasskey({ csrf, credential })),
  )

/** Whether this device can do it, or null until the browser said. */
const useOnThisDevice = (): boolean | null => {
  const [can, setCan] = useState<boolean | null>(null)
  useEffect(() => void Passkey.onThisDevice().then(setCan), [])
  return can
}

const NOT_HERE = "Dieses Gerät kann das nicht: Es hat keine Gesichtserkennung, keinen Fingerabdruck und keine PIN eingerichtet, oder der Browser ist zu alt."

function Lost({ question, children }: { readonly question: string; readonly children: ReactNode }) {
  return (
    <details className="lost">
      <summary>{question}</summary>
      {children}
    </details>
  )
}

/** The step after the password: the code from the authenticator app, or the passkey. */
export function SecondFactor({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  // A computer without Bluetooth can't reach the phone, and trying again would never help.
  const [unreached, setUnreached] = useState(false)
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
              <span className="fld-l">Code aus der App auf deinem Handy</span>
              <input className="in" name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9 ]*" required autoFocus />
              <span className="fld-l">Auf dem iPhone meist in „Passwörter“, sonst zum Beispiel in „Google Authenticator“.</span>
            </label>
            <button className="btn-pri" type="submit" disabled={busy}>
              Bestätigen
            </button>
          </form>
        )}
        {methods.includes("passkey") &&
          (Passkey.supported() ? (
            <>
              <button
                className={methods.includes("totp") ? "btn-sec" : "btn-pri"}
                type="button"
                disabled={busy}
                onClick={() => void run(Api.passkeyLoginOptions.pipe(Effect.flatMap(Passkey.get), Effect.tapError(() => Effect.sync(() => setUnreached(true))), Effect.flatMap(Api.logInWithPasskey)))}
              >
                {Passkey.CONFIRM}
              </button>
              <p className="hint login-pk">Hast du es am Handy eingerichtet, wähl gleich „Smartphone“ und halte es bereit.</p>
            </>
          ) : (
            <p className="card-lead">Du hast ein anderes Gerät dafür eingerichtet, und dieser Browser ist zu alt dafür. Melde dich dort an.</p>
          ))}
        <Problem problem={problem} />
        {unreached && !methods.includes("totp") && (
          <p className="card-lead">
            Klappt es an diesem Computer nicht, melde dich am Handy an: {window.location.host}/panel. Unter „Team und Zugang“, „Gesicht, Fingerabdruck und Handy“ richtest du den Code vom Handy ein. Der geht an jedem Computer.
          </p>
        )}
        <Lost question="Handy verloren oder App gelöscht?">
          <p>Bitte jemanden, der bei euch die Zugänge verwaltet: Im Team neben deinem Namen auf „Handy verloren“ drücken. Du bekommst einen QR-Code auf Papier, mit dem du wieder hineinkommst.</p>
          <p>Verwaltest nur du die Zugänge, frag, wer eure Website betreut.</p>
        </Lost>
        <button className="login-x" type="button" onClick={() => void Panel.logOut(registry, session.csrf)}>
          Abbrechen
        </button>
      </div>
    </main>
  )
}

/** An admin's first login: no privilege until a second factor is set up. The device's own way comes first, since it takes one press. */
export function Enrol({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const here = useOnThisDevice()
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const done = (full: Api.Session) => Panel.entered(registry, full)
  const signedOut = (failure: Api.Unauthorized) => Panel.signedOut(registry, failure)

  const passkey = async () => {
    setBusy(true)
    setProblem(null)
    await Attempt.run(addPasskey(session.csrf), done, (shown) => (typeof shown === "string" ? setProblem(shown) : signedOut(shown)))
    setBusy(false)
  }

  return (
    <main className="mat mat-login">
      <div className="card login enrol">
        <h1 className="card-t">Noch ein Schritt, dann bist du drin</h1>
        <p className="card-lead">Du verwaltest Zugänge. Damit niemand hineinkommt, der bloß dein Passwort kennt, bestätigst du jede Anmeldung mit etwas, das nur du hast{here === false && ": deinem Handy"}.</p>
        {here === true && (
          <section>
            <button className="btn-pri" type="button" disabled={busy} onClick={() => void passkey()}>
              Dieses Gerät verwenden
            </button>
            <p className="hint">Am einfachsten: mit Face ID, Fingerabdruck, Windows Hello oder PIN. Dein Gerät nennt das vielleicht „Passkey“. Nicht an einem Computer, den du mit anderen teilst.</p>
          </section>
        )}
        {here !== null && (
          <section>
            <TotpSetup csrf={session.csrf} first={!here} onDone={done} onSignedOut={signedOut}>
              <p className="hint">Dein Handy zeigt dir bei jeder Anmeldung sechs Ziffern, die du hier eingibst. Das geht an jedem Computer.</p>
            </TotpSetup>
          </section>
        )}
        <Problem problem={problem} />
        <Lost question="Was, wenn ich mein Handy verliere?">
          <p>Dann druckt dir jemand anderes, der Zugänge verwaltet, einen QR-Code aus. Damit legst du ein neues Passwort fest und richtest dein neues Handy ein. Verwaltest nur du die Zugänge, lade bald jemanden dazu ein.</p>
        </Lost>
        <button className="login-x" type="button" onClick={() => void Panel.logOut(registry, session.csrf)}>
          Abmelden
        </button>
      </div>
    </main>
  )
}

const day = (iso: string) => new Date(iso).toLocaleDateString("de-DE", { day: "numeric", month: "long", year: "numeric" })

const summaryOf = (security: Api.Security | null): string => {
  if (security === null) return "Wird geladen …"
  const devices = security.passkeys.length
  const ways = [...(devices === 0 ? [] : [devices === 1 ? "1 Gerät" : `${devices} Geräte`]), ...(security.totp ? ["Code vom Handy"] : [])]
  return ways.length === 0 ? "Noch nicht eingerichtet" : `Eingerichtet: ${ways.join(" und ")}`
}

/** The person's own second factors, on the page of their own things. */
export function OwnFactor({ session, open }: { readonly session: Api.Session; readonly open: boolean }) {
  const registry = useContext(RegistryContext)
  const here = useOnThisDevice()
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

  const ways = security === null ? 0 : security.passkeys.length + (security.totp ? 1 : 0)
  return (
    <Own icon="key" title="Gesicht, Fingerabdruck und Handy" detail={summaryOf(security)} open={open}>
      {session.account.role === "admin" && ways === 1 && (
        <p className="card-lead">
          Du hast erst einen Weg eingerichtet. Mit einem zweiten kommst du auch dann hinein, wenn dieses Gerät weg ist.
        </p>
      )}
      <h3>Dein Gerät</h3>
      <p className="card-lead">Du meldest dich ohne Passwort an, mit Gesicht, Fingerabdruck oder PIN. Dein Gerät nennt das vielleicht „Passkey“.</p>
      {security !== null && security.passkeys.length > 0 && (
        <ul className="own-l" aria-label="Deine Geräte">
          {security.passkeys.map((passkey) => (
            <li key={passkey.id}>
              <span>
                Eingerichtet am {day(passkey.createdAt)}
                <small>{passkey.lastUsedAt === null ? "Noch nicht benutzt" : `Zuletzt benutzt am ${day(passkey.lastUsedAt)}`}</small>
              </span>
              <button className="btn-sm" type="button" disabled={busy} onClick={() => void run(Api.removePasskey({ csrf, id: passkey.id }), setSecurity)}>
                Entfernen
              </button>
            </li>
          ))}
        </ul>
      )}
      {here === false && <p className="card-lead">{NOT_HERE}</p>}
      {here !== null && Passkey.supported() && (
        <button className="btn-sec" type="button" disabled={busy} onClick={() => void run(addPasskey(csrf), reload)}>
          {here ? "Dieses Gerät einrichten" : "Handy oder Sicherheitsschlüssel einrichten"}
        </button>
      )}
      <h3>Code vom Handy</h3>
      {security?.totp === true ? (
        <>
          <p className="card-lead">Eingerichtet. Nach dem Passwort fragt die Anmeldung nach sechs Ziffern aus der App.</p>
          <button className="btn-sm" type="button" disabled={busy} onClick={() => void run(Api.removeTotp(csrf), setSecurity)}>
            Code vom Handy entfernen
          </button>
        </>
      ) : (
        security !== null && (
          <TotpSetup csrf={csrf} onDone={() => void reload()} onSignedOut={signedOut}>
            <p className="hint">Dein Handy zeigt dir sechs Ziffern, die du nach dem Passwort eingibst.</p>
          </TotpSetup>
        )
      )}
      <Problem problem={problem} />
    </Own>
  )
}
