import { closestCenter, type CollisionDetection, DndContext, type DndContextProps, type DragEndEvent, KeyboardCode, type KeyboardCoordinateGetter, KeyboardSensor, PointerSensor, type UniqueIdentifier, useSensor, useSensors } from "@dnd-kit/core"
import { arrayMove, SortableContext, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type ReactNode, useContext, useMemo, useRef, useState } from "react"
import { Grip } from "./Abschnitte.tsx"
import { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { Here } from "./Here.ts"
import { Icon } from "./Icon.tsx"
import { Latest } from "./Latest.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { Press } from "./Press.tsx"
import { Recent } from "./Recent.ts"
import { needsTranslation, PageOpen } from "./Uebersetzung.tsx"
import { Visibility } from "./Visibility.ts"

/** A draft's age as the panel says it. */
export const draftAge = (days: number | null) => (days === null || days === 0 ? "Entwurf von heute" : days === 1 ? "Entwurf von gestern" : `Entwurf von vor ${days} Tagen`)

const nameOf = PageTree.called

/** The same for a Page that is online already, whose draft changes it. */
const changedAge = (days: number | null) => `${days === null || days === 0 ? "Geändert" : days === 1 ? "Gestern geändert" : `Vor ${days} Tagen geändert`}, noch nicht online`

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
  readonly areas: ReadonlyArray<Areas.Area>
  /** Everyone's drafts, of which the list shows those of colleagues beside the person's own. */
  readonly drafts: ReadonlyArray<Api.TeamDraft>
  /** The Page that was open last. */
  readonly current: string | null
}

/**
 * The Pages of the Site as the visitors' menu orders them, child Pages folded away under their parent, those
 * of an Area in its own list, and those hardly anyone opens at the end. A handle moves a Page among its siblings,
 * and the new order is online at once. A search finds a Page in the whole Site and says where it lies.
 */
export function PageList(props: Omit<ListProps, "current"> & {
  /** Shows the Pages with something left to translate, and what, in place of the folders. */
  readonly untranslated: boolean
  readonly csrf: string
  readonly account: string
}) {
  const { pages, areas, drafts, csrf } = props
  const registry = useContext(RegistryContext)
  const list = useRef<HTMLDivElement>(null)
  const [query, setQuery] = useState("")
  const [current] = useState(() => Recent.read(props.account).find((id) => id.startsWith("pg_")) ?? null)
  const folders = useMemo(() => PageTree.folders(Areas.others(areas, pages)), [areas, pages])
  const rare = folders.filter(PageTree.isRare)
  const { isOpen, isOnTheWay, toggle } = useFolders(props.account, pages.find((page) => page.id === current)?.path)
  const look = (path: string) => {
    registry.set(Here.placeAtom, isOpen(path) ? PageTree.parent(path) : path)
    toggle(path)
  }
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
  const move = (under: string | null, shown: ReadonlyArray<string>, page: Api.PageSummary) => {
    // The server takes the order of all Pages of the folder, also of those that fold away or show elsewhere.
    const ids = PageTree.merged(pages.filter((other) => PageTree.parent(other.path) === under && PageTree.isMovable(other)).map((other) => other.id), shown)
    Panel.reorderPages(registry, ids)
    void run(
      Api.orderPages({ csrf, under, pages: ids }).pipe(
        Effect.map((id) => (id === null ? null : { text: `„${nameOf(page)}“ steht jetzt an Stelle ${shown.indexOf(page.id) + 1}. Das ist schon online.`, undo: { id, page: page.id } })),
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
          <Found pages={PageTree.search(pages, query.trim())} all={pages} drafts={drafts} current={current} />
        ) : props.untranslated ? (
          <ul>
            {pages.filter(needsTranslation).map((page) => (
              <li key={page.id}>
                <PageLink page={page} drafts={drafts} current={current} />
                <PageOpen page={page} />
              </li>
            ))}
          </ul>
        ) : (
          <>
            <Siblings pages={pages} areas={areas} drafts={drafts} current={current} folders={folders.filter((folder) => !rare.includes(folder))} depth={0} isOpen={isOpen} isOnTheWay={isOnTheWay} onToggle={look} onMove={move} />
            {rare.length > 0 && (
              <details className="rare" open={rare.some(({ page }) => page?.id === current)}>
                <summary>
                  {rareName(rare)}
                  {rare.some(({ page }) => page !== null && isDrafted(page, drafts)) && (
                    <small className="ri-draft">
                      <i className="mk-draft" aria-hidden="true" /> Etwas darin ist noch nicht online
                    </small>
                  )}
                </summary>
                <ul>
                  {rare.map(({ page }) => page !== null && <li key={page.id}><PageLink page={page} drafts={drafts} current={current} /></li>)}
                </ul>
              </details>
            )}
          </>
        )}
        {moved !== null && (
          <p className="ri-moved" role="status">
            {moved.text}
            {moved.undo !== undefined && (
              <>
                {" "}
                <Press
                  className="chipbtn"
                  onPress={() => moved.undo !== undefined && run(Api.revert({ csrf, ...moved.undo }).pipe(Effect.as({ text: "Die Reihenfolge ist wieder wie vorher." })))}
                >
                  Rückgängig
                </Press>
              </>
            )}
          </p>
        )}
      </div>
    </>
  )
}

/** The Pages a search found, each with the folders it lies in. */
function Found(props: { readonly pages: ReadonlyArray<Api.PageSummary>; readonly all: ReadonlyArray<Api.PageSummary>; readonly drafts: ReadonlyArray<Api.TeamDraft>; readonly current: string | null }) {
  const count = props.pages.length
  return (
    <>
      <p className="ri-found" role="status">
        {count === 0 ? "Keine Seite gefunden." : count === 1 ? "1 Seite gefunden" : `${count} Seiten gefunden`}
      </p>
      <ul>
        {props.pages.map((page) => (
          <li key={page.id}>
            <PageLink page={page} drafts={props.drafts} current={props.current}>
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
  const rest = all ? [] : dated.slice(NEWEST).filter((folder) => folder.page?.id !== props.current && !props.isOnTheWay(folder.path) && ![folder.page, ...pagesIn(folder)].some((page) => page != null && isDrafted(page, props.drafts)))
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

/** Whether somebody has something on a Page that is not online. */
const isDrafted = (page: Api.PageSummary, drafts: ReadonlyArray<Api.TeamDraft>) => page.draft !== undefined || drafts.some((draft) => draft.record === page.id)

/** What of a Page is not online yet: the person's own draft with its age, and whose the others are. */
const DraftMark = ({ page, drafts }: { readonly page: Api.PageSummary; readonly drafts: ReadonlyArray<Api.TeamDraft> }) =>
  [...(page.draft === undefined ? [] : [page.created === true ? draftAge(page.draft.days) : changedAge(page.draft.days)]), ...drafts.filter((draft) => draft.record === page.id && !draft.mine).map((draft) => `Geändert von ${draft.by}, noch nicht online`)].map((says) => (
    <small className="ri-draft" key={says}>
      <i className="mk-draft" aria-hidden="true" /> {says}
    </small>
  ))

/** The Pages hardly anyone opens, by the names of the first two: whoever looks for the Impressum finds it by that. */
const rareName = (rare: ReadonlyArray<PageTree.Folder>): string => {
  const names = rare.toSorted((a, b) => PageTree.wanted(a.path) - PageTree.wanted(b.path)).flatMap(({ page }) => (page === null ? [] : [nameOf(page)]))
  const rest = names.length - 2
  return rest > 0 ? `${names.slice(0, 2).join(", ")} und ${rest} weitere` : names.join(" und ")
}

const indentOf = (depth: number) => (depth === 0 ? undefined : { paddingInlineStart: `${16 + depth * 22}px` })

const day = new Intl.DateTimeFormat("de-DE", { dateStyle: "medium", timeZone: "UTC" })

/** The way to a Page, with its date and what sets it apart: that it is new, that not everyone finds it, and a draft of it. */
function PageLink(props: { readonly page: Api.PageSummary; readonly drafts: ReadonlyArray<Api.TeamDraft>; readonly current: string | null; readonly depth?: number; readonly children?: ReactNode }) {
  const { page } = props
  // The date alone, as it is stored: a local time without a zone, which is never converted.
  const mark = Visibility.mark(page)
  const date = page.date == null ? Number.NaN : Date.parse(`${page.date.slice(0, 10)}T00:00:00Z`)
  return (
    <a className="ri" href={`#/seiten/${page.id}`} data-last={page.id === props.current ? "" : undefined} style={indentOf(props.depth ?? 0)}>
      <span>{nameOf(page)}</span>
      {page.title !== null && page.title !== nameOf(page) && <small className="ri-what">{page.title}</small>}
      {page.created === true && <span className="ri-new"> · neu</span>}
      {!Number.isNaN(date) && <small className="ri-date">{day.format(date)}</small>}
      {props.children}
      {mark !== undefined && (
        <small className="ri-draft">
          {page.status === "draft" && <i className="mk-gone" aria-hidden="true" />} {mark}
        </small>
      )}
      <DraftMark page={page} drafts={props.drafts} />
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
      {inside.length === 1 ? "1 Seite" : `${inside.length} Seiten`}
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
            <PageLink page={page} drafts={props.drafts} current={props.current} depth={depth}>
              {!open && inside.some((child) => isDrafted(child, props.drafts)) && !isDrafted(page, props.drafts) && (
                <small className="ri-draft">
                  <i className="mk-draft" aria-hidden="true" /> Etwas darin ist noch nicht online
                </small>
              )}
            </PageLink>
            {inside.length > 0 && page.created !== true && (
              <a className="ri-plus" href={`#/seiten/neu/${folder.path}`} aria-label={`Neue Seite unter „${name}“`} title={`Neue Seite unter „${name}“`}>
                <Icon name="plus" />
              </a>
            )}
            {inside.length > 0 && (
              <button className="ri-fold" {...toggle}>
                {count}
              </button>
            )}
          </>
        )}
        {props.areas
          .filter((area) => props.pages.some((entry) => entry.template === area.name && PageTree.parent(entry.path) === folder.path))
          .map((area) => (
            <a className="ri-area" key={area.name} href={Areas.href(area)} aria-label={`Zur Liste „${area.label}“`}>
              Zur Liste
            </a>
          ))}
        {handle}
      </div>
      {open && folder.children.length > 0 && (
        <>
          <Siblings {...list} folders={folder.children} depth={depth + 1} />
          <a className="ri ri-add" href={`#/seiten/neu/${folder.path}`} style={indentOf(depth + 1)}>
            + Neue Seite unter „{name}“
          </a>
        </>
      )}
    </>
  )
}
