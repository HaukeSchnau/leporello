import type { Api } from "./Api.ts"
import { Days } from "./Days.ts"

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

/** Whether a Page's Template lists it by a date, the newest first. */
export const isDated = (page: Api.PageSummary): boolean => page.date !== undefined

/** Whether a Page takes a place among its siblings: every live one but the start page, which is always first, and those that go by their date. */
export const isMovable = (page: Api.PageSummary): boolean => page.path !== "home" && page.created !== true && !isDated(page)

/** The Pages below a path, at any depth. */
export const below = (pages: ReadonlyArray<Api.PageSummary>, path: string): ReadonlyArray<Api.PageSummary> => pages.filter((page) => page.path.startsWith(`${path}/`))

/** Where the Page lies that answers an address the Site doesn't have (src/Render/UrlTree.php). */
export const MISSING = "404"

/** What the Pages are for that have a part of their own on every Site. */
export const purpose = ({ path }: Pick<Api.PageSummary, "path">): string | undefined => (path === "home" ? "Startseite" : path === MISSING ? "Hinweis bei falscher Adresse" : undefined)

/** What a person calls a Page in a list: by its title, or by what it is for, whatever its title says. */
export const called = (page: Pick<Api.PageSummary, "title" | "path">): string => purpose(page) ?? page.title ?? page.path

/** The addresses the law gives a Page for, which somebody opens once in years. */
const LEGAL = /^(?:impressum|datenschutz(?:erklaerung)?|barrierefreiheit(?:serklaerung)?|agb|widerruf(?:sbelehrung)?|cookies?)$/

/** Those people look for by name, the most wanted first. */
const WANTED = [/^impressum$/, /^datenschutz/, LEGAL]

/** How soon a Page is named among those hardly anyone opens: the lower, the sooner. */
export const wanted = (path: string): number => WANTED.filter((names) => !names.test(path)).length

/** Whether hardly anyone opens a Page: at the top, alone, and in no menu or there by law, such as the one for wrong addresses. */
export const isRare = ({ page, path, children }: Folder): boolean => page !== null && !path.includes("/") && children.length === 0 && page.created !== true && (page.status === "unlisted" || LEGAL.test(path))

/** The order `all` with those of it that `moved` names in the order of `moved`, each other where it was. */
export const merged = (all: ReadonlyArray<string>, moved: ReadonlyArray<string>): ReadonlyArray<string> => {
  const next = moved.values()
  return all.map((id) => (moved.includes(id) ? (next.next().value ?? id) : id))
}

/** What a person calls the folder at a path: its Page's title, or its name in the address when it has no Page. */
export const nameAt = (pages: ReadonlyArray<Api.PageSummary>, path: string): string => pages.find((page) => page.path === path)?.title ?? slug(path)

/** The names of the folders a path lies in, from the top down, such as "Aktuelles › Archiv"; empty at the top. */
export const trail = (pages: ReadonlyArray<Api.PageSummary>, path: string): string => {
  const folders = path.split("/").slice(0, -1)
  return folders.map((_, i) => nameAt(pages, folders.slice(0, i + 1).join("/"))).join(" › ")
}

/** A text as a search compares it: without case, accents, the dots of an umlaut and the places a word may break at. */
export const plain = (text: string): string => text.toLowerCase().replaceAll("ß", "ss").normalize("NFD").replace(/[\u0300-\u036f\u00ad]/g, "")

/** Whether every word a person typed is in one of the texts. */
export const matches = (query: string, ...texts: ReadonlyArray<string>): boolean => {
  const all = plain(texts.join(" "))
  return plain(query).split(/\s+/).every((word) => all.includes(word))
}

/** What a date begins with that a person typed as "2023", "05.2023" or "12.05.2023", or undefined for any other word. */
export const datePrefix = (word: string): string | undefined => {
  const typed = /^(?:(?:(\d{1,2})\.)?(\d{1,2})\.)?(\d{4})$/.exec(word)
  return typed === null ? undefined : [typed[3], typed[2]?.padStart(2, "0"), typed[1]?.padStart(2, "0")].filter((part) => part !== undefined).join("-")
}

/** Whether a word is the name of the month of a date, or starts it: "Feb", "Februar". Two letters start too many. */
const isMonth = (word: string, date: string): boolean => word.length >= 3 && plain(Days.monthName(date)).startsWith(word)

/** Whether a word is the day of a date, as in "11. Februar". */
const isDay = (word: string, date: string): boolean => /^\d{1,2}\.$/.test(word) && Number(date.slice(8, 10)) === Number.parseInt(word, 10)

type Searched = Pick<Api.PageSummary, "title" | "path" | "date">

const texts = new WeakMap<Searched, string>()
/** What a Page is found by, made once: a search asks for it with every key. */
const textOf = (page: Searched): string => {
  const known = texts.get(page)
  if (known !== undefined) return known
  const text = plain(`${page.title ?? ""} ${url(page.path)} ${purpose(page) ?? ""}`)
  texts.set(page, text)
  return text
}

/**
 * Whether a Page holds each word a person typed in its title or address, in the date its Template lists it by, or in
 * what else its line `shows`.
 */
export const finds = (page: Searched, query: string, shows = ""): boolean => {
  const text = shows === "" ? textOf(page) : `${textOf(page)} ${plain(shows)}`
  return query
    .trim()
    .split(/\s+/)
    .every((word) => {
      const date = datePrefix(word)
      const typed = plain(word)
      return (date !== undefined && page.date?.startsWith(date) === true) || text.includes(typed) || (page.date != null && (isMonth(typed, page.date) || isDay(typed, page.date)))
    })
}

/** The Pages a person looks for, those with the very title they typed before the others. */
export const search = (pages: ReadonlyArray<Api.PageSummary>, query: string): ReadonlyArray<Api.PageSummary> => {
  const found = pages.filter((page) => finds(page, query))
  const exact = found.filter((page) => plain(page.title ?? "") === plain(query.trim()))
  return exact.length === 0 ? found : [...exact, ...found.filter((page) => !exact.includes(page))]
}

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

/** Where a Page can lie: a folder by its path, or the top level, which is null. */
export interface Place {
  readonly path: string | null
  readonly name: string
  /** The folders around it. */
  readonly trail: string
}

const placeAt = (pages: ReadonlyArray<Api.PageSummary>, path: string | null): Place => (path === null ? { path, name: "Ganz oben", trail: "unter keiner anderen Seite" } : { path, name: nameAt(pages, path), trail: trail(pages, path) })

/**
 * Where a Page of a Template may lie, `now` first when it is none of them. A Template names the folders for
 * its Pages with `under`, which counts while the Site has one of them; any other takes the top level and every
 * live folder but the start page, the Page for wrong addresses, those hardly anyone opens, and what goes by its date,
 * such as news, until something lies below it.
 */
export const places = (pages: ReadonlyArray<Api.PageSummary>, under: ReadonlyArray<string> | undefined, now?: string | null): ReadonlyArray<Place> => {
  const flat = (folders: ReadonlyArray<Folder>): ReadonlyArray<string> => 
    folders.flatMap((folder) => [...(folder.path === MISSING || isRare(folder) || (folder.page !== null && isDated(folder.page) && folder.children.length === 0) ? [] : [folder.path]), ...flat(folder.children)])
  const all = [...new Set(flat(folders(pages.filter((page) => page.path !== "home" && page.created !== true))))]
  const named = (under ?? []).filter((path) => all.includes(path))
  const paths = named.length > 0 ? named : [null, ...all]
  return (now === undefined || paths.includes(now) ? paths : [now, ...paths]).map((path) => placeAt(pages, path))
}

const SEGMENT = /^[a-z0-9]+(?:-[a-z0-9]+)*$/

/** Whether a text is one URL segment, as a slug must be. */
export const isSlug = (text: string): boolean => SEGMENT.test(text)

/** What a person reads when a slug is not one, in the server's words. */
export const NOT_A_SLUG = "Eine Adresse besteht aus Kleinbuchstaben, Ziffern und einzelnen Bindestrichen."

/** `slug`, or with a number behind it when the folder has a Page of that address: the same event comes back every year. */
export const freeSlug = (pages: ReadonlyArray<Api.PageSummary>, under: string | null, slug: string): string => {
  const taken = new Set(pages.map((page) => page.path))
  let free = slug
  for (let number = 2; taken.has(join(under, free)); number++) free = `${slug}-${number}`
  return free
}

/** The next address to try when `slug` is taken by a Page the list doesn't know, such as a colleague's. */
export const nextSlug = (slug: string): string => {
  const [, name = slug, number] = /^(.+?)(?:-(\d+))?$/.exec(slug) ?? []
  // A year at the end belongs to the name.
  return number === undefined || number.length > 3 ? `${slug}-2` : `${name}-${Number(number) + 1}`
}

/** Whether an address comes from a title, with a number behind it or without. */
export const isMadeFrom = (slug: string, title: string): boolean => {
  const own = slugFor(title)
  return own === "" || slug === own || (slug.startsWith(`${own}-`) && /^\d+$/.test(slug.slice(own.length + 1)))
}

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
