import type { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { Days } from "./Days.ts"
import type { Dump } from "./Dump.ts"
import type { IconName } from "./Icon.tsx"
import { Kind } from "./Kind.ts"
import { PageTree } from "./PageTree.ts"

// The panel's one search: everything a person may look for, with where it lies. It looks through what the
// panel has loaded, so it answers with each key.

/** Something the search finds and opens. */
export interface Entry {
  readonly key: string
  readonly group: string
  readonly title: string
  /** Where it lies, or what it is. */
  readonly where: string
  readonly icon: IconName
  readonly thumbnail?: string | null
  readonly href: string
  /** The Site Field it is, which `href` alone doesn't open. */
  readonly field?: string
  /** It leaves the panel for the website. */
  readonly outside?: boolean
  readonly date?: string | null
  /** What a person can do, rather than something there is. It shows before anything is typed. */
  readonly action?: "first" | "other"
  /** Still to come, so it stands before what is over. */
  readonly ahead?: boolean
  /** More words that find it. */
  readonly also?: string
}

/** Several entries of one kind, the best first, and how many more there are. */
export interface Group {
  readonly label: string
  readonly hits: ReadonlyArray<Entry>
  readonly more: number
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
export const siteEntries = (label: string, fields: ReadonlyArray<Dump.Field>, values: Readonly<Record<string, unknown>>): ReadonlyArray<Entry> => {
  const entry = (path: string, title: string, where: string): Entry => ({ key: `site ${path}`, group: label, title, where: `${label} › ${where}`, icon: "contact", href: "#/", field: path })
  return fields.flatMap((field) => {
    const value = values[field.name]
    if (field.type === "list" && Array.isArray(value))
      return value.filter(isItem).flatMap((item) => {
        const parts = field.fields.map((sub) => ({ name: sub.name, says: said(sub, item.fields[sub.name]) })).filter(({ says }) => says.length > 0)
        return parts[0] === undefined ? [] : [entry(`${field.name}/${item.id}/${parts[0].name}`, parts.flatMap(({ says }) => says).join(" · "), field.label)]
      })
    const says = field.type === "select" || field.type === "toggle" || field.type === "colour" ? [] : texts(value)
    return says.length === 0 ? [] : [entry(field.name, says.join(" "), field.label)]
  })
}

export const pageEntries = (areas: ReadonlyArray<Areas.Area>, pages: ReadonlyArray<Api.PageSummary>, today: string): ReadonlyArray<Entry> => {
  const byTemplate = new Map(areas.map((area) => [area.name, area]))
  const names = new Map(pages.map((page) => [page.path, page.title ?? PageTree.slug(page.path)]))
  const trail = (path: string) => {
    const folders = path.split("/").slice(0, -1)
    return folders.map((slug, i) => names.get(folders.slice(0, i + 1).join("/")) ?? slug).join(" › ")
  }
  return pages.map((page): Entry => {
    const area = byTemplate.get(page.template)
    const base = { key: page.id, title: page.title ?? "Ohne Titel", href: `#/seiten/${page.id}`, date: page.date ?? null, also: PageTree.url(page.path) }
    if (area === undefined) return { ...base, group: "Seiten", icon: "page", where: page.path === "home" ? "Startseite" : `Seite${page.path.includes("/") ? ` unter ${trail(page.path)}` : ""}`, ...(page.path === "home" ? { also: "Startseite" } : {}) }
    const when = page.date == null ? "" : area.looksAhead ? Days.appointment(page.date, page.entry?.until) : Days.day(page.date, today)
    return { ...base, group: area.label, icon: area.icon, where: [area.label, when].filter((part) => part !== "").join(", "), thumbnail: page.entry?.thumbnail ?? null, ahead: area.looksAhead && (page.entry?.until ?? page.date?.slice(0, 10) ?? today) >= today }
  })
}

export const fileEntries = (files: ReadonlyArray<Api.MediaFile>): ReadonlyArray<Entry> =>
  files.map((file) => {
    const kind = Kind.of(file.type)
    const on = (file.uses ?? []).map((use) => use.title ?? PageTree.url(use.path))
    const what = { image: "Foto", pdf: "Dokument", audio: "Audio", video: "Film" }[kind]
    return {
      key: file.id,
      group: kind === "pdf" ? "Dokumente" : "Fotos",
      title: file.title ?? file.alt ?? `${what} ohne Titel`,
      where: on.length === 0 ? `${what}, auf keiner Seite` : `${what}, steht auf: ${on.slice(0, 3).join(", ")}${on.length > 3 ? " …" : ""}`,
      icon: kind === "pdf" ? "document" : "photo",
      thumbnail: file.thumbnail,
      href: `#/medien/${file.id}`,
      also: `${file.alt ?? ""} ${on.join(" ")}`,
    }
  })

interface Prepared {
  readonly entry: Entry
  readonly title: string
  readonly all: string
  readonly digits: string
}

/** A number as it is dialled: without what people write between the digits, and without the zero or the country before it. */
const dialled = (text: string) => text.replace(/^\s*(?:\+|00)49/, "").replace(/\D/g, "").replace(/^0+/, "")

export const prepare = (entries: ReadonlyArray<Entry>): ReadonlyArray<Prepared> =>
  entries.map((entry) => ({
    entry,
    title: PageTree.plain(entry.title),
    all: PageTree.plain(`${entry.title} ${entry.where} ${entry.also ?? ""}`),
    digits: entry.field === undefined ? "" : entry.title.replaceAll(/(?:\+|00)49/g, "").replace(/\D/g, ""),
  }))

/** How well an entry fits, the lower the better, or null when it lacks a word. */
const fit = ({ entry, title, all, digits }: Prepared, query: string, words: ReadonlyArray<{ readonly word: string; readonly date: string | undefined }>, number: string | null): number | null => {
  if (number !== null && digits.includes(number)) return 0
  if (!words.every(({ word, date }) => all.includes(word) || (date !== undefined && entry.date?.startsWith(date) === true))) return null
  // A word typed is meant as the start of one: "tür" is in "Tür" before it is in "Abitur".
  const starts = (word: string) => title.startsWith(word) || new RegExp(`[^\\p{L}\\p{N}]${word.replace(/[^\p{L}\p{N}]/gu, "\\$&")}`, "u").test(title)
  const spoken = words.filter(({ date }) => date === undefined)
  const score = title === query ? 0 : title.startsWith(query) ? 2 : spoken.every(({ word }) => starts(word)) ? 3 : spoken.every(({ word }) => title.includes(word)) ? 5 : 6
  return entry.ahead === true ? score - 1 : score
}

/** How many entries of a group show until the person asks for all of them. */
const SHOWN = 5

/** What fits a query, by group. The group with the best hit comes first, and in it the best hit. */
export const find = (prepared: ReadonlyArray<Prepared>, typed: string, opened: ReadonlySet<string>): ReadonlyArray<Group> => {
  const query = PageTree.plain(typed.trim())
  const words = query.split(/\s+/).map((word) => ({ word, date: PageTree.datePrefix(word) }))
  const number = /^[\d\s+()/.-]+$/.test(typed) && dialled(typed).length >= 3 ? dialled(typed) : null
  const groups = new Map<string, Array<{ readonly entry: Entry; readonly score: number }>>()
  for (const candidate of prepared) {
    const score = query === "" ? (candidate.entry.action === "first" ? 0 : null) : fit(candidate, query, words, number)
    if (score === null) continue
    const group = groups.get(candidate.entry.group)
    if (group === undefined) groups.set(candidate.entry.group, [{ entry: candidate.entry, score }])
    else group.push({ entry: candidate.entry, score })
  }
  return [...groups]
    .map(([label, hits]) => ({ label, hits: hits.toSorted((a, b) => a.score - b.score) }))
    .toSorted((a, b) => (a.hits[0]?.score ?? 0) - (b.hits[0]?.score ?? 0))
    .map(({ label, hits }) => {
      const shown = opened.has(label) ? hits : hits.slice(0, SHOWN)
      return { label, hits: shown.map(({ entry }) => entry), more: hits.length - shown.length }
    })
}

export * as Finder from "./Finder.ts"
