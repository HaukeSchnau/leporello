import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import * as Result from "effect/Result"
import { Api } from "./Api.ts"

// The media library's files, as image Fields pick from them. Read once per panel load; an upload adds its file.

export type Library =
  | { readonly kind: "loading" }
  | { readonly kind: "failed" }
  | { readonly kind: "loaded"; readonly files: ReadonlyArray<Api.MediaFile> }

export const libraryAtom = Atom.make<Library>({ kind: "loading" }).pipe(Atom.keepAlive)

let reading: Promise<void> | undefined

/** Reads the library unless it is read or being read. After a failure, the next call tries again. */
export const load = (registry: AtomRegistry.AtomRegistry) => {
  if (registry.get(libraryAtom).kind === "loaded") return
  reading ??= Effect.runPromise(Effect.result(Api.media)).then((result) => {
    reading = undefined
    registry.set(libraryAtom, Result.isSuccess(result) ? { kind: "loaded", files: result.success } : { kind: "failed" })
  })
}

/** A file just uploaded. A library still being read will list it anyway. */
export const added = (registry: AtomRegistry.AtomRegistry, file: Api.MediaFile) =>
  registry.update(libraryAtom, (library): Library => (library.kind === "loaded" ? { kind: "loaded", files: [...library.files, file] } : library))

export * as Library from "./Library.ts"
