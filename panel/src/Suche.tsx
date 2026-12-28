import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import * as Result from "effect/Result"
import { useContext, useEffect, useMemo, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import type { Editor } from "./Editor.ts"
import { Finder } from "./Finder.ts"
import { Icon, type IconName } from "./Icon.tsx"
import { Library } from "./Library.ts"
import type { Nav } from "./Nav.ts"
import { Recent } from "./Recent.ts"
import { OneTab } from "./OneTab.ts"
import { type Tab, TargetSearch } from "./TargetSearch.tsx"
import { Texts } from "./Texts.ts"
import { Versions } from "./Versions.ts"

// The panel's one search, over whatever is on the screen: Pages, entries of the Areas, documents, photos, what
// the Site Fields hold, and what a person can do. It answers from what the panel has loaded (Finder.ts), and a
// moment later with what the texts of Pages hold (Texts.ts).

export const searchingAtom = Atom.make(false).pipe(Atom.keepAlive)

/** What the Site Fields hold online, read when the search first opens and again each time it does. */
const siteAtom = Atom.make<Readonly<Record<string, unknown>> | null>(null).pipe(Atom.keepAlive)

const isMac = /Mac|iPhone|iPad/.test(navigator.platform)

/** The way to the search in the rail. */
export function SearchEntry() {
  const [, setSearching] = useAtom(searchingAtom)
  return (
    <button className="ri ri-find" type="button" title="Suchen" onClick={() => setSearching(true)}>
      <Icon name="find" />
      <span className="ri-l">Suchen</span>
      <kbd aria-hidden="true">{isMac ? "⌘K" : "Strg K"}</kbd>
    </button>
  )
}

/** The way to the search among a phone's tabs. */
export function SearchTab() {
  const [, setSearching] = useAtom(searchingAtom)
  return (
    <button className="tab" type="button" onClick={() => setSearching(true)}>
      <Icon name="find" />
      <span>Suchen</span>
    </button>
  )
}

interface Props extends Nav.Loaded {
  readonly nav: Nav.Nav
  readonly controller: Editor.Controller
}

/** Opens with Ctrl+K or ⌘K from anywhere; in a rich text with links those keys stay the link's. */
export function Suche(props: Props) {
  const [searching, setSearching] = useAtom(searchingAtom)
  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.defaultPrevented || !(event.ctrlKey || event.metaKey) || event.shiftKey || event.altKey || event.key.toLowerCase() !== "k") return
      event.preventDefault()
      setSearching(true)
    }
    window.addEventListener("keydown", onKey)
    return () => window.removeEventListener("keydown", onKey)
  }, [setSearching])
  return searching ? <Palette {...props} onClose={() => setSearching(false)} /> : null
}

const DO = "Tun"
const GO = "Gehe zu"
const NONE: ReadonlyArray<Api.MediaFile> = []

/** What a person can start, and where they can go, by the words they may use for it. */
const actions = (nav: Nav.Nav, admin: boolean): { readonly toDo: ReadonlyArray<Finder.Action>; readonly toGo: ReadonlyArray<Finder.Action> } => {
  const go = (title: string, href: string, icon: IconName, also = ""): Finder.Action => ({ id: `go ${href}`, group: GO, title, href, icon, also })
  return {
    toDo: [
      ...nav.areas.map((area): Finder.Action => ({ id: `new ${area.name}`, group: DO, title: area.start, href: Areas.startHref(area), icon: "plus", also: `neu anlegen erstellen ${area.label}` })),
      { id: "new", group: DO, title: "Neue Seite", href: "#/seiten/neu", icon: "plus", also: "anlegen erstellen" },
    ],
    toGo: [
      ...[nav.start, ...nav.work, ...nav.foot].map((item) => ({ ...go(item.label, item.href, item.icon), ...(item.outside === true ? { outside: true } : {}) })),
      go("Geplante Änderungen", "#/geplant", "clock", "einplanen zeitplan"),
      go("Passwort ändern", "#/passwort", "key", "kennwort"),
      go("Dein Name", "#/name", "people", "heißen umbenennen"),
      go("Gesicht, Fingerabdruck und Handy", "#/anmeldung", "key", "anmeldung passkey face id windows hello authenticator einloggen handy zweiter nachweis"),
      go("KI-Assistenten", "#/assistenten", "star", "claude chatgpt"),
      ...(admin ? [go("Team", "#/konten", "people", "konto benutzer kollegin kollege jemanden einladen zugang beenden sperren passwort zurücksetzen vergessen handy verloren blatt"), go("Technik", "#/server", "list", "server alles in ordnung fehler problem sicherung backup prüfen")] : []),
    ],
  }
}

function Palette(props: Props & { readonly onClose: () => void }) {
  const { nav, dump, pages, site, today, session, controller, onClose } = props
  const registry = useContext(RegistryContext)
  const dialog = useRef<HTMLDialogElement>(null)
  const library = useAtomValue(Library.libraryAtom)
  const values = useAtomValue(siteAtom)
  const [opened, setOpened] = useState<Finder.Opened>({ query: "", groups: [] })
  useEffect(() => {
    dialog.current?.showModal()
    Library.load(registry)
    if (site !== null) void Effect.runPromise(Effect.result(Api.page(Api.SITE))).then((result) => Result.isSuccess(result) && registry.set(siteAtom, result.success.page.fields))
  }, [registry, site])

  const files = library.kind === "loaded" ? library.files : NONE
  const [recent] = useState(() => Recent.read(session.account.id))
  const find = useMemo(
    () =>
      Finder.make({
        areas: nav.areas,
        pages,
        today,
        files,
        site: values === null ? [] : Finder.siteHits(site?.title ?? "Auf allen Seiten", dump.site?.fields ?? [], values),
        ...actions(nav, session.account.role === "admin"),
        recent,
      }),
    [nav, pages, today, files, values, site?.title, dump.site, session.account.role, recent],
  )
  const [query, setQuery] = useState("")
  const texts = Texts.useTexts(query)
  const found = texts === "failed" ? undefined : texts
  const tabs = useMemo((): ReadonlyArray<Tab<Finder.Hit>> => [{ key: "all", label: "Treffer", options: (typed) => find(typed, opened, found) }], [find, opened, found])
  const isEmpty = useMemo(() => find(query, opened, found).length === 0, [find, query, opened, found])

  const choose = (hit: Finder.Hit) => {
    if (hit.rest !== undefined) return setOpened({ query: hit.rest, groups: [...(opened.query === hit.rest ? opened.groups : []), hit.group] })
    onClose()
    if (hit.at !== undefined) {
      registry.set(Versions.shownAtom, false)
      controller.openAt(hit.at.page, hit.at.field, null, hit.at.lang)
    } else if (hit.field !== undefined) controller.openSiteField(hit.field)
    else if (hit.outside === true) window.open(hit.href, OneTab.WEBSITE)
    else window.location.hash = hit.href
  }
  return (
    <dialog className="find" ref={dialog} aria-label="Suchen" onClose={onClose} onClick={(event) => event.target === dialog.current && onClose()}>
      <TargetSearch
        tabs={tabs}
        label="Suchen"
        placeholder="Wort, Name, Datum, Telefonnummer …"
        onQuery={setQuery}
        note={texts === "failed" ? "In den Texten ließ sich gerade nicht suchen." : texts === null && isEmpty ? "Sucht in Texten und Fotos …" : undefined}
        onChoose={choose}
        onClose={onClose}
        close="Schließen"
      />
      {library.kind === "loading" && <p className="hint find-wait">Dokumente und Fotos kommen gleich dazu.</p>}
    </dialog>
  )
}
