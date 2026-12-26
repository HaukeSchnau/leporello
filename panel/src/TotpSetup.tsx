import type * as Effect from "effect/Effect"
import { type FormEvent, useMemo, useState } from "react"
import { renderSVG } from "uqr"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"

/** Four characters at a time, as people type a key off the screen. */
const grouped = (secret: string) => secret.match(/.{1,4}/g)?.join(" ") ?? secret

/**
 * Sets up an authenticator app: the QR code and the key to type, shown this once, then a code from
 * the app to confirm it.
 */
export function TotpSetup(props: { readonly csrf: string; readonly onDone: (session: Api.Session) => unknown; readonly onSignedOut: (failure: Api.Unauthorized) => unknown }) {
  const [started, setStarted] = useState<Api.TotpStart | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const qr = useMemo(() => (started === null ? null : `data:image/svg+xml,${encodeURIComponent(renderSVG(started.uri))}`), [started])

  const run = async <A,>(effect: Effect.Effect<A, Attempt.Failure>, then: (value: A) => unknown) => {
    setBusy(true)
    await Attempt.run(effect, then, (shown) => (typeof shown === "string" ? setProblem(shown) : props.onSignedOut(shown)))
    setBusy(false)
  }

  const confirm = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const code = String(new FormData(event.currentTarget).get("code"))
    void run(Api.confirmTotp({ csrf: props.csrf, code }), props.onDone)
  }

  return (
    <div className="totp">
      {started === null || qr === null ? (
        <button className="btn-sec" type="button" disabled={busy} onClick={() => void run(Api.startTotp(props.csrf), setStarted)}>
          Authenticator-App einrichten
        </button>
      ) : (
        <form className="login" onSubmit={confirm}>
          <p className="card-lead">Scanne den QR-Code mit deiner Authenticator-App, zum Beispiel der von Google, Microsoft oder deinem Passwortmanager.</p>
          <img className="totp-qr" src={qr} alt="QR-Code für die Authenticator-App" width={200} height={200} />
          <p className="card-lead">
            Oder tipp diesen Schlüssel ein: <code className="totp-key" aria-label="Schlüssel">{grouped(started.secret)}</code>
          </p>
          <label className="fld">
            <span className="fld-l">Code aus der App</span>
            <input className="in" name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9 ]*" required />
          </label>
          <button className="btn-pri" type="submit" disabled={busy}>
            Bestätigen
          </button>
        </form>
      )}
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
    </div>
  )
}
