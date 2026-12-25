import { closestCenter, DndContext, type DndContextProps, type DragEndEvent, KeyboardCode, type KeyboardCoordinateGetter, KeyboardSensor, PointerSensor, type UniqueIdentifier, useSensor, useSensors } from "@dnd-kit/core"
import { arrayMove, SortableContext, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { RegistryContext } from "@effect/atom-react"
import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import { type ReactNode, useContext, useState } from "react"
import { Grip } from "./Abschnitte.tsx"
import { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Latest } from "./Latest.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { PageOpen } from "./Uebersetzung.tsx"

/** A draft's age as the panel says it. */
export const draftAge = (days: number | null) => (days === null || days === 0 ? "Entwurf von heute" : days === 1 ? "Entwurf von gestern" : `Entwurf von vor ${days} Tagen`)

const nameOf = (page: Api.PageSummary) => page.title ?? page.path

/** What the last move did, and the Change set "Rückgängig" takes back. */
interface Moved {
  readonly text: string
  readonly undo?: { readonly id: string; readonly page: string }
}

interface ListProps {
  readonly pages: ReadonlyArray<Api.PageSummary>
  /** The Page that is open. */
  readonly current: string | null
  /** Whether each Page says what is left to translate on it. */
  readonly translations: boolean
}

/**
 * The Pages of the Site as the visitors' menu orders them, child Pages under their parent. A handle moves
 * a Page among its siblings, and the new order is online at once.
 */
export function PageList(props: ListProps & { readonly csrf: string }) {
  const { pages, csrf } = props
  const registry = useContext(RegistryContext)
  const [moved, setMoved] = useState<Moved | null>(null)
  const [asking] = useState(Latest.make)

  /** Runs one change of the order and shows what became of it, unless the person has made another one since. */
  const run = async (change: Effect.Effect<Moved | null, Effect.Error<ReturnType<typeof Api.revert>>>) => {
    const isNewest = asking()
    setMoved(null)
    const result = await Effect.runPromise(Effect.result(change))
    if (!isNewest()) return
    if (Result.isSuccess(result)) setMoved(result.success)
    else if (result.failure._tag === "Api.Unauthorized") return Panel.signedOut(registry)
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
      <Siblings {...props} folders={PageTree.folders(pages)} depth={0} onMove={move} />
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
    </>
  )
}

interface SiblingsProps extends ListProps {
  readonly folders: ReadonlyArray<PageTree.Folder>
  readonly depth: number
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

/**
 * An arrow key moves a Page onto the next sibling, centre on centre, so that sibling is the closest whatever
 * the two hold. dnd-kit's own goes by the edges, and a row here is as tall as its child Pages make it.
 */
const onePlaceAlong =
  (ids: ReadonlyArray<string>): KeyboardCoordinateGetter =>
  (event, { active, context: { collisionRect, droppableRects, over } }) => {
    if (event.code !== KeyboardCode.Up && event.code !== KeyboardCode.Down) return undefined
    event.preventDefault()
    const next = ids[ids.indexOf(String(over?.id ?? active)) + (event.code === KeyboardCode.Up ? -1 : 1)]
    const rect = next === undefined ? undefined : droppableRects.get(next)
    return rect === undefined || collisionRect === null ? undefined : { x: rect.left, y: rect.top + (rect.height - collisionRect.height) / 2 }
  }

/** What lies in one folder. Its live Pages change places with each other alone, so each folder is a list of its own to dnd-kit. */
function Siblings(props: SiblingsProps) {
  const { folders, depth, ...list } = props
  const movable = folders.flatMap(({ page }) => (page !== null && PageTree.isMovable(page) ? [page] : []))
  const ids = movable.map((page) => page.id)
  const position = (id: UniqueIdentifier) => ids.indexOf(String(id)) + 1
  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 4 } }),
    useSensor(KeyboardSensor, { coordinateGetter: onePlaceAlong(ids) }),
  )
  const onDragEnd = ({ active, over }: DragEndEvent) => {
    const page = movable.find((candidate) => candidate.id === active.id)
    if (page === undefined || over === null || active.id === over.id) return
    props.onMove(PageTree.parent(page.path), arrayMove(ids, ids.indexOf(page.id), ids.indexOf(String(over.id))), page)
  }
  const sortable = ids.length > 1
  const rows = (
    <ul>
      {folders.map((folder) => {
        const row = { ...list, folder, depth }
        return sortable && folder.page !== null && PageTree.isMovable(folder.page) ? <SortableItem key={folder.page.id} {...row} page={folder.page} /> : <li key={folder.page?.id ?? folder.path}><Row {...row} /></li>
      })}
    </ul>
  )
  if (!sortable) return rows
  return (
    <DndContext
      sensors={sensors}
      collisionDetection={closestCenter}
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
        <PageOpen page={site} indent={0} />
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

/** A Page's link, or the name of a folder that has no Page, and below it what lies in it. */
function Row({ handle, ...props }: RowProps & { readonly handle?: ReactNode }) {
  const { folder, depth, ...list } = props
  const { page } = folder
  const indent = depth === 0 ? undefined : { paddingInlineStart: `${16 + depth * 14}px` }
  return (
    <>
      <div className="ri-row">
        {page === null ? (
          <span className="ri ri-folder" style={indent}>
            {PageTree.slug(folder.path)}
          </span>
        ) : (
          <a className="ri" href={`#/seiten/${page.id}`} aria-current={page.id === props.current ? "page" : undefined} style={indent}>
            {nameOf(page)}
            {page.created === true && <span className="ri-new"> · neu</span>}
            <DraftMark page={page} />
          </a>
        )}
        {handle}
      </div>
      {page !== null && props.translations && <PageOpen page={page} indent={depth * 14} />}
      {folder.children.length > 0 && <Siblings {...list} folders={folder.children} depth={depth + 1} />}
    </>
  )
}
