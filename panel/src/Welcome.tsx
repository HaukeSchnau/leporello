import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { useSiteName } from "./Brand.tsx"
import { NameField } from "./OwnName.tsx"
import { Panel } from "./Panel.ts"
import { People } from "./People.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"

type Link =
  | { readonly kind: "reading" }
  | { readonly kind: "open"; readonly name: string | null; readonly email: string }
  /** Used, run out or replaced by a newer one. */
  | { readonly kind: "void" }
  | { readonly kind: "unread" }

const OFFLINE = "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal."

/** Where a password link lands, from an admin's sheet or a reset mail: its person sets a password and is logged in. */
export function Welcome({ token, kind }: { readonly token: string; readonly kind: "welcome" | "reset" }) {
  const registry = useContext(RegistryContext)
  const siteName = useSiteName([])
  const [link, setLink] = useState<Link>({ kind: "reading" })
  const [shown, setShown] = useState(false)
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)

  useEffect(() => {
    let here = true
    void Effect.runPromise(Effect.result(Api.linkOwner(token))).then((result) => {
      if (here) setLink(Result.isSuccess(result) ? { kind: "open", ...result.success } : { kind: result.failure._tag === "Api.Refused" && result.failure.status === 404 ? "void" : "unread" })
    })
    return () => {
      here = false
    }
  }, [token])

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
      case "Api.Refused":
        // Used on another device, say, since the page opened.
        return result.failure.status === 404 ? setLink({ kind: "void" }) : setProblem(result.failure.message)
      case "Api.Unauthorized":
        return setProblem(result.failure.message)
      case "Api.Invalid":
      case "Api.Stale":
      case "Api.Conflicted":
      case "Api.Offline":
        return setProblem(OFFLINE)
    }
  }

  if (link.kind === "reading") return <main className="mat mat-login" aria-busy="true" />
  if (link.kind === "unread")
    return (
      <main className="mat mat-login">
        <div className="card login">
          <Problem problem={OFFLINE} />
          <button className="btn-pri" type="button" onClick={() => window.location.reload()}>
            Noch einmal versuchen
          </button>
        </div>
      </main>
    )
  if (link.kind === "void")
    return (
      <main className="mat mat-login">
        <div className="card login" role="alert">
          <h1 className="card-t">Dieser Link gilt nicht mehr</h1>
          <p className="card-lead">Er geht nur einmal und nur eine Zeit lang. Hast du dein Passwort damit schon festgelegt, melde dich einfach an. Sonst bitte um einen neuen.</p>
          <p className="card-lead">Hast du ihn noch nie benutzt, obwohl er noch gelten müsste? Dann sag gleich Bescheid, von wem du ihn hast. Vielleicht war jemand anderes damit hier.</p>
          <a className="login-x" href="#/">
            Zur Anmeldung
          </a>
        </div>
      </main>
    )
  const called = link.name === null ? "" : `, ${People.called(link.name)}`
  return (
    <main className="mat mat-login">
      <form className="card login" onSubmit={submit}>
        <h1 className="card-t">{kind === "welcome" ? `Willkommen${called}` : `Neues Passwort${called === "" ? "" : ` für ${link.name}`}`}</h1>
        <p className="card-lead">
          {kind === "welcome" ? `Hier bearbeitest du die Website „${siteName}“. Leg dafür ein Passwort fest.` : "Leg ein neues Passwort fest. Danach bist du auf allen anderen Geräten abgemeldet."}
        </p>
        {kind === "welcome" && <NameField name={link.name} />}
        <label className="fld">
          <span className="fld-l">Damit meldest du dich an</span>
          <input className="in" name="email" type="email" autoComplete="username" readOnly value={link.email} />
        </label>
        <label className="fld">
          <span className="fld-l">Neues Passwort, mindestens 12 Zeichen</span>
          <input className="in" name="password" type={shown ? "text" : "password"} autoComplete="new-password" autoCapitalize="none" spellCheck={false} minLength={12} required />
        </label>
        <label className="show">
          <input type="checkbox" checked={shown} onChange={(event) => setShown(event.currentTarget.checked)} />
          Passwort anzeigen
        </label>
        <Problem problem={problem} />
        <Press className="btn-pri" type="submit" running={busy}>
          Passwort speichern
        </Press>
      </form>
    </main>
  )
}
