import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { type FormEvent, type ReactNode, useContext, useEffect, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { type Handed, HandOver } from "./Blatt.tsx"
import { Icon } from "./Icon.tsx"
import { Panel } from "./Panel.ts"
import { People } from "./People.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"
import { Proof } from "./Proof.tsx"
import { Modal } from "./RichTextInput.tsx"
import { Typed } from "./Typed.ts"

// The Team screen, an admin's: who edits the Site, who hasn't come in yet, inviting someone, and helping whoever cannot get in.

/** What the open dialog asks before it happens, or the sheet that came of it. */
type Asked =
  | { readonly kind: "password" | "phone" | "end" | "role"; readonly account: Api.AccountEntry }
  | { readonly kind: "sheet"; readonly handed: Handed }
  /** Closed before it was printed or its link copied. It shows no second time. */
  | { readonly kind: "unused"; readonly handed: Handed }

const day = (iso: string) => new Date(iso).toLocaleDateString("de-DE", { day: "numeric", month: "long", year: "numeric" })
const until = new Intl.DateTimeFormat("de-DE", { weekday: "long", day: "numeric", month: "long" })

/** What a sheet for this account is for: it follows from how the account stands. */
const reasonOf = (account: Api.AccountEntry): Handed["reason"] => (account.status === "active" ? "password" : account.recovered === undefined ? "invite" : "phone")

const waitsFor = { invite: "Eingeladen, war noch nicht hier.", password: "Ein neues Passwort wartet.", phone: "Wartet auf ein neues Passwort." } as const satisfies Record<Handed["reason"], string>

export function Accounts({ session, areas, siteName }: { readonly session: Api.Session; /** The Site's Areas, by name. */ readonly areas: ReadonlyArray<string>; readonly siteName: string }) {
  const registry = useContext(RegistryContext)
  const [accounts, setAccounts] = useState<ReadonlyArray<Api.AccountEntry> | null>(null)
  const [asked, setAsked] = useState<Asked | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  // The invitation comes back with what was typed after a session that ran out.
  const [inviting, setInviting] = Typed.useTyped("einladung offen", false)
  const [name, setName] = Typed.useTyped("einladung name", "")
  const [email, setEmail] = Typed.useTyped("einladung email", "")
  // The least that anyone may do comes first, so that nobody gets more by a press too few.
  const least = areas.length === 0 ? "editor" : "areas"
  const [role, setRole] = Typed.useTyped<Api.Role>("einladung rolle", least)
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
  const isUsed = useRef(false)
  const close = () => {
    setProblem(null)
    setAsked((now) => (now?.kind === "sheet" && !isUsed.current ? { kind: "unused", handed: now.handed } : null))
  }
  const hand =
    (reason: Handed["reason"]) =>
    ({ account, link }: Api.AccountWithLink) => {
      replace(account)
      isUsed.current = false
      setAsked({ kind: "sheet", handed: { reason, account, link } })
    }

  const invite = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    void run(Api.createAccount({ csrf, name, email, role }), (made) => {
      setInviting(false)
      setName("")
      setEmail("")
      setRole(least)
      hand("invite")(made)
    })
  }
  const newLink = (account: Api.AccountEntry) => run(Api.newLink({ csrf, account: account.id }), hand(reasonOf(account)))
  const setDisabled = (account: string, disabled: boolean) =>
    run(Api.setDisabled({ csrf, account, disabled }), (entry) => {
      replace(entry)
      setAsked(null)
    })

  const button = (label: string, onPress: () => unknown) => (
    <Press className="btn-sm" disabled={busy} onPress={onPress}>
      {label}
    </Press>
  )
  /** The sheet someone still holds: what it is for, until when it is valid, and what can be done about it. */
  const sheetOf = (account: Api.AccountEntry): ReactNode => {
    const { linkExpiresAt: end } = account
    if (account.status === "disabled" || (account.status === "active" && end === null)) return null
    const open = end !== null && new Date(end).getTime() > Date.now()
    return (
      <span className="acc-sheet">
        <Icon name="clock" />
        <span>
          {waitsFor[reasonOf(account)]} {end === null ? "Es gibt kein gültiges Blatt." : open ? `Das Blatt gilt bis ${until.format(new Date(end))}.` : `Das Blatt ist am ${until.format(new Date(end))} abgelaufen.`}
        </span>
        <span className="acc-acts">
          {button(open ? "Durch ein neues ersetzen" : "Neues Blatt", () => newLink(account))}
          {account.status === "active" && button(open ? "Ungültig machen" : "Nicht mehr nötig", () => run(Api.endLink({ csrf, account: account.id }), replace))}
        </span>
      </span>
    )
  }
  const line = (account: Api.AccountEntry, acts: ReactNode) => (
    <li className="acc" key={account.id}>
      <span className="who" aria-hidden="true">
        {People.initials(account.displayName)}
      </span>
      <span className="row-t">
        <span className="row-n">{account.name ?? account.email}</span>
        <small>
          {account.name !== null && `${account.email} · `}
          {account.status === "disabled" ? (account.wasIn ? "Kommt nicht mehr hinein" : "Einladung zurückgezogen, war nie hier") : `Darf ${lowered(People.may(account.role, areas))}`}
        </small>
        {account.enrolling && <small>Hat ein Passwort, muss aber den letzten Schritt der Anmeldung noch machen</small>}
        {account.recovered !== undefined && (
          <small>
            Nach verlorenem Handy zurückgesetzt von {account.recovered.by} am {day(account.recovered.at)}
          </small>
        )}
      </span>
      <span className="acc-acts">{acts}</span>
      {sheetOf(account)}
    </li>
  )

  const working = (accounts ?? []).filter((account) => account.status !== "disabled")
  const ended = (accounts ?? []).filter((account) => account.status === "disabled")
  const actsOf = (account: Api.AccountEntry): ReactNode => {
    if (account.id === session.account.id) return <a href="#/zugang">Das bist du</a>
    const rights = button("Rechte ändern", () => ask({ kind: "role", account }))
    if (account.status === "invited")
      return (
        <>
          {rights}
          {button(reasonOf(account) === "invite" ? "Einladung zurückziehen" : "Zugang beenden", () => ask({ kind: "end", account }))}
        </>
      )
    return (
      <>
        {rights}
        {account.linkExpiresAt === null && button("Passwort zurücksetzen", () => ask({ kind: "password", account }))}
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
          <h2>Ohne Zugang</h2>
          <ul className="rows" aria-label="Ohne Zugang">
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
            <Rights areas={areas} value={role} onChange={setRole} />
            <p className="hint">Du bekommst ein Blatt zum Ausdrucken mit einem QR-Code. Es gilt 30 Tage und nur einmal. Das Passwort wählt die Person selbst.</p>
            <Problem problem={problem} />
            <div className="dlg-b">
              <Press className="btn-pri" type="submit" running={busy}>
                Einladung erstellen
              </Press>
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
            areas={areas}
            siteName={siteName}
            busy={busy}
            problem={problem}
            onClose={close}
            onUse={() => void (isUsed.current = true)}
            onBack={(handed) => setAsked({ kind: "sheet", handed })}
            onPassword={newLink}
            onPhone={(account, proof) => void run(Api.recover({ csrf, account: account.id, proof }), hand("phone"))}
            onRole={(account, next) =>
              void run(Api.changeRole({ csrf, account: account.id, role: next }), (entry) => {
                replace(entry)
                setAsked(null)
                // What they had begun elsewhere is on the start page for the others.
                void Panel.refreshPages(registry)
              })
            }
            onEnd={(account) => setDisabled(account.id, true)}
          />
        </Modal>
      )}
    </section>
  )
}

/** A sentence that goes on after another word. */
const lowered = (text: string) => text.slice(0, 1).toLowerCase() + text.slice(1)

/** What someone may do, the least first. A Site without Areas has nothing less than all of it. */
function Rights(props: { readonly areas: ReadonlyArray<string>; readonly value: Api.Role; readonly onChange: (role: Api.Role) => void }) {
  const roles: ReadonlyArray<Api.Role> = props.areas.length === 0 && props.value !== "areas" ? ["editor", "admin"] : ["areas", "editor", "admin"]
  return (
    <fieldset className="may">
      <legend className="fld-l">Darf</legend>
      {roles.map((each) => (
        <label key={each}>
          <input type="radio" name="role" value={each} aria-labelledby={`may-${each}`} aria-describedby={`means-${each}`} checked={props.value === each} onChange={() => props.onChange(each)} />
          <span>
            <span id={`may-${each}`}>{People.may(each, props.areas)}</span>
            <small id={`means-${each}`}>{People.means[each]}</small>
          </span>
        </label>
      ))}
    </fieldset>
  )
}

/** Another choice for someone who is on the team already, with what comes of what they have begun. */
function ChangeRights(props: {
  readonly account: Api.AccountEntry
  readonly areas: ReadonlyArray<string>
  readonly busy: boolean
  readonly problem: string | null
  readonly onChange: (role: Api.Role) => void
  readonly onClose: () => void
}) {
  const { account } = props
  const [role, setRole] = useState(account.role)
  const name = People.called(account.displayName)
  return (
    <form
      onSubmit={(event) => {
        event.preventDefault()
        if (role === account.role) props.onClose()
        else props.onChange(role)
      }}
    >
      <Rights areas={props.areas} value={role} onChange={setRole} />
      {role === "areas" && account.role !== "areas" && <p className="hint">Was {name} auf anderen Seiten angefangen hat, bleibt liegen. Du findest es auf „Start“ und kannst es übernehmen.</p>}
      {role === "admin" && account.role !== "admin" && account.status === "active" && <p className="hint">{name} meldet sich danach neu an und richtet dabei das Handy oder das Gerät ein.</p>}
      <Problem problem={props.problem} />
      <div className="dlg-b">
        <Press className="btn-pri" type="submit" running={props.busy}>
          Speichern
        </Press>
        <button className="btn-sm" type="button" onClick={props.onClose}>
          Abbrechen
        </button>
      </div>
    </form>
  )
}

/** Whether the person has never been in, so that there is only an invitation to take back. */
const invited = (account: Api.AccountEntry) => account.status === "invited" && reasonOf(account) === "invite"

const titleOf = (asked: Asked): string => {
  switch (asked.kind) {
    case "password":
      return `Passwort von ${asked.account.displayName} zurücksetzen?`
    case "phone":
      return `Hat ${asked.account.displayName} das Handy verloren?`
    case "role":
      return `Was darf ${asked.account.displayName}?`
    case "end":
      return invited(asked.account) ? `Einladung von ${asked.account.displayName} zurückziehen?` : `Zugang von ${asked.account.displayName} beenden?`
    case "sheet":
      return `Das Blatt für ${asked.handed.account.displayName}`
    case "unused":
      return "Noch nicht gedruckt und kein Link kopiert"
  }
}

/** What will happen, said before it does. */
function Question(props: {
  readonly asked: Asked
  readonly areas: ReadonlyArray<string>
  readonly siteName: string
  readonly busy: boolean
  readonly problem: string | null
  readonly onClose: () => void
  readonly onUse: () => void
  readonly onBack: (handed: Handed) => void
  readonly onPassword: (account: Api.AccountEntry) => unknown
  readonly onPhone: (account: Api.AccountEntry, proof: Api.Proof) => void
  readonly onRole: (account: Api.AccountEntry, role: Api.Role) => void
  readonly onEnd: (account: Api.AccountEntry) => unknown
}) {
  const { asked, busy, problem, onClose } = props
  if (asked.kind === "sheet") return <HandOver handed={asked.handed} siteName={props.siteName} onUse={props.onUse} onDone={onClose} />
  if (asked.kind === "unused")
    return (
      <>
        <p className="rg-p">Ohne das Blatt oder den Link kommt {People.called(asked.handed.account.displayName)} nicht hinein, und beides siehst du nur jetzt.</p>
        <div className="dlg-b">
          <button className="btn-pri" type="button" onClick={() => props.onBack(asked.handed)}>
            Zurück zum Blatt
          </button>
          <button className="btn-sm" type="button" onClick={onClose}>
            Trotzdem schließen
          </button>
        </div>
      </>
    )
  const { account } = asked
  const name = People.called(account.displayName)
  if (asked.kind === "role") return <ChangeRights account={account} areas={props.areas} busy={busy} problem={problem} onChange={(role) => props.onRole(account, role)} onClose={onClose} />
  if (asked.kind === "phone")
    return (
      <Proof label="Handy verloren" confirm="Sofort zurücksetzen" busy={busy} problem={problem} onProof={(proof) => props.onPhone(account, proof)} onCancel={onClose}>
        <p className="rg-p">
          {name} wird sofort überall abgemeldet. Das alte Passwort, das Handy und die App öffnen den Zugang nicht mehr. Du bekommst ein Blatt zum Ausdrucken, mit dem {name} wieder hineinkommt. Es gilt 3 Tage und nur einmal.
        </p>
        <p className="rg-p">Gib das Blatt {name} am besten persönlich. Bestätige vorher, dass du es bist.</p>
      </Proof>
    )
  const confirm = (label: string, onPress: () => unknown) => (
    <>
      <Problem problem={problem} />
      <div className="dlg-b">
        <Press className="btn-pri" disabled={busy} onPress={onPress}>
          {label}
        </Press>
        <button className="btn-sm" type="button" onClick={onClose}>
          Abbrechen
        </button>
      </div>
    </>
  )
  return asked.kind === "password" ? (
    <>
      <p className="rg-p">
        Du bekommst ein Blatt zum Ausdrucken, mit dem {name} ein neues Passwort festlegt. Es gilt 14 Tage und nur einmal. Bis dahin gilt das alte Passwort weiter. Mit dem neuen wird {name} auf allen anderen Geräten abgemeldet.
      </p>
      {confirm("Blatt erstellen", () => props.onPassword(account))}
    </>
  ) : invited(account) ? (
    <>
      <p className="rg-p">Das Blatt gilt dann nicht mehr, und {name} kommt nicht hinein. Du kannst {name} jederzeit wieder zulassen.</p>
      {confirm("Einladung zurückziehen", () => props.onEnd(account))}
    </>
  ) : (
    <>
      <p className="rg-p">{name} wird sofort überall abgemeldet und kommt nicht mehr hinein, auch nicht mit einem verbundenen KI-Assistenten.</p>
      <p className="rg-p">Alles, was {name} gemacht hat, bleibt: Seiten, Fotos, geplante Änderungen und der Name im Verlauf. Du kannst {name} jederzeit wieder zulassen.</p>
      {confirm("Zugang beenden", () => props.onEnd(account))}
    </>
  )
}
