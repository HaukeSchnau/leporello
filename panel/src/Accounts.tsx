import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type FormEvent, useCallback, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Panel } from "./Panel.ts"
import { Route } from "./Route.ts"
import { Typed } from "./Typed.ts"

const roleLabel = { admin: "Admin", editor: "Redaktion" } as const
const statusLabel = { invited: "Eingeladen", active: "Aktiv", disabled: "Gesperrt" } as const

interface Handed {
  readonly email: string
  readonly url: string
}

/** The admin's Konten screen: who may use the panel, new editors, and disabling an account. */
export function Accounts({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [accounts, setAccounts] = useState<ReadonlyArray<Api.AccountEntry> | null>(null)
  const [handed, setHanded] = useState<Handed | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [email, setEmail] = Typed.useTyped("konten email", "")
  const [role, setRole] = Typed.useTyped<Api.AccountEntry["role"]>("konten rolle", "editor")
  const { csrf } = session

  const run = useCallback(
    async <A,>(effect: Effect.Effect<A, Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline>, then: (value: A) => void) => {
      setBusy(true)
      const result = await Effect.runPromise(Effect.result(effect))
      setBusy(false)
      if (Result.isSuccess(result)) {
        setProblem(null)
        return then(result.success)
      }
      switch (result.failure._tag) {
        case "Api.Unauthorized":
          return Panel.signedOut(registry, result.failure)
        case "Api.Refused":
          return setProblem(result.failure.message)
        case "Api.Invalid":
        case "Api.Stale":
        case "Api.Conflicted":
        case "Api.Offline":
          return setProblem("Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal.")
      }
    },
    [registry],
  )

  useEffect(() => {
    void run(Api.accounts, setAccounts)
  }, [run])

  const replace = (entry: Api.AccountEntry) =>
    setAccounts((list) => {
      const others = (list ?? []).filter((account) => account.id !== entry.id)
      return [...others, entry].toSorted((a, b) => a.id.localeCompare(b.id))
    })

  const hand = ({ account, link }: Api.AccountWithLink) => {
    replace(account)
    setHanded({ email: account.email, url: Route.welcomeUrl(link.token) })
  }

  const create = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    await run(Api.createAccount({ csrf, email, role }), (made) => {
      hand(made)
      setEmail("")
      setRole("editor")
    })
  }

  return (
    <section className="card accounts" aria-labelledby="konten-h">
      <header className="card-h">
        <h1 className="card-t" id="konten-h">
          Konten
        </h1>
        <span className="card-sub">Wer das Panel benutzen darf</span>
      </header>

      {accounts === null ? (
        <p className="mat-empty" aria-busy="true">
          Die Konten werden geladen …
        </p>
      ) : (
        <ul className="acc-list">
          {accounts.map((account) => (
            <li className="acc" key={account.id}>
              <span className="acc-mail">{account.name ?? account.email}</span>
              <span className="acc-meta">
                {account.name !== null && <span>{account.email}</span>}
                {roleLabel[account.role]}
                <span className="acc-state" data-state={account.status}>
                  <i className="dot" aria-hidden="true" />
                  {statusLabel[account.status]}
                </span>
              </span>
              {account.id !== session.account.id && (
                <span className="acc-acts">
                  {account.status !== "disabled" && (
                    <button className="btn-sm" type="button" disabled={busy} onClick={() => void run(Api.newLink({ csrf, account: account.id }), hand)}>
                      Neuer Link
                    </button>
                  )}
                  <button
                    className="btn-sm"
                    type="button"
                    disabled={busy}
                    onClick={() =>
                      void run(Api.setDisabled({ csrf, account: account.id, disabled: account.status !== "disabled" }), (entry) => {
                        replace(entry)
                        // Disabling voided the account's link, so the screen stops offering it.
                        if (entry.status === "disabled") setHanded((shown) => (shown?.email === entry.email ? null : shown))
                      })
                    }
                  >
                    {account.status === "disabled" ? "Freischalten" : "Sperren"}
                  </button>
                </span>
              )}
            </li>
          ))}
        </ul>
      )}

      {handed !== null && <HandedLink handed={handed} />}

      <form className="acc-new" onSubmit={create}>
        <h2 className="card-t">Neues Konto</h2>
        <label className="fld">
          <span className="fld-l">E-Mail-Adresse</span>
          <input className="in" type="email" autoComplete="off" required value={email} onChange={(event) => setEmail(event.currentTarget.value)} />
        </label>
        <label className="fld">
          <span className="fld-l">Rolle</span>
          <select className="in" name="role" value={role} onChange={(event) => setRole(event.currentTarget.value === "admin" ? "admin" : "editor")}>
            <option value="editor">{roleLabel.editor}</option>
            <option value="admin">{roleLabel.admin}</option>
          </select>
        </label>
        <p className="card-lead">
          {role === "admin"
            ? "Ein Admin verwaltet auch Konten, Einstellungen und die Zugänge aller Assistenten. Bei der ersten Anmeldung richtet er einen zweiten Faktor ein."
            : "Das Konto darf Seiten bearbeiten und veröffentlichen, aber keine Konten oder Einstellungen verwalten. Seine eigenen Assistenten verbindet es selbst."}
        </p>
        <button className="btn-pri" type="submit" disabled={busy}>
          Konto anlegen
        </button>
      </form>

      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
    </section>
  )
}

/** The one time the admin sees a password link. Leporello sends no mail, so the admin passes it on. */
function HandedLink({ handed }: { readonly handed: Handed }) {
  const [copied, setCopied] = useState(false)
  useEffect(() => setCopied(false), [handed])

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(handed.url)
      setCopied(true)
    } catch {
      setCopied(false)
    }
  }

  return (
    <div className="acc-link" role="status">
      <label className="fld">
        <span className="fld-l">Link für {handed.email}</span>
        <input className="in" readOnly value={handed.url} onFocus={(event) => event.currentTarget.select()} />
      </label>
      <p className="card-lead">
        Gib den Link an {handed.email} weiter, zum Beispiel per Nachricht. Damit legt {handed.email} ein eigenes Passwort fest. Der Link gilt drei Tage und nur einmal.
      </p>
      <button className="btn-sm" type="button" onClick={() => void copy()}>
        {copied ? "Kopiert" : "Link kopieren"}
      </button>
    </div>
  )
}
