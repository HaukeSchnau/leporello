import { type ReactNode, useEffect, useMemo, useRef } from "react"
import type { Api } from "./Api.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"

// A look through the library's files, in the library and where a Field picks one: a search, the kinds,
// and the newest files first, some at a time, because a library may hold a thousand.

const PAGE = 60

export interface View {
  readonly query: string
  readonly only: Kind.Kind | "unused" | null
  readonly count: number
}

export const START: View = { query: "", only: null, count: PAGE }

const isUnused = (file: Api.MediaFile) => (file.uses ?? []).length === 0
const matches = (file: Api.MediaFile, only: View["only"]) => only === null || (only === "unused" ? isUnused(file) : Kind.of(file.type) === only)

export function Shelf(props: {
  readonly files: ReadonlyArray<Api.MediaFile>
  readonly view: View
  readonly onView: (view: View) => void
  /** Whether the person narrows the files down by kind and use too. */
  readonly narrows?: boolean
  /** The list, whose items are links or inputs. */
  readonly children: (files: ReadonlyArray<Api.MediaFile>) => ReactNode
}) {
  const { files, view, onView } = props
  const list = useRef<HTMLDivElement>(null)
  const search = useMemo(() => Library.search(files), [files])
  const choices = useMemo(() => {
    const kinds = Kind.ALL.filter((kind) => files.some((file) => Kind.of(file.type) === kind))
    const unused = files.some(isUnused) && !files.every(isUnused)
    return props.narrows !== true || (kinds.length < 2 && !unused) ? [] : [null, ...(kinds.length < 2 ? [] : kinds), ...(unused ? (["unused"] as const) : [])]
  }, [files, props.narrows])
  // A choice whose last file is gone holds nothing back.
  const only = choices.includes(view.only) ? view.only : null
  const found = useMemo(() => search(view.query).filter((file) => matches(file, only)), [search, view.query, only])
  const shown = useMemo(() => found.slice(0, view.count), [found, view.count])

  // The button may go with the last files, so the focus goes on to the first of the new ones.
  const from = useRef<number | null>(null)
  useEffect(() => {
    if (from.current === null) return
    list.current?.querySelectorAll<HTMLElement>("li a, input[type=radio]")[from.current]?.focus({ preventScroll: true })
    from.current = null
  }, [shown])

  return (
    <>
      {files.length > 12 && (
        <input
          className="in lib-search"
          type="search"
          aria-label="Dateien suchen"
          placeholder="Suchen: Titel, Beschreibung oder Seite"
          value={view.query}
          onChange={(event) => onView({ ...view, query: event.currentTarget.value, count: PAGE })}
        />
      )}
      {choices.length > 1 && (
        <div className="lib-kinds" role="group" aria-label="Zeigen">
          {choices.map((choice) => (
            <button className="btn-sm" type="button" key={choice} aria-pressed={choice === only} onClick={() => onView({ ...view, only: choice, count: PAGE })}>
              {choice === null ? "Alle" : choice === "unused" ? "Nicht verwendet" : Kind.PLURAL[choice]}
            </button>
          ))}
        </div>
      )}
      <p className="hint lib-found" role="status">
        {view.query.trim() !== "" && (found.length === 0 ? "Keine Datei passt dazu." : found.length === 1 ? "1 Datei gefunden" : `${found.length.toLocaleString("de-DE")} Dateien gefunden`)}
      </p>
      <div ref={list}>{shown.length > 0 && props.children(shown)}</div>
      {found.length > shown.length && (
        <div className="lib-more">
          <button
            className="btn-sm"
            type="button"
            onClick={() => {
              from.current = shown.length
              onView({ ...view, count: view.count + PAGE })
            }}
          >
            Mehr zeigen
          </button>
          <span className="hint">
            {shown.length.toLocaleString("de-DE")} von {found.length.toLocaleString("de-DE")}
          </span>
        </div>
      )}
    </>
  )
}
