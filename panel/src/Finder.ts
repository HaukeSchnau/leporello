import type { Api } from "./Api.ts"
import type { Areas } from "./Areas.ts"
import { Days } from "./Days.ts"
import { Draft } from "./Draft.ts"
import type { Dump } from "./Dump.ts"
import { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { PageTree } from "./PageTree.ts"
import type { Option } from "./TargetSearch.tsx"
import { Targets } from "./Targets.ts"
import type { Texts } from "./Texts.ts"

// The panel's one search: everything a person may look for, in groups, each hit with where it lies. It looks
// through what the panel has loaded, so it answers with each key. Which Page comes before which is Targets.pages().

/** Something the search finds and opens. */
export interface Hit extends Option {
  readonly group: string
  readonly href: string
  /** The Site Field it is, which `href` alone doesn't open. */
  readonly field?: string
  /** The Field of a Page whose text it is, by its draft key. */
  readonly at?: { readonly page: string; readonly key: string }
  /** Each Field of a list's entry, so that the cursor goes to the one the person looked for. */
  readonly parts?: ReadonlyArray<{ readonly path: string; readonly label: string; readonly text: string }>
  /** It leaves the panel for the website. */
  readonly outside?: boolean
  /** It is the way to the rest of its group, for this query. */
  readonly rest?: string
}

/** What a person can do or where they can go. `also` holds other words for it, and those to do show before anything is typed. */
export interface Action extends Hit {
  readonly also: string
}

/** What a Site Field holds, as a person reads it: its texts, without IDs and links to Pages. */
const texts = (value: unknown): ReadonlyArray<string> => {
  if (typeof value === "string") return /^(?:pg|md|se|it|em)_[0-9A-Z]{26}/.test(value) || value.trim() === "" ? [] : [value.trim().replaceAll(/\s*\n\s*/g, ", ")]
  if (typeof value === "number") return [value.toLocaleString("de-DE")]
  if (Array.isArray(value)) return value.flatMap(texts)
  if (typeof value !== "object" || value === null) return []
  const { fields, content, text } = value as { readonly fields?: object; readonly content?: unknown; readonly text?: unknown }
  if (fields !== undefined) return Object.values(fields).flatMap(texts)
  return [...texts(text), ...texts(content)]
}

/** What a Field of a list's entry says: an option by its label, anything else by its texts. */
const said = (field: Dump.Field, value: unknown): ReadonlyArray<string> =>
  field.type === "select" ? field.options.filter((option) => (Array.isArray(value) ? value : [value]).includes(option.value)).map((option) => option.label) : texts(value)

const isItem = (value: unknown): value is { readonly id: string; readonly fields: Readonly<Record<string, unknown>> } => typeof value === "object" && value !== null && "id" in value && "fields" in value

/** The Site Fields by what they hold: each value, and each entry of a list with all it says. */
export const siteHits = (label: string, fields: ReadonlyArray<Dump.Field>, values: Readonly<Record<string, unknown>>): ReadonlyArray<Hit> => {
  const hit = (path: string, title: string, where: string): Hit => ({ id: `site ${path}`, group: label, title, detail: `${label} › ${where}`, icon: "contact", href: "#/", field: path })
  return fields.flatMap((field) => {
    const value = values[field.name]
    if (field.type === "list" && Array.isArray(value))
      return value.filter(isItem).flatMap((item) => {
        const parts = field.fields.flatMap((sub) => {
          const says = said(sub, item.fields[sub.name])
          return says.length === 0 ? [] : [{ path: `${field.name}/${item.id}/${sub.name}`, label: sub.label, text: says.join(" · ") }]
        })
        return parts[0] === undefined ? [] : [{ ...hit(parts[0].path, parts.map(({ text }) => text).join(" · "), field.label), parts }]
      })
    const says = field.type === "select" || field.type === "toggle" || field.type === "colour" ? [] : texts(value)
    return says.length === 0 ? [] : [hit(field.name, says.join(" "), field.label)]
  })
}

/** A number as it is dialled: without what people write between the digits, and without the zero or the country before it. */
const dialled = (text: string) => text.replaceAll(/(?:\+|00)49/g, "").replace(/\D/g, "").replace(/^0+/, "")

/** How many hits of a group show until the person asks for all of them. */
const SHOWN = 5

export interface Sources {
  readonly areas: ReadonlyArray<Areas.Area>
  readonly pages: ReadonlyArray<Api.PageSummary>
  readonly today: string
  readonly files: ReadonlyArray<Api.MediaFile>
  /** What the Site Fields hold: siteHits(). */
  readonly site: ReadonlyArray<Hit>
  readonly toDo: ReadonlyArray<Action>
  readonly toGo: ReadonlyArray<Action>
  /** The IDs of the records opened last. */
  readonly recent: ReadonlyArray<string>
}

interface Group {
  readonly size: number
  /** Its first hits, so that only what shows is worded. */
  readonly take: (most: number) => ReadonlyArray<Hit>
  /** Its first hit is still to come. */
  readonly ahead?: boolean
}

const groupOf = <A>(found: ReadonlyArray<A>, word: (one: A) => Hit): Group => ({ size: found.length, take: (most) => found.slice(0, most).map(word) })

/** The groups a person has opened, for one query. */
export interface Opened {
  readonly query: string
  readonly groups: ReadonlyArray<string>
}

/** The heading over what is found in the text of Pages. */
const IN_TEXT = "Im Text"

/**
 * The search over `sources`, which it prepares once. `texts` is what the server found in the texts: null while that is
 * on its way, and left out when none comes. It stands below everything found by name, so that it moves nothing when it
 * comes. Photos are many and rarely meant, so they stand below it, and wait for it.
 */
export const make = ({ areas, pages, today, files, site, toDo, toGo, recent }: Sources): ((query: string, opened: Opened, texts?: Texts.Found | null) => ReadonlyArray<Hit>) => {
  const areaOf = new Map(areas.map((area) => [area.name, area]))
  const byId = new Map(pages.map((page) => [page.id, page]))
  const names = new Map(pages.map((page) => [page.path, page.title ?? PageTree.slug(page.path)]))
  const under = (path: string) => {
    const folders = path.split("/").slice(0, -1)
    return folders.map((slug, i) => names.get(folders.slice(0, i + 1).join("/")) ?? slug).join(" › ")
  }
  const pageHit = (page: Api.PageSummary): Hit => {
    const area = areaOf.get(page.template)
    const base = { id: page.id, title: page.title ?? "Ohne Titel", href: `#/seiten/${page.id}` }
    if (area === undefined) return { ...base, group: "Seiten", icon: "page", detail: page.path === "home" ? "Startseite" : `Seite${page.path.includes("/") ? ` unter ${under(page.path)}` : ""}` }
    const when = page.date == null ? "" : area.looksAhead ? Days.appointment(page.date, page.entry?.until) : Days.day(page.date, today)
    return { ...base, group: area.label, icon: area.icon, picture: page.entry?.thumbnail, detail: [area.label, when].filter((part) => part !== "").join(", ") }
  }
  const fileHit = (file: Api.MediaFile): Hit => {
    const kind = Kind.of(file.type)
    const what = { image: "Foto", pdf: "Dokument", audio: "Audio", video: "Film" }[kind]
    const on = (file.uses ?? []).map((use) => use.title ?? PageTree.url(use.path))
    return {
      id: file.id,
      group: kind === "pdf" ? "Dokumente" : "Fotos",
      title: file.title ?? file.alt ?? `${what} ohne Titel`,
      detail: on.length === 0 ? `${what}, auf keiner Seite` : `${what}, steht auf: ${on.slice(0, 3).join(", ")}${on.length > 3 ? " …" : ""}`,
      icon: kind === "pdf" ? "document" : "photo",
      picture: file.thumbnail ?? undefined,
      href: `#/medien/${file.id}`,
    }
  }
  const inLibrary = Library.search(files)
  const inSite = (query: string, number: string | null) => {
    const has = (text: string, ...more: ReadonlyArray<string>) => (number !== null && dialled(text).includes(number)) || PageTree.matches(query, text, ...more)
    return site
      .filter((hit) => has(hit.title, hit.detail ?? "", ...(hit.parts ?? []).map(({ label }) => label)))
      .map((hit): Hit => {
        const aim = hit.parts?.find(({ text }) => has(text)) ?? hit.parts?.find(({ label }) => PageTree.matches(query, label))
        return aim === undefined ? hit : { ...hit, field: aim.path }
      })
  }
  const isAhead = (page: Api.PageSummary) => (page.entry?.until ?? page.date?.slice(0, 10) ?? today) >= today

  /** An Area's Pages as Targets ranks them, but events to come before those that are over, the next one first. */
  const inArea = (area: Areas.Area, found: ReadonlyArray<Api.PageSummary>): Group => {
    const own = found.filter((page) => page.template === area.name)
    if (!area.looksAhead) return groupOf(own, pageHit)
    const ahead = own.filter(isAhead).toSorted((a, b) => (a.date ?? "").localeCompare(b.date ?? ""))
    return { ...groupOf([...ahead, ...own.filter((page) => !isAhead(page))], pageHit), ahead: ahead.length > 0 }
  }

  return (query, opened, texts) => {
    if (query.trim() === "") {
      const last = recent.flatMap((id) => [...pages.filter((page) => page.id === id).map(pageHit), ...files.filter((file) => file.id === id).map(fileHit)])
      return [...toDo, ...last.map((hit) => ({ ...hit, group: "Zuletzt offen" }))]
    }
    const number = /^[\d\s+()/.-]+$/.test(query) && dialled(query).length >= 3 ? dialled(query) : null
    const found = Targets.pages(pages, query)
    const inFiles = inLibrary(query)
    const isDocument = (file: Api.MediaFile) => Kind.of(file.type) === "pdf"
    const own = (hit: Hit) => hit
    const fits = (action: Action) => PageTree.matches(query.trim(), action.title, action.also)
    const groups: ReadonlyArray<Group> = [
      groupOf(toDo.filter(fits), own),
      groupOf(found.filter((page) => !areaOf.has(page.template)), pageHit),
      ...areas.map((area) => inArea(area, found)),
      groupOf(inSite(query.trim(), number), own),
      groupOf(inFiles.filter(isDocument), fileHit),
      groupOf(toGo.filter(fits), own),
    ]
    const named = new Set(found)
    const isAnswered = texts === undefined || texts?.query === query.trim()
    const inTexts = (isAnswered ? (texts?.hits ?? []) : []).flatMap(({ page: id, field, lang, text }) => {
      const page = byId.get(id)
      return page === undefined || named.has(page) ? [] : [{ page, key: lang === undefined ? field : Draft.key(field, lang), text }]
    })
    const place = ({ take, ahead }: Group) => (Targets.isExact(take(1)[0]?.title ?? "", query) ? 0 : ahead === true ? 1 : 2)
    return groups
      .filter(({ size }) => size > 0)
      .toSorted((a, b) => place(a) - place(b))
      .concat(groupOf(inTexts, ({ page, key, text }): Hit => ({ ...pageHit(page), id: `text ${page.id}`, group: IN_TEXT, excerpt: text, at: { page: page.id, key } })), groupOf(isAnswered ? inFiles.filter((file) => !isDocument(file)) : [], fileHit))
      .filter(({ size }) => size > 0)
      .flatMap(({ size, take }): ReadonlyArray<Hit> => {
        const group = take(1)[0]?.group ?? ""
        const rest = size - SHOWN
        if (rest <= 0 || (opened.query === query && opened.groups.includes(group))) return take(size)
        return [...take(SHOWN), { id: `rest ${group}`, group, title: rest === 1 ? "1 weiteren zeigen" : `${rest.toLocaleString("de-DE")} weitere zeigen`, href: "", rest: query }]
      })
  }
}

export * as Finder from "./Finder.ts"
