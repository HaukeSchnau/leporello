import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import { type FormEvent, useContext, useEffect, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Panel } from "./Panel.ts"
import { Passkey } from "./Passkey.ts"
import { Typed } from "./Typed.ts"

// The Assistenten screen: the Assistant tokens of whoever is logged in, made by hand or by a
// connection from Claude or ChatGPT, and for an admin everyone else's. The panel calls a token a
// "Zugang", since a client has no use for the word token.

const kindLabel = { connection: "Verbindung", personal: "Eigener Zugang" } as const
const stateLabel = { active: "Aktiv", blocked: "Gesperrt", expired: "Abgelaufen", revoked: "Widerrufen" } as const

/** An account's tokens. The own account comes first. */
interface Owned {
  readonly account: string
  readonly email: string
  readonly tokens: ReadonlyArray<Api.AssistantToken>
}

const time = new Intl.DateTimeFormat("de-DE", { dateStyle: "long", timeStyle: "short" })
const date = new Intl.DateTimeFormat("de-DE", { dateStyle: "long" })
const usedAt = (token: Api.AssistantToken) => (token.lastUsedAt === null ? "Noch nie benutzt" : `Zuletzt benutzt am ${time.format(new Date(token.lastUsedAt))}`)

const load = (session: Api.Session): Effect.Effect<ReadonlyArray<Owned>, Attempt.Failure> => {
  const own = { id: session.account.id, email: session.account.email }
  const others =
    session.account.role === "admin"
      ? Api.accounts.pipe(Effect.map((accounts) => accounts.filter((account) => account.id !== own.id && account.status !== "invited")))
      : Effect.succeed([])
  return others.pipe(
    Effect.flatMap((accounts) =>
      Effect.forEach([own, ...accounts], ({ id, email }) => Api.assistantTokens(id).pipe(Effect.map((tokens) => ({ account: id, email, tokens }))), { concurrency: 4 }),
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
      setDone(`„${token.name}“ ist widerrufen und kommt nicht mehr an die Website.`)
      replace(account, token)
    })

  const list = ({ account, email, tokens }: Owned) => {
    const mine = account === session.account.id
    return (
      <ul className="ast-list" aria-label={mine ? "Deine Zugänge" : `Zugänge von ${email}`}>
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
                <button className="btn-sm" type="button" disabled={busy} aria-label={`${token.name} widerrufen`} onClick={() => void revoke(account, token.id)}>
                  Widerrufen
                </button>
              </div>
              {confirming === token.id && (
                <Confirm
                  name={token.name}
                  busy={busy}
                  problem={problem}
                  onConfirm={(proof) => void switchPublish(account, token.id, { publish: true, ...proof })}
                  onPasskey={() =>
                    void run(Api.passkeyLoginOptions.pipe(Effect.flatMap(Passkey.get)), (credential) => void switchPublish(account, token.id, { publish: true, credential }))
                  }
                  onCancel={() => {
                    setProblem(null)
                    setConfirming(null)
                  }}
                />
              )}
            </li>
          ))}
      </ul>
    )
  }

  const own = owned?.[0]
  const others = (owned ?? []).slice(1).filter(({ tokens }) => tokens.some((token) => token.state !== "revoked"))
  const revoked = (owned ?? []).flatMap(({ account, email, tokens }) =>
    tokens.filter((token) => token.state === "revoked").map((token) => ({ token, email: account === session.account.id ? null : email })),
  )

  return (
    <section className="card" aria-labelledby="assistenten-h">
      <header className="card-h">
        <h1 className="card-t" id="assistenten-h">
          Assistenten
        </h1>
        <span className="card-sub">Wer in deinem Namen Änderungen vorschlägt</span>
      </header>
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
        <button className="btn-pri" type="submit" disabled={busy || own === undefined}>
          Zugang anlegen
        </button>
      </form>

      {others.length > 0 && (
        <div className="ast-others">
          <h2 className="card-t">Zugänge anderer Konten</h2>
          <p className="card-lead">Du kannst sie widerrufen und ihnen das Veröffentlichen nehmen. Erlauben kann es nur die Person selbst.</p>
          {others.map((owner) => (
            <div key={owner.account}>
              <h3 className="ast-owner">{owner.email}</h3>
              {list(owner)}
            </div>
          ))}
        </div>
      )}

      {revoked.length > 0 && (
        <details className="ast-gone">
          <summary>Widerrufene Zugänge ({revoked.length})</summary>
          <ul className="ast-list" aria-label="Widerrufene Zugänge">
            {revoked.map(({ token, email }) => (
              <li className="ast" key={token.id}>
                <Entry token={token} owner={email} />
              </li>
            ))}
          </ul>
        </details>
      )}
    </section>
  )
}

function Problem({ problem }: { readonly problem: string | null }) {
  return (
    problem !== null && (
      <p className="problem" role="alert">
        <span className="problem-mk" aria-hidden="true">!</span> {problem}
      </p>
    )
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
        {token.revokedAt !== null && ` · Widerrufen am ${date.format(new Date(token.revokedAt))}`}
        {token.expiresAt !== null && (token.state === "active" || token.state === "blocked") && ` · Läuft ohne Nutzung am ${date.format(new Date(token.expiresAt))} ab`}
      </span>
      {token.state === "blocked" && <span className="ast-facts">Das Konto ist gesperrt. Schaltest du es frei, gilt auch dieser Zugang wieder.</span>}
      {token.state === "expired" && <span className="ast-facts">Der Assistent war zu lange nicht da, oder das Passwort hat sich geändert. Verbinde ihn neu.</span>}
    </div>
  )
}

/** Letting an Assistant publish takes the login's proof again, so a panel left open is not enough. */
function Confirm(props: {
  readonly name: string
  readonly busy: boolean
  readonly problem: string | null
  readonly onConfirm: (proof: { readonly password: string; readonly code?: string }) => void
  readonly onPasskey: () => void
  readonly onCancel: () => void
}) {
  const registry = useContext(RegistryContext)
  const [security, setSecurity] = useState<Api.Security | null>(null)
  const [problem, setProblem] = useState<string | null>(null)
  useEffect(() => void Attempt.run(Api.security, setSecurity, (shown) => (typeof shown === "string" ? setProblem(shown) : Panel.signedOut(registry, shown))), [])

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    const code = form.get("code")
    props.onConfirm({ password: String(form.get("password")), ...(code === null ? {} : { code: String(code) }) })
  }

  const passkey = security !== null && security.passkeys.length > 0 && Passkey.supported()
  // With a passkey as the only second factor, a password alone would not be enough.
  const password = security !== null && (security.totp || security.passkeys.length === 0)
  return (
    <form className="ast-confirm" onSubmit={submit} aria-label="Veröffentlichen erlauben">
      <p className="card-lead">
        „{props.name}“ kann dann eigene Vorschläge ohne dich online stellen. Bestätige, dass du es bist.
      </p>
      {password && (
        <>
          <label className="fld">
            <span className="fld-l">Dein Passwort</span>
            <input className="in" name="password" type="password" autoComplete="current-password" required autoFocus />
          </label>
          {security.totp && (
            <label className="fld">
              <span className="fld-l">Code aus der Authenticator-App</span>
              <input className="in" name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9 ]*" required />
              <span className="fld-l">Jeder Code gilt einmal. Hast du dich gerade erst angemeldet, warte auf den nächsten.</span>
            </label>
          )}
        </>
      )}
      <Problem problem={props.problem ?? problem} />
      <div className="ast-acts">
        {password && (
          <button className="btn-pri" type="submit" disabled={props.busy}>
            Veröffentlichen erlauben
          </button>
        )}
        {passkey && (
          <button className="btn-sec" type="button" disabled={props.busy} onClick={props.onPasskey}>
            Mit Passkey bestätigen
          </button>
        )}
        <button className="btn-sm" type="button" onClick={props.onCancel}>
          Abbrechen
        </button>
      </div>
    </form>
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
        {copied ? "Kopiert" : "Schlüssel kopieren"}
      </button>
    </div>
  )
}
