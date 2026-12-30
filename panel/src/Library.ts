import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import * as Result from "effect/Result"
import { Api } from "./Api.ts"
import { Latest } from "./Latest.ts"

// The media library's files, newest first, as the library lists them and image Fields pick from them.
// Read once per panel load; an upload adds its file, and a Publish reads them again, since it may change
// their metadata or where they are used.

export type Library =
  | { readonly kind: "loading" }
  | { readonly kind: "failed" }
  | ({ readonly kind: "loaded" } & Api.Media)

export const libraryAtom = Atom.make<Library>({ kind: "loading" }).pipe(Atom.keepAlive)

const ask = Latest.make()
let reading: Promise<void> | undefined

/** Reads the library unless it is read or being read. After a failure, the next call tries again. */
export const load = (registry: AtomRegistry.AtomRegistry) => {
  if (registry.get(libraryAtom).kind === "loaded") return
  if (reading !== undefined) return
  const isNewest = ask()
  reading = Effect.runPromise(Effect.result(Api.media)).then((result) => {
    if (!isNewest()) return
    reading = undefined
    registry.set(libraryAtom, Result.isSuccess(result) ? { kind: "loaded", ...result.success } : { kind: "failed" })
  })
}

/** Reads the library again, keeping what it shows until the new list arrives, which is when the answer comes. */
export const refresh = (registry: AtomRegistry.AtomRegistry): Promise<void> => {
  const isNewest = ask()
  reading = Effect.runPromise(Effect.result(Api.media)).then((result) => {
    if (!isNewest()) return
    reading = undefined
    if (Result.isSuccess(result)) registry.set(libraryAtom, { kind: "loaded", ...result.success })
  })
  return reading
}

/**
 * A file just uploaded, or one the library had, as `known` says. An answer still on its way may lack it, and
 * where a file that a colleague uploaded is used is not known here, so then the library is read again.
 */
export const added = (registry: AtomRegistry.AtomRegistry, file: Api.MediaFile, known: boolean) => {
  const library = registry.get(libraryAtom)
  const isNew = library.kind === "loaded" && !library.files.some((entry) => entry.id === file.id)
  if (isNew) registry.set(libraryAtom, { ...library, files: [{ uses: [], ...file }, ...library.files] })
  if (reading !== undefined || (isNew && known)) refresh(registry)
}

/** The files whose texts are not the person's to change, as far as the library was read. */
export const closed = (library: Library): ReadonlySet<string> => new Set(library.kind === "loaded" ? library.files.filter((file) => file.readOnly === true).map((file) => file.id) : [])

/** A file's live alt text, or null when it has none or the library is not read yet. */
export const alt = (library: Library, file: string): string | null => (library.kind === "loaded" ? (library.files.find((candidate) => candidate.id === file)?.alt ?? null) : null)

/** The point of a photo that stays visible as it is live, or null when it has none or the library is not read yet. */
export const point = (library: Library, file: string): unknown => (library.kind === "loaded" ? (library.files.find((candidate) => candidate.id === file)?.record.fields["focus"] ?? null) : null)

/** A photo whose point just went live, before the library is read again. */
export const pointed = (registry: AtomRegistry.AtomRegistry, file: string, point: unknown) =>
  registry.update(
    libraryAtom,
    (library): Library =>
      library.kind === "loaded"
        ? { ...library, files: library.files.map((entry) => (entry.id === file ? { ...entry, record: { ...entry.record, fields: { ...entry.record.fields, focus: point } } } : entry)) }
        : library,
  )

/** A file whose alt text just went live, before the library is read again. */
export const described = (registry: AtomRegistry.AtomRegistry, file: string, alt: unknown) =>
  registry.update(
    libraryAtom,
    (library): Library =>
      library.kind === "loaded" ? { ...library, files: library.files.map((entry) => (entry.id === file ? { ...entry, alt: typeof alt === "string" ? alt : null } : entry)) } : library,
  )

/** A text as the search compares it: without case and accents, which some devices store as characters of their own. */
const plain = (text: string) => text.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase()

/** The name a file has on the website, as its address or that of one of its widths gives it. */
const STORED = /^[0-9a-f]{16}(?=[-.]|$)/

/**
 * Finds the files that hold every word of a query in their title, their description or the title of a
 * Page that uses them. A file's title is the name it was uploaded with until someone changes it.
 */
export const search = (files: ReadonlyArray<Api.MediaFile>) => {
  const texts = files.map((file) => ({ file, text: plain([file.title, file.alt, ...(file.uses ?? []).map((use) => use.title ?? use.path)].join("\n")) }))
  return (query: string): ReadonlyArray<Api.MediaFile> => {
    const words = plain(query).split(/\s+/).filter((word) => word !== "")
    return texts
      .filter(({ file, text }) =>
        words.every((word) => {
          const name = STORED.exec(word.slice(word.lastIndexOf("/") + 1))?.[0]
          return text.includes(word) || (name !== undefined && file.record.file.name.startsWith(name))
        }),
      )
      .map(({ file }) => file)
  }
}

export * as Library from "./Library.ts"
