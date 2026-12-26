import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useId, useMemo, useRef, useState } from "react"
import { Abschnitte } from "./Abschnitte.tsx"
import { Accounts } from "./Accounts.tsx"
import { Api } from "./Api.ts"
import { Assistenten } from "./Assistenten.tsx"
import { Bar } from "./Bar.tsx"
import { ChangePassword } from "./ChangePassword.tsx"
import { Conflicts, type Row } from "./Conflicts.tsx"
import { Draft } from "./Draft.ts"
import { Dockable, useDock, useNarrow } from "./Dock.tsx"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { Fassung, namesNew, stackLabel } from "./Fassung.tsx"
import { Forgot } from "./Forgot.tsx"
import { Formular } from "./Formular.tsx"
import { GoneFields } from "./GoneFields.tsx"
import { Geplant, GeplantLink, GeplantNotice, GeplantOnPage, PlanButton } from "./Geplant.tsx"
import { Login } from "./Login.tsx"
import { Logout } from "./Logout.tsx"
import { LogoutFailed } from "./LogoutFailed.tsx"
import { Minimap } from "./Minimap.tsx"
import { NewPage } from "./NewPage.tsx"
import { draftAge, PageList, SiteEntry } from "./PageList.tsx"
import { Panel } from "./Panel.ts"
import { Library } from "./Library.ts"
import { MediaWorkspace, Mediathek } from "./Mediathek.tsx"
import { Nachrichten } from "./Nachrichten.tsx"
import { Route } from "./Route.ts"
import { RevertButton } from "./Rueckgaengig.tsx"
import { Schedule } from "./Schedule.ts"
import { useShowWhyNot } from "./Scroll.ts"
import { Enrol, SecondFactor, Security } from "./SecondFactor.tsx"
import { Seite } from "./Seite.tsx"
import { Server } from "./Server.tsx"
import { Teilen } from "./Teilen.tsx"
import { labelAt, LanguageSwitch, OpenPages } from "./Uebersetzung.tsx"
import { UploadsLeft, UploadSign, useComing } from "./UploadList.tsx"
import { Unbroken } from "./Unbroken.tsx"
import { choiceAt } from "./VariantAndTone.tsx"
import { Vorschlag, VorschlagRail } from "./Vorschlag.tsx"
import { SeeOnline, WebsiteLink } from "./Website.tsx"
import type { Context } from "./Wert.tsx"
import { Welcome } from "./Welcome.tsx"
import { Worded } from "./Worded.tsx"

export function App() {
  const route = Route.useRoute()
  const auth = useAtomValue(Panel.authAtom)
  // A password link works whoever is logged in on this device.
  if (route.kind === "welcome" || route.kind === "reset") return <Welcome token={route.token} kind={route.kind} />
  if (route.kind === "forgot") return <Forgot />
  switch (auth.kind) {
    case "checking":
      return <main className="mat" aria-busy="true" />
    case "out":
      return <Login message={auth.message} />
    case "leaving":
      return <LogoutFailed />
    case "secondFactor":
      return <SecondFactor session={auth.session} />
    case "enrol":
      return <Enrol session={auth.session} />
    case "in":
      return <Shell session={auth.session} dump={auth.dump} pages={auth.pages} site={auth.site} discarded={auth.discarded} route={route} />
  }
}

function Shell(props: {
  readonly session: Api.Session
  readonly dump: Dump.Shape
  readonly pages: ReadonlyArray<Api.PageSummary>
  readonly site: Api.PageSummary | null
  readonly discarded: ReadonlyArray<Api.Discarded>
  readonly route: Route.Route
}) {
  const registry = useContext(RegistryContext)
  // The open record: a Page, or a file of the library, which the Editor opens the same way.
  const page = props.route.kind === "page" || props.route.kind === "media" ? props.route.id : null
  const library = props.route.kind === "library"
  // Users, settings and tokens are the agency's. An editor never sees them, even by typing the address.
  const admin = props.session.account.role === "admin"
  const accounts = admin && props.route.kind === "accounts"
  const server = admin && props.route.kind === "server"
  const submissions = props.route.kind === "submissions"
  const creating = props.route.kind === "new"
  const password = props.route.kind === "password"
  const security = props.route.kind === "security"
  const proposal = props.route.kind === "proposal" ? props.route.id : null
  const scheduled = props.route.kind === "scheduled"
  const assistants = props.route.kind === "assistants"
  const open = useAtomValue(Editor.openAtom)
  const narrow = useNarrow()
  const [untranslated, setUntranslated] = useState(false)
  const controller = useMemo(
    () =>
      Editor.make({
        registry,
        csrf: props.session.csrf,
        account: props.session.account.id,
        dump: props.dump,
        onUnauthorized: (failure) => Panel.signedOut(registry, failure),
        onPublished: () => {
          void Panel.refreshPages(registry)
          // A Publish may change a file's metadata or where files are used.
          Library.refresh(registry)
          registry.set(Schedule.planningAtom, false)
          void Schedule.refresh(registry)
        },
        onGone: (notice, record) => {
          window.location.hash = record.startsWith("md_") ? "#/medien" : "#/"
          registry.set(Editor.noticeAtom, notice)
        },
      }),
    [registry, props.session.csrf, props.session.account.id, props.dump],
  )

  useEffect(() => controller.start(), [controller])

  const isFresh = useRef(true)
  useEffect(() => {
    if (page === null) controller.close()
    else void controller.open(page)
    registry.set(Schedule.planningAtom, false)
    // The list shows each draft's age. Refreshing it on the way between Pages, never while one is
    // edited, keeps a drag in the Formular from being re-rendered away. The login brought it just now.
    if (!isFresh.current) void Panel.refreshPages(registry)
    isFresh.current = false
  }, [registry, controller, page])

  useEffect(() => {
    window.addEventListener("keydown", controller.onHistoryKey, { capture: true })
    return () => window.removeEventListener("keydown", controller.onHistoryKey, { capture: true })
  }, [controller])


  useEffect(() => {
    // Closing or hiding the tab sends what typing has not saved yet, so nothing is lost.
    const onHide = () => document.visibilityState === "hidden" && controller.flushOnExit()
    window.addEventListener("pagehide", controller.flushOnExit)
    window.addEventListener("pagehide", controller.uploads.publishOnExit)
    document.addEventListener("visibilitychange", onHide)
    return () => {
      window.removeEventListener("pagehide", controller.flushOnExit)
      window.removeEventListener("pagehide", controller.uploads.publishOnExit)
      document.removeEventListener("visibilitychange", onHide)
    }
  }, [controller])

  const summary = page === Api.SITE ? (props.site ?? undefined) : props.pages.find((candidate) => candidate.id === page)
  const title = open.kind === "editing" && open.media !== null ? null : (summary?.title ?? null)
  const nothing = page === null && !accounts && !server && !creating && !password && !security && !assistants && !library && proposal === null && !scheduled && !submissions

  return (
    <div className="panel" data-page={nothing ? "none" : "open"}>
      <Bar>
        <a className="bar-site" href="#/">
          <Mark />
          <span className="bar-name">Leporello</span>
        </a>
        {title !== null && <span className="bar-page">{title}</span>}
        <UploadSign />
        {open.kind === "editing" && <Status controller={controller} title={title} page={summary} editing={open} />}
      </Bar>
      <div className="body">
        <nav className="rail" aria-label="Seiten">
          <VorschlagRail current={proposal} />
          <ul className="ri-top">
            <li>
              <a className="ri" href="#/medien" aria-current={library || props.route.kind === "media" ? "page" : undefined}>
                Mediathek
              </a>
            </li>
            <li>
              <a className="ri" href="#/nachrichten" aria-current={submissions ? "page" : undefined}>
                Nachrichten
              </a>
            </li>
            <GeplantLink current={scheduled} />
          </ul>
          {props.site !== null && <SiteEntry site={props.site} fields={props.dump.site?.fields ?? []} current={page} />}
          <div className="ri-pages">
            <h2 className="rail-h">Seiten</h2>
            <a className="ri ri-add" href="#/seiten/neu" aria-current={creating ? "page" : undefined}>
              + Neue Seite
            </a>
          </div>
          <OpenPages pages={props.pages} shown={untranslated} onToggle={() => setUntranslated(!untranslated)} />
          <PageList pages={props.pages} current={page} untranslated={untranslated} csrf={props.session.csrf} account={props.session.account.id} />
          {admin && (
            <>
              <h2 className="rail-h">Verwaltung</h2>
              <ul>
                <li>
                  <a className="ri" href="#/konten" aria-current={accounts ? "page" : undefined}>
                    Konten
                  </a>
                </li>
                <li>
                  <a className="ri" href="#/server" aria-current={server ? "page" : undefined}>
                    Server
                  </a>
                </li>
              </ul>
            </>
          )}
          <a className="ri ri-pw" href="#/assistenten" aria-current={assistants ? "page" : undefined}>
            Assistenten
          </a>
          <a className="ri ri-pw" href="#/anmeldung" aria-current={security ? "page" : undefined}>
            Anmeldung
          </a>
          <a className="ri ri-pw" href="#/passwort" aria-current={password ? "page" : undefined}>
            Passwort ändern
          </a>
          <Logout csrf={props.session.csrf} pages={props.pages} controller={controller} />
        </nav>
        <main className="mat">
          <Unbroken at={JSON.stringify(props.route)}>
            <Discarded account={props.session.account.id} discarded={props.discarded} />
            <UploadsLeft uploads={controller.uploads} />
            <GeplantNotice quiet={scheduled} />
            <Notice controller={controller} />
            <LeftUnsaved />
            {accounts && <Accounts session={props.session} />}
            {server && <Server session={props.session} />}
            {creating && <NewPage session={props.session} dump={props.dump} pages={props.pages} />}
            {password && <ChangePassword session={props.session} />}
            {security && <Security session={props.session} />}
            {scheduled && <Geplant controller={controller} csrf={props.session.csrf} />}
            {submissions && <Nachrichten session={props.session} />}
            {assistants && <Assistenten session={props.session} />}
            {library && <Mediathek controller={controller} />}
            {proposal !== null && <Vorschlag key={proposal} id={proposal} session={props.session} dump={props.dump} pages={props.pages} />}
            {open.kind === "none" && nothing && <p className="mat-empty">{narrow ? "Tipp auf die Seite, die du bearbeiten möchtest." : "Wähl links eine Seite aus, die du bearbeiten möchtest."}</p>}
            {open.kind === "loading" && (
              <p className="mat-empty" aria-busy="true">
                {open.page.startsWith("md_") ? "Die Datei wird geladen …" : "Die Seite wird geladen …"}
              </p>
            )}
            {open.kind === "failed" && (
              <p className="problem" role="alert">
                <span className="problem-mk" aria-hidden="true">!</span> {open.message}
              </p>
            )}
            {open.kind === "editing" && <RevertConflict editing={open} controller={controller} context={props} />}
            {open.kind === "editing" && open.offered[0] !== undefined && <Offered key={open.offered[0].key} editing={open} copy={open.offered[0]} controller={controller} context={props} />}
            {open.kind === "editing" && <GoneFields gone={open.gone} controller={controller} context={props} />}
            {open.kind === "editing" && <MovedConflict editing={open} controller={controller} context={props} />}
            {open.kind === "editing" && <GeplantOnPage key={`geplant ${open.page}`} controller={controller} csrf={props.session.csrf} />}
            {open.kind === "editing" &&
              (open.media === null ? (
                <Workspace key={open.page} editing={open} controller={controller} title={title} summary={summary} pages={props.pages} dump={props.dump} csrf={props.session.csrf} />
              ) : (
                <MediaWorkspace key={open.page} editing={open} controller={controller} />
              ))}
          </Unbroken>
        </main>
      </div>
    </div>
  )
}

/**
 * The open Page's three Surfaces: the outline rail pinned on the left, the page preview in the middle
 * and the fields card docked on the right, or in the flow under its Section. On a narrow screen the
 * card is always in the flow, and the rail is the minimap.
 */
function Workspace(props: {
  readonly editing: Editor.Editing
  readonly controller: Editor.Controller
  readonly title: string | null
  readonly summary: Api.PageSummary | undefined
  readonly pages: ReadonlyArray<Api.PageSummary>
  readonly dump: Dump.Shape
  readonly csrf: string
}) {
  const narrow = useNarrow()
  const selected = useAtomValue(Editor.selectedAtom)
  const reopening = useAtomValue(Editor.reopeningAtom)
  const hasSections = props.editing.fields.some((field) => field.type === "sections")
  const dock = useDock()
  const [shown, setShown] = useState<Document | null>(null)
  const docked = !narrow && (dock.docked || !hasSections)
  const formular = <Formular editing={props.editing} controller={props.controller} title={props.title} pages={props.pages} dump={props.dump} />
  const card = narrow || !hasSections ? formular : <Dockable dock={dock}>{formular}</Dockable>
  const anchored = !docked && selected !== null
  return (
    <div className="ws" data-outline={hasSections ? "" : undefined} data-flow={docked ? undefined : ""} inert={reopening}>
      <LanguageSwitch editing={props.editing} />
      {hasSections && !narrow && <Abschnitte editing={props.editing} controller={props.controller} />}
      {hasSections && narrow && <Minimap editing={props.editing} controller={props.controller} page={shown} />}
      {!anchored && <div className="ws-card">{card}</div>}
      <Seite
        page={props.editing.page}
        controller={props.controller}
        docked={docked}
        anchored={anchored ? card : undefined}
        onShown={setShown}
        header={
          <>
            <WebsiteLink page={props.summary} />
            <Teilen page={props.editing.page} csrf={props.csrf} />
          </>
        }
      />
    </div>
  )
}

const SAVING = { saving: "Wird gespeichert …", failed: "Nicht gespeichert, neuer Versuch gleich", incomplete: "Noch nicht alles gespeichert", saved: "Gespeichert" } as const

const plural = (n: number) => `${n} ${n === 1 ? "Änderung" : "Änderungen"}`

function Status({ controller, title, page, editing }: { readonly controller: Editor.Controller; readonly title: string | null; readonly page: Api.PageSummary | undefined; readonly editing: Editor.Editing }) {
  const count = useAtomValue(Editor.countAtom)
  const outcome = useAtomValue(Editor.outcomeAtom)
  const moved = useAtomValue(Editor.movedAtom)
  const revert = useAtomValue(Editor.revertAtom)
  const days = useAtomValue(Editor.daysAtom)
  const saving = useAtomValue(Editor.statusAtom)
  const canUndo = useAtomValue(Editor.canUndoAtom)
  const obstacle = useAtomValue(Editor.obstacleAtom)
  const hasProblems = obstacle !== null
  const pageChange = useAtomValue(Editor.pageChangeAtom)
  const media = useAtomValue(Editor.isMediaAtom)
  const scheduled = useAtomValue(Schedule.onOpenAtom).length > 0
  const showWhyNot = useShowWhyNot()
  const [state, label] = ((): readonly [string, string] => {
    if (revert !== null) return ["conf", "Rückgängig wartet auf deine Entscheidung"]
    if (count > 0 && moved.length > 0) return ["conf", `${plural(count)}, inzwischen online geändert`]
    if (pageChange === "create") return ["edit", "Neue Seite, nicht veröffentlicht"]
    if (pageChange === "delete") return ["edit", "Wird beim Veröffentlichen gelöscht"]
    if (count > 0) return ["edit", `${plural(count)}, nicht veröffentlicht`]
    if (outcome?.kind === "published") return ["pub", `Veröffentlicht. ${media ? "Die Datei ist so online." : page?.id === Api.SITE ? "Alle Seiten zeigen es so." : outcome.draft.draft.values["$status"] === "draft" ? "Besucher sehen die Seite nicht." : "Die Seite ist online."}`]
    if (outcome?.kind === "reverted") return ["pub", `Rückgängig gemacht. ${media ? "Die Datei ist" : page?.id === Api.SITE ? "Alle Seiten sind" : "Die Seite ist"} wieder wie vorher.`]
    if (scheduled) return ["clean", "Kein Entwurf, Änderung geplant"]
    return ["clean", "Alles ist veröffentlicht"]
  })()
  const coming = useComing(useAtomValue(Editor.recordAtom))
  const saved = coming !== null && (saving === "saved" || saving === "saving") ? coming : SAVING[saving]
  // Undo before Publish steps back through the draft; after it, "Rückgängig" takes the Publish back.
  const published = count === 0 && outcome?.kind === "published" && revert === null ? outcome : null

  return (
    <>
      <div className="bar-status" data-state={state} role="status">
        <i className="dot" aria-hidden="true" />
        <span>{label}</span>
        {published !== null && !media && <SeeOnline page={page} />}
        {(count > 0 || coming !== null) && <small>{days !== null && days > 0 && count > 0 ? `${saved} · ${draftAge(days)}` : saved}</small>}
        {count > 0 && obstacle !== null && (
          <button className="bar-why chipbtn" type="button" onClick={() => controller.goTo(obstacle.path)}>
            „{obstacleLabel(editing, obstacle.path)}“ {obstacle.missing ? "fehlt noch" : "stimmt noch nicht"}
          </button>
        )}
      </div>
      <div className="bar-acts">
        {published !== null ? (
          <RevertButton published={published} title={title} controller={controller} />
        ) : (
          <button className="btn-sec" type="button" onClick={controller.undo} disabled={!canUndo}>
            Schritt zurück
          </button>
        )}
        <PlanButton disabled={count === 0 || hasProblems || moved.length > 0} />
        <button className="btn-pub" type="button" onClick={() => void controller.publish().then(showWhyNot)} disabled={count === 0 || hasProblems || moved.length > 0}>
          Veröffentlichen
        </button>
      </div>
    </>
  )
}

/** A Field's label in the Formular, with its language when it is a Translation. */
const pageKeys: Readonly<Record<string, string>> = { $path: "Adresse", $page: "Seite", $sort: "Reihenfolge", $slug: "Adresse", $status: "Sichtbarkeit", $file: "Fassung", $media: "Datei" }
const labelOf = (editing: Editor.Editing, field: string, lang: string | undefined, page?: string) =>
  page !== undefined ? (field === "alt" ? "Beschreibung des Bildes" : "Datei") : `${pageKeys[field] ?? choiceAt(editing, field)?.label ?? labelAt(editing, field)}${lang === undefined ? "" : ` (${lang})`}`

/** The name of the place an obstacle is at, whose path carries its language. */
const obstacleLabel = (editing: Editor.Editing, path: string) => {
  const translation = FieldPath.translation(path)
  if (translation !== undefined) return `${labelAt(editing, path)} (${translation.lang})`
  const colon = path.indexOf(":")
  return colon === -1 ? labelOf(editing, path, undefined) : labelOf(editing, path.slice(colon + 1), path.slice(0, colon))
}

/** The draft's Fields a colleague published since: the editor decides for each before Publish. */
function MovedConflict({ editing, controller, context }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly context: Context }) {
  if (editing.moved.length === 0) return null
  const rows: ReadonlyArray<Row> = editing.moved.map((moved) => ({
    page: moved.page,
    field: moved.field,
    lang: moved.lang,
    label: stackLabel(editing, moved) ?? labelOf(editing, moved.field, moved.lang, moved.page),
    now: moved.now,
    mine: Draft.valueAt(editing.draft, moved.field, moved.lang, moved.page),
    show: (value) => <Fassung editing={editing} at={moved} value={value} context={context} />,
  }))
  return (
    <Conflicts
      // A value that moves again asks again: a choice is made against what is shown.
      key={JSON.stringify(editing.moved)}
      heading="Inzwischen online geändert"
      intro="Jemand hat diese Felder veröffentlicht, nachdem du angefangen hast. Bevor du veröffentlichst: Welche Fassung soll gelten?"
      rows={rows}
      theirs={{ label: "Jetzt online", cta: "Diese Fassung behalten" }}
      mine={{ label: "Dein Entwurf", cta: "Meine Fassung behalten" }}
      footnote={editing.moved.some((moved) => namesNew(editing, moved)) ? "Ein Abschnitt, den jemand neu dazugestellt hat, bleibt in beiden Fassungen." : undefined}
      confirm="Übernehmen"
      onConfirm={controller.resolveMoved}
    />
  )
}

/** Unsaved edits another tab saved over: the person sees both versions and puts theirs back in or drops them. */
function Offered({ editing, copy, controller, context }: { readonly editing: Editor.Editing; readonly copy: Editor.Copy; readonly controller: Editor.Controller; readonly context: Context }) {
  const mine = { ...editing, draft: Draft.restored(editing.draft, copy) }
  const id = useId()
  return (
    <section className="card conflicts" aria-labelledby={id}>
      <h2 className="cf-h" id={id}>
        Hier steht noch etwas, das nicht gespeichert ist
      </h2>
      <p className="cf-p">{editing.media === null ? "Diese Seite" : "Diese Datei"} wurde inzwischen an anderer Stelle gespeichert. Was du davor geschrieben hast, ist noch da. Soll es wieder hinein?</p>
      {Draft.differences(editing.draft, mine.draft).map((difference) => (
        <div className="cf-row" key={Draft.keyOf(difference)}>
          <div className="cf-l">{stackLabel(mine, difference) ?? labelOf(mine, difference.field, difference.lang, difference.page)}</div>
          <div className="cf-opts">
            {([["Jetzt gespeichert", editing, difference.now], ["Deine Fassung", mine, difference.mine]] as const).map(([label, shown, value]) => (
              <div className="opt" key={label}>
                <span className="opt-l">{label}</span>
                <span className="opt-v">
                  <Fassung editing={shown} at={difference} value={value} context={context} />
                </span>
              </div>
            ))}
          </div>
        </div>
      ))}
      <div className="cf-acts">
        <button className="btn-pri" type="button" onClick={() => controller.decide(copy, "mine")}>
          Meine Fassung einsetzen
        </button>
        <button className="btn-sec" type="button" onClick={() => controller.decide(copy, "theirs")}>
          Meine Fassung verwerfen
        </button>
      </div>
    </section>
  )
}

/** A "Rückgängig" that found Fields a colleague changed since: nothing is overwritten until the editor decides. */
function RevertConflict({ editing, controller, context }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly context: Context }) {
  const revert = editing.revert
  if (revert === null) return null
  const conflicting = new Set(revert.conflicts.map(Draft.keyOf))
  const rows: ReadonlyArray<Row> = revert.conflicts.map((conflict) => ({
    page: conflict.page,
    field: conflict.field,
    lang: conflict.lang,
    label: stackLabel(editing, conflict) ?? labelOf(editing, conflict.field, conflict.lang, conflict.page),
    now: conflict.now,
    mine: revert.changes.find((change) => Draft.keyOf(change) === Draft.keyOf(conflict))?.after,
    show: (value) => <Fassung editing={editing} at={conflict} value={value} context={context} />,
  }))
  const others = revert.changes.filter((change) => !conflicting.has(Draft.keyOf(change))).map((change) => labelOf(editing, change.field, change.lang, change.page))
  return (
    <Conflicts
      key={revert.id + JSON.stringify(revert.conflicts)}
      heading="Rückgängig: inzwischen geändert"
      intro="Jemand hat diese Felder geändert, nachdem du veröffentlicht hast. Rückgängig überschreibt nichts, bis du entscheidest."
      rows={rows}
      theirs={{ label: "Jetzt online", cta: "Fassung von jetzt behalten" }}
      mine={{ label: "Vor deiner Veröffentlichung", cta: "Frühere Fassung zurückholen" }}
      footnote={others.length === 0 ? undefined : `Ohne Rückfrage zurückgesetzt: ${others.join(", ")}.`}
      confirm="Freigeben und veröffentlichen"
      onConfirm={controller.revert}
      onCancel={() => void controller.cancelRevert()}
    />
  )
}

const dismissedKey = (account: string) => `leporello.dismissed.${account}`

const readDismissed = (account: string): ReadonlyArray<string> => {
  try {
    const stored: unknown = JSON.parse(localStorage.getItem(dismissedKey(account)) ?? "[]")
    return Array.isArray(stored) ? stored.filter((id) => typeof id === "string") : []
  } catch {
    return []
  }
}

/** The editor's drafts the server discarded after 90 untouched days, until they hide the notice. */
function Discarded(props: { readonly account: string; readonly discarded: ReadonlyArray<Api.Discarded> }) {
  const [dismissed, setDismissed] = useState(() => readDismissed(props.account))
  const shownNow = props.discarded.filter((record) => !dismissed.includes(record.id))
  const dismiss = (id: string) => {
    const next = [...dismissed, id]
    setDismissed(next)
    try {
      localStorage.setItem(dismissedKey(props.account), JSON.stringify(next))
    } catch {
      // The notice comes back on the next visit, until the record expires.
    }
  }
  return shownNow.map((record) => {
    const name = record.title === null ? "eine Seite" : `„${record.title}“`
    return (
      <p className="notice notice-gone" role="status" key={record.id}>
        <span className="notice-tag">
          <i className="mk-gone" aria-hidden="true" /> Verworfen
        </span>{" "}
        Dein Entwurf für {name} lag 90 Tage unberührt. Leporello hat ihn verworfen, online hat sich nichts geändert.{" "}
        <button className="chipbtn" type="button" onClick={() => dismiss(record.id)}>
          Ausblenden
        </button>
      </p>
    )
  })
}

/** What just happened, and after a Page was deleted, the way to take that back. */
function Notice({ controller }: { readonly controller: Editor.Controller }) {
  const notice = useAtomValue(Editor.noticeAtom)
  const gone = useAtomValue(Editor.goneAtom)
  return notice === null ? null : (
    <p className="notice notice-now" role="status">
      <Worded text={notice} />
      {gone !== null && (
        <>
          {" "}
          <button className="chipbtn" type="button" onClick={() => void controller.revertGone()}>
            Löschen rückgängig machen
          </button>
        </>
      )}
    </p>
  )
}

/** The records the person left before their last edits were saved, each with the way back. */
function LeftUnsaved() {
  return useAtomValue(Editor.leftAtom).map(({ page, title }) => (
    <p key={page} className="notice notice-now" role="status">
      Deine letzten Änderungen an „{title}“ sind noch nicht gespeichert.{" "}
      <a href={page.startsWith("md_") ? `#/medien/${page}` : `#/seiten/${page}`}>{page.startsWith("md_") ? "Datei öffnen" : "Seite öffnen"}</a>
    </p>
  ))
}

function Mark() {
  return (
    <svg className="mark" viewBox="0 0 24 16" aria-hidden="true">
      <path d="M2 3h6v10H2zM9 3h6v10H9zM16 3h6v10h-6z" fill="none" stroke="currentColor" strokeWidth="1.4" />
    </svg>
  )
}
