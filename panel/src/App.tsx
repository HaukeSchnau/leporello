import { RegistryContext, useAtomValue } from "@effect/atom-react"
import { useContext, useEffect, useMemo, useSyncExternalStore } from "react"
import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Formular } from "./Formular.tsx"
import { Login } from "./Login.tsx"
import { Panel } from "./Panel.ts"

export function App() {
  const auth = useAtomValue(Panel.authAtom)
  switch (auth.kind) {
    case "checking":
      return <main className="mat" aria-busy="true" />
    case "out":
      return <Login message={auth.message} />
    case "in":
      return <Shell session={auth.session} dump={auth.dump} pages={auth.pages} />
  }
}

// The open Page lives in the URL's hash, so a reload reopens it and the Site serves one index.html.
const pageHash = /^#\/seiten\/(pg_[0-9A-HJKMNP-TV-Z]{26})$/
const subscribeHash = (onChange: () => void) => {
  window.addEventListener("hashchange", onChange)
  return () => window.removeEventListener("hashchange", onChange)
}
const usePageId = () => useSyncExternalStore(subscribeHash, () => pageHash.exec(window.location.hash)?.[1] ?? null)

function Shell(props: { readonly session: Api.Session; readonly dump: Dump.Shape; readonly pages: ReadonlyArray<Api.PageSummary> }) {
  const registry = useContext(RegistryContext)
  const page = usePageId()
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
    <div className="panel" data-page={page === null ? "none" : "open"}>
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
          <button className="ri ri-out" type="button" onClick={() => void Panel.logOut(registry, props.session.csrf)}>
            Abmelden
          </button>
        </nav>
        <main className="mat">
          <Notice />
          {open.kind === "none" && <p className="mat-empty">Wähl links eine Seite aus, die du bearbeiten möchtest.</p>}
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
