import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { type FormEvent, type ReactNode, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { type Handed, HandOver } from "./Blatt.tsx"
import { Icon } from "./Icon.tsx"
import { Panel } from "./Panel.ts"
import { People } from "./People.ts"
import { Problem } from "./Problem.tsx"
import { Proof } from "./Proof.tsx"
import { Modal } from "./RichTextInput.tsx"
import { Typed } from "./Typed.ts"

// The Team screen, an admin's: who edits the Site, inviting someone, and helping whoever cannot get in.

/** What the open dialog asks before it happens, or the sheet that came of it. */
type Asked =
  | { readonly kind: "password" | "phone" | "end"; readonly account: Api.AccountEntry }
  | { readonly kind: "sheet"; readonly handed: Handed }

const day = (iso: string) => new Date(iso).toLocaleDateString("de-DE", { day: "numeric", month: "long", year: "numeric" })

export function Accounts({ session, siteName }: { readonly session: Api.Session; readonly siteName: string }) {
  const registry = useContext(RegistryContext)
  const [accounts, setAccounts] = useState<ReadonlyArray<Api.AccountEntry> | null>(null)
  const [asked, setAsked] = useState<Asked | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  // The invitation comes back with what was typed after a session that ran out.
  const [inviting, setInviting] = Typed.useTyped("einladung offen", false)
  const [name, setName] = Typed.useTyped("einladung name", "")
  const [email, setEmail] = Typed.useTyped("einladung email", "")
  const [role, setRole] = Typed.useTyped<Api.AccountEntry["role"]>("einladung rolle", "editor")
  const { csrf } = session

  const run = async <A,>(effect: Effect.Effect<A, Attempt.Failure>, then: (value: A) => void) => {
    setBusy(true)
    setProblem(null)
    await Attempt.run(effect, then, (shown) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown)))
    setBusy(false)
  }
  // The list loads once, when the screen opens; each change answers with the account as it is now.
  useEffect(() => void run(Api.accounts, setAccounts), [])

  const replace = (entry: Api.AccountEntry) =>
    setAccounts((list) => [...(list ?? []).filter((account) => account.id !== entry.id), entry].toSorted((a, b) => a.id.localeCompare(b.id)))
  const ask = (next: Asked) => {
    setProblem(null)
    setAsked(next)
  }
  const close = () => {
    setProblem(null)
    setAsked(null)
  }
  const hand =
    (reason: Handed["reason"]) =>
    ({ account, link }: Api.AccountWithLink) => {
      replace(account)
      setAsked({ kind: "sheet", handed: { reason, account, link } })
    }

  const invite = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    void run(Api.createAccount({ csrf, name, email, role }), (made) => {
      setInviting(false)
      setName("")
      setEmail("")
      setRole("editor")
      hand("invite")(made)
    })
  }
  const newLink = (reason: Handed["reason"], account: string) => void run(Api.newLink({ csrf, account }), hand(reason))
  const setDisabled = (account: string, disabled: boolean) =>
    void run(Api.setDisabled({ csrf, account, disabled }), (entry) => {
      replace(entry)
      setAsked(null)
    })

  const button = (label: string, onClick: () => void) => (
    <button className="btn-sm" type="button" disabled={busy} onClick={onClick}>
      {label}
    </button>
  )
  const line = (account: Api.AccountEntry, acts: ReactNode) => (
    <li className="acc" key={account.id}>
      <span className="who" aria-hidden="true">
        {People.initials(account.displayName)}
      </span>
      <span className="row-t">
        <span className="row-n">{account.name ?? account.email}</span>
        <small>
          {account.name !== null && `${account.email} · `}
          {account.status === "disabled" ? "Kommt nicht mehr hinein" : `Darf ${People.may[account.role]}`}
        </small>
        {account.status === "invited" && <small>{account.recovered === undefined ? "Eingeladen, war noch nicht hier" : "Wartet auf ein neues Passwort"}</small>}
        {account.recovered !== undefined && (
          <small>
            Nach verlorenem Handy zurückgesetzt von {account.recovered.by} am {day(account.recovered.at)}
          </small>
        )}
      </span>
      <span className="acc-acts">{acts}</span>
    </li>
  )

  const working = (accounts ?? []).filter((account) => account.status !== "disabled")
  const ended = (accounts ?? []).filter((account) => account.status === "disabled")
  const actsOf = (account: Api.AccountEntry): ReactNode => {
    if (account.id === session.account.id) return <a href="#/zugang">Das bist du</a>
    if (account.status === "invited")
      return (
        <>
          {button("Neues Blatt", () => newLink(account.recovered === undefined ? "invite" : "phone", account.id))}
          {button("Zugang beenden", () => ask({ kind: "end", account }))}
        </>
      )
    return (
      <>
        {button("Passwort zurücksetzen", () => ask({ kind: "password", account }))}
        {button("Handy verloren", () => ask({ kind: "phone", account }))}
        {button("Zugang beenden", () => ask({ kind: "end", account }))}
      </>
    )
  }

  return (
    <section className="screen" aria-labelledby="team-h">
      <header className="screen-h">
        <h1 id="team-h">Team</h1>
        <button
          className="btn-pri btn-ico"
          type="button"
          onClick={() => {
            setProblem(null)
            setInviting(true)
          }}
        >
          <Icon name="plus" />
          Jemanden einladen
        </button>
      </header>
      {asked === null && !inviting && <Problem problem={problem} />}
      {accounts === null ? (
        problem === null && (
          <p className="mat-empty" aria-busy="true">
            Das Team wird geladen …
          </p>
        )
      ) : (
        <ul className="rows" aria-label="Team">
          {working.map((account) => line(account, actsOf(account)))}
        </ul>
      )}
      {ended.length > 0 && (
        <>
          <h2>Nicht mehr dabei</h2>
          <ul className="rows" aria-label="Nicht mehr dabei">
            {ended.map((account) => line(account, button("Wieder zulassen", () => setDisabled(account.id, false))))}
          </ul>
        </>
      )}

      {inviting && (
        <Modal title="Jemanden einladen" onClose={() => setInviting(false)}>
          <form onSubmit={invite}>
            <label className="fld">
              <span className="fld-l">Name</span>
              <input className="in" autoComplete="off" maxLength={80} pattern=".*\S.*" required autoFocus value={name} onChange={(event) => setName(event.currentTarget.value)} />
            </label>
            <label className="fld">
              <span className="fld-l">E-Mail-Adresse, mit der sich die Person anmeldet</span>
              <input className="in" type="email" autoComplete="off" required value={email} onChange={(event) => setEmail(event.currentTarget.value)} />
            </label>
            <fieldset className="may">
              <legend className="fld-l">Darf</legend>
              {(["editor", "admin"] as const).map((each) => (
                <label key={each}>
                  <input type="radio" name="role" value={each} checked={role === each} onChange={() => setRole(each)} />
                  {People.may[each]}
                </label>
              ))}
            </fieldset>
            <p className="hint">Du bekommst ein Blatt zum Ausdrucken mit einem QR-Code, der einmal gilt. Das Passwort wählt die Person selbst.</p>
            <Problem problem={problem} />
            <div className="dlg-b">
              <button className="btn-pri" type="submit" disabled={busy}>
                Einladung erstellen
              </button>
              <button className="btn-sm" type="button" onClick={() => setInviting(false)}>
                Abbrechen
              </button>
            </div>
          </form>
        </Modal>
      )}
      {asked !== null && (
        <Modal key={asked.kind} title={titleOf(asked)} onClose={close}>
          <Question
            asked={asked}
            siteName={siteName}
            busy={busy}
            problem={problem}
            onClose={close}
            onPassword={(account) => newLink("password", account.id)}
            onPhone={(account, proof) => void run(Api.recover({ csrf, account: account.id, proof }), hand("phone"))}
            onEnd={(account) => setDisabled(account.id, true)}
          />
        </Modal>
      )}
    </section>
  )
}

const titleOf = (asked: Asked): string => {
  switch (asked.kind) {
    case "password":
      return `Passwort von ${asked.account.displayName} zurücksetzen?`
    case "phone":
      return `Hat ${asked.account.displayName} das Handy verloren?`
    case "end":
      return `Zugang von ${asked.account.displayName} beenden?`
    case "sheet":
      return `Das Blatt für ${asked.handed.account.displayName}`
  }
}

/** What will happen, said before it does. */
function Question(props: {
  readonly asked: Asked
  readonly siteName: string
  readonly busy: boolean
  readonly problem: string | null
  readonly onClose: () => void
  readonly onPassword: (account: Api.AccountEntry) => void
  readonly onPhone: (account: Api.AccountEntry, proof: Api.Proof) => void
  readonly onEnd: (account: Api.AccountEntry) => void
}) {
  const { asked, busy, problem, onClose } = props
  if (asked.kind === "sheet") return <HandOver handed={asked.handed} siteName={props.siteName} onDone={onClose} />
  const { account } = asked
  const name = People.called(account.displayName)
  if (asked.kind === "phone")
    return (
      <Proof label="Handy verloren" confirm="Sofort zurücksetzen" busy={busy} problem={problem} onProof={(proof) => props.onPhone(account, proof)} onCancel={onClose}>
        <p className="rg-p">
          {name} wird sofort überall abgemeldet. Das alte Passwort, das Handy und die App öffnen den Zugang nicht mehr. Du bekommst ein Blatt, mit dem {name} wieder hineinkommt.
        </p>
        <p className="rg-p">Gib das Blatt {name} am besten persönlich. Bestätige vorher, dass du es bist.</p>
      </Proof>
    )
  const confirm = (label: string, onClick: () => void) => (
    <>
      <Problem problem={problem} />
      <div className="dlg-b">
        <button className="btn-pri" type="button" disabled={busy} onClick={onClick}>
          {label}
        </button>
        <button className="btn-sm" type="button" onClick={onClose}>
          Abbrechen
        </button>
      </div>
    </>
  )
  return asked.kind === "password" ? (
    <>
      <p className="rg-p">
        Du bekommst ein Blatt, mit dem {name} ein neues Passwort festlegt. Bis dahin gilt das alte weiter. Mit dem neuen wird {name} auf allen anderen Geräten abgemeldet.
      </p>
      {confirm("Blatt erstellen", () => props.onPassword(account))}
    </>
  ) : (
    <>
      <p className="rg-p">{name} wird sofort überall abgemeldet und kommt nicht mehr hinein, auch nicht mit einem verbundenen KI-Assistenten.</p>
      <p className="rg-p">Alles, was {name} gemacht hat, bleibt: Seiten, Fotos, geplante Änderungen und der Name im Verlauf. Du kannst {name} jederzeit wieder zulassen.</p>
      {confirm("Zugang beenden", () => props.onEnd(account))}
    </>
  )
}
