import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import * as Result from "effect/Result"
import { Api } from "./Api.ts"
import { Latest } from "./Latest.ts"

// The media library's files, as the library lists them and image Fields pick from them. Read once per
// panel load; an upload adds its file, and a Publish reads them again, since it may change their
// metadata or where they are used.

export type Library =
  | { readonly kind: "loading" }
  | { readonly kind: "failed" }
  | { readonly kind: "loaded"; readonly files: ReadonlyArray<Api.MediaFile> }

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
    registry.set(libraryAtom, Result.isSuccess(result) ? { kind: "loaded", files: result.success } : { kind: "failed" })
  })
}

/** Reads the library again, keeping what it shows until the new list arrives. */
export const refresh = (registry: AtomRegistry.AtomRegistry) => {
  const isNewest = ask()
  reading = Effect.runPromise(Effect.result(Api.media)).then((result) => {
    if (!isNewest()) return
    reading = undefined
    if (Result.isSuccess(result)) registry.set(libraryAtom, { kind: "loaded", files: result.success })
  })
}

/** A file just uploaded. An answer still on its way may lack it, so the library is read again. */
export const added = (registry: AtomRegistry.AtomRegistry, file: Api.MediaFile) => {
  registry.update(libraryAtom, (library): Library => (library.kind === "loaded" ? { kind: "loaded", files: [...library.files, { uses: [], ...file }] } : library))
  if (reading !== undefined) refresh(registry)
}

/** A file's live alt text, or null when it has none or the library is not read yet. */
export const alt = (library: Library, file: string): string | null => (library.kind === "loaded" ? (library.files.find((candidate) => candidate.id === file)?.alt ?? null) : null)

/** A file whose alt text just went live, before the library is read again. */
export const described = (registry: AtomRegistry.AtomRegistry, file: string, alt: unknown) =>
  registry.update(
    libraryAtom,
    (library): Library =>
      library.kind === "loaded" ? { kind: "loaded", files: library.files.map((entry) => (entry.id === file ? { ...entry, alt: typeof alt === "string" ? alt : null } : entry)) } : library,
  )

export * as Library from "./Library.ts"
