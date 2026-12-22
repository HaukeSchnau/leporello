import * as Effect from "effect/Effect"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import * as Result from "effect/Result"
import { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Latest } from "./Latest.ts"
import { Passkey } from "./Passkey.ts"

// Who is logged in, and what the panel loaded for them: the dump and the list of Pages.

export type Auth =
  | { readonly kind: "checking" }
  | { readonly kind: "out"; readonly message: string | null }
  /** The password was right; the code or the passkey is still to come. */
  | { readonly kind: "secondFactor"; readonly session: Api.Session }
  /** An admin's password was right, and they have no second factor yet: they set one up first. */
  | { readonly kind: "enrol"; readonly session: Api.Session }
  | {
      readonly kind: "in"
      readonly session: Api.Session
      readonly dump: Dump.Shape
      readonly pages: ReadonlyArray<Api.PageSummary>
      /** The editor's drafts the server discarded lately, which the panel tells them about. */
      readonly discarded: ReadonlyArray<Api.Discarded>
    }

export const authAtom = Atom.make<Auth>({ kind: "checking" }).pipe(Atom.keepAlive)

const askPages = Latest.make()

const enter = (session: Api.Session): Effect.Effect<Auth, Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline> => {
  switch (session.stage) {
    case "secondFactor":
      return Effect.succeed({ kind: "secondFactor", session })
    case "enrol":
      return Effect.succeed({ kind: "enrol", session })
    case "full":
      // A list asked for in an earlier session names that person's drafts.
      askPages()
      return Effect.all([Api.schema, Api.pages], { concurrency: 2 }).pipe(
        Effect.map(([dump, { pages, discarded }]) => ({ kind: "in", session, dump, pages, discarded }) as const),
      )
  }
}

const settle = async (
  registry: AtomRegistry.AtomRegistry,
  effect: Effect.Effect<Auth, Api.Unauthorized | Api.Stale | Api.Conflicted | Api.Invalid | Api.Refused | Api.Offline | Passkey.Cancelled>,
) => {
  const result = await Effect.runPromise(Effect.result(effect))
  if (Result.isSuccess(result)) return registry.set(authAtom, result.success)
  switch (result.failure._tag) {
    case "Api.Unauthorized":
    case "Api.Refused":
      return registry.set(authAtom, { kind: "out", message: result.failure.message })
    case "Passkey.Cancelled":
      return registry.set(authAtom, { kind: "out", message: "Die Anmeldung mit dem Passkey ist nicht zustande gekommen." })
    case "Api.Invalid":
      return registry.set(authAtom, { kind: "out", message: "Der Server hat die Anmeldung nicht angenommen." })
    case "Api.Stale":
    case "Api.Conflicted":
    case "Api.Offline":
      return registry.set(authAtom, { kind: "out", message: "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal." })
  }
}

/** Opens the panel with the session the cookie carries, or the login without one. */
export const boot = (registry: AtomRegistry.AtomRegistry) =>
  settle(
    registry,
    Api.session.pipe(
      Effect.flatMap(enter),
      Effect.catchTag("Api.Unauthorized", () => Effect.succeed({ kind: "out", message: null } as const)),
    ),
  )

/** Opens the panel for a session the server just started, such as after setting a password. */
export const entered = (registry: AtomRegistry.AtomRegistry, session: Api.Session) => settle(registry, enter(session))

export const logIn = (registry: AtomRegistry.AtomRegistry, credentials: { readonly email: string; readonly password: string }) =>
  settle(registry, Api.logIn(credentials).pipe(Effect.flatMap(enter)))

/** Logs in with a passkey alone: the device verifies its person, so no password and no code follow. */
export const logInWithPasskey = (registry: AtomRegistry.AtomRegistry) =>
  settle(registry, Api.passkeyLoginOptions.pipe(Effect.flatMap(Passkey.get), Effect.flatMap(Api.logInWithPasskey), Effect.flatMap(enter)))

export const logOut = async (registry: AtomRegistry.AtomRegistry, csrf: string) => {
  await Effect.runPromise(Effect.result(Api.logOut(csrf)))
  registry.set(authAtom, { kind: "out", message: null })
}

/** Reads the list of Pages again, whose titles a Publish may have changed, with the editor's drafts. */
export const refreshPages = async (registry: AtomRegistry.AtomRegistry) => {
  const isNewest = askPages()
  const result = await Effect.runPromise(Effect.result(Api.pages))
  if (Result.isSuccess(result) && isNewest()) registry.update(authAtom, (auth) => (auth.kind === "in" ? { ...auth, ...result.success } : auth))
}

export const signedOut = (registry: AtomRegistry.AtomRegistry) =>
  registry.set(authAtom, { kind: "out", message: "Deine Sitzung ist abgelaufen. Melde dich bitte neu an." })

export * as Panel from "./Panel.ts"
