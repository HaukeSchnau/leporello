import type * as Effect from "effect/Effect"
import { type FormEvent, type ReactNode, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"
import { QrCode } from "./QrCode.tsx"

/** Four characters at a time, as people type a key off the screen. */
const grouped = (secret: string) => secret.match(/.{1,4}/g)?.join(" ") ?? secret

const key = (secret: string) => (
  <code className="totp-key" aria-label="Schlüssel">
    {grouped(secret)}
  </code>
)

/** Nobody can scan the screen they hold, so on a phone the app opens by a link. A school's touch screen counts as one too. */
const ON_PHONE = window.matchMedia("(pointer: coarse)").matches

/**
 * Sets up the code from an app on the phone: the iPhone brings one, Android has none of its own. The QR code
 * and the key to type are shown this once, then a code from the app confirms it.
 */
export function TotpSetup(props: {
  readonly csrf: string
  /** Whether it is the way the screen recommends. */
  readonly first?: boolean
  /** What it is, which its steps replace once they show. */
  readonly children: ReactNode
  readonly onDone: (session: Api.Session) => unknown
  readonly onSignedOut: (failure: Api.Unauthorized) => unknown
}) {
  const [started, setStarted] = useState<Api.TotpStart | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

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
      {started === null ? (
        <>
          <Press className={props.first === true ? "btn-pri" : "btn-sec"} disabled={busy} onPress={() => run(Api.startTotp(props.csrf), setStarted)}>
            Code vom Handy einrichten
          </Press>
          {props.children}
        </>
      ) : (
        <form className="login" onSubmit={confirm}>
          {ON_PHONE ? (
            <>
              <p className="card-lead">
                Auf dem iPhone öffnet sich die App „Passwörter“. Auf Android hol dir vorher „Google Authenticator“ aus dem Play Store. „Microsoft Authenticator“ geht auch.
              </p>
              <a className="btn-sec totp-open" href={started.uri}>
                In der App öffnen
              </a>
              <p className="card-lead">Öffnet sich nichts, leg in der App selbst einen Eintrag mit diesem Schlüssel an: {key(started.secret)}</p>
              <details className="lost">
                <summary>Mit einem anderen Gerät scannen</summary>
                <QrCode content={started.uri} label="QR-Code für dein Handy" />
              </details>
            </>
          ) : (
            <>
              <ul className="totp-how">
                <li>
                  <b>iPhone:</b> Halte die Kamera auf das Quadrat und tipp auf den Hinweis. Die Ziffern stehen dann in der App „Passwörter“, die schon da ist.
                </li>
                <li>
                  <b>Android:</b> Hol dir „Google Authenticator“ aus dem Play Store und scanne das Quadrat damit.
                </li>
              </ul>
              <QrCode content={started.uri} label="QR-Code für dein Handy" />
              <p className="hint">„Google Authenticator“ und „Microsoft Authenticator“ gibt es kostenlos für jedes Handy. Zum Eintippen statt Scannen: {key(started.secret)}</p>
            </>
          )}
          <label className="fld">
            <span className="fld-l">Sechs Ziffern vom Handy</span>
            <input className="in" name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9 ]*" required />
          </label>
          <Press className="btn-pri" type="submit" running={busy}>
            Bestätigen
          </Press>
        </form>
      )}
      <Problem problem={problem} />
    </div>
  )
}
