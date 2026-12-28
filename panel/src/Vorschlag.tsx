import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Predicate from "effect/Predicate"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import { type ReactNode, type SyntheticEvent, useCallback, useContext, useEffect, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Canvas } from "./Canvas.ts"
import { Conflicts } from "./Conflicts.tsx"
import { Dump } from "./Dump.ts"
import { Latest } from "./Latest.ts"
import { Library } from "./Library.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Sections } from "./Sections.ts"
import { PreviewLinks } from "./Teilen.tsx"
import { Visibility } from "./Visibility.ts"
import { Abschnitt, type Context, Felder, Wert } from "./Wert.tsx"
import { Typed } from "./Typed.ts"
import { Worded } from "./Worded.tsx"

// The review of an Assistant's Proposal at #/vorschlaege/<cs_>: each change against the live Page,
// the Pages with the Proposal applied, and the decision. Accepting sends the hash of the Proposal on
// screen, so what goes live is what the person read.

export const openAtom = Atom.make<ReadonlyArray<Api.ProposalSummary>>([]).pipe(Atom.keepAlive)

const askOpen = Latest.make()

export const refreshOpen = async (registry: AtomRegistry.AtomRegistry) => {
  const isNewest = askOpen()
  const result = await Effect.runPromise(Effect.result(Api.proposals))
  if (Result.isSuccess(result) && isNewest()) registry.set(openAtom, result.success)
}

type Status = Api.Proposal["status"]

/** Each state as the review says it, with the marker's shape. */
const STATES: Readonly<Record<Status, readonly [marker: string, label: string]>> = {
  proposed: ["edit", "Wartet auf deine Entscheidung"],
  approved: ["clean", "Geplant"],
  conflicted: ["conf", "Konflikt"],
  rejected: ["gone", "Abgelehnt"],
  live: ["pub", "Online"],
}

function State({ status, short }: { readonly status: Status; readonly short?: boolean }) {
  const [marker, long] = STATES[status]
  // The rail is too narrow for the whole sentence.
  const label = short === true && status === "proposed" ? "Wartet auf dich" : long
  return (
    <span className="vs-state" data-state={marker}>
      <i className={marker === "gone" ? "mk-gone" : "dot"} aria-hidden="true" /> {label}
    </span>
  )
}

const named = (note: string | null) => note ?? "Vorschlag ohne Notiz"

/** The open Proposals at the top of the rail. Nothing shows while there are none. */
export function VorschlagRail({ current }: { readonly current: string | null }) {
  const registry = useContext(RegistryContext)
  const open = useAtomValue(openAtom)
  useEffect(() => void refreshOpen(registry), [registry, current])
  if (open.length === 0) return null
  return (
    <>
      <h2 className="rail-h">Vorschläge</h2>
      <ul>
        {open.map((proposal) => (
          <li key={proposal.id}>
            <a className="ri" href={`#/vorschlaege/${proposal.id}`} aria-current={proposal.id === current ? "page" : undefined}>
              <span className="ri-l">{named(proposal.note)}</span>
              <small className="ri-draft">
                <State status={proposal.status} short />
              </small>
            </a>
          </li>
        ))}
      </ul>
    </>
  )
}

type Failure = Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline

type Loaded = { readonly kind: "loading" } | { readonly kind: "failed"; readonly message: string } | { readonly kind: "loaded"; readonly proposal: Api.Proposal }

export function Vorschlag(props: { readonly id: string; readonly session: Api.Session; readonly dump: Dump.Shape; readonly pages: ReadonlyArray<Api.PageSummary> }) {
  const registry = useContext(RegistryContext)
  const [loaded, setLoaded] = useState<Loaded>({ kind: "loading" })
  const [refusal, setRefusal] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const { id } = props
  const csrf = props.session.csrf

  const failure = useCallback(
    (error: Failure): string => {
      switch (error._tag) {
        case "Api.Unauthorized":
          Panel.signedOut(registry, error)
          return error.message
        case "Api.Refused":
          return error.message
        case "Api.Invalid":
          return `Der Vorschlag passt nicht mehr zur Website, deshalb ist nichts davon online gegangen. ${error.problems.map((problem) => Api.problemText(problem)).join(" ")}`
        default:
          return "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal."
      }
    },
    [registry],
  )

  useEffect(() => {
    let current = true
    void Effect.runPromise(Effect.result(Api.proposal(id))).then((result) => {
      if (!current) return
      setLoaded(Result.isSuccess(result) ? { kind: "loaded", proposal: result.success } : { kind: "failed", message: failure(result.failure) })
    })
    return () => {
      current = false
    }
  }, [id, failure])

  const decide = async (decision: Effect.Effect<Api.Decision, Failure>) => {
    setBusy(true)
    const result = await Effect.runPromise(Effect.result(decision))
    setBusy(false)
    if (Result.isFailure(result)) return setRefusal(failure(result.failure))
    setLoaded({ kind: "loaded", proposal: result.success.proposal })
    setRefusal(result.success.refusal)
    void refreshOpen(registry)
    if (result.success.proposal.status === "live") {
      void Panel.refreshPages(registry)
      Library.refresh(registry)
    }
  }

  if (loaded.kind === "loading") {
    return (
      <p className="mat-empty" aria-busy="true">
        Der Vorschlag wird geladen …
      </p>
    )
  }
  if (loaded.kind === "failed") {
    return (
      <p className="problem" role="alert">
        <span className="problem-mk" aria-hidden="true">!</span> {loaded.message}
      </p>
    )
  }

  const { proposal } = loaded
  const context: Context = { dump: props.dump, pages: props.pages }
  const isOpen = proposal.status === "proposed" || proposal.status === "approved" || proposal.status === "conflicted"
  const moved = proposal.changes.filter((change) => change.moved === true)

  return (
    <div className="vs" data-open={isOpen ? "" : undefined}>
      <div className="vs-main">
        <section className="card vs-card" aria-label="Vorschlag">
          <p className="vs-head" role="status">
            <State status={proposal.status} />
          </p>
          <h1 className="vs-t">{named(proposal.note)}</h1>
          <p className="vs-by">
            {proposal.assistant === null ? "Von einem Assistenten" : `Von ${proposal.assistant}`}
            {proposal.createdAt !== null && ` · ${when(proposal.createdAt, proposal.zone)}`}
          </p>
          <Zeiten proposal={proposal} />
          {proposal.status === "rejected" && (
            <p className="vs-times">
              {proposal.reason === null ? "Ohne Grund abgelehnt" : `Grund: ${proposal.reason}`}
              {proposal.rejectedAt !== null && ` (${when(proposal.rejectedAt, proposal.zone)})`}
            </p>
          )}
          {proposal.obstacles.map((obstacle) => (
            <Problem key={obstacle}>{obstacle}</Problem>
          ))}
          {proposal.pages.map((page) => (
            <Seitenteil key={page.id} page={page} proposal={proposal} context={context} />
          ))}
        </section>
        {moved.length > 0 && (
          <Conflicts
            key={proposal.hash + moved.map((change) => JSON.stringify(change.before)).join()}
            heading="Inzwischen online geändert"
            intro="Diese Felder hat jemand geändert, nachdem dein Assistent sie gelesen hat. Welche Fassung soll gelten? Danach siehst du den Vorschlag noch einmal und gibst ihn frei."
            rows={moved.map((change) => ({
              page: change.page,
              field: change.field,
              lang: change.lang,
              label: labelOf(change, proposal, props.dump),
              now: change.before,
              mine: change.after,
              show: (value) => <Seite value={value} change={change} proposal={proposal} context={context} />,
            }))}
            theirs={{ label: "Jetzt online", cta: "Diese Fassung behalten" }}
            mine={{ label: "Vorschlag", cta: "Vorschlag übernehmen" }}
            confirm="Weiter mit dieser Auswahl"
            onConfirm={(choices) =>
              decide(Api.resolveProposal({ csrf, id, hash: proposal.hash, resolutions: Api.resolutions(choices, moved.map((change) => ({ ...change, now: change.before }))) }))
            }
          />
        )}
        {refusal !== null && <Problem alert><Worded text={refusal} /></Problem>}
        {isOpen && (
          <Entscheidung
            id={id}
            busy={busy}
            isPlanned={proposal.publishAt !== null && new Date(proposal.publishAt).getTime() > Date.now()}
            canAccept={proposal.status !== "approved" && moved.length === 0}
            onAccept={() => decide(Api.acceptProposal({ csrf, id, hash: proposal.hash }))}
            onReject={(reason) => void decide(Api.rejectProposal({ csrf, id, reason }))}
          />
        )}
        {proposal.status === "live" && proposal.pages[0] !== undefined && (
          <p className="vs-times">
            <a href={`#/seiten/${proposal.pages[0].id}`}>Seite zum Bearbeiten öffnen</a>
          </p>
        )}
      </div>
      {isOpen && (
        <Vorschau proposal={proposal}>
          <PreviewLinks
            record={id}
            csrf={csrf}
            shows="die Website mit diesem Vorschlag"
            ends="oder bis er online geht oder abgelehnt wird"
          />
        </Vorschau>
      )}
    </div>
  )
}

function Problem(props: { readonly alert?: boolean; readonly children: ReactNode }) {
  return (
    <p className="problem vs-problem" role={props.alert === true ? "alert" : undefined}>
      <span className="problem-mk" aria-hidden="true">!</span> {props.children}
    </p>
  )
}

/** An instant in the Site's time zone, as the Assistant's message names it too. */
const when = (time: string, zone: string) => `${new Intl.DateTimeFormat("de-DE", { dateStyle: "medium", timeStyle: "short", timeZone: zone }).format(new Date(time))} Uhr`

/** When it goes live and is undone again, which its Change set carries and accepting it agrees to. */
function Zeiten({ proposal }: { readonly proposal: Api.Proposal }) {
  const { publishAt, revertAt, zone } = proposal
  if (publishAt === null && revertAt === null) return null
  const past = (time: string) => new Date(time).getTime() <= Date.now()
  const undecided = proposal.status === "proposed" || proposal.status === "conflicted"
  return (
    <dl className="vs-times">
      {publishAt !== null && (
        <>
          <dt>Geht online</dt>
          <dd>{undecided && past(publishAt) ? `sofort (geplant war ${when(publishAt, zone)})` : when(publishAt, zone)}</dd>
        </>
      )}
      {revertAt !== null && (
        <>
          <dt>Wird zurückgenommen</dt>
          <dd>
            {when(revertAt, zone)}
            {undecided && past(revertAt) && " (liegt schon zurück, er wäre also gleich wieder weg)"}
          </dd>
        </>
      )}
    </dl>
  )
}

/** The changes to one Page. */
function Seitenteil(props: { readonly page: Api.ProposalPage; readonly proposal: Api.Proposal; readonly context: Context }) {
  const { page, proposal, context } = props
  // A new Page is one change with everything in it; its place in the URL tree belongs to it.
  const changes = proposal.changes.filter((change) => change.page === page.id && !(page.created && change.field === "$path"))
  return (
    <section className="vs-page" aria-label={page.title ?? page.path ?? page.id}>
      <h2 className="vs-page-t">
        {page.title ?? page.path ?? page.id} {page.created && <small>Neue Seite</small>}
      </h2>
      {page.path !== null && <p className="vs-path">{PageTree.url(page.path)}</p>}
      {changes.map((change) => (
        <Aenderung key={`${change.lang ?? ""} ${change.field}`} change={change} proposal={proposal} context={context} />
      ))}
    </section>
  )
}

const languages = new Intl.DisplayNames("de", { type: "language" })

/** What a change is called: its Section first when it sits in one, and its language when it is a Translation. */
const labelOf = (change: Api.ProposalChange, proposal: Api.Proposal, dump: Dump.Shape): string => {
  const [, section, part] = change.field.split("/")
  const type = section === undefined || part === undefined ? undefined : proposal.sections[section]
  const name = change.field === "$slug" ? "Adresse" : change.label
  return `${type === undefined ? "" : `${dump.sectionTypes[type]?.label ?? type}: `}${name}${change.lang === undefined || change.lang === dump.sourceLanguage ? "" : ` (${languages.of(change.lang) ?? change.lang})`}`
}

function Aenderung(props: { readonly change: Api.ProposalChange; readonly proposal: Api.Proposal; readonly context: Context }) {
  const { change, proposal, context } = props
  const label = labelOf(change, proposal, context.dump)
  const side = (value: unknown) => <Seite value={value} change={change} proposal={proposal} context={context} />
  // A Page or Section that comes or goes has only one side to show.
  const whole = change.field === "$page" || (/\/se_[^/]+$/.test(change.field) && change.lang === undefined)
  const live = proposal.status === "live"
  return (
    <div className="vs-ch" role="group" aria-label={label}>
      <h3 className="vs-l">
        {label}
        {change.moved === true && (
          <span className="vs-moved">
            <span className="cf-mk" aria-hidden="true">!</span> inzwischen online geändert
          </span>
        )}
      </h3>
      <div className="vs-sides">
        {!(whole && change.before === null) && (
          <div className="vs-side">
            <span className="vs-side-l">{live ? "Vorher" : proposal.status === "rejected" ? "Bisher" : "Jetzt online"}</span>
            <div className="vs-v">{side(change.before)}</div>
          </div>
        )}
        <div className="vs-side vs-after">
          <span className="vs-side-l">{live ? "Seitdem online" : "Vorschlag"}</span>
          <div className="vs-v">{whole && change.after === null ? "Wird entfernt" : side(change.after)}</div>
        </div>
      </div>
    </div>
  )
}

/** The Field a change's path names, through Sections and list items. */
const fieldOf = (change: Api.ProposalChange, proposal: Api.Proposal, dump: Dump.Shape): Dump.Field | undefined => {
  const template = proposal.pages.find((page) => page.id === change.page)?.template
  let fields = template == null ? undefined : Dump.fieldsOf(dump, template)
  const segments = change.field.split("/")
  for (let i = 0; ; i += 2) {
    const field: Dump.Field | undefined = fields?.find((candidate) => candidate.name === segments[i])
    const within = segments[i + 1]
    if (within === undefined || field === undefined) return field
    fields = field.type === "list" ? field.fields : dump.sectionTypes[proposal.sections[within] ?? ""]?.fields
  }
}

const NewPage = Schema.Struct({
  template: Schema.String,
  status: Schema.String,
  fields: Schema.Record(Schema.String, Schema.Unknown),
  translations: Schema.optionalKey(Schema.Record(Schema.String, Schema.Record(Schema.String, Schema.Unknown))),
})
const isNewPage = Schema.is(NewPage)
const isTranslation = Schema.is(Schema.Struct({ value: Schema.Unknown, source: Schema.Unknown }))
const isIds = Schema.is(Schema.Array(Schema.String))

/** One side of a change: the value its path holds before or after. */
function Seite(props: { readonly value: unknown; readonly change: Api.ProposalChange; readonly proposal: Api.Proposal; readonly context: Context }): ReactNode {
  const { change, proposal, context } = props
  const { dump } = context
  const value = isTranslation(props.value) ? props.value.value : props.value
  const [, id, part] = change.field.split("/")
  const typeOf = (section: string) => dump.sectionTypes[proposal.sections[section] ?? ""]

  if (change.field === "$status") return Visibility.label(value)
  if (change.field === "$page" && isNewPage(value)) {
    const fields = dump.templates[value.template]?.fields ?? []
    return (
      <>
        <p className="vs-visible">{Visibility.label(value.status)}</p>
        <Felder fields={fields} values={value.fields} context={context} />
        {Object.entries(value.translations ?? {}).map(([lang, byPath]) => (
          <div className="wt-part" key={lang}>
            <p className="wt-part-h">{languages.of(lang) ?? lang}</p>
            <dl className="wt-fields">
              {Object.entries(byPath).map(([path, translation]) => {
                const inner = { ...change, field: path, lang }
                const field = fieldOf(inner, proposal, dump)
                return [
                  <dt key={`${path} label`}>{path === "$slug" ? "Adresse" : (field?.label ?? path)}</dt>,
                  <dd key={path}>
                    <Seite value={translation} change={inner} proposal={proposal} context={context} />
                  </dd>,
                ]
              })}
            </dl>
          </div>
        ))}
      </>
    )
  }
  if (id === "$order" && isIds(value)) {
    return (
      <ol className="wt-list">
        {value.map((section) => (
          <li key={section}>{typeOf(section)?.label ?? section}</li>
        ))}
      </ol>
    )
  }
  if (id !== undefined && part === "$variant" && Predicate.isString(value)) return typeOf(id)?.variants[value] ?? value
  if (id !== undefined && part === "$tone" && Predicate.isString(value)) return dump.tones[value]?.label ?? value
  if (id !== undefined && part === undefined) {
    const section = Sections.of([value])[0]
    if (section !== undefined) return <Abschnitt section={section} context={context} />
  }
  return <Wert field={fieldOf(change, proposal, dump)} value={value} context={context} />
}

/** Accept, or reject with a reason the Assistant reads. */
function Entscheidung(props: { readonly id: string; readonly busy: boolean; readonly canAccept: boolean; readonly onAccept: () => unknown; /** Whether it goes online only at a time to come. */ readonly isPlanned: boolean; readonly onReject: (reason: string) => void }) {
  const [rejecting, setRejecting] = useState(false)
  const [reason, setReason] = Typed.useTyped(`vorschlag ${props.id}`, "")
  if (rejecting) {
    return (
      <form
        className="vs-decide"
        onSubmit={(event) => {
          event.preventDefault()
          props.onReject(reason)
        }}
      >
        <label className="fld">
          <span className="fld-l">Grund (optional, dein Assistent kann ihn lesen)</span>
          <textarea className="in" rows={2} maxLength={1000} autoFocus value={reason} onChange={(event) => setReason(event.currentTarget.value)} />
        </label>
        <div className="vs-acts">
          <Press className="btn-pri" type="submit" running={props.busy}>
            Vorschlag ablehnen
          </Press>
          <button className="btn-sec" type="button" disabled={props.busy} onClick={() => setRejecting(false)}>
            Abbrechen
          </button>
        </div>
      </form>
    )
  }
  return (
    <div className="vs-decide vs-acts">
      <Press className="btn-pri" disabled={props.busy || !props.canAccept} onPress={props.onAccept}>
        {props.isPlanned ? "Wie geplant veröffentlichen" : "Veröffentlichen"}
      </Press>
      <button className="btn-sec" type="button" disabled={props.busy} onClick={() => setRejecting(true)}>
        Ablehnen
      </button>
    </div>
  )
}

/** The Pages the Proposal touches, rendered with all of it applied. Like the editor's preview, the frame runs no script and follows no link. */
function Vorschau({ proposal, children }: { readonly proposal: Api.Proposal; readonly children: ReactNode }) {
  const [chosen, setChosen] = useState(0)
  const page = proposal.pages[chosen] ?? proposal.pages[0]
  const observer = useRef<ResizeObserver | null>(null)
  useEffect(() => () => observer.current?.disconnect(), [])
  const onLoad = (event: SyntheticEvent<HTMLIFrameElement>) => {
    const frame = event.currentTarget
    const document = frame.contentDocument
    if (document === null) return
    observer.current?.disconnect()
    observer.current = new ResizeObserver(() => Canvas.fit(frame))
    for (const element of Canvas.measured(document)) observer.current.observe(element)
    document.addEventListener("click", (click) => click.preventDefault(), { capture: true })
  }
  if (page === undefined) return null
  return (
    <section className="vs-preview" aria-label="Vorschau mit dem Vorschlag">
      {children}
      {proposal.pages.length > 1 && (
        <div className="vs-tabs" role="group" aria-label="Seite in der Vorschau">
          {proposal.pages.map((candidate, i) => (
            <button className="btn-sm" type="button" key={candidate.id} aria-pressed={i === chosen} onClick={() => setChosen(i)}>
              {candidate.title ?? candidate.path ?? candidate.id}
            </button>
          ))}
        </div>
      )}
      {/* The hash in the address loads the frame again once the Proposal is another. */}
      <iframe className="seite-frame" title="Vorschau der Seite" src={`/panel/api/proposals/${proposal.id}/preview/${page.id}?v=${proposal.hash}`} sandbox="allow-same-origin" onLoad={onLoad} />
    </section>
  )
}
