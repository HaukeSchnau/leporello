import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useMemo } from "react"
import { Accounts } from "./Accounts.tsx"
import type { Api } from "./Api.ts"
import { ChangePassword } from "./ChangePassword.tsx"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Forgot } from "./Forgot.tsx"
import { Formular } from "./Formular.tsx"
import { Login } from "./Login.tsx"
import { Panel } from "./Panel.ts"
import { Route } from "./Route.ts"
import { Welcome } from "./Welcome.tsx"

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
    case "in":
      return <Shell session={auth.session} dump={auth.dump} pages={auth.pages} route={route} />
  }
}

function Shell(props: { readonly session: Api.Session; readonly dump: Dump.Shape; readonly pages: ReadonlyArray<Api.PageSummary>; readonly route: Route.Route }) {
  const registry = useContext(RegistryContext)
  const page = props.route.kind === "page" ? props.route.id : null
  // Users, settings and tokens are the agency's. An editor never sees them, even by typing the address.
  const admin = props.session.account.role === "admin"
  const accounts = admin && props.route.kind === "accounts"
  const password = props.route.kind === "password"
  const open = useAtomValue(Editor.openAtom)
  const controller = useMemo(
    () =>
      Editor.make({
        registry,
        csrf: props.session.csrf,
        dump: props.dump,
        onUnauthorized: () => Panel.signedOut(registry),
        onPublished: () => void Panel.refreshPages(registry),
      }),
    [registry, props.session.csrf, props.dump],
  )

  useEffect(() => {
    if (page === null) registry.set(Editor.openAtom, { kind: "none" })
    else void controller.open(page)
  }, [registry, controller, page])

  useEffect(() => {
    // Closing or hiding the tab sends what typing has not saved yet, so nothing is lost.
    const onHide = () => document.visibilityState === "hidden" && controller.flushOnExit()
    window.addEventListener("pagehide", controller.flushOnExit)
    document.addEventListener("visibilitychange", onHide)
    return () => {
      window.removeEventListener("pagehide", controller.flushOnExit)
      document.removeEventListener("visibilitychange", onHide)
    }
  }, [controller])

  const title = props.pages.find((summary) => summary.id === page)?.title ?? null

  return (
    <div className="panel" data-page={page === null && !accounts && !password ? "none" : "open"}>
      <header className="bar">
        <a className="bar-site" href="#/">
          <Mark />
          <span className="bar-name">Leporello</span>
        </a>
        {title !== null && <span className="bar-page">{title}</span>}
        {open.kind === "editing" && <Status controller={controller} />}
      </header>
      <div className="body">
        <nav className="rail" aria-label="Seiten">
          <h2 className="rail-h">Seiten</h2>
          <ul>
            {props.pages.map((summary) => (
              <li key={summary.id}>
                <a className="ri" href={`#/seiten/${summary.id}`} aria-current={summary.id === page ? "page" : undefined}>
                  {summary.title ?? summary.path}
                </a>
              </li>
            ))}
          </ul>
          {admin && (
            <>
              <h2 className="rail-h">Verwaltung</h2>
              <ul>
                <li>
                  <a className="ri" href="#/konten" aria-current={accounts ? "page" : undefined}>
                    Konten
                  </a>
                </li>
              </ul>
            </>
          )}
          <a className="ri ri-pw" href="#/passwort" aria-current={password ? "page" : undefined}>
            Passwort ändern
          </a>
          <button className="ri ri-out" type="button" onClick={() => void Panel.logOut(registry, props.session.csrf)}>
            Abmelden
          </button>
        </nav>
        <main className="mat">
          <Notice />
          {accounts && <Accounts session={props.session} />}
          {password && <ChangePassword session={props.session} />}
          {open.kind === "none" && !accounts && !password && <p className="mat-empty">Wähl links eine Seite aus, die du bearbeiten möchtest.</p>}
          {open.kind === "loading" && <p className="mat-empty" aria-busy="true">Die Seite wird geladen …</p>}
          {open.kind === "failed" && (
            <p className="problem" role="alert">
              <span className="problem-mk" aria-hidden="true">!</span> {open.message}
            </p>
          )}
          {open.kind === "editing" && <Formular key={open.page} editing={open} controller={controller} title={title} />}
        </main>
      </div>
    </div>
  )
}

const plural = (n: number) => `${n} ${n === 1 ? "Änderung" : "Änderungen"}`

function Status({ controller }: { readonly controller: Editor.Controller }) {
  const count = useAtomValue(Editor.countAtom)
  const published = useAtomValue(Editor.publishedAtom)
  const saving = useAtomValue(Editor.savingAtom)
  const canUndo = useAtomValue(Editor.canUndoAtom)
  const hasProblems = useAtomValue(Editor.hasProblemsAtom)
  const state = count > 0 ? "edit" : published ? "pub" : "clean"
  const label = count > 0 ? `${plural(count)}, nicht veröffentlicht` : published ? "Veröffentlicht. Die Seite ist online." : "Alles ist veröffentlicht"

  return (
    <>
      <div className="bar-status" data-state={state} role="status">
        <i className="dot" aria-hidden="true" />
        <span>{label}</span>
        {count > 0 && <small>{saving === "saving" ? "Wird gespeichert …" : saving === "failed" ? "Nicht gespeichert, neuer Versuch gleich" : "Gespeichert"}</small>}
      </div>
      <div className="bar-acts">
        <button className="btn-sec" type="button" onClick={controller.undo} disabled={!canUndo}>
          Schritt zurück
        </button>
        <button className="btn-pub" type="button" onClick={() => void controller.publish()} disabled={count === 0 || hasProblems}>
          Veröffentlichen
        </button>
      </div>
    </>
  )
}

function Notice() {
  const notice = useAtomValue(Editor.noticeAtom)
  return notice === null ? null : (
    <p className="notice" role="status">
      {notice}
    </p>
  )
}

function Mark() {
  return (
    <svg className="mark" viewBox="0 0 24 16" aria-hidden="true">
      <path d="M2 3h6v10H2zM9 3h6v10H9zM16 3h6v10h-6z" fill="none" stroke="currentColor" strokeWidth="1.4" />
    </svg>
  )
}
