import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import type { Uploads } from "./Uploads.ts"

// What a person does to files of the library in one press: another version, several deleted, several
// described. Each is online at once, and a message says so with "Rückgängig" beside it.

export interface Done {
  readonly text: string
  /** Takes it back, or null when nothing happened that could be. */
  readonly undo: (() => Promise<void>) | null
}

/** What the last press did, until the person closes it or does something else. */
export const doneAtom = Atom.make<Done | null>(null).pipe(Atom.keepAlive)

type Failure = Api.Unauthorized | Api.Refused | Api.Invalid | Api.Stale | Api.Conflicted | Api.Offline

const SAME = "Das ist dieselbe Datei wie die, die schon online ist."
const EVERYWHERE = "Die neue Fassung ist online, überall, wo die Datei steht. Alte Links führen ab jetzt zur neuen Datei."

export const make = (options: {
  readonly registry: AtomRegistry.AtomRegistry
  readonly csrf: string
  readonly uploads: Uploads.Controller
  readonly onUnauthorized: (failure: Api.Unauthorized) => void
  /** Something went online: about the file, when it is one. */
  readonly onChanged: (file: string | null) => void
}) => {
  const { registry, csrf } = options
  const say = (text: string, undo: Done["undo"] = null) => registry.set(doneAtom, { text, undo })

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
      say("Rückgängig gemacht. Es ist wieder wie vorher.")
      return options.onChanged(file)
    }
    // Nobody resolves it here, so the newer state stays and nothing waits.
    if (answer.failure._tag === "Api.Conflicted") await Effect.runPromise(Effect.result(Api.cancelRevert({ csrf, page: file, id })))
    const said = why(answer.failure)
    if (said !== null) say(said)
  }

  const versioned = (file: string, answer: { readonly result: "live" | "same"; readonly id?: string }, text: string) => {
    if (answer.result === "same" || answer.id === undefined) return say(SAME)
    say(text, back(file, answer.id))
    options.onChanged(file)
  }

  return {
    /** Puts a new version online, wherever the file stands, once it is there. */
    replace: (upload: File, file: string, place: string) => {
      registry.set(doneAtom, null)
      options.uploads.toVersion(upload, file, place, (answer) => versioned(file, answer, EVERYWHERE))
    },
    /** Puts an earlier version online again. */
    bringBack: async (file: string, version: Api.Version) => {
      const answer = await run(Api.useVersion({ csrf, id: file, name: version.name }))
      if (answer !== null) versioned(file, answer, "Die frühere Fassung ist wieder online, überall, wo die Datei steht.")
    },
    plan: (files: ReadonlyArray<string>) => run(Api.planDeletion({ csrf, files })),
    /** Deletes what the person agreed to. The answer is the plan as it is now when that changed, or whether it is done. */
    remove: async (plan: Api.Plan, asked: ReadonlyArray<string>): Promise<Api.Plan | boolean> => {
      const answer = await run(Api.deleteFiles({ csrf, files: asked, agreed: plan.hash }))
      if (answer === null) return false
      if ("plan" in answer) return answer.plan
      const [first] = plan.files
      say(plan.files.length === 1 ? "Gelöscht. Es liegt im Papierkorb." : `${plan.files.length} Dateien gelöscht. Sie liegen im Papierkorb.`, async () => {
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
      say(changes.length === 1 ? "Die Beschreibung ist online." : `${changes.length} Beschreibungen sind online.`, back(first.file, id))
      options.onChanged(first.file)
      return true
    },
  }
}

export type Controller = ReturnType<typeof make>

export * as Files from "./Files.ts"
