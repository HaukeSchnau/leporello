import type { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import type { Dump } from "./Dump.ts"
import type { IconName } from "./Icon.tsx"
import { Kind } from "./Kind.ts"
import type { Route } from "./Route.ts"

// Where everything in the panel is: the entries of the rail, and of the phone's tabs and start page.

export interface Item {
  /** What it leads to, which also tells the entry of an open record (placeOf()). */
  readonly key: string
  readonly label: string
  readonly href: string
  readonly icon: IconName
  readonly count?: number
  /** It leaves the panel for the website. */
  readonly outside?: boolean
}

export interface Nav {
  readonly areas: ReadonlyArray<Areas.Area>
  /** The Page that shows an Area's entries to visitors, by its ID: it is the Area's other side, and not one more Page. */
  readonly shows: ReadonlyMap<string, Areas.Area>
  readonly start: Item
  /** What people work on. */
  readonly work: ReadonlyArray<Item>
  /** The website itself, and what is about people and settings. */
  readonly foot: ReadonlyArray<Item>
}

export interface Loaded extends Pick<Api.Pages, "pages" | "site" | "today"> {
  readonly dump: Dump.Shape
  readonly session: Api.Session
}

/** How many an Area holds, or for events, how many are still to come. */
const countOf = (area: Areas.Area, { pages, today }: Loaded): number =>
  pages.filter((page) => page.template === area.name && (!area.looksAhead || (page.entry?.until ?? page.date?.slice(0, 10) ?? today) >= today)).length

export const make = (loaded: Loaded): Nav => {
  const areas = Areas.all(loaded.dump)
  const isWhole = loaded.session.ask === undefined
  return {
    areas,
    shows: new Map(
      areas.toReversed().flatMap((area) => {
        const page = Areas.above(area, loaded.dump, loaded.pages)
        return page === undefined ? [] : [[page.id, area] as const]
      }),
    ),
    start: { key: "start", label: "Start", href: "#/", icon: "home" },
    work: [
      ...areas.map((area): Item => ({ key: area.name, label: area.label, href: Areas.href(area), icon: area.icon, count: countOf(area, loaded) })),
      ...(isWhole ? [{ key: "$pages", label: "Seiten", href: "#/seiten", icon: "page" } as const] : []),
      { key: "$documents", label: "Dokumente", href: "#/dokumente", icon: "document" },
      { key: "$photos", label: "Fotos", href: "#/fotos", icon: "photo" },
      ...(loaded.site === null ? [] : [{ key: "$site", label: loaded.site.title ?? "Auf allen Seiten", href: `#/seiten/${loaded.site.id}`, icon: "contact" } as const]),
      ...(!isWhole || Object.keys(loaded.dump.forms).length === 0 ? [] : [{ key: "$inbox", label: "Anfragen", href: "#/anfragen", icon: "mail" } as const]),
    ],
    foot: [
      { key: "$website", label: "Website ansehen", href: "/", icon: "website", outside: true },
      { key: "$trash", label: "Papierkorb", href: "#/papierkorb", icon: "trash" },
      { key: "$access", label: loaded.session.account.role === "admin" ? "Team und Zugang" : "Dein Zugang", href: "#/zugang", icon: "people" },
    ],
  }
}

/** The entry a screen belongs to: that of the list an open record is in. `type` is an open file's, null while nobody knows it. */
export const placeOf = (route: Route.Route, page: Api.PageSummary | undefined, nav: Nav, type: string | null, siteId: string): string | null => {
  switch (route.kind) {
    case "home":
      return "start"
    case "area":
      return route.name
    case "new":
      return route.template ?? "$pages"
    case "page":
      return route.id === siteId ? "$site" : nav.areas.some((area) => area.name === page?.template) ? (page?.template ?? null) : (nav.shows.get(route.id)?.name ?? "$pages")
    case "pages":
      return "$pages"
    case "library":
      return route.only === "pdf" ? "$documents" : "$photos"
    case "media":
      return type === null ? null : Kind.of(type) === "image" ? "$photos" : "$documents"
    case "submissions":
      return "$inbox"
    case "trash":
      return "$trash"
    case "access":
    case "accounts":
    case "server":
    case "assistants":
      return "$access"
    default:
      return null
  }
}

export * as Nav from "./Nav.ts"
