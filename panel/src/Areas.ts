import type { Api } from "./Api.ts"
import { Days } from "./Days.ts"
import type { Dump } from "./Dump.ts"
import { PageTree } from "./PageTree.ts"
import { Schedule } from "./Schedule.ts"
import { Visibility } from "./Visibility.ts"

// An Area is a kind of Page people work with by the dozen, such as news or events: a list of its own in the
// panel, under the name the Schema gives it (Template::area()). Its Pages show there and not among "Seiten".

export interface Area {
  /** Its Template. */
  readonly name: string
  readonly label: string
  /** What the button that starts a new one says. */
  readonly start: string
  readonly icon: (typeof Dump.AREA_ICONS)[number]
  /** Its Pages take place on their date, so what is to come stands first. */
  readonly looksAhead: boolean
  /** The options a list of its Pages can be narrowed to, by value. */
  readonly options: ReadonlyMap<string, string>
}

const optionsOf = (dump: Dump.Shape, name: string): ReadonlyMap<string, string> => {
  const by = Object.values(dump.templates).find((template) => template.filteredBy?.[0] === name)?.filteredBy?.[1]
  const field = dump.templates[name]?.fields.find((candidate) => candidate.name === by)
  return new Map(field?.type === "select" ? field.options.map(({ value, label }) => [value, label]) : [])
}

/** The Site's Areas, in the order the Schema declares them. */
export const all = (dump: Dump.Shape): ReadonlyArray<Area> =>
  Object.entries(dump.templates).flatMap(([name, { area }]) =>
    area === undefined ? [] : [{ name, label: area.label, start: area.new, icon: area.icon, looksAhead: area.looksAhead === true, options: optionsOf(dump, name) }],
  )

/** The Page the entries lie below, as the Schema says or as most of them do: visitors find their list there. */
export const above = (area: Area, dump: Dump.Shape, pages: ReadonlyArray<Api.PageSummary>): Api.PageSummary | undefined => {
  const folder = dump.templates[area.name]?.under?.[0] ?? PageTree.parent(pages.find((page) => page.template === area.name)?.path ?? "")
  return pages.find((page) => page.path === folder)
}

/** What the panel calls that Page beside its entries: a second "Termine" in another place read like another thing. */
export const FOR_VISITORS = "Seite für Besucher"

export const href = (area: Area): string => `#/bereich/${area.name}`
export const startHref = (area: Area): string => `#/neu/${area.name}`

/** What becomes of a Page, in words: whether visitors see it, and what still waits. */
export interface State {
  readonly kind: "online" | "draft" | "changed" | "planned" | "link" | "hidden"
  readonly text: string
}

/** Who has something on a Page that is not online, besides the person at work. */
export interface Waiting {
  readonly drafts: ReadonlyArray<Api.TeamDraft>
  readonly scheduled: ReadonlyArray<Api.Scheduled>
}

export const stateOf = (page: Api.PageSummary, waiting: Waiting): State => {
  if (page.created === true) return { kind: "draft", text: "Entwurf" }
  if (page.draft !== undefined) return { kind: "changed", text: "Geändert, noch nicht online" }
  const other = waiting.drafts.find((draft) => draft.record === page.id && !draft.mine)
  if (other !== undefined) return { kind: "changed", text: `Geändert von ${other.by}, noch nicht online` }
  const start = waiting.scheduled.find((entry) => entry.record === page.id && entry.kind === "change")?.start
  if (start != null) return { kind: "planned", text: `Geplant für ${Schedule.shown(start)}` }
  if (page.status === "listed") return { kind: "online", text: "Online" }
  return { kind: page.status === "draft" ? "hidden" : "link", text: Visibility.mark(page) ?? "Online" }
}

/** One line of an Area's list. */
export interface Row {
  readonly id: string
  readonly title: string
  readonly href: string
  readonly date: string | null
  readonly until: string | undefined
  readonly chosen: ReadonlyArray<string>
  readonly thumbnail: string | undefined
  readonly state: State
  /** What the search looks through. */
  readonly page: Pick<Api.PageSummary, "title" | "path" | "date">
}

const UNTITLED = "Ohne Titel"

/** The lines of an Area, new ones first and then by date, the newest first. */
export const rows = (area: Area, pages: ReadonlyArray<Api.PageSummary>, waiting: Waiting): ReadonlyArray<Row> => [
  ...waiting.drafts
    .filter((draft) => draft.created === area.name && !draft.mine)
    .map((draft): Row => ({
      id: draft.record,
      title: draft.title ?? UNTITLED,
      href: `#/seiten/${draft.record}`,
      date: null,
      until: undefined,
      chosen: [],
      thumbnail: undefined,
      state: { kind: "draft", text: `Entwurf von ${draft.by}` },
      page: { title: draft.title, path: "", date: null },
    })),
  ...pages
    .filter((page) => page.template === area.name)
    .map((page): Row => ({
      id: page.id,
      title: page.title ?? UNTITLED,
      href: `#/seiten/${page.id}`,
      date: page.date ?? null,
      until: page.entry?.until,
      chosen: page.entry?.chosen ?? [],
      thumbnail: page.entry?.thumbnail,
      state: stateOf(page, waiting),
      page,
    }))
    .toSorted((a, b) => Number(b.state.kind === "draft") - Number(a.state.kind === "draft")),
]

/** Which lines the person wants to see: every one, those not online, or those that chose an option. */
export type Only = { readonly kind: "all" } | { readonly kind: "drafts" } | { readonly kind: "option"; readonly value: string }

const isWaiting = (state: State) => state.kind !== "online" && state.kind !== "link"

/** The lines that fit: of what a person wants to see, those that show or are about each word they typed. */
export const narrowed = (area: Area, rows: ReadonlyArray<Row>, only: Only, query: string, today: string): ReadonlyArray<Row> =>
  rows.filter(
    (row) =>
      (only.kind === "all" || (only.kind === "drafts" ? isWaiting(row.state) : row.chosen.includes(only.value))) &&
      (query.trim() === "" || PageTree.finds(row.page, query, `${detail(area, row, today)} ${row.state.text}`)),
  )

/** How many lines wait to go online. */
export const waitingIn = (rows: ReadonlyArray<Row>): number => rows.filter((row) => isWaiting(row.state)).length

const lastDay = (row: Row): string | undefined => (row.until ?? row.date)?.slice(0, 10)

/** Events as a person looks for them: those to come, the next one first and those without a date before it, and those that are over, the last one first. */
export const split = (rows: ReadonlyArray<Row>, today: string): { readonly ahead: ReadonlyArray<Row>; readonly over: ReadonlyArray<Row> } => {
  const isOver = (row: Row) => (lastDay(row) ?? today) < today
  return { ahead: rows.filter((row) => !isOver(row)).toSorted((a, b) => (a.date ?? "").localeCompare(b.date ?? "")), over: rows.filter(isOver) }
}

/** What stands under a line's title: when, and what it chose. */
export const detail = (area: Area, row: Row, today: string): string =>
  [row.date === null ? (row.page.path === "" ? "" : "noch ohne Datum") : area.looksAhead ? Days.appointment(row.date, row.until) : Days.day(row.date, today), ...row.chosen.map((value) => area.options.get(value) ?? value)]
    .filter((part) => part !== "")
    .join(" · ")

/** The Pages that show among "Seiten": all but those of an Area, unless another Page lies below one. */
export const others = (areas: ReadonlyArray<Area>, pages: ReadonlyArray<Api.PageSummary>): ReadonlyArray<Api.PageSummary> => {
  const names = new Set(areas.map((area) => area.name))
  const rest = pages.filter((page) => !names.has(page.template))
  return rest.length === pages.length ? pages : pages.filter((page) => !names.has(page.template) || rest.some((other) => other.path.startsWith(`${page.path}/`)))
}

export * as Areas from "./Areas.ts"
