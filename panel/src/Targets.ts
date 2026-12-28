import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { PageTree } from "./PageTree.ts"
import type { Option } from "./TargetSearch.tsx"

// What a link may lead to, in the order a person expects it: the Pages of the menu first, then what a Template
// lists by a date, such as news, the newest first and with its year.

/** Whether a title is just what a person typed. */
export const isExact = (title: string, query: string): boolean => query.trim() !== "" && PageTree.plain(title.trim()) === PageTree.plain(query.trim())

/** Whether each word a person typed starts one of the title: "tür" is in "Tür" before it is in "Abitur". A date is looked for elsewhere. */
export const starts = (title: string, query: string): boolean => {
  const words = PageTree.plain(title).split(/[^\p{L}\p{N}]+/u)
  return PageTree.plain(query.trim())
    .split(/\s+/)
    .every((typed) => PageTree.datePrefix(typed) !== undefined || typed.split(/[^\p{L}\p{N}]+/u).every((part) => part === "" || words.some((word) => word.startsWith(part))))
}

/**
 * The Pages that fit the query: one of just that name first, then the others of the menu, those that are in none, and
 * the dated ones. Of each, those with a word that starts as typed come first.
 */
export const pages = (all: ReadonlyArray<Api.PageSummary>, query: string): ReadonlyArray<Api.PageSummary> => {
  const rank = (page: Api.PageSummary) => (page.date !== undefined ? 3 : isExact(page.title ?? "", query) ? 0 : page.status === "listed" ? 1 : 2) + (starts(page.title ?? "", query) ? 0 : 0.5)
  const inTree = PageTree.entries(all).map(({ page }) => page)
  return PageTree.search(inTree, query)
    .map((page, at) => ({ page, at, rank: rank(page) }))
    .toSorted((a, b) => a.rank - b.rank || (a.rank >= 3 ? (b.page.date ?? "").localeCompare(a.page.date ?? "") : 0) || a.at - b.at)
    .map(({ page }) => page)
}

export const pageOption = (page: Api.PageSummary, templates: Dump.Shape["templates"] | undefined): Option => {
  const kind = page.date === undefined ? undefined : templates?.[page.template]?.label
  const year = page.date?.slice(0, 4)
  return {
    id: page.id,
    title: page.title ?? PageTree.url(page.path),
    detail: [...(kind === undefined ? [PageTree.url(page.path)] : [year === undefined ? kind : `${kind}, ${year}`]), ...(Object.keys(page.urls).length === 0 ? ["noch nicht online"] : [])].join(" · "),
  }
}

export const fileOption = (file: Api.MediaFile): Option => ({ id: file.id, title: Link.fileName(file), detail: Kind.measures(file.record.file), picture: file.thumbnail ?? undefined })

/** The files of some kinds that fit a query, newest first. */
export const files = (all: ReadonlyArray<Api.MediaFile>, takes: (kind: Kind.Kind) => boolean) => {
  const search = Library.search(all.filter((file) => takes(Kind.of(file.type))))
  return (query: string): ReadonlyArray<Option> => search(query).map(fileOption)
}

/** The target that a typed address is by itself: a website, an email address or a phone number. */
export const typed = (text: string, before: string | null): Option | undefined => {
  const trimmed = text.trim()
  const kind = /^\S+@\S+\.\S+$/.test(trimmed) ? "email" : /^(?:tel:)?\+?\d[\d\s()/.-]{3,}$/.test(trimmed) && !/^\d{4}$/.test(trimmed) ? "tel" : /^(?:[a-z][a-z0-9+-]*:\/\/\S+|[^\s@]+\.[a-z]{2,}(?:[/?#:]\S*)?)$/i.test(trimmed) ? "web" : null
  const href = kind === null ? null : Link.hrefFor(kind, trimmed, before)
  if (kind === null || href === null || !Link.isHref(href)) return undefined
  return { id: href, title: Link.textOf(href), detail: { email: "E-Mail schreiben", tel: "Anrufen", web: "Andere Website" }[kind] }
}

export * as Targets from "./Targets.ts"
