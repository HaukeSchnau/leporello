import { type ReactNode, useEffect, useMemo, useRef } from "react"
import type { Api } from "./Api.ts"
import { Library } from "./Library.ts"

// A look through the library's files, in the library and where a Field picks one: a search, a few choices
// that narrow them down, and some at a time, because a library may hold a thousand.

const PAGE = 60

export interface View {
  readonly query: string
  /** The choice that narrows the files down, by its key. */
  readonly only: string | null
  readonly count: number
}

export const START: View = { query: "", only: null, count: PAGE }

export interface Choice {
  readonly key: string
  readonly label: string
  readonly takes: (file: Api.MediaFile) => boolean
}

export const isUnused = (file: Api.MediaFile) => (file.uses ?? []).length === 0

const NONE: ReadonlyArray<Choice> = []

export function Shelf(props: {
  readonly files: ReadonlyArray<Api.MediaFile>
  readonly view: View
  readonly onView: (view: View) => void
  /** What the person narrows the files down by. One that takes none of them, or all, isn't offered. */
  readonly choices?: ReadonlyArray<Choice>
  readonly search: string
  /** Whether the person starts by searching, with the cursor in the box. */
  readonly startsWithSearch?: boolean
  /** The list, whose items are links or inputs, and every file found. */
  readonly children: (shown: ReadonlyArray<Api.MediaFile>, found: ReadonlyArray<Api.MediaFile>) => ReactNode
}) {
  const { files, view, onView } = props
  const list = useRef<HTMLDivElement>(null)
  const search = useMemo(() => Library.search(files), [files])
  const all = props.choices ?? NONE
  const choices = useMemo(() => all.filter(({ takes }) => files.some(takes) && !files.every(takes)), [files, all])
  // A choice whose last file is gone holds nothing back.
  const only = choices.find(({ key }) => key === view.only)
  const isSearched = view.query.trim() !== ""
  const found = useMemo(() => search(view.query).filter((file) => only === undefined || only.takes(file)), [search, view.query, only])
  const shown = useMemo(() => found.slice(0, view.count), [found, view.count])

  // The button may go with the last files, so the focus goes on to the first of the new ones.
  const from = useRef<number | null>(null)
  useEffect(() => {
    if (from.current === null) return
    list.current?.querySelectorAll<HTMLElement>("li a, input[type=radio], .img-pick input")[from.current]?.focus({ preventScroll: true })
    from.current = null
  }, [shown])

  return (
    <>
      {(props.startsWithSearch === true || files.length > 12) && (
        <input
          className="in lib-search"
          type="search"
          autoFocus={props.startsWithSearch}
          aria-label={props.search}
          placeholder={props.search}
          value={view.query}
          onChange={(event) => onView({ ...view, query: event.currentTarget.value, count: PAGE })}
        />
      )}
      {choices.length > 0 && (
        <div className="lib-kinds" role="group" aria-label="Zeigen">
          {[null, ...choices].map((choice) => (
            <button className="btn-sm" type="button" key={choice?.key ?? ""} aria-pressed={choice === (only ?? null) && (choice !== null || !isSearched)} onClick={() => onView(choice === null ? START : { ...view, only: choice.key, count: PAGE })}>
              {choice?.label ?? "Alle"}
            </button>
          ))}
        </div>
      )}
      <p className="hint lib-found">
        <span role="status">{isSearched && (found.length === 0 ? "Nichts passt dazu." : `${found.length.toLocaleString("de-DE")} von ${files.length.toLocaleString("de-DE")}`)}</span>{" "}
        {isSearched && (
          <button className="chipbtn" type="button" onClick={() => onView(START)}>
            Alle zeigen
          </button>
        )}
      </p>
      <div ref={list}>{shown.length > 0 && props.children(shown, found)}</div>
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
