import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { type ReactNode, useContext, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from "react"
import { Abschnitte } from "./Abschnitte.tsx"
import { Accounts } from "./Accounts.tsx"
import { Anfragen } from "./Anfragen.tsx"
import { Api } from "./Api.ts"
import { Assistenten } from "./Assistenten.tsx"
import { Bar } from "./Bar.tsx"
import { Bereich } from "./Bereich.tsx"
import { Brand, useSiteName } from "./Brand.tsx"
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
import { Nav } from "./Nav.ts"
import { NewPage } from "./NewPage.tsx"
import { draftAge } from "./PageList.tsx"
import { Panel } from "./Panel.ts"
import { Papierkorb } from "./Papierkorb.tsx"
import { Library } from "./Library.ts"
import { MediaWorkspace } from "./Datei.tsx"
import { Mediathek } from "./Mediathek.tsx"
import { Rail, Tabs } from "./Rail.tsx"
import { Recent } from "./Recent.ts"
import { Route } from "./Route.ts"
import { RevertButton } from "./Rueckgaengig.tsx"
import { Schedule } from "./Schedule.ts"
import { useShowWhyNot } from "./Scroll.ts"
import { Enrol, SecondFactor, Security } from "./SecondFactor.tsx"
import { Seite } from "./Seite.tsx"
import { Seiten } from "./Seiten.tsx"
import { Server } from "./Server.tsx"
import { Start } from "./Start.tsx"
import { Suche } from "./Suche.tsx"
import { Teilen } from "./Teilen.tsx"
import { Toast } from "./Toast.tsx"
import { labelAt, LanguageSwitch } from "./Uebersetzung.tsx"
import { UploadsLeft, UploadSign, useComing } from "./UploadList.tsx"
import { Unbroken } from "./Unbroken.tsx"
import { choiceAt } from "./VariantAndTone.tsx"
import { Verlauf, VerlaufButton } from "./Verlauf.tsx"
import { Versions } from "./Versions.ts"
import { Vorschlag, VorschlagRail } from "./Vorschlag.tsx"
import { SeeOnline, WebsiteLink } from "./Website.tsx"
import type { Context } from "./Wert.tsx"
import { Welcome } from "./Welcome.tsx"
import { Worded } from "./Worded.tsx"
import { Zugang } from "./Zugang.tsx"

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
      return <Shell {...auth} route={route} />
  }
}

/** What the person came from stays where they left it: a list keeps its place, and every other screen starts at its top. */
const usePlaces = (route: Route.Route) => {
  const places = useRef(new Map<string, number>())
  useEffect(() => {
    const note = () => void places.current.set(window.location.hash, window.scrollY)
    window.addEventListener("scroll", note, { passive: true })
    return () => window.removeEventListener("scroll", note)
  }, [])
  const isFirst = useRef(true)
  useLayoutEffect(() => {
    if (isFirst.current) {
      isFirst.current = false
      return
    }
    const keeps = route.kind === "area" || route.kind === "pages" || route.kind === "library"
    window.scrollTo({ top: keeps ? (places.current.get(window.location.hash) ?? 0) : 0, behavior: "instant" })
  }, [route])
}

function Shell(props: Panel.In & { readonly route: Route.Route }) {
  const { session, dump, pages, site, drafts, today, route } = props
  const registry = useContext(RegistryContext)
  // The open record: a Page, or a file of the library, which the Editor opens the same way.
  const page = route.kind === "page" || route.kind === "media" ? route.id : null
  // Users, settings and tokens are the agency's. An editor never sees them, even by typing the address.
  const admin = session.account.role === "admin"
  const open = useAtomValue(Editor.openAtom)
  const verlauf = useAtomValue(Versions.shownAtom)
  const narrow = useNarrow()
  const nav = useMemo(() => Nav.make({ dump, pages, site, today, session }), [dump, pages, site, today, session])
  const siteName = useSiteName(pages)
  usePlaces(route)
  const controller = useMemo(
    () =>
      Editor.make({
        registry,
        csrf: session.csrf,
        account: session.account.id,
        dump,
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
    [registry, session.csrf, session.account.id, dump],
  )

  useEffect(() => controller.start(), [controller])

  const isFresh = useRef(true)
  useEffect(() => {
    if (page === null) controller.close()
    else void controller.open(page)
    if (page !== null) Recent.note(session.account.id, page)
    registry.set(Schedule.planningAtom, false)
    registry.set(Versions.shownAtom, false)
    // The lists show each draft's age. Refreshing them on the way between Pages, never while one is
    // edited, keeps a drag in the Formular from being re-rendered away. The login brought them just now.
    if (!isFresh.current) void Panel.refreshPages(registry)
    isFresh.current = false
  }, [registry, controller, session.account.id, page])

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

  const summary = page === Api.SITE ? (site ?? undefined) : pages.find((candidate) => candidate.id === page)
  const media = open.kind === "editing" ? open.media : null
  const title = open.kind === "editing" && media !== null ? null : (summary?.title ?? null)
  const place = Nav.placeOf(route, summary, nav, media?.record.file.type ?? null, Api.SITE)
  const item = nav.work.find((candidate) => candidate.key === place)
  // The Site Fields are in no list, so the way back from them leads to the start.
  const back = item === undefined || page === Api.SITE ? nav.start : item
  const area = route.kind === "area" || route.kind === "new" ? nav.areas.find((candidate) => candidate.name === (route.kind === "area" ? route.name : route.template)) : undefined
  const here = title ?? item?.label
  useEffect(() => {
    document.title = here === undefined || here === siteName ? siteName : `${here} · ${siteName}`
  }, [here, siteName])

  const brand = <Brand name={siteName} />
  const logout = <Logout csrf={session.csrf} pages={pages} controller={controller} />
  const start = <Start dump={dump} session={session} pages={pages} site={site} today={today} nav={nav} drafts={drafts} narrow={narrow} brand={brand} logout={logout} />
  const screen = ((): ReactNode => {
    switch (route.kind) {
      case "area":
        return area === undefined ? start : <Bereich key={area.name} area={area} pages={pages} drafts={drafts} today={today} />
      case "pages":
        return <Seiten pages={pages} areas={nav.areas} csrf={session.csrf} account={session.account.id} />
      case "library":
        return <Mediathek key={route.only} controller={controller} only={route.only} />
      case "new":
        return <NewPage key={area?.name ?? route.under} session={session} dump={dump} pages={pages} area={area} under={route.under} />
      case "submissions":
        return <Anfragen session={session} />
      case "scheduled":
        return <Geplant controller={controller} csrf={session.csrf} />
      case "proposal":
        return <Vorschlag key={route.id} id={route.id} session={session} dump={dump} pages={pages} />
      case "access":
        return <Zugang session={session} logout={narrow ? logout : null} />
      case "trash":
        return <Papierkorb session={session} />
      case "password":
        return <ChangePassword session={session} />
      case "security":
        return <Security session={session} />
      case "assistants":
        return <Assistenten session={session} />
      case "accounts":
        return admin ? <Accounts session={session} /> : start
      case "server":
        return admin ? <Server session={session} /> : start
      case "page":
      case "media":
        return null
      default:
        return start
    }
  })()

  return (
    <div className="panel" data-page={page === null ? "none" : "open"}>
      {!narrow && (
        <Rail nav={nav} place={place} brand={brand} logout={logout}>
          <GeplantLink current={route.kind === "scheduled"} />
          <VorschlagRail current={route.kind === "proposal" ? route.id : null} />
        </Rail>
      )}
      <div className="main">
        {page === null ? (
          <header className="bar-sign">
            <UploadSign />
          </header>
        ) : (
          <Bar>
            <a className="bar-back" href={back.href}>
              {back.label}
            </a>
            {title !== null && page !== Api.SITE && <span className="bar-page">{title}</span>}
            {page === Api.SITE && <span className="bar-page">{item?.label}</span>}
            <UploadSign />
            {open.kind === "editing" && <Status controller={controller} title={title} page={summary} editing={open} />}
          </Bar>
        )}
        <main className="mat">
          <Unbroken at={JSON.stringify(route)}>
            <Discarded account={session.account.id} discarded={props.discarded} />
            <UploadsLeft uploads={controller.uploads} />
            <GeplantNotice quiet={route.kind === "scheduled"} />
            <Notice controller={controller} />
            <LeftUnsaved />
            {screen}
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
            {open.kind === "editing" && <GeplantOnPage key={`geplant ${open.page}`} controller={controller} csrf={session.csrf} />}
            {open.kind === "editing" &&
              (verlauf ? (
                <Verlauf key={open.page} editing={open} controller={controller} />
              ) : open.media === null ? (
                <Workspace key={open.page} editing={open} controller={controller} title={title} summary={summary} pages={pages} dump={dump} csrf={session.csrf} />
              ) : (
                <MediaWorkspace key={open.page} editing={open} controller={controller} />
              ))}
          </Unbroken>
          <Toast />
        </main>
      </div>
      {narrow && page === null && <Tabs nav={nav} place={place} />}
      <Suche dump={dump} session={session} pages={pages} site={site} today={today} nav={nav} controller={controller} />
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
        <VerlaufButton editing={editing} />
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
      intro={`${editing.movedBy ?? "Jemand"} hat hier etwas veröffentlicht, nachdem du angefangen hast. Bevor du veröffentlichst: Welche Fassung soll gelten?`}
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
