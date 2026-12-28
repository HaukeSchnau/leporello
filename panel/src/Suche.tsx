import { RegistryContext, useAtom, useAtomValue } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import * as Result from "effect/Result"
import { useContext, useEffect, useId, useMemo, useRef, useState } from "react"
import { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import type { Editor } from "./Editor.ts"
import { Finder } from "./Finder.ts"
import { Icon } from "./Icon.tsx"
import { Library } from "./Library.ts"
import type { Nav } from "./Nav.ts"
import { Recent } from "./Recent.ts"
import { Picture } from "./Row.tsx"

// The panel's one search, over whatever is on the screen: Pages, entries of the Areas, documents, photos, what
// the Site Fields hold, and what a person can do. It answers from what the panel has loaded (Finder.ts).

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

/** What a person can do and where they can go, by the words they may use for it. */
const actions = (nav: Nav.Nav, admin: boolean): ReadonlyArray<Finder.Entry> => {
  const go = (key: string, title: string, href: string, icon: Finder.Entry["icon"], also: string): Finder.Entry => ({ key, group: GO, title, where: "", href, icon, also, action: "other" })
  return [
    ...nav.areas.map((area): Finder.Entry => ({ key: `new ${area.name}`, group: DO, title: area.start, where: "", href: Areas.startHref(area), icon: "plus", also: `neu anlegen erstellen ${area.label}`, action: "first" })),
    { key: "new", group: DO, title: "Neue Seite", where: "", href: "#/seiten/neu", icon: "plus", also: "anlegen erstellen", action: "first" },
    ...[nav.start, ...nav.work, ...nav.foot].map((item): Finder.Entry => ({ key: `go ${item.key}`, group: GO, title: item.label, where: "", href: item.href, icon: item.icon, action: "other", ...(item.outside === true ? { outside: true } : {}) })),
    go("go scheduled", "Geplante Änderungen", "#/geplant", "clock", "einplanen zeitplan"),
    go("go password", "Passwort ändern", "#/passwort", "key", "kennwort"),
    go("go security", "Name und Anmeldung", "#/anmeldung", "key", "passkey fingerabdruck authenticator einloggen"),
    go("go assistants", "KI-Assistenten", "#/assistenten", "star", "claude chatgpt"),
    ...(admin ? [go("go team", "Team", "#/konten", "people", "konto benutzer kollegin einladen zugang"), go("go server", "Technik", "#/server", "list", "server")] : []),
  ]
}

function Palette(props: Props & { readonly onClose: () => void }) {
  const { nav, dump, pages, site, today, session, controller, onClose } = props
  const registry = useContext(RegistryContext)
  const id = useId()
  const dialog = useRef<HTMLDialogElement>(null)
  const list = useRef<HTMLDivElement>(null)
  const library = useAtomValue(Library.libraryAtom)
  const values = useAtomValue(siteAtom)
  const [query, setQuery] = useState("")
  const [opened, setOpened] = useState<ReadonlySet<string>>(new Set())
  const [active, setActive] = useState(0)
  useEffect(() => {
    dialog.current?.showModal()
    Library.load(registry)
    if (site !== null) void Effect.runPromise(Effect.result(Api.page(Api.SITE))).then((result) => Result.isSuccess(result) && registry.set(siteAtom, result.success.page.fields))
  }, [registry, site])

  const files = library.kind === "loaded" ? library.files : null
  const label = site?.title ?? "Auf allen Seiten"
  const prepared = useMemo(
    () =>
      Finder.prepare([
        ...actions(nav, session.account.role === "admin"),
        ...Finder.pageEntries(nav.areas, pages, today),
        ...(values === null ? [] : Finder.siteEntries(label, dump.site?.fields ?? [], values)),
        ...Finder.fileEntries(files ?? []),
      ]),
    [nav, session.account.role, pages, today, values, label, dump.site, files],
  )
  const [recent] = useState(() => Recent.read(session.account.id))
  const groups = useMemo((): ReadonlyArray<Finder.Group> => {
    const found = Finder.find(prepared, query, opened)
    if (query.trim() !== "") return found
    const last = recent.flatMap((record) => prepared.filter(({ entry }) => entry.key === record).map(({ entry }) => entry))
    return last.length === 0 ? found : [...found, { label: "Zuletzt offen", hits: last, more: 0 }]
  }, [prepared, query, opened, recent])
  // Every line the arrow keys go through: the hits, and after a group with more of them the way to those.
  const lines = groups.flatMap((group) => [...group.hits.map((entry) => ({ entry, group: group.label })), ...(group.more > 0 ? [{ entry: null, group: group.label }] : [])])
  const at = Math.min(active, lines.length - 1)
  const count = groups.reduce((sum, group) => sum + group.hits.length + group.more, 0)

  const choose = (line: (typeof lines)[number] | undefined) => {
    if (line === undefined) return
    if (line.entry === null) return setOpened(new Set([...opened, line.group]))
    onClose()
    if (line.entry.field !== undefined) controller.openSiteField(line.entry.field)
    else if (line.entry.outside === true) window.open(line.entry.href, "_blank", "noreferrer")
    else window.location.hash = line.entry.href
  }
  const move = (to: number) => {
    setActive(to)
    list.current?.querySelectorAll("[role=option]")[to]?.scrollIntoView({ block: "nearest" })
  }

  let line = -1
  const option = () => {
    const mine = ++line
    return { id: `${id}-${mine}`, role: "option", "aria-selected": mine === at, onClick: () => choose(lines[mine]), onPointerMove: () => mine !== at && setActive(mine) } as const
  }
  return (
    <dialog className="find" ref={dialog} aria-label="Suchen" onClose={onClose} onClick={(event) => event.target === dialog.current && onClose()}>
      <div className="find-top">
        <Icon name="find" />
        <input
          type="text"
          role="combobox"
          autoFocus
          autoComplete="off"
          enterKeyHint="go"
          aria-label="Suchen"
          aria-expanded="true"
          aria-controls={`${id}-list`}
          aria-activedescendant={at < 0 ? undefined : `${id}-${at}`}
          placeholder="Seite, Dokument, Foto, Telefonnummer …"
          value={query}
          onChange={(event) => {
            setQuery(event.currentTarget.value)
            setOpened(new Set())
            move(0)
          }}
          onKeyDown={(event) => {
            if (event.key === "ArrowDown") move((at + 1) % Math.max(lines.length, 1))
            else if (event.key === "ArrowUp") move((at - 1 + lines.length) % Math.max(lines.length, 1))
            else if (event.key === "Enter") choose(lines[at])
            else return
            event.preventDefault()
          }}
        />
        <button className="find-x" type="button" onClick={onClose}>
          Schließen
        </button>
      </div>
      <p className="find-said" role="status">
        {query.trim() !== "" && (count === 0 ? "Nichts gefunden." : count === 1 ? "1 Treffer" : `${count.toLocaleString("de-DE")} Treffer`)}
        {query.trim() !== "" && files === null && library.kind === "loading" && " Dokumente und Fotos kommen gleich dazu."}
      </p>
      <div className="find-list" id={`${id}-list`} role="listbox" aria-label="Treffer" ref={list}>
        {groups.map((group) => (
          <div key={group.label} role="group" aria-labelledby={`${id}-${group.label}`}>
            <div className="find-g" id={`${id}-${group.label}`}>
              {group.label}
            </div>
            {group.hits.map((entry) => (
              <div className="find-o" key={entry.key} {...option()}>
                {entry.thumbnail == null ? <span className="row-ico"><Icon name={entry.icon} /></span> : <Picture src={entry.thumbnail} icon={entry.icon} />}
                <span className="row-t">
                  <span className="row-n">{entry.title}</span>
                  {entry.where !== "" && <small>{entry.where}</small>}
                </span>
              </div>
            ))}
            {group.more > 0 && (
              <div className="find-o find-more" {...option()}>
                {group.more === 1 ? "1 weiteren zeigen" : `${group.more.toLocaleString("de-DE")} weitere zeigen`}
              </div>
            )}
          </div>
        ))}
      </div>
    </dialog>
  )
}
