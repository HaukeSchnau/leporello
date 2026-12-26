import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import type { Api } from "./Api.ts"
import type { Passkey } from "./Passkey.ts"

// What the login and security screens do with a request that failed.

export type Failure = Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline | Passkey.Cancelled

/** A failure as the person reads it, or as it is when the session is gone and the login takes over. */
const problemOf = (failure: Failure): string | Api.Unauthorized => {
  switch (failure._tag) {
    case "Api.Unauthorized":
      return failure
    case "Api.Refused":
      return failure.message
    case "Passkey.Cancelled":
      return "Der Passkey ist nicht zustande gekommen. Versuch es bitte noch einmal."
    case "Api.Invalid":
    case "Api.Stale":
    case "Api.Conflicted":
    case "Api.Offline":
      return "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal."
  }
}

/** Runs `effect`, and hands its failure to `onProblem` in the person's words. */
export const run = async <A,>(effect: Effect.Effect<A, Failure>, then: (value: A) => unknown, onProblem: (problem: string | Api.Unauthorized) => void) => {
  const result = await Effect.runPromise(Effect.result(effect))
  if (Result.isSuccess(result)) return then(result.success)
  return onProblem(problemOf(result.failure))
}

export * as Attempt from "./Attempt.ts"
