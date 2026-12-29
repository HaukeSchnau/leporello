import { RegistryContext } from "@effect/atom-react"
import { useCallback, useContext, useEffect, useMemo, useState } from "react"
import { Api } from "./Api.ts"
import { Attempt } from "./Attempt.ts"
import { Days } from "./Days.ts"
import { AtWork } from "./Kollegen.tsx"
import { Latest } from "./Latest.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { People } from "./People.ts"
import { Press } from "./Press.tsx"
import { Row } from "./Row.tsx"
import { Said } from "./Said.ts"

// Who changed what on the whole website, the newest first: by person and by Page, thirty at a time.

/** Where the record of an entry opens, or null for one that is gone or about several Pages. Several files are at the top of the photos or the documents. */
export const recordHref = (entry: Api.HistoryEntry): string | null =>
  entry.library !== undefined ? (entry.library === "image" ? "#/fotos" : "#/dokumente") : entry.record === null || entry.deleted === true ? null : entry.record.startsWith("md_") ? `#/medien/${entry.record}` : `#/seiten/${entry.record}`

export function ChangeRow({ entry, me, href }: { readonly entry: Api.HistoryEntry; readonly me: string; readonly href: string | null }) {
  return (
    <Row
      href={href}
      lead={<span className="who" aria-hidden="true">{People.initials((entry.wrote ?? entry.who).name)}</span>}
      title={entry.title}
      detail={Said.short(entry.what)}
      note={`${People.whose(entry, me)}, ${Days.ago(entry.at)}`}
    />
  )
}

const MOST = 30

export function Aenderungen(props: { readonly me: string; readonly pages: ReadonlyArray<Api.PageSummary>; readonly site: Api.PageSummary | null }) {
  const registry = useContext(RegistryContext)
  const [who, setWho] = useState("")
  const [record, setRecord] = useState("")
  const [entries, setEntries] = useState<ReadonlyArray<Api.HistoryEntry> | null>(null)
  const [people, setPeople] = useState<Api.History["people"]>([])
  const [more, setMore] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)
  const [ask] = useState(Latest.make)
  const read = useCallback(
    (before?: number) => {
      const isNewest = ask()
      return Attempt.run(
        Api.history({ limit: MOST, before, who: who === "" ? null : who, record: record === "" ? null : record }),
        (answer) => {
          if (!isNewest()) return
          setProblem(null)
          setEntries((now) => (before === undefined ? answer.history : [...(now ?? []), ...answer.history]))
          setPeople(answer.people)
          setMore(answer.more)
        },
        (failure) => (typeof failure === "string" ? setProblem(failure) : Panel.signedOut(registry, failure)),
      )
    },
    [registry, ask, who, record],
  )
  useEffect(() => void read(), [read])
  const pages = useMemo(
    () => [...(props.site === null ? [] : [{ id: props.site.id, title: props.site.title ?? "Auf allen Seiten" }]), ...props.pages.filter((page) => page.created !== true).map((page) => ({ id: page.id, title: PageTree.called(page) }))].toSorted((a, b) => a.title.localeCompare(b.title, "de")),
    [props.pages, props.site],
  )
  return (
    <section className="screen" aria-label="Alle Änderungen">
      <header className="screen-h">
        <h1>Alle Änderungen</h1>
      </header>
      <AtWork />
      <div className="narrows">
        <select className="in" aria-label="Von wem" value={who} onChange={(event) => setWho(event.currentTarget.value)}>
          <option value="">Von allen</option>
          {people.map(({ id, name }) => (
            <option key={id} value={id}>
              {id === props.me ? `${name} (du)` : name}
            </option>
          ))}
        </select>
        <select className="in" aria-label="Auf welcher Seite" value={record} onChange={(event) => setRecord(event.currentTarget.value)}>
          <option value="">Auf allen Seiten</option>
          {pages.map(({ id, title }) => (
            <option key={id} value={id}>
              {title}
            </option>
          ))}
        </select>
      </div>
      {problem !== null && (
        <p className="problem" role="alert">
          <span className="problem-mk" aria-hidden="true">!</span> {problem}
        </p>
      )}
      {entries === null && problem === null && <p className="hint" aria-busy="true">Die Änderungen werden geladen …</p>}
      {entries?.length === 0 && <p className="nothing">Hier hat noch niemand etwas geändert.</p>}
      {entries !== null && entries.length > 0 && (
        <ul className="rows" aria-label="Alle Änderungen">
          {entries.map((entry) => {
            const href = recordHref(entry)
            return <ChangeRow key={`${entry.seq} ${entry.record}`} entry={entry} me={props.me} href={href === null || entry.record === null ? href : `${href}/verlauf/${entry.seq}`} />
          })}
        </ul>
      )}
      {more && (
        <Press className="more" onPress={() => read(entries?.at(-1)?.seq)}>
          Ältere zeigen
        </Press>
      )}
    </section>
  )
}
