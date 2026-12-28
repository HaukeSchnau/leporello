import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import * as Result from "effect/Result"
import { type ReactNode, useContext, useEffect, useMemo, useState } from "react"
import { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { ChangeRow, recordHref } from "./Aenderungen.tsx"
import { AreaRow, useWaiting } from "./Bereich.tsx"
import { Drafts } from "./Drafts.ts"
import { Icon, type IconName } from "./Icon.tsx"
import { Kind } from "./Kind.ts"
import { AtWork } from "./Kollegen.tsx"
import { Library } from "./Library.ts"
import type { Nav } from "./Nav.ts"
import { PageTree } from "./PageTree.ts"
import { People } from "./People.ts"
import { tabsOf } from "./Rail.tsx"
import { Picture, Row } from "./Row.tsx"
import { Said } from "./Said.ts"
import { Schedule } from "./Schedule.ts"
import { searchingAtom } from "./Suche.tsx"
import { Uploads } from "./Uploads.ts"
import { openAtom as proposalsAtom, refreshOpen } from "./Vorschlag.tsx"

// The start page: what people come to do, what is not online yet and whose it is, who changed what last, and
// what is coming up. A Site without Areas has its Pages there instead of events.

/** Who changed what last, a line for each Page and person, kept so that coming back shows it at once. */
const recentAtom = Atom.make<ReadonlyArray<Api.HistoryEntry> | null>(null).pipe(Atom.keepAlive)

const greeting = (hour: number): string => (hour >= 5 && hour < 11 ? "Guten Morgen" : hour >= 11 && hour < 18 ? "Guten Tag" : "Guten Abend")

function Task(props: { readonly href: string; readonly icon: IconName; readonly children: string }) {
  return (
    <li>
      <a className="task" href={props.href}>
        <Icon name={props.icon} />
        {props.children}
      </a>
    </li>
  )
}

function Part(props: { readonly title: string; readonly all?: string | undefined; readonly children: ReactNode }) {
  return (
    <section className="part" aria-label={props.title}>
      <h2>
        {props.title}
        {props.all !== undefined && <a href={props.all}>Alle</a>}
      </h2>
      {props.children}
    </section>
  )
}

/** The first lines of a list, and all of them once the person asks. */
function Few(props: { readonly label: string; readonly most: number; readonly children: ReadonlyArray<ReactNode> }) {
  const [all, setAll] = useState(false)
  const rest = props.children.length - props.most
  return (
    <>
      <ul className="rows" aria-label={props.label}>
        {all ? props.children : props.children.slice(0, props.most)}
      </ul>
      {!all && rest > 0 && (
        <button className="more" type="button" onClick={() => setAll(true)}>
          {rest === 1 ? "1 weiteres zeigen" : `${rest} weitere zeigen`}
        </button>
      )}
    </>
  )
}

export function Start(props: Nav.Loaded & {
  readonly nav: Nav.Nav
  readonly drafts: ReadonlyArray<Api.TeamDraft>
  /** Whether the start page is also the way to every place the tabs lack. */
  readonly narrow: boolean
  readonly brand: ReactNode
  readonly logout: ReactNode
}) {
  const { nav, pages, today, session } = props
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const recent = useAtomValue(recentAtom)
  useEffect(() => {
    Library.load(registry)
    void refreshOpen(registry)
    void Effect.runPromise(Effect.result(Api.history({ limit: 6, once: true }))).then((result) => Result.isSuccess(result) && registry.set(recentAtom, result.success.history))
  }, [registry])
  const waiting = useWaiting(props.drafts)
  const [hour] = useState(() => new Date().getHours())
  const hasDocuments = library.kind === "loaded" && library.files.some((file) => Kind.of(file.type) === "pdf") && session.ask === undefined
  const home = pages.find((page) => page.path === "home")
  const events = nav.areas.find((area) => area.looksAhead)
  const next = useMemo(() => (events === undefined ? [] : Areas.split(Areas.rows(events, pages, waiting), today).ahead.filter((row) => row.date !== null).slice(0, 4)), [events, pages, waiting, today])
  const name = session.account.name
  const work = (
    <>
      <NotOnline {...props} waiting={waiting} />
      {recent !== null && recent.length > 0 && (
        <Part title="Zuletzt geändert" all="#/verlauf">
          <ul className="rows" aria-label="Zuletzt geändert">
            {recent.map((entry) => (
              <ChangeRow key={`${entry.seq} ${entry.record}`} entry={entry} me={session.account.id} href={recordHref(entry)} />
            ))}
          </ul>
        </Part>
      )}
    </>
  )

  return (
    <div className="screen start">
      {props.narrow && props.brand}
      <h1>
        {greeting(hour)}
        {name === null || name === "" ? "" : `, ${People.called(name)}`}. Was steht an?
      </h1>
      <ul className="tasks" aria-label="Was steht an?">
        {nav.areas.map((area) => (
          <Task key={area.name} href={Areas.startHref(area)} icon={area.icon}>
            {area.start}
          </Task>
        ))}
        {nav.areas.length === 0 && home !== undefined && (
          <Task href={`#/seiten/${home.id}`} icon="pen">
            Startseite ändern
          </Task>
        )}
        {nav.areas.length === 0 && props.site !== null && (
          <Task href={`#/seiten/${props.site.id}`} icon="contact">
            {`${props.site.title ?? "Auf allen Seiten"} ändern`}
          </Task>
        )}
        {nav.areas.length > 0 && session.ask === undefined && (
          <li>
            <button className="task" type="button" onClick={() => registry.set(searchingAtom, "change")}>
              <Icon name="pen" />
              Etwas auf der Website ändern
            </button>
          </li>
        )}
        {hasDocuments && (
          <Task href="#/dokumente" icon="swap">
            Dokument austauschen
          </Task>
        )}
      </ul>
      {nav.areas.length === 0 && session.ask !== undefined && <p className="nothing">Was du bearbeiten konntest, gibt es auf der Website nicht mehr. Frag {People.whom(session.ask)}.</p>}
      <div className="parts">
        <div>{nav.areas.length === 0 && session.ask === undefined ? <TopPages pages={pages} waiting={waiting} /> : work}</div>
        <div>
          {events !== undefined && next.length > 0 && (
            <Part title={`Nächste ${events.label}`} all={Areas.href(events)}>
              <ul className="rows" aria-label={`Nächste ${events.label}`}>
                {next.map((row) => (
                  <AreaRow key={row.id} area={events} row={row} today={today} />
                ))}
              </ul>
            </Part>
          )}
          {nav.areas.length === 0 && session.ask === undefined && work}
          {props.narrow && (
            <Part title="Alles andere">
              <ul className="rows" aria-label="Alles andere">
                {[...nav.work.filter((item) => !tabsOf(nav).items.includes(item)), ...nav.foot].map((item) => (
                  <Row key={item.key} href={item.href} lead={<span className="row-ico"><Icon name={item.icon} /></span>} title={item.label} />
                ))}
                <li className="row">{props.logout}</li>
              </ul>
            </Part>
          )}
        </div>
      </div>
    </div>
  )
}

/** The Pages at the top of the Site, where a Site without Areas has its work. */
function TopPages({ pages, waiting }: { readonly pages: ReadonlyArray<Api.PageSummary>; readonly waiting: Areas.Waiting }) {
  return (
    <Part title="Seiten" all="#/seiten">
      <Few label="Seiten" most={8}>
        {pages
          .filter((page) => !page.path.includes("/"))
          .map((page) => {
            const below = PageTree.below(pages, page.path).length
            return <Row key={page.id} href={`#/seiten/${page.id}`} title={PageTree.called(page)} detail={below === 0 ? undefined : below === 1 ? "1 Seite darunter" : `${below} Seiten darunter`} state={Areas.stateOf(page, waiting)} />
          })}
      </Few>
    </Part>
  )
}

/** Every draft of the team, what goes online by itself, and what an Assistant proposes, each with whose it is. */
function NotOnline(props: Nav.Loaded & { readonly nav: Nav.Nav; readonly drafts: ReadonlyArray<Api.TeamDraft>; readonly waiting: Areas.Waiting }) {
  const { pages, dump, nav } = props
  const library = useAtomValue(Library.libraryAtom)
  const proposals = useAtomValue(proposalsAtom)
  const uploads = useAtomValue(Uploads.uploadsAtom)
  const elsewhere = useAtomValue(Uploads.elsewhereAtom)
  const isKnown = useAtomValue(Uploads.knownAtom)
  const left = useAtomValue(Uploads.leftAtom)
  const writing = useAtomValue(Drafts.writingAtom)
  // The list is as old as this screen, and who writes is asked for again and again.
  const isWritten = (draft: Api.TeamDraft) => !draft.mine && (writing === null ? draft.writing : writing.some(({ by, record }) => by === draft.by && record === draft.record))
  const about = (record: string, created?: string) => {
    if (record === Api.SITE) return { href: `#/seiten/${record}`, lead: <Picture src={null} icon="contact" /> }
    if (record.startsWith("md_")) {
      const file = library.kind === "loaded" ? library.files.find((candidate) => candidate.id === record) : undefined
      return { href: `#/medien/${record}`, lead: <Picture src={file?.thumbnail} icon={file !== undefined && Kind.of(file.type) === "pdf" ? "document" : "photo"} /> }
    }
    const page = pages.find((candidate) => candidate.id === record)
    const area = nav.areas.find((candidate) => candidate.name === (page?.template ?? created))
    return { href: page === undefined && created === undefined ? null : `#/seiten/${record}`, lead: <Picture src={page?.entry?.thumbnail} icon={area?.icon ?? "page"} /> }
  }
  const rows = [
    // What never arrived comes first: nobody else will tell.
    ...uploads.filter((upload) => Uploads.isPending(upload) || upload.state.kind === "failed").map((upload) => (
      <Row
        key={upload.key}
        href={Uploads.hrefOf(upload)}
        lead={<Picture src={null} icon={upload.exchanges === undefined ? "photo" : "document"} />}
        title={upload.exchanges?.title ?? upload.name}
        detail={`${upload.exchanges === undefined ? "Datei" : `Neue Fassung „${upload.name}“`}, ${upload.state.kind === "failed" ? "nicht hochgeladen" : "wird hochgeladen …"}`}
        state={upload.state.kind === "failed" ? { kind: "changed", text: "Braucht dich" } : { kind: "draft", text: "Unterwegs" }}
      />
    )),
    ...elsewhere.map(({ key, file, title }) => <Row key={key} href={`#/medien/${file}`} lead={<Picture src={null} icon="document" />} title={title} detail="Neue Fassung" state={{ kind: "draft", text: "Unterwegs" }} />),
    ...proposals.map((proposal) => <Row key={proposal.id} href={`#/vorschlaege/${proposal.id}`} lead={<Picture src={null} icon="star" />} title={proposal.note ?? "Vorschlag"} detail={`Vorschlag${proposal.assistant === null ? "" : ` von ${proposal.assistant}`}, wartet auf eine Entscheidung`} state={{ kind: "changed", text: "Vorschlag" }} />),
    ...props.drafts.filter((draft) => !draft.mine || !uploads.some((upload) => upload.exchanges?.file === draft.record && Uploads.isActive(upload))).map((draft) => {
      const { href, lead } = about(draft.record, draft.created)
      const kind = dump.templates[draft.created ?? ""]?.label ?? "Neue Seite"
      const age = draft.days === null || draft.days === 0 ? "heute" : draft.days === 1 ? "gestern" : `vor ${draft.days} Tagen`
      const whose = isWritten(draft) ? `${draft.by} schreibt gerade` : `${draft.mine ? "von dir" : `von ${draft.by}`}, ${age}`
      return <Row key={draft.id} href={href} lead={lead} title={draft.title ?? "Ohne Titel"} detail={draft.created === undefined ? Said.short(draft.what) : `${kind}, ${whose}`} note={draft.created === undefined ? whose : undefined} state={draft.created === undefined ? { kind: "changed", text: "Geändert" } : { kind: "draft", text: "Entwurf" }} />
    }),
    ...props.waiting.scheduled.map((entry) => {
      const whose = entry.by === "assistant" ? "von einem Assistenten" : entry.mine ? "von dir" : `von ${entry.name}`
      const at = entry.kind === "revert" ? entry.end : entry.start
      const isPlanned = Schedule.stateOf(entry) === "planned"
      return <Row key={entry.id} href="#/geplant" lead={about(entry.record).lead} title={entry.title ?? "Ohne Titel"} detail={`${at === null ? "" : `${Schedule.shown(at)}, `}${whose}`} state={isPlanned ? { kind: "planned", text: entry.kind === "revert" ? "Endet" : "Geplant" } : { kind: "changed", text: "Braucht dich" }} />
    }),
  ]
  return (
    <Part title="Noch nicht online">
      {rows.length === 0 ? <p className="nothing">{!isKnown || left.length > 0 ? "\u00a0" : writing === null || writing.length === 0 ? "Alles ist online." : "Alles andere ist online."}</p> : <Few label="Noch nicht online" most={6}>{rows}</Few>}
      <AtWork />
    </Part>
  )
}
