import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { type FormEvent, type ReactNode, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Panel } from "./Panel.ts"
import { Passkey } from "./Passkey.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"

/** Asks whoever is logged in to prove again who they are, for what a panel left open must not be enough for. */
export function Proof(props: {
  readonly label: string
  /** What the proof allows, before it is asked for. */
  readonly children: ReactNode
  readonly confirm: string
  readonly busy: boolean
  readonly problem: string | null
  readonly onProof: (proof: Api.Proof) => void
  readonly onCancel: () => void
}) {
  const registry = useContext(RegistryContext)
  const [security, setSecurity] = useState<Api.Security | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [asking, setAsking] = useState(false)
  const failed = (shown: string | Api.Unauthorized) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown))
  useEffect(() => void Attempt.run(Api.security, setSecurity, failed), [])

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setProblem(null)
    const form = new FormData(event.currentTarget)
    const code = form.get("code")
    props.onProof({ password: String(form.get("password")), ...(code === null ? {} : { code: String(code) }) })
  }
  const byPasskey = async () => {
    setAsking(true)
    setProblem(null)
    await Attempt.run(Api.passkeyLoginOptions.pipe(Effect.flatMap(Passkey.get)), (credential) => props.onProof({ credential }), failed)
    setAsking(false)
  }

  const busy = props.busy || asking
  const passkey = security !== null && security.passkeys.length > 0 && Passkey.supported()
  // With a passkey as the only second factor, a password alone would not be enough.
  const password = security !== null && (security.totp || security.passkeys.length === 0)
  return (
    <form className="proof" onSubmit={submit} aria-label={props.label}>
      {props.children}
      {password && (
        <>
          <label className="fld">
            <span className="fld-l">Dein Passwort</span>
            <input className="in" name="password" type="password" autoComplete="current-password" required autoFocus />
          </label>
          {security.totp && (
            <label className="fld">
              <span className="fld-l">Code aus der App auf deinem Handy</span>
              <input className="in" name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9 ]*" required />
              <span className="fld-l">Jeder Code gilt einmal. Hast du dich gerade erst angemeldet, warte auf den nächsten.</span>
            </label>
          )}
        </>
      )}
      <Problem problem={problem ?? props.problem} />
      <div className="dlg-b">
        {password && (
          <Press className="btn-pri" type="submit" running={busy}>
            {props.confirm}
          </Press>
        )}
        {passkey && (
          <Press className={password ? "btn-sec" : "btn-pri"} disabled={busy} onPress={() => byPasskey()}>
            {Passkey.CONFIRM}
          </Press>
        )}
        <button className="btn-sm" type="button" onClick={props.onCancel}>
          Abbrechen
        </button>
      </div>
    </form>
  )
}
