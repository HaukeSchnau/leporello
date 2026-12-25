import type { Api } from "./Api.ts"

// The URL tree as the panel shows it: each Page sits at a path in `content/`, `termine/brotbackkurs`
// under `termine`, and the German slug is the path's last segment. `home` is the start page at `/`.

export interface Entry {
  readonly page: Api.PageSummary
  /** How many Pages it sits under. */
  readonly depth: number
}

/** The Pages in the server's order, each parent before its child Pages. */
export const entries = (pages: ReadonlyArray<Api.PageSummary>): ReadonlyArray<Entry> => pages.map((page) => ({ page, depth: page.path.split("/").length - 1 }))

/** A folder of the URL tree with what lies in it. Its Page is null when it has Pages below it but none of its own. */
export interface Folder {
  readonly path: string
  readonly page: Api.PageSummary | null
  readonly children: ReadonlyArray<Folder>
}

/** The Pages as folders inside folders, in the server's order. */
export const folders = (pages: ReadonlyArray<Api.PageSummary>, under: string | null = null): ReadonlyArray<Folder> => {
  const depth = under === null ? 1 : under.split("/").length + 1
  const paths = [...new Set(pages.filter((page) => under === null || page.path.startsWith(`${under}/`)).map((page) => page.path.split("/").slice(0, depth).join("/")))]
  return paths.flatMap((path) => {
    // The editor may be creating a Page where a colleague put one meanwhile, so a path can have two.
    const [first = null, ...others] = pages.filter((page) => page.path === path)
    return [{ path, page: first, children: folders(pages, path) }, ...others.map((page) => ({ path, page, children: [] }))]
  })
}

/** Whether a Page takes a place among its siblings: every live one but the start page, which is always first. */
export const isMovable = (page: Api.PageSummary): boolean => page.path !== "home" && page.created !== true

/** The Pages with those of one folder in the order `ids`, each with its child Pages. */
export const reordered = (pages: ReadonlyArray<Api.PageSummary>, ids: ReadonlyArray<string>): ReadonlyArray<Api.PageSummary> => {
  const moved = ids.flatMap((id) => {
    const path = pages.find((page) => page.id === id)?.path
    return path === undefined ? [] : pages.filter((page) => page.path === path || page.path.startsWith(`${path}/`))
  })
  const at = pages.findIndex((page) => moved.includes(page))
  const others = pages.filter((page) => !moved.includes(page))
  return [...others.slice(0, at), ...moved, ...others.slice(at)]
}

/** The German URL of the Page at a path, as visitors see it: the start page is `/`. */
export const url = (path: string): string => (path === "home" ? "/" : `/${path}/`)

/** The path of the Page a path sits under, or null at the top. */
export const parent = (path: string): string | null => {
  const slash = path.lastIndexOf("/")
  return slash === -1 ? null : path.slice(0, slash)
}

export const slug = (path: string): string => path.slice(path.lastIndexOf("/") + 1)

export const join = (under: string | null, slug: string): string => (under === null ? slug : `${under}/${slug}`)

/** The Pages a Page can sit under: every live Page but the start page, which has none. */
export const parents = (pages: ReadonlyArray<Api.PageSummary>): ReadonlyArray<Entry> =>
  entries(pages).filter((entry) => entry.page.path !== "home" && entry.page.created !== true)

const SEGMENT = /^[a-z0-9]+(?:-[a-z0-9]+)*$/

/** Whether a text is one URL segment, as a slug must be. */
export const isSlug = (text: string): boolean => SEGMENT.test(text)

/** What a person reads when a slug is not one, in the server's words. */
export const NOT_A_SLUG = "Eine Adresse besteht aus Kleinbuchstaben, Ziffern und einzelnen Bindestrichen."

const UMLAUTS: Readonly<Record<string, string>> = { ä: "ae", ö: "oe", ü: "ue", ß: "ss" }

/** A slug for a title, as a person would write it: "Osterbacken für Kinder" is osterbacken-fuer-kinder. */
export const slugFor = (title: string): string =>
  title
    .toLowerCase()
    .replace(/[äöüß]/g, (letter) => UMLAUTS[letter] ?? letter)
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "")

export * as PageTree from "./PageTree.ts"
