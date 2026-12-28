import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { type ReactNode, useContext, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from "react"
import { Abschnitte } from "./Abschnitte.tsx"
import { Accounts } from "./Accounts.tsx"
import { Aenderungen } from "./Aenderungen.tsx"
import { Ahead } from "./Ahead.ts"
import { Anfragen } from "./Anfragen.tsx"
import { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { Assistenten } from "./Assistenten.tsx"
import { Bar } from "./Bar.tsx"
import { Bereich, Sides } from "./Bereich.tsx"
import { Brand, SERVED, useSiteName } from "./Brand.tsx"
import { Conflicts, type Row } from "./Conflicts.tsx"
import { Draft } from "./Draft.ts"
import { Drafts } from "./Drafts.ts"
import { useNarrow } from "./Dock.tsx"
import { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Fassung, namesNew, stackLabel } from "./Fassung.tsx"
import { Forgot } from "./Forgot.tsx"
import { FixedParts } from "./FixedParts.tsx"
import { Formular } from "./Formular.tsx"
import { GoneFields } from "./GoneFields.tsx"
import { Geplant, GeplantLink, GeplantNotice, GeplantOnPage } from "./Geplant.tsx"
import { Here } from "./Here.ts"
import { Beside, Entwurf } from "./Kollegen.tsx"
import { Login } from "./Login.tsx"
import { Logout } from "./Logout.tsx"
import { LogoutFailed } from "./LogoutFailed.tsx"
import { Minimap } from "./Minimap.tsx"
import { Narrowed } from "./Narrowed.ts"
import { Nav } from "./Nav.ts"
import { NewPage } from "./NewPage.tsx"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Papierkorb } from "./Papierkorb.tsx"
import { Leftovers } from "./Leftovers.tsx"
import { Library } from "./Library.ts"
import { MediaWorkspace } from "./Datei.tsx"
import { IsNewer } from "./Dokumente.tsx"
import { Mediathek } from "./Mediathek.tsx"
import { Press } from "./Press.tsx"
import { Rail, Tabs } from "./Rail.tsx"
import { Recent } from "./Recent.ts"
import { Route } from "./Route.ts"
import { Schedule } from "./Schedule.ts"
import { Enrol, SecondFactor } from "./SecondFactor.tsx"
import { Seite } from "./Seite.tsx"
import { Seiten } from "./Seiten.tsx"
import { Server } from "./Server.tsx"
import { conflictAt, Status } from "./Stand.tsx"
import { Start } from "./Start.tsx"
import { Suche } from "./Suche.tsx"
import { Teilen } from "./Teilen.tsx"
import { Toast } from "./Toast.tsx"
import { LanguageSwitch } from "./Uebersetzung.tsx"
import { UploadsLeft, UploadSign } from "./UploadList.tsx"
import { Uploads } from "./Uploads.ts"
import { Unbroken } from "./Unbroken.tsx"
import { Verlauf } from "./Verlauf.tsx"
import { Versions } from "./Versions.ts"
import { Vorschlag, VorschlagRail } from "./Vorschlag.tsx"
import { viewAtom } from "./View.tsx"
import type { Context } from "./Wert.tsx"
import { Welcome } from "./Welcome.tsx"
import { Worded } from "./Worded.tsx"
import { Zugang } from "./Zugang.tsx"

export function App() {
  const route = Route.useRoute()
  const auth = useAtomValue(Panel.authAtom)
  // Whoever logged out leaves no title of a Page behind.
  const isIn = auth.kind === "in"
  useEffect(() => {
    if (!isIn) document.title = SERVED
  }, [isIn])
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
  const places = useRef(new Map<string, { readonly y: number; readonly opened?: { readonly href: string; readonly top: number } }>())
  useEffect(() => {
    const note = () => void places.current.set(window.location.hash, { y: window.scrollY })
    // Lines out of sight have an assumed height, so the entry someone opened tells the place better than a number of pixels.
    const press = (event: MouseEvent) => {
      // Only the way back keeps the place in a list. Whoever goes there anew starts at its top.
      const to = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href^="#/"]:not(.bar-back)') : null
      if (to !== null) places.current.delete(to.hash)
      if (to !== null && to.hash === window.location.hash) window.scrollTo({ top: 0, behavior: "instant" })
      const link = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('main a[href^="#/"]') : null
      if (link !== null) places.current.set(window.location.hash, { y: window.scrollY, opened: { href: link.getAttribute("href") ?? "", top: link.getBoundingClientRect().top } })
    }
    window.addEventListener("scroll", note, { passive: true })
    window.addEventListener("click", press, true)
    return () => {
      window.removeEventListener("scroll", note)
      window.removeEventListener("click", press, true)
    }
  }, [])
  const isFirst = useRef(true)
  useLayoutEffect(() => {
    if (isFirst.current) {
      isFirst.current = false
      return
    }
    const keeps = route.kind === "area" || route.kind === "pages" || route.kind === "library"
    const place = keeps ? places.current.get(window.location.hash) : undefined
    window.scrollTo({ top: place?.y ?? 0, behavior: "instant" })
    const opened = place?.opened
    if (opened === undefined) return
    const align = () => {
      const link = [...document.querySelectorAll('main a[href^="#/"]')].find((candidate) => candidate.getAttribute("href") === opened.href)
      if (link !== undefined) window.scrollBy({ top: link.getBoundingClientRect().top - opened.top, behavior: "instant" })
    }
    align()
    // The lines around it have their real height with the next frame.
    const next = requestAnimationFrame(align)
    return () => cancelAnimationFrame(next)
  }, [route])
}

function Shell(props: Panel.In & { readonly route: Route.Route }) {
  const { session, dump, pages, drafts, today, route } = props
  const isWhole = session.ask === undefined
  // Lists, the search and the start page have what the person may change. The rest is there for links to lead to it.
  const own = useMemo(() => (isWhole ? pages : pages.filter((page) => page.readOnly !== true)), [isWhole, pages])
  const site = props.site?.readOnly === true ? null : props.site
  const registry = useContext(RegistryContext)
  // The open record: a Page, or a file of the library, which the Editor opens the same way.
  const page = route.kind === "page" || route.kind === "media" ? route.id : null
  const seq = route.kind === "page" || route.kind === "media" ? route.seq : null
  // Users, settings and tokens are the agency's. An editor never sees them, even by typing the address.
  const admin = session.account.role === "admin"
  const open = useAtomValue(Editor.openAtom)
  const isComing = open.kind === "loading" && !open.page.startsWith("md_")
  const arriving = useAtomValue(Uploads.uploadsAtom).find((upload) => upload.exchanges?.file === page && Uploads.isActive(upload))
  const verlauf = useAtomValue(Versions.shownAtom)
  const entwurf = useAtomValue(Drafts.shownAtom)
  const narrow = useNarrow()
  const nav = useMemo(() => Nav.make({ dump, pages: own, site, today, session }), [dump, own, site, today, session])
  const siteName = useSiteName(pages)
  usePlaces(route)
  Narrowed.useNarrowed(route)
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
          if (notice !== null) registry.set(Editor.noticeAtom, notice)
        },
      }),
    [registry, session.csrf, session.account.id, dump],
  )

  useEffect(() => controller.start(), [controller])
  useEffect(() => Ahead.listen(registry), [registry])

  const isFresh = useRef(true)
  useEffect(() => {
    if (page === null) controller.close()
    else void controller.open(page)
    if (page !== null) Recent.note(session.account.id, page)
    registry.set(Schedule.planningAtom, false)
    registry.set(Versions.shownAtom, seq !== null)
    registry.set(Drafts.shownAtom, null)
    // The lists show each draft's age. Refreshing them on the way between Pages, never while one is
    // edited, keeps a drag in the Formular from being re-rendered away. The login brought them just now.
    if (!isFresh.current) void Panel.refreshPages(registry)
    isFresh.current = false
  }, [registry, controller, session.account.id, page, seq])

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
  const section = summary === undefined || page === Api.SITE ? undefined : Here.of(pages, nav.areas, summary)
  useEffect(() => {
    if (section !== undefined) registry.set(Here.placeAtom, section)
  }, [registry, section, page])
  const library = useAtomValue(Library.libraryAtom)
  const media = open.kind === "editing" ? open.media : null
  // The list the person comes from knows the kind of a file before the file is read.
  const fileType = media?.record.file.type ?? (library.kind === "loaded" ? library.files.find((file) => file.id === page)?.type : undefined) ?? null
  // A colleague's new Page is in no list but theirs, and shows as their draft.
  const theirs = open.kind === "failed" ? drafts.find((draft) => draft.record === open.page && !draft.mine && draft.created !== undefined) : undefined
  const title = open.kind === "editing" && media !== null ? null : (summary?.title ?? theirs?.title ?? null)
  const place = Nav.placeOf(route, summary, nav, fileType, Api.SITE)
  const item = nav.work.find((candidate) => candidate.key === place)
  // The Site Fields are in no list, so the way back from them leads to the start.
  const shows = page === null ? undefined : nav.shows.get(page)
  const back = item === undefined || page === Api.SITE ? nav.start : item
  const area = route.kind === "area" || route.kind === "new" ? nav.areas.find((candidate) => candidate.name === (route.kind === "area" ? route.name : route.template)) : undefined
  const here = title ?? item?.label
  useEffect(() => {
    document.title = here === undefined || here === siteName ? siteName : `${here} · ${siteName}`
  }, [here, siteName])

  const brand = <Brand name={siteName} />
  const logout = <Logout csrf={session.csrf} pages={pages} controller={controller} />
  const start = <Start dump={dump} session={session} pages={own} site={site} today={today} documents={props.documents} nav={nav} drafts={drafts} narrow={narrow} brand={brand} logout={logout} />
  const screen = ((): ReactNode => {
    switch (route.kind) {
      case "area":
        return area === undefined ? start : <Bereich key={area.name} area={area} above={Areas.above(area, dump, pages)} pages={own} drafts={drafts} today={today} controller={controller} />
      case "pages":
        return !isWhole ? start : <Seiten pages={pages} areas={nav.areas} drafts={drafts} csrf={session.csrf} account={session.account.id} />
      case "library":
        return <Mediathek key={route.only} controller={controller} only={route.only} />
      case "new":
        return !isWhole && area === undefined ? start : <NewPage key={area?.name ?? route.under} session={session} dump={dump} pages={pages} area={area} under={route.under} />
      case "submissions":
        return isWhole ? <Anfragen session={session} /> : start
      case "scheduled":
        return <Geplant controller={controller} csrf={session.csrf} />
      case "proposal":
        return <Vorschlag key={route.id} id={route.id} session={session} dump={dump} pages={pages} />
      case "access":
        return <Zugang key={route.open} session={session} open={route.open} logout={narrow ? logout : null} />
      case "history":
        return <Aenderungen me={session.account.id} pages={pages} site={site} />
      case "trash":
        return <Papierkorb session={session} />
      case "assistants":
        return <Assistenten session={session} />
      case "accounts":
        return admin ? <Accounts session={session} areas={nav.areas.map(({ label }) => label)} siteName={siteName} /> : start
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
            {title !== null && page !== Api.SITE && <span className="bar-page">{shows !== undefined ? Areas.FOR_VISITORS : summary === undefined ? title : PageTree.called(summary)}</span>}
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
              <p className={isComing ? "mat-empty mat-comes" : "mat-empty"} aria-busy="true">
                {arriving !== undefined ? `„${arriving.name}“ wird hochgeladen …` : open.page.startsWith("md_") ? "Die Datei wird geladen …" : "Die Seite wird geladen …"}
              </p>
            )}
            {theirs !== undefined && <Entwurf draft={theirs} controller={controller} onClose={null} />}
            {open.kind === "failed" && theirs === undefined && (
              <p className="problem" role="alert">
                <span className="problem-mk" aria-hidden="true">!</span> {open.message}
              </p>
            )}
            {open.kind === "editing" && open.media === null && <Leftovers key={`left ${open.page}`} page={open.page} pages={pages} site={site} controller={controller} />}
            {open.kind === "editing" && <Beside controller={controller} />}
            {open.kind === "editing" && <RevertConflict editing={open} controller={controller} context={props} />}
            {open.kind === "editing" && open.offered[0] !== undefined && <Offered key={open.offered[0].key} editing={open} copy={open.offered[0]} controller={controller} context={props} />}
            {open.kind === "editing" && <GoneFields gone={open.gone} controller={controller} context={props} />}
            {open.kind === "editing" && <MovedConflict editing={open} controller={controller} context={props} />}
            {open.kind === "editing" && <GeplantOnPage key={`geplant ${open.page}`} controller={controller} csrf={session.csrf} />}
            {open.kind === "editing" && entwurf !== null && <Entwurf key={entwurf.id} draft={entwurf} controller={controller} onClose={() => registry.set(Drafts.shownAtom, null)} />}
            {open.kind === "editing" && entwurf === null && verlauf && <Verlauf key={open.page} editing={open} controller={controller} at={seq} />}
            {open.kind === "editing" && open.media !== null && entwurf === null && !verlauf && <MediaWorkspace key={open.page} editing={open} pages={pages} controller={controller} />}
            {/* The page is asked for beside its record, so its frame is there before the form and stays when that comes. */}
            {shows !== undefined && summary !== undefined && entwurf === null && !verlauf && <Sides area={shows} above={summary} at="page" />}
            {(isComing || (open.kind === "editing" && open.media === null)) && entwurf === null && !verlauf && (
              <Workspace
                key={open.page}
                page={open.page}
                editing={open.kind === "editing" ? open : null}
                controller={controller}
                title={title}
                summary={summary}
                pages={pages}
                dump={dump}
                csrf={session.csrf}
              />
            )}
          </Unbroken>
          <Toast />
        </main>
      </div>
      {narrow && page === null && <Tabs nav={nav} place={place} />}
      <Suche dump={dump} session={session} pages={own} site={site} today={today} nav={nav} controller={controller} />
      <IsNewer controller={controller} />
    </div>
  )
}

/**
 * The open Page's three Surfaces: the outline rail pinned on the left, the page preview in the middle
 * and the fields card on the right. On a narrow screen the card opens in the flow, under its Section, and the
 * rail is the minimap.
 */
function Workspace(props: {
  readonly page: string
  /** Null until the record is there. */
  readonly editing: Editor.Editing | null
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
  const view = useAtomValue(viewAtom)
  const { editing } = props
  const fields = editing?.fields ?? Dump.fieldsOf(props.dump, props.summary?.template ?? "") ?? []
  const hasSections = fields.some((field) => field.type === "sections")
  const [shown, setShown] = useState<Document | null>(null)
  const card = editing === null ? <ComingCard title={props.title} /> : <Formular editing={editing} controller={props.controller} title={props.title} pages={props.pages} dump={props.dump} />
  const anchored = narrow && selected !== null
  return (
    <div className="ws" data-outline={hasSections ? "" : undefined} data-view={view} inert={reopening}>
      {editing !== null && <LanguageSwitch editing={editing} />}
      {editing !== null && hasSections && !narrow && <Abschnitte editing={editing} controller={props.controller} />}
      {editing !== null && hasSections && narrow && <Minimap editing={editing} controller={props.controller} page={shown} />}
      {!anchored && <div className="ws-card">{card}</div>}
      <Seite
        page={props.page}
        pages={props.pages}
        controller={props.controller}
        docked={!narrow}
        anchored={anchored ? card : undefined}
        onShown={setShown}
        header={<Teilen page={props.page} csrf={props.csrf} />}
        footer={editing === null ? null : <FixedParts editing={editing} dump={props.dump} pages={props.pages} />}
      />
    </div>
  )
}

/** The form before its values are there: its name, and lines where its Fields will be. */
function ComingCard({ title }: { readonly title: string | null }) {
  return (
    <section className="card formular comes" aria-hidden="true">
      <header className="card-h">
        <span className="card-t">{title}</span>
      </header>
      <i />
      <i />
      <i />
    </section>
  )
}

/** The draft's Fields a colleague published since: the editor decides for each before Publish. */
function MovedConflict({ editing, controller, context }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly context: Context }) {
  if (editing.moved.length === 0) return null
  const rows: ReadonlyArray<Row> = editing.moved.map((moved) => ({
    page: moved.page,
    field: moved.field,
    lang: moved.lang,
    label: stackLabel(editing, moved) ?? conflictAt(editing, moved.field, moved.lang, moved.page),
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
      confirm="Weiter mit dieser Auswahl"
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
          <div className="cf-l">{stackLabel(mine, difference) ?? conflictAt(mine, difference.field, difference.lang, difference.page)}</div>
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

/** A Publish taken back that found Fields a colleague changed since: nothing is overwritten until the editor decides. */
function RevertConflict({ editing, controller, context }: { readonly editing: Editor.Editing; readonly controller: Editor.Controller; readonly context: Context }) {
  const revert = editing.revert
  if (revert === null) return null
  const conflicting = new Set(revert.conflicts.map(Draft.keyOf))
  const rows: ReadonlyArray<Row> = revert.conflicts.map((conflict) => ({
    page: conflict.page,
    field: conflict.field,
    lang: conflict.lang,
    label: stackLabel(editing, conflict) ?? conflictAt(editing, conflict.field, conflict.lang, conflict.page),
    now: conflict.now,
    mine: revert.changes.find((change) => Draft.keyOf(change) === Draft.keyOf(conflict))?.after,
    show: (value) => <Fassung editing={editing} at={conflict} value={value} context={context} />,
  }))
  const others = revert.changes.filter((change) => !conflicting.has(Draft.keyOf(change))).map((change) => conflictAt(editing, change.field, change.lang, change.page))
  return (
    <Conflicts
      key={revert.id + JSON.stringify(revert.conflicts)}
      heading={`${revert.again ? "Wieder veröffentlichen" : "Zurücknehmen"}: inzwischen geändert`}
      intro="Diese Stellen wurden danach noch einmal geändert. Online ändert sich nichts, bis du entscheidest."
      rows={rows}
      theirs={{ label: "Jetzt online", cta: "Fassung von jetzt behalten" }}
      mine={{ label: revert.again ? "Was wieder online soll" : "Vor der Änderung", cta: revert.again ? "Das wieder veröffentlichen" : "Frühere Fassung zurückholen" }}
      footnote={others.length === 0 ? undefined : `Ohne Rückfrage ${revert.again ? "wieder online" : "zurückgesetzt"}: ${others.join(", ")}.`}
      confirm="So veröffentlichen"
      onConfirm={(choices) => controller.revert(choices)}
      onCancel={controller.cancelRevert}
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

/** The editor's drafts that a colleague took over, or the server discarded after 90 untouched days, until they hide the notice. */
function Discarded(props: { readonly account: string; readonly discarded: ReadonlyArray<Api.Discarded> }) {
  const [dismissed, setDismissed] = useState(() => readDismissed(props.account))
  // A draft that went back and forth says only who has it now.
  const shownNow = props.discarded.filter((record, i) => !dismissed.includes(record.id) && (record.by === null || props.discarded.findIndex((other) => other.by !== null && other.page === record.page) === i))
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
    if (record.by !== null)
      return (
        <p className="notice notice-now" role="status" key={record.id}>
          {record.by} hat deinen Entwurf für {name} übernommen.{" "}
          {record.page !== null && (
            <a className="chipbtn" href={record.page.startsWith("md_") ? `#/medien/${record.page}` : `#/seiten/${record.page}`}>
              Ansehen
            </a>
          )}{" "}
          <Close onClick={() => dismiss(record.id)} />
        </p>
      )
    return (
      <p className="notice notice-gone" role="status" key={record.id}>
        <span className="notice-tag">
          <i className="mk-gone" aria-hidden="true" /> Verworfen
        </span>{" "}
        Dein Entwurf für {name} lag 90 Tage unberührt. Leporello hat ihn verworfen, online hat sich nichts geändert.{" "}
        <Close onClick={() => dismiss(record.id)} />
      </p>
    )
  })
}

const Close = (props: { readonly onClick: () => void }) => (
  <button className="chipbtn" type="button" aria-label="Meldung schließen" onClick={props.onClick}>
    ×
  </button>
)

/** What just happened, and after a draft was discarded, the way to take that back. */
function Notice({ controller }: { readonly controller: Editor.Controller }) {
  const registry = useContext(RegistryContext)
  const notice = useAtomValue(Editor.noticeAtom)
  const discarded = useAtomValue(Editor.discardedAtom)
  // It is about what the person sees now, and would seem to be about whatever they open next.
  useEffect(() => {
    if (notice === null) return
    const at = window.location.hash
    const moved = () => {
      if (window.location.hash === at || registry.get(Editor.noticeAtom) !== notice) return
      registry.set(Editor.noticeAtom, null)
    }
    window.addEventListener("hashchange", moved)
    return () => window.removeEventListener("hashchange", moved)
  }, [registry, notice])
  return notice === null ? null : (
    <p className="notice notice-now" role="status">
      <Worded text={notice} />
      {discarded?.notice === notice && (
        <>
          {" "}
          <Press className="chipbtn" onPress={() => controller.restoreDiscarded()}>
            Rückgängig
          </Press>
        </>
      )}{" "}
      <Close onClick={() => registry.set(Editor.noticeAtom, null)} />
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
