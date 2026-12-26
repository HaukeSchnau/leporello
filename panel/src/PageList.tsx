import { closestCenter, type CollisionDetection, DndContext, type DndContextProps, type DragEndEvent, KeyboardCode, type KeyboardCoordinateGetter, KeyboardSensor, PointerSensor, type UniqueIdentifier, useSensor, useSensors } from "@dnd-kit/core"
import { arrayMove, SortableContext, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type ReactNode, useContext, useEffect, useMemo, useRef, useState } from "react"
import { Grip } from "./Abschnitte.tsx"
import { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Latest } from "./Latest.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { needsTranslation, PageOpen } from "./Uebersetzung.tsx"
import { Visibility } from "./Visibility.ts"

/** A draft's age as the panel says it. */
export const draftAge = (days: number | null) => (days === null || days === 0 ? "Entwurf von heute" : days === 1 ? "Entwurf von gestern" : `Entwurf von vor ${days} Tagen`)

const nameOf = (page: Api.PageSummary) => page.title ?? page.path

/** How many of a folder's Pages show that are listed by a date, before the person asks for the rest. */
const NEWEST = 20

/** The folders someone opened, by path, which the browser keeps for their next visit. */
const foldersKey = (account: string) => `leporello.folders.${account}`
const readFolders = (account: string): ReadonlyArray<string> => {
  try {
    const stored: unknown = JSON.parse(localStorage.getItem(foldersKey(account)) ?? "[]")
    return Array.isArray(stored) ? stored.filter((path) => typeof path === "string") : []
  } catch {
    return []
  }
}

/** Which folders stand open: those someone opened, and those on the way to the Page opened last until they close one. */
const useFolders = (account: string, current: string | undefined) => {
  const [opened, setOpened] = useState(() => readFolders(account))
  // Leaving a Page keeps the list as it is, so the person finds their place in it again.
  const [openPath, setOpenPath] = useState(current)
  if (current !== undefined && current !== openPath) setOpenPath(current)
  const [closed, setClosed] = useState<{ readonly on: string | undefined; readonly paths: ReadonlyArray<string> }>({ on: undefined, paths: [] })
  const isOnTheWay = (path: string) => openPath?.startsWith(`${path}/`) === true
  const closedHere = closed.on === openPath ? closed.paths : []
  const isOpen = (path: string) => opened.includes(path) || (isOnTheWay(path) && !closedHere.includes(path))
  const toggle = (path: string) => {
    const next = isOpen(path) ? opened.filter((other) => other !== path) : [...opened, path]
    setClosed({ on: openPath, paths: isOpen(path) ? [...closedHere, path] : closedHere.filter((other) => other !== path) })
    setOpened(next)
    try {
      localStorage.setItem(foldersKey(account), JSON.stringify(next))
    } catch {
      // The folders are closed again on the next visit.
    }
  }
  return { isOpen, isOnTheWay, toggle }
}

/** What the last move did, and the Change set "Rückgängig" takes back. */
interface Moved {
  readonly text: string
  readonly undo?: { readonly id: string; readonly page: string }
}

interface ListProps {
  readonly pages: ReadonlyArray<Api.PageSummary>
  /** The Page that is open. */
  readonly current: string | null
}

/**
 * The Pages of the Site as the visitors' menu orders them, child Pages folded away under their parent. A
 * handle moves a Page among its siblings, and the new order is online at once. A search finds a Page in the
 * whole Site and says where it lies.
 */
export function PageList(props: ListProps & {
  /** Shows the Pages with something left to translate, and what, in place of the folders. */
  readonly untranslated: boolean
  readonly csrf: string
  readonly account: string
}) {
  const { pages, csrf, current } = props
  const registry = useContext(RegistryContext)
  const list = useRef<HTMLDivElement>(null)
  const [query, setQuery] = useState("")
  const [shownFor, setShownFor] = useState(current)
  // What was looked for is found, so the list shows it in its place.
  if (shownFor !== current) {
    setShownFor(current)
    if (current !== null) setQuery("")
  }
  const folders = useMemo(() => PageTree.folders(pages), [pages])
  const { isOpen, isOnTheWay, toggle } = useFolders(props.account, pages.find((page) => page.id === current)?.path)
  useEffect(() => {
    list.current?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: "nearest" })
  }, [current])
  const [moved, setMoved] = useState<Moved | null>(null)
  const [asking] = useState(Latest.make)

  /** Runs one change of the order and shows what became of it, unless the person has made another one since. */
  const run = async (change: Effect.Effect<Moved | null, Effect.Error<ReturnType<typeof Api.revert>>>) => {
    const isNewest = asking()
    setMoved(null)
    const result = await Effect.runPromise(Effect.result(change))
    if (!isNewest()) return
    if (Result.isSuccess(result)) setMoved(result.success)
    else if (result.failure._tag === "Api.Unauthorized") return Panel.signedOut(registry, result.failure)
    else setMoved({ text: result.failure._tag === "Api.Refused" ? result.failure.message : "Die Reihenfolge ließ sich gerade nicht ändern. Versuch es gleich noch einmal." })
    await Panel.refreshPages(registry)
  }
  const move = (under: string | null, ids: ReadonlyArray<string>, page: Api.PageSummary) => {
    Panel.reorderPages(registry, ids)
    void run(
      Api.orderPages({ csrf, under, pages: ids }).pipe(
        Effect.map((id) => (id === null ? null : { text: `„${nameOf(page)}“ steht jetzt an Stelle ${ids.indexOf(page.id) + 1}. Das ist schon online.`, undo: { id, page: page.id } })),
      ),
    )
  }

  return (
    <>
      <input
        className="ri-search"
        type="search"
        aria-label="Seite suchen"
        placeholder="Seite suchen"
        value={query}
        onChange={(event) => setQuery(event.currentTarget.value)}
        onKeyDown={(event) => {
          if (event.key === "Escape") setQuery("")
          else if (event.key === "Enter") list.current?.querySelector<HTMLElement>("a")?.click()
        }}
      />
      <div className="ri-list" ref={list}>
        {query.trim() !== "" ? (
          <Found pages={PageTree.search(pages, query.trim())} all={pages} current={current} />
        ) : props.untranslated ? (
          <ul>
            {pages.filter(needsTranslation).map((page) => (
              <li key={page.id}>
                <PageLink page={page} current={current} />
                <PageOpen page={page} />
              </li>
            ))}
          </ul>
        ) : (
          <Siblings {...props} folders={folders} depth={0} isOpen={isOpen} isOnTheWay={isOnTheWay} onToggle={toggle} onMove={move} />
        )}
        {moved !== null && (
          <p className="ri-moved" role="status">
            {moved.text}
            {moved.undo !== undefined && (
              <>
                {" "}
                <button
                  className="chipbtn"
                  type="button"
                  onClick={() => moved.undo !== undefined && void run(Api.revert({ csrf, ...moved.undo }).pipe(Effect.as({ text: "Die Reihenfolge ist wieder wie vorher." })))}
                >
                  Rückgängig
                </button>
              </>
            )}
          </p>
        )}
      </div>
    </>
  )
}

/** The Pages a search found, each with the folders it lies in. */
function Found(props: { readonly pages: ReadonlyArray<Api.PageSummary>; readonly all: ReadonlyArray<Api.PageSummary>; readonly current: string | null }) {
  const count = props.pages.length
  return (
    <>
      <p className="ri-found" role="status">
        {count === 0 ? "Keine Seite gefunden." : count === 1 ? "1 Seite gefunden" : `${count} Seiten gefunden`}
      </p>
      <ul>
        {props.pages.map((page) => (
          <li key={page.id}>
            <PageLink page={page} current={props.current}>
              <small className="ri-what">{PageTree.trail(props.all, page.path) || PageTree.url(page.path)}</small>
            </PageLink>
          </li>
        ))}
      </ul>
    </>
  )
}

interface SiblingsProps extends ListProps {
  readonly folders: ReadonlyArray<PageTree.Folder>
  readonly depth: number
  readonly isOpen: (path: string) => boolean
  readonly isOnTheWay: (path: string) => boolean
  readonly onToggle: (path: string) => void
  readonly onMove: (under: string | null, ids: ReadonlyArray<string>, page: Api.PageSummary) => void
}

/** What a screen reader hears while a Page moves. `position` counts from 1. */
const movesAloud = (name: (id: UniqueIdentifier) => string, position: (id: UniqueIdentifier) => number): NonNullable<DndContextProps["accessibility"]> => ({
  screenReaderInstructions: { draggable: "Mit der Leertaste nimmst du die Seite auf, mit den Pfeiltasten verschiebst du sie, mit der Leertaste legst du sie ab. Escape bricht ab." },
  announcements: {
    onDragStart: ({ active }) => `${name(active.id)} aufgenommen.`,
    onDragOver: ({ active, over }) => (over === null ? `${name(active.id)} ist über keiner Stelle.` : `${name(active.id)} ist jetzt an Stelle ${position(over.id)}.`),
    onDragEnd: ({ active, over }) => (over === null ? `${name(active.id)} abgelegt.` : `${name(active.id)} an Stelle ${position(over.id)} abgelegt.`),
    onDragCancel: ({ active }) => `Verschieben abgebrochen. ${name(active.id)} bleibt, wo sie war.`,
  },
})

/** The sibling the arrow keys have moved a Page onto, or null while they haven't. */
interface Aim {
  current: string | null
}

/**
 * An arrow key moves a Page onto the next sibling, centre on centre. The sibling counts from the last key
 * press: dnd-kit's `over` follows only once the list has rendered, so a quick second press would name the
 * same sibling again.
 */
const onePlaceAlong =
  (ids: ReadonlyArray<string>, aim: Aim): KeyboardCoordinateGetter =>
  (event, { active, context: { collisionRect, droppableRects } }) => {
    if (event.code !== KeyboardCode.Up && event.code !== KeyboardCode.Down) return undefined
    event.preventDefault()
    const next = ids[ids.indexOf(aim.current ?? String(active)) + (event.code === KeyboardCode.Up ? -1 : 1)]
    const rect = next === undefined ? undefined : droppableRects.get(next)
    if (next === undefined || rect === undefined || collisionRect === null) return undefined
    aim.current = next
    return { x: rect.left, y: rect.top + (rect.height - collisionRect.height) / 2 }
  }

/** What the arrow keys aim at, wherever the row is on its way there, or what is closest to the pointer. */
const aimedAt =
  (aim: Aim): CollisionDetection =>
  (args) =>
    aim.current === null ? closestCenter(args) : [{ id: aim.current }]

/** What lies in one folder. Its live Pages change places with each other alone, so each folder is a list of its own to dnd-kit. */
function Siblings(props: SiblingsProps) {
  const { folders, depth, ...list } = props
  const [all, setAll] = useState(false)
  const isDated = ({ page }: PageTree.Folder) => page !== null && PageTree.isDated(page)
  const dated = folders.filter(isDated)
  // The open Page and one with a draft always show, however old.
  const rest = all ? [] : dated.slice(NEWEST).filter((folder) => folder.page?.id !== props.current && !props.isOnTheWay(folder.path) && ![folder.page, ...pagesIn(folder)].some((page) => page?.draft !== undefined))
  const movable = folders.flatMap(({ page }) => (page !== null && PageTree.isMovable(page) ? [page] : []))
  const ids = movable.map((page) => page.id)
  const position = (id: UniqueIdentifier) => ids.indexOf(String(id)) + 1
  const aim = useRef<string | null>(null)
  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 4 } }),
    useSensor(KeyboardSensor, { coordinateGetter: onePlaceAlong(ids, aim), scrollBehavior: "auto" }),
  )
  const onDragEnd = ({ active, over }: DragEndEvent) => {
    const page = movable.find((candidate) => candidate.id === active.id)
    const onto = aim.current ?? over?.id
    if (page === undefined || onto === undefined || active.id === onto) return
    props.onMove(PageTree.parent(page.path), arrayMove(ids, ids.indexOf(page.id), ids.indexOf(String(onto))), page)
  }
  const sortable = ids.length > 1
  const rows = (
    <ul>
      {folders.filter((folder) => !rest.includes(folder)).map((folder) => {
        const row = { ...list, folder, depth }
        return sortable && folder.page !== null && PageTree.isMovable(folder.page) ? <SortableItem key={folder.page.id} {...row} page={folder.page} /> : <li key={folder.page?.id ?? folder.path}><Row {...row} /></li>
      })}
      {rest.length > 0 && (
        <li>
          <button className="ri ri-rest" type="button" style={indentOf(depth)} onClick={() => setAll(true)}>
            {rest.length === 1 ? "1 ältere zeigen" : `${rest.length} ältere zeigen`}
          </button>
        </li>
      )}
    </ul>
  )
  if (!sortable) return rows
  return (
    <DndContext
      sensors={sensors}
      collisionDetection={aimedAt(aim)}
      onDragStart={() => {
        aim.current = null
      }}
      onDragEnd={onDragEnd}
      accessibility={movesAloud((id) => `„${movable.filter((page) => page.id === id).map(nameOf).join("")}“`, position)}
    >
      <SortableContext items={ids} strategy={verticalListSortingStrategy}>
        {rows}
      </SortableContext>
    </DndContext>
  )
}

interface RowProps extends Omit<SiblingsProps, "folders"> {
  readonly folder: PageTree.Folder
}

function SortableItem(props: RowProps & { readonly page: Api.PageSummary }) {
  const { page, ...row } = props
  const sortable = useSortable({ id: page.id })
  return (
    <li ref={sortable.setNodeRef} className={sortable.isDragging ? "ri-item dragging" : "ri-item"} style={{ transform: CSS.Translate.toString(sortable.transform), transition: sortable.transition }}>
      <Row
        {...row}
        handle={
          <button className="handle" type="button" aria-label={`${nameOf(page)} verschieben`} {...sortable.attributes} {...sortable.listeners}>
            <Grip />
          </button>
        }
      />
    </li>
  )
}

/** How many Fields the entry names, so a phone's list of Pages starts high on the screen. */
const NAMED = 4

/**
 * The way to the Site Fields, above the Pages: who looks for the phone number in the footer looks in no
 * Page. It names the first Fields, since "Auf allen Seiten" alone doesn't say what is there.
 */
export function SiteEntry(props: { readonly site: Api.PageSummary; readonly fields: ReadonlyArray<Dump.Field>; readonly current: string | null }) {
  const { site, fields } = props
  return (
    <ul className="ri-site">
      <li>
        <a className="ri" href={`#/seiten/${site.id}`} aria-current={site.id === props.current ? "page" : undefined}>
          {nameOf(site)}
          <small className="ri-what">{`${fields.slice(0, NAMED).map((field) => field.label).join(", ")}${fields.length > NAMED ? " …" : ""}`}</small>
          <DraftMark page={site} />
        </a>
        <PageOpen page={site} />
      </li>
    </ul>
  )
}

const DraftMark = ({ page }: { readonly page: Api.PageSummary }) =>
  page.draft !== undefined && (
    <small className="ri-draft">
      <i className="mk-draft" aria-hidden="true" /> {draftAge(page.draft.days)}
    </small>
  )

const indentOf = (depth: number) => (depth === 0 ? undefined : { paddingInlineStart: `${16 + depth * 14}px` })

const day = new Intl.DateTimeFormat("de-DE", { dateStyle: "medium", timeZone: "UTC" })

/** The way to a Page, with its date and what sets it apart: that it is new, that not everyone finds it, and a draft of it. */
function PageLink(props: { readonly page: Api.PageSummary; readonly current: string | null; readonly depth?: number; readonly children?: ReactNode }) {
  const { page } = props
  // The date alone, as it is stored: a local time without a zone, which is never converted.
  const date = page.date == null ? Number.NaN : Date.parse(`${page.date.slice(0, 10)}T00:00:00Z`)
  return (
    <a className="ri" href={`#/seiten/${page.id}`} aria-current={page.id === props.current ? "page" : undefined} style={indentOf(props.depth ?? 0)}>
      {nameOf(page)}
      {page.created === true && <span className="ri-new"> · neu</span>}
      {!Number.isNaN(date) && <small className="ri-date">{day.format(date)}</small>}
      {props.children}
      {page.status !== "listed" && (
        <small className="ri-draft">
          <i className={page.status === "draft" ? "mk-gone" : "mk-link"} aria-hidden="true" /> {Visibility.label(page.status)}
        </small>
      )}
      <DraftMark page={page} />
    </a>
  )
}

const pagesIn = (folder: PageTree.Folder): ReadonlyArray<Api.PageSummary> => folder.children.flatMap((child) => [...(child.page === null ? [] : [child.page]), ...pagesIn(child)])

/** A Page's link, or the name of a folder that has no Page, with how many Pages it holds, and below it those once it is open. */
function Row({ handle, ...props }: RowProps & { readonly handle?: ReactNode }) {
  const { folder, depth, ...list } = props
  const { page } = folder
  const inside = pagesIn(folder)
  const open = props.isOpen(folder.path)
  const name = page === null ? PageTree.slug(folder.path) : nameOf(page)
  const toggle = {
    type: "button",
    "aria-expanded": open,
    "aria-label": `${inside.length === 1 ? "1 Seite" : `${inside.length} Seiten`} in „${name}“`,
    onClick: () => props.onToggle(folder.path),
  } as const
  const count = (
    <span className="ri-count" aria-hidden="true">
      {inside.length}
      <svg viewBox="0 0 10 10">
        <path d="M3 1.5 6.5 5 3 8.5" fill="none" stroke="currentColor" strokeWidth="1.4" />
      </svg>
    </span>
  )
  return (
    <>
      <div className="ri-row">
        {page === null ? (
          <button className="ri ri-folder" style={indentOf(depth)} {...toggle}>
            <span>{name}</span>
            {count}
          </button>
        ) : (
          <>
            <PageLink page={page} current={props.current} depth={depth}>
              {!open && inside.some((child) => child.draft !== undefined) && page.draft === undefined && (
                <small className="ri-draft">
                  <i className="mk-draft" aria-hidden="true" /> Entwurf darin
                </small>
              )}
            </PageLink>
            {inside.length > 0 && (
              <button className="ri-fold" {...toggle}>
                {count}
              </button>
            )}
          </>
        )}
        {handle}
      </div>
      {open && folder.children.length > 0 && <Siblings {...list} folders={folder.children} depth={depth + 1} />}
    </>
  )
}
