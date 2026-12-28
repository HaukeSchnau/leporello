import { useAtom, useAtomValue } from "@effect/atom-react"
import * as Atom from "effect/reactivity/Atom"
import { type ReactNode, useMemo, useState } from "react"
import type { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { Days } from "./Days.ts"
import type { Editor } from "./Editor.ts"
import { Icon } from "./Icon.tsx"
import { PageDeletion } from "./Loeschen.tsx"
import { OneTab } from "./OneTab.ts"
import { Picture, Row } from "./Row.tsx"
import { Schedule } from "./Schedule.ts"

interface View {
  readonly only: Areas.Only
  readonly query: string
}
const START: View = { only: { kind: "all" }, query: "" }

/** What the person looked for in each Area, kept while they open an entry and come back (Narrowed.ts). */
export const viewsAtom = Atom.make<Readonly<Record<string, View>>>({}).pipe(Atom.keepAlive)

/** Who has something waiting on which Page, for the words of a list. */
export const useWaiting = (drafts: ReadonlyArray<Api.TeamDraft>): Areas.Waiting => {
  const scheduled = useAtomValue(Schedule.listAtom)?.scheduled
  return useMemo(() => ({ drafts, scheduled: scheduled ?? [] }), [drafts, scheduled])
}

/** The day of an event as a leaf of a calendar. */
export function Leaf({ date }: { readonly date: string | null }) {
  const leaf = date === null ? null : Days.leaf(date)
  return (
    <span className="leaf" aria-hidden="true">
      {leaf === null ? (
        <Icon name="calendar" />
      ) : (
        <>
          <span>{leaf.day}</span>
          <small>{leaf.month}</small>
        </>
      )}
    </span>
  )
}

export function AreaRow({ area, row, today, act }: { readonly area: Areas.Area; readonly row: Areas.Row; readonly today: string; readonly act?: ReactNode }) {
  return (
    <Row
      href={row.href}
      lead={area.looksAhead ? <Leaf date={row.date} /> : <Picture src={row.thumbnail} icon={area.icon} />}
      title={row.title}
      detail={Areas.detail(area, row, today)}
      state={row.state}
      act={act}
    />
  )
}

/** The two sides of an Area: its entries, and the Page that shows them to visitors. */
export function Sides({ area, above, at }: { readonly area: Areas.Area; readonly above: Api.PageSummary; readonly at: "entries" | "page" }) {
  const visited = Object.values(above.urls)[0]
  if (above.readOnly === true && visited === undefined) return null
  return (
    <nav className="sides" aria-label={area.label}>
      <a href={Areas.href(area)} aria-current={at === "entries" ? "page" : undefined}>
        Einträge
      </a>
      {/* Who may not change that Page looks at it on the website itself. */}
      <a href={above.readOnly === true ? visited : `#/seiten/${above.id}`} aria-current={at === "page" ? "page" : undefined} {...(above.readOnly === true ? { target: OneTab.WEBSITE } : {})}>
        {Areas.FOR_VISITORS}
      </a>
    </nav>
  )
}

/** The Pages of an Area as a list: narrowed by an option or to what is not online, and searched by all its lines show. */
export function Bereich(props: { readonly area: Areas.Area; /** The Page its entries lie below, which shows them to visitors. */ readonly above: Api.PageSummary | undefined; readonly pages: ReadonlyArray<Api.PageSummary>; readonly drafts: ReadonlyArray<Api.TeamDraft>; readonly today: string; readonly controller: Editor.Controller }) {
  const { area, pages, today } = props
  const [doomed, setDoomed] = useState<Api.PageSummary | null>(null)
  const waiting = useWaiting(props.drafts)
  const [views, setViews] = useAtom(viewsAtom)
  const view = views[area.name] ?? START
  const setView = (next: View) => setViews({ ...views, [area.name]: next })
  const all = useMemo(() => Areas.rows(area, pages, waiting), [area, pages, waiting])
  const isWaiting = Areas.waitingIn(all)
  // A choice whose last line is gone holds nothing back.
  const only = view.only.kind === "drafts" && isWaiting === 0 ? START.only : view.only
  const found = useMemo(() => Areas.narrowed(area, all, only, view.query, today), [area, all, only, view.query, today])
  const { ahead, over } = useMemo(() => (area.looksAhead ? Areas.split(found, today) : { ahead: found, over: [] }), [area, found, today])
  const isNarrowed = only.kind !== "all" || view.query.trim() !== ""
  const list = (rows: ReadonlyArray<Areas.Row>, label: string) => (
    <ul className="rows" aria-label={label}>
      {rows.map((row) => (
        <AreaRow key={row.id} area={area} row={row} today={today} act={<Delete page={pages.find((page) => page.id === row.id)} onPress={setDoomed} />} />
      ))}
    </ul>
  )
  const chip = (label: string, value: Areas.Only) => (
    <button
      className="chip"
      type="button"
      key={label}
      // "Alle" is all of them, so it lets go of what was typed as well.
      aria-pressed={JSON.stringify(value) === JSON.stringify(only) && (value.kind !== "all" || !isNarrowed)}
      onClick={() => setView(value.kind === "all" ? START : { ...view, only: value })}
    >
      {label}
    </button>
  )

  return (
    <section className="screen" aria-label={area.label}>
      <header className="screen-h">
        <h1>{area.label}</h1>
        <a className="btn-pri btn-ico" href={Areas.startHref(area)}>
          <Icon name="plus" />
          {area.start}
        </a>
      </header>
      {props.above !== undefined && <Sides area={area} above={props.above} at="entries" />}
      <div className="narrows">
        {(area.options.size > 0 || isWaiting > 0) && (
          <div className="chips" role="group" aria-label="Zeigen">
            {chip("Alle", { kind: "all" })}
            {[...area.options].map(([value, label]) => chip(label, { kind: "option", value }))}
            {isWaiting > 0 && chip("Entwürfe", { kind: "drafts" })}
          </div>
        )}
        <input
          className="in narrows-q"
          type="search"
          aria-label={`${area.label} durchsuchen`}
          placeholder="Titel, Monat, Jahr …"
          value={view.query}
          onChange={(event) => setView({ ...view, query: event.currentTarget.value })}
        />
      </div>
      <p className="hint found">
        <span role="status">{isNarrowed && (found.length === 0 ? "Nichts gefunden." : `${found.length.toLocaleString("de-DE")} von ${all.length.toLocaleString("de-DE")}`)}</span>{" "}
        {isNarrowed && (
          <button className="chipbtn" type="button" onClick={() => setView(START)}>
            Alle zeigen
          </button>
        )}
      </p>
      {all.length === 0 && <p className="nothing">Hier ist noch nichts.</p>}
      {area.looksAhead && ahead.length > 0 && <h2>Kommen noch</h2>}
      {area.looksAhead && ahead.length === 0 && over.length > 0 && !isNarrowed && <p className="nothing">Gerade steht nichts an.</p>}
      {ahead.length > 0 && list(ahead, area.looksAhead ? "Kommen noch" : area.label)}
      {over.length > 0 && <h2>Vorbei</h2>}
      {over.length > 0 && list(over, "Vorbei")}
      {doomed !== null && <PageDeletion page={doomed} controller={props.controller} onClose={() => setDoomed(null)} />}
    </section>
  )
}

/** Deletes an entry from its line. A draft that was never online is discarded where it is written. */
function Delete({ page, onPress }: { readonly page: Api.PageSummary | undefined; readonly onPress: (page: Api.PageSummary) => void }) {
  if (page === undefined || page.created === true) return null
  return (
    <button className="row-act" type="button" aria-haspopup="dialog" aria-label={`„${page.title ?? "Ohne Titel"}“ löschen`} title="Löschen" onClick={() => onPress(page)}>
      <Icon name="trash" />
    </button>
  )
}
