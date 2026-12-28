import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { type FormEvent, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Problem } from "./Problem.tsx"
import { Proof } from "./Proof.tsx"
import { Typed } from "./Typed.ts"

// The Assistenten screen: the Assistant tokens of whoever is logged in, made by hand or by a
// connection from Claude or ChatGPT, and for an admin everyone else's. The panel calls a token a
// "Zugang", since a client has no use for the word token.

const kindLabel = { connection: "Verbindung", personal: "Eigener Zugang" } as const
const stateLabel = { active: "Aktiv", blocked: "Gesperrt", expired: "Abgelaufen", revoked: "Beendet" } as const

/** An account's tokens. The own account comes first. */
interface Owned {
  readonly account: string
  readonly owner: string
  readonly tokens: ReadonlyArray<Api.AssistantToken>
}

const time = new Intl.DateTimeFormat("de-DE", { dateStyle: "long", timeStyle: "short" })
const date = new Intl.DateTimeFormat("de-DE", { dateStyle: "long" })
const usedAt = (token: Api.AssistantToken) => (token.lastUsedAt === null ? "Noch nie benutzt" : `Zuletzt benutzt am ${time.format(new Date(token.lastUsedAt))}`)

const load = (session: Api.Session): Effect.Effect<ReadonlyArray<Owned>, Attempt.Failure> => {
  const own = session.account
  const others =
    session.account.role === "admin"
      ? Api.accounts.pipe(Effect.map((accounts) => accounts.filter((account) => account.id !== own.id && account.status !== "invited")))
      : Effect.succeed([])
  return others.pipe(
    Effect.flatMap((accounts) =>
      Effect.forEach([own, ...accounts], ({ id, name, email }) => Api.assistantTokens(id).pipe(Effect.map((tokens) => ({ account: id, owner: name ?? email, tokens }))), { concurrency: 4 }),
    ),
  )
}

export function Assistenten({ session }: { readonly session: Api.Session }) {
  const registry = useContext(RegistryContext)
  const [owned, setOwned] = useState<ReadonlyArray<Owned> | null>(null)
  const [created, setCreated] = useState<Api.NewAssistantToken | null>(null)
  /** The token whose switch waits for the person to confirm. */
  const [confirming, setConfirming] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [name, setName] = Typed.useTyped("assistenten name", "")
  const { csrf } = session

  const run = async <A,>(effect: Effect.Effect<A, Attempt.Failure>, then: (value: A) => void) => {
    setBusy(true)
    await Attempt.run(
      effect,
      (value) => {
        setProblem(null)
        then(value)
      },
      (shown) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown)),
    )
    setBusy(false)
  }

  // The list loads once, when the screen opens; each change answers with the token as it is now.
  useEffect(() => void run(load(session), setOwned), [])

  const replace = (account: string, token: Api.AssistantToken) =>
    setOwned((all) =>
      (all ?? []).map((owner) =>
        owner.account !== account
          ? owner
          : { ...owner, tokens: owner.tokens.some(({ id }) => id === token.id) ? owner.tokens.map((now) => (now.id === token.id ? token : now)) : [...owner.tokens, token] },
      ),
    )

  const create = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    await run(Api.createAssistantToken({ csrf, account: session.account.id, name }), (made) => {
      setDone(null)
      setCreated(made)
      replace(session.account.id, made.token)
      setName("")
    })
  }

  const switchPublish = (account: string, id: string, change: Api.PublishSwitch) =>
    run(Api.switchPublish({ csrf, account, id, change }), (token) => {
      setConfirming(null)
      setDone(token.publish ? `„${token.name}“ darf jetzt veröffentlichen.` : `„${token.name}“ darf nur noch vorschlagen.`)
      replace(account, token)
    })

  const revoke = (account: string, id: string) =>
    run(Api.revokeAssistantToken({ csrf, account, id }), (token) => {
      setConfirming((now) => (now === id ? null : now))
      setCreated((now) => (now?.token.id === id ? null : now))
      setDone(`„${token.name}“ kommt nicht mehr an die Website.`)
      replace(account, token)
    })

  const list = ({ account, owner, tokens }: Owned) => {
    const mine = account === session.account.id
    return (
      <ul className="ast-list" aria-label={mine ? "Deine Zugänge" : `Zugänge von ${owner}`}>
        {tokens
          .filter((token) => token.state !== "revoked")
          .map((token) => (
            <li className="ast" key={token.id}>
              <Entry token={token} />
              <div className="ast-acts">
                {token.state !== "expired" && (
                  <label className="tgl">
                    <input
                      type="checkbox"
                      role="switch"
                      aria-label={`${token.name} darf veröffentlichen`}
                      checked={token.publish}
                      // Only the person a token publishes for allows that; an admin can take it away.
                      disabled={busy || (!mine && !token.publish)}
                      onChange={() => {
                        setDone(null)
                        setProblem(null)
                        if (token.publish) void switchPublish(account, token.id, { publish: false })
                        else setConfirming(token.id)
                      }}
                    />
                    <span className="ast-sw">Darf veröffentlichen</span>
                  </label>
                )}
                <Press className="btn-sm" disabled={busy} aria-label={`${token.name} beenden`} onPress={() => revoke(account, token.id)}>
                  Zugang beenden
                </Press>
              </div>
              {confirming === token.id && (
                <Proof
                  label="Veröffentlichen erlauben"
                  confirm="Veröffentlichen erlauben"
                  busy={busy}
                  problem={problem}
                  onProof={(proof) => void switchPublish(account, token.id, { publish: true, ...proof })}
                  onCancel={() => {
                    setProblem(null)
                    setConfirming(null)
                  }}
                >
                  <p className="card-lead">„{token.name}“ kann dann eigene Vorschläge ohne dich online stellen. Bestätige, dass du es bist.</p>
                </Proof>
              )}
            </li>
          ))}
      </ul>
    )
  }

  const own = owned?.[0]
  const others = (owned ?? []).slice(1).filter(({ tokens }) => tokens.some((token) => token.state !== "revoked"))
  const revoked = (owned ?? []).flatMap(({ account, owner, tokens }) =>
    tokens.filter((token) => token.state === "revoked").map((token) => ({ token, owner: account === session.account.id ? null : owner })),
  )

  return (
    <section className="card" aria-labelledby="assistenten-h">
      <header className="card-h">
        <h1 className="card-t" id="assistenten-h">
          KI-Assistenten
        </h1>
        <span className="card-sub">Programme wie ChatGPT und Claude, die dir beim Schreiben helfen</span>
      </header>
      <p className="card-lead">Die Website kannst du ohne sie pflegen. Benutzt du schon eines, kann es dir hier Änderungen vorschlagen.</p>
      <p className="card-lead">
        Verbinde Claude oder ChatGPT mit der Adresse <code className="ast-code">{`${window.location.origin}/mcp`}</code>. Ein Assistent schlägt Änderungen vor. Veröffentlichen
        darf er erst, wenn du es ihm erlaubst.
      </p>

      {done !== null && (
        <p className="ast-done" role="status">
          {done}
        </p>
      )}
      {confirming === null && <Problem problem={problem} />}

      {own === undefined ? (
        problem === null && (
          <p className="mat-empty" aria-busy="true">
            Die Zugänge werden geladen …
          </p>
        )
      ) : own.tokens.some((token) => token.state !== "revoked") ? (
        list(own)
      ) : (
        <p className="ast-none">Du hast noch keinen Assistenten verbunden.</p>
      )}

      {created !== null && <Secret key={created.token.id} created={created} />}

      <form className="acc-new" onSubmit={create}>
        <h2 className="card-t">Zugang von Hand anlegen</h2>
        <p className="card-lead">Für Programme, die sich nicht selbst verbinden, zum Beispiel Claude Code oder ein Skript.</p>
        <label className="fld">
          <span className="fld-l">Name, zum Beispiel „Claude auf dem Laptop“</span>
          <input className="in" autoComplete="off" maxLength={80} pattern=".*\S.*" required value={name} onChange={(event) => setName(event.currentTarget.value)} />
        </label>
        <Press className="btn-pri" type="submit" running={busy} disabled={own === undefined}>
          Zugang anlegen
        </Press>
      </form>

      {others.length > 0 && (
        <div className="ast-others">
          <h2 className="card-t">Zugänge der anderen</h2>
          <p className="card-lead">Du kannst ihren Zugang beenden und ihnen das Veröffentlichen nehmen. Erlauben kann es nur die Person selbst.</p>
          {others.map((owner) => (
            <div key={owner.account}>
              <h3 className="ast-owner">{owner.owner}</h3>
              {list(owner)}
            </div>
          ))}
        </div>
      )}

      {revoked.length > 0 && (
        <details className="ast-gone">
          <summary>Beendete Zugänge ({revoked.length})</summary>
          <ul className="ast-list" aria-label="Beendete Zugänge">
            {revoked.map(({ token, owner }) => (
              <li className="ast" key={token.id}>
                <Entry token={token} owner={owner} />
              </li>
            ))}
          </ul>
        </details>
      )}
    </section>
  )
}

/** What a token is, what state it is in and when it was used. */
function Entry({ token, owner = null }: { readonly token: Api.AssistantToken; readonly owner?: string | null }) {
  return (
    <div className="ast-about">
      <span className="ast-name">{token.name}</span>
      <span className="acc-meta">
        {kindLabel[token.kind]}
        <span className="ast-state" data-state={token.state}>
          <i className="dot" aria-hidden="true" />
          {stateLabel[token.state]}
        </span>
      </span>
      <span className="ast-facts">
        {owner !== null && <>{owner} · </>}
        {usedAt(token)} · {token.kind === "connection" ? "Verbunden" : "Angelegt"} am {date.format(new Date(token.createdAt))}
        {token.revokedAt !== null && ` · Beendet am ${date.format(new Date(token.revokedAt))}`}
        {token.expiresAt !== null && (token.state === "active" || token.state === "blocked") && ` · Läuft ohne Nutzung am ${date.format(new Date(token.expiresAt))} ab`}
      </span>
      {token.state === "blocked" && <span className="ast-facts">Die Person kommt gerade nicht hinein. Lässt du sie wieder zu, gilt auch dieser Zugang wieder.</span>}
      {token.state === "expired" && <span className="ast-facts">Der Assistent war zu lange nicht da, oder das Passwort hat sich geändert. Verbinde ihn neu.</span>}
    </div>
  )
}

/** The one time a new token's secret is on the screen. */
function Secret({ created }: { readonly created: Api.NewAssistantToken }) {
  const [copied, setCopied] = useState(false)
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(created.secret)
      setCopied(true)
    } catch {
      setCopied(false)
    }
  }
  return (
    <div className="acc-link" role="status">
      <label className="fld">
        <span className="fld-l">Schlüssel für „{created.token.name}“</span>
        <input className="in" readOnly value={created.secret} onFocus={(event) => event.currentTarget.select()} />
      </label>
      <p className="card-lead">Du siehst den Schlüssel nur jetzt. Trag ihn im Programm als Bearer-Token ein und gib ihn niemandem weiter.</p>
      <button className="btn-sm" type="button" onClick={() => void copy()}>
        {copied ? "Schlüssel kopiert" : "Schlüssel kopieren"}
      </button>
    </div>
  )
}
