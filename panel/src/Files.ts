import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import type { Uploads } from "./Uploads.ts"

// What a person does to files of the library outside a form. Another version is their draft of the file, which the
// bar puts online like any other. Several deleted or described are online at once, and a message says so with
// "Rückgängig" beside it. A deleted Page has the same message (Editor.ts).

export interface Done {
  /** It names what it is about, since it may stand under something else. */
  readonly text: string
  /** Where what it is about is, when that is elsewhere. */
  readonly href?: string
  /** The address it was said at: it goes as the person moves on. */
  readonly at: string
  /** Takes it back, or null when nothing happened that could be. */
  readonly undo: (() => Promise<void>) | null
}

/** What the last press did, until the person closes it, does something else or goes elsewhere. */
export const doneAtom = Atom.make<Done | null>(null).pipe(Atom.keepAlive)

type Failure = Api.Unauthorized | Api.Refused | Api.Invalid | Api.Stale | Api.Conflicted | Api.Offline

export const make = (options: {
  readonly registry: AtomRegistry.AtomRegistry
  readonly csrf: string
  readonly uploads: Uploads.Controller
  readonly onUnauthorized: (failure: Api.Unauthorized) => void
  /** Something went online: about the file, when it is one. */
  readonly onChanged: (file: string | null) => Promise<void>
}) => {
  const { registry, csrf } = options
  const say = (text: string, undo: Done["undo"] = null, href?: string) => registry.set(doneAtom, { text, undo, at: window.location.hash, ...(href === undefined ? {} : { href }) })

  /** What a file is called, in quotes. */
  const named = (id: string | undefined): string => {
    const library = registry.get(Library.libraryAtom)
    const file = library.kind === "loaded" ? library.files.find((candidate) => candidate.id === id) : undefined
    return file === undefined ? "Die Datei" : `„${Link.fileName(file)}“`
  }

  /** What went wrong, in the person's words, or null when the login says it. */
  const why = (failure: Failure): string | null => {
    switch (failure._tag) {
      case "Api.Unauthorized":
        options.onUnauthorized(failure)
        return null
      case "Api.Refused":
        return failure.message
      case "Api.Invalid":
        return failure.problems[0]?.message ?? "Das hat nicht geklappt."
      case "Api.Conflicted":
        return "Jemand hat das inzwischen noch einmal geändert. Es bleibt alles, wie es jetzt ist."
      case "Api.Stale":
      case "Api.Offline":
        return "Das hat nicht geklappt. Versuch es gleich noch einmal."
    }
  }

  /** Runs what a press asks for. A failure is said, and the answer is null then. */
  const run = async <A>(request: Effect.Effect<A, Failure>): Promise<A | null> => {
    const result = await Effect.runPromise(Effect.result(request))
    if (Result.isSuccess(result)) return result.success
    const said = why(result.failure)
    if (said !== null) say(said)
    return null
  }

  /** "Rückgängig" for a Change set whose first file is `file`. */
  const back = (file: string, id: string) => async () => {
    const answer = await Effect.runPromise(Effect.result(Api.revert({ csrf, page: file, id })))
    if (Result.isSuccess(answer)) {
      say(`Rückgängig gemacht. ${named(file)} ist wieder wie vorher.`)
      return options.onChanged(file)
    }
    // Nobody resolves it here, so the newer state stays and nothing waits.
    if (answer.failure._tag === "Api.Conflicted") await Effect.runPromise(Effect.result(Api.cancelRevert({ csrf, page: file, id })))
    const said = why(answer.failure)
    if (said !== null) say(said)
  }

  /** A new version is in the person's draft, and the file shows it beside the one online. */
  const arrived = ({ file, title }: Uploads.Exchanged) => (answer: Api.NewVersion): Promise<void> => {
    const href = `#/medien/${file}`
    const isElsewhere = window.location.hash !== href
    if (answer.result === "same") say(`Das ist genau die Datei, die bei „${title}“ schon online ist.`)
    else if (isElsewhere) say(`Die neue Fassung von „${title}“ ist hochgeladen, aber noch nicht online.`, null, href)
    return options.onChanged(file)
  }

  /** Uploads a new version and shows the file, where it stands beside the one online until the person publishes it. */
  const replace = (upload: File, exchanged: Uploads.Exchanged) => {
    registry.set(doneAtom, null)
    window.location.hash = `#/medien/${exchanged.file}`
    options.uploads.toVersion(upload, exchanged, arrived(exchanged))
  }

  return {
    say,
    why,
    start: () => void options.uploads.resume(arrived, options.onChanged),
    replace,
    /** The person said that the file on its way to the library is the new version of `older`. */
    exchange: (id: number, upload: File, older: Api.MediaFile) => {
      options.uploads.remove(id)
      replace(upload, { file: older.id, title: Link.fileName(older) })
    },
    /** Has the person's draft bring an earlier version back. */
    bringBack: async (exchanged: Uploads.Exchanged, version: Api.Version) => {
      const answer = await run(Api.useVersion({ csrf, id: exchanged.file, name: version.name }))
      if (answer !== null) await arrived(exchanged)(answer)
    },
    plan: (files: ReadonlyArray<string>) => run(Api.planDeletion({ csrf, files })),
    /**
     * Deletes what the person agreed to, and goes on to `next` when that was the open file. The answer is the plan as
     * it is now when that changed, or whether it is done.
     */
    remove: async (plan: Api.Plan, asked: ReadonlyArray<string>, next?: string): Promise<Api.Plan | boolean> => {
      const answer = await run(Api.deleteFiles({ csrf, files: asked, agreed: plan.hash }))
      if (answer === null) return false
      if ("plan" in answer) return answer.plan
      const [first] = plan.files
      if (next !== undefined) window.location.hash = next
      say(plan.files.length === 1 ? `${named(first)} ist gelöscht und liegt im Papierkorb.` : `${plan.files.length} Dateien gelöscht. Sie liegen im Papierkorb.`, async () => {
        const back = first === undefined ? null : await run(Api.bringBack({ csrf, record: first, below: true }))
        if (back === null) return
        say(back.result === "cannot" ? back.error : "Rückgängig gemacht. Alles steht wieder da, wo es war.")
        options.onChanged(null)
      })
      options.onChanged(null)
      return true
    },
    /** Puts the descriptions of several photos online together. */
    describe: async (changes: ReadonlyArray<Api.Detail>): Promise<boolean> => {
      const [first] = changes
      if (first === undefined) return false
      const id = await run(Api.describeFiles({ csrf, changes }))
      if (id === null) return false
      say(changes.length === 1 ? `Die Beschreibung von ${named(first.file)} ist online.` : `${changes.length} Beschreibungen sind online.`, back(first.file, id))
      options.onChanged(first.file)
      return true
    },
  }
}

export type Controller = ReturnType<typeof make>

export * as Files from "./Files.ts"
