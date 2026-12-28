import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import * as Result from "effect/Result"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Editor } from "./Editor.ts"
import { Latest } from "./Latest.ts"

// The Site's scheduled changes, everyone's: those waiting for their start, the ends of those that are
// live, and those a start or an end found in conflict. Times are the Site's wall clock, as the server
// gives them ("2027-12-20T00:00"), so nothing here converts between zones.

/** What was read last, or null before the first answer. */
export const listAtom = Atom.make<Api.Schedule | null>(null).pipe(Atom.keepAlive)

/** Whether the form that schedules the open draft shows. */
export const planningAtom = Atom.make(false).pipe(Atom.keepAlive)

/** Those on the open Page or media file, and on a file the open Page shows: what was written there about a photo is planned at the photo. */
export const onOpenAtom = Atom.make((get): ReadonlyArray<Api.Scheduled> => {
  const open = get(Editor.openAtom)
  if (open.kind !== "editing") return []
  const shown = Object.values(open.draft.values)
  return get(listAtom)?.scheduled.filter((entry) => entry.record === open.page || (entry.record.startsWith("md_") && shown.some((value) => Draft.shows(value, entry.record)))) ?? []
})

const ask = Latest.make()

/** A failure keeps what shows; the next look tries again. */
export const refresh = async (registry: AtomRegistry.AtomRegistry) => {
  const isNewest = ask()
  const result = await Effect.runPromise(Effect.result(Api.scheduled))
  if (Result.isSuccess(result) && isNewest()) registry.set(listAtom, result.success)
}

export type State = "planned" | "warning" | "conflict" | "stuck" | "missed" | "lost" | "held"

/** Where an entry stands. A planned one whose Fields someone changed since warns before its time comes, and so does one whose Field is gone or whose planner may not change all of it any more. */
export const stateOf = (entry: Api.Scheduled): State => {
  if (entry.lost.length > 0) return "lost"
  if (entry.held !== undefined) return "held"
  if (entry.status === "conflicted") return "conflict"
  if (entry.status === "overdue") return "stuck"
  if (entry.status === "missed") return "missed"
  return entry.moved > 0 ? "warning" : "planned"
}

/** "2027-12-20T00:00" as "20.12.2027, 00:00 Uhr". */
export const shown = (local: string): string => {
  const [date = "", time = ""] = local.split("T")
  return `${date.split("-").reverse().join(".")}, ${time} Uhr`
}

export * as Schedule from "./Schedule.ts"
