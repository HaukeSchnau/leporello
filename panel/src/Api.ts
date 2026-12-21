import * as Data from "effect/Data"
import * as Effect from "effect/Effect"
import * as Schema from "effect/Schema"
import type { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"

// The panel's JSON API under /panel/api/ (src/Http/PanelApi.php). The session cookie authenticates;
// every write carries the session's CSRF token in a header.

const Change = Schema.Struct({
  field: Schema.String,
  lang: Schema.optionalKey(Schema.String),
  before: Schema.Unknown,
  after: Schema.Unknown,
})

/** A Field whose live value is no longer the `before` a Change set holds: a colleague changed it since. */
const Moved = Schema.Struct({ field: Schema.String, lang: Schema.optionalKey(Schema.String), now: Schema.Unknown })
export interface Moved extends Schema.Schema.Type<typeof Moved> {}

const ChangeSet = Schema.Struct({
  id: Schema.String,
  status: Schema.String,
  rev: Schema.Number,
  /** Whole days since the editor last saved it. */
  days: Schema.NullOr(Schema.Number),
  changes: Schema.Array(Change),
  moved: Schema.Array(Moved),
})
export interface ChangeSet extends Schema.Schema.Type<typeof ChangeSet> {}

/** A revert ("Rückgängig") that conflicted: what it puts back, and the Fields a colleague changed since. */
const Revert = Schema.Struct({ id: Schema.String, reverts: Schema.String, changes: Schema.Array(Change), conflicts: Schema.Array(Moved) })
export interface Revert extends Schema.Schema.Type<typeof Revert> {}

const Session = Schema.Struct({
  account: Schema.Struct({ id: Schema.String, email: Schema.String, role: Schema.String }),
  csrf: Schema.String,
})
export interface Session extends Schema.Schema.Type<typeof Session> {}

const PageSummary = Schema.Struct({
  id: Schema.String,
  path: Schema.String,
  template: Schema.String,
  status: Schema.String,
  title: Schema.NullOr(Schema.String),
  /** The editor's draft of the Page, if there is one. */
  draft: Schema.optionalKey(Schema.Struct({ changes: Schema.Number, days: Schema.NullOr(Schema.Number) })),
})
export interface PageSummary extends Schema.Schema.Type<typeof PageSummary> {}

/** A draft of the editor's that no one saved for 90 days, which the server discarded. */
const Discarded = Schema.Struct({
  id: Schema.String,
  page: Schema.NullOr(Schema.String),
  changes: Schema.Number,
  updatedAt: Schema.NullOr(Schema.String),
  discardedAt: Schema.NullOr(Schema.String),
})
export interface Discarded extends Schema.Schema.Type<typeof Discarded> {}

const Pages = Schema.Struct({ pages: Schema.Array(PageSummary), discarded: Schema.Array(Discarded) })
export interface Pages extends Schema.Schema.Type<typeof Pages> {}

const Page = Schema.Struct({
  path: Schema.String,
  page: Schema.Struct({ id: Schema.String, template: Schema.String, fields: Schema.Record(Schema.String, Schema.Unknown) }),
  changeSet: Schema.NullOr(ChangeSet),
  revert: Schema.NullOr(Revert),
})
export interface Page extends Schema.Schema.Type<typeof Page> {}

/** No session, or it ended: the panel shows the login. */
export class Unauthorized extends Data.TaggedError("Api.Unauthorized")<{ readonly message: string }> {}

/** Another tab saved the editing Change set since this one last saw it. */
export class Stale extends Data.TaggedError("Api.Stale")<{ readonly changeSet: ChangeSet | null }> {}

/** A colleague changed the same Fields since: Publish found the editing set conflicted, or "Rückgängig" did. */
export class Conflicted extends Data.TaggedError("Api.Conflicted")<{ readonly changeSet: ChangeSet | null; readonly revert: Revert | null }> {}

/** The server refused, with its own message for the person. */
export class Refused extends Data.TaggedError("Api.Refused")<{ readonly status: number; readonly message: string }> {}

/** One rule the server found broken, at its Field path. Its message is English; its code is stable. */
export interface Problem {
  readonly field: string
  readonly lang?: string | undefined
  readonly code?: string | undefined
  readonly message: string
}

// The server words its problems in English for the CLI and Assistants, and names each by a code. An
// invalid value keeps the server's detail, which says what is wrong with it.
const problemTexts: Readonly<Record<string, string>> = {
  reservedPath: "Diese Adresse ist für Leporello reserviert.",
  urlClash: "Diese Adresse hat schon eine andere Seite.",
  unknownField: "Dieses Feld gibt es auf der Seite nicht mehr.",
}

/** A problem in German: its own text for a code the panel knows, otherwise a general line with the server's English detail. */
export const problemText = (problem: Problem): string =>
  (problem.code === undefined ? undefined : problemTexts[problem.code]) ?? `Der Server nimmt das nicht an: ${problem.message}`

/** The server refused values that break the Schema, each at its Field path. */
export class Invalid extends Data.TaggedError("Api.Invalid")<{ readonly problems: ReadonlyArray<Problem> }> {}

/** The request never got an answer the panel could read. */
export class Offline extends Data.TaggedError("Api.Offline")<{ readonly cause: unknown }> {}

interface Answer {
  readonly status: number
  readonly body: unknown
}

const send = (
  method: "GET" | "POST" | "PUT",
  route: string,
  options: { readonly csrf?: string; readonly body?: unknown; readonly keepalive?: boolean } = {},
) =>
  Effect.tryPromise({
    try: async (signal): Promise<Answer> => {
      const response = await fetch(`/panel/api/${route}`, {
        method,
        signal,
        credentials: "same-origin",
        // A request with keepalive outlives the tab, so an autosave sent as it closes still arrives.
        keepalive: options.keepalive ?? false,
        headers: {
          Accept: "application/json",
          ...(options.body === undefined ? {} : { "Content-Type": "application/json" }),
          ...(options.csrf === undefined ? {} : { "X-Leporello-Csrf": options.csrf }),
        },
        ...(options.body === undefined ? {} : { body: JSON.stringify(options.body) }),
      })
      const text = await response.text()
      return { status: response.status, body: text === "" ? null : JSON.parse(text) }
    },
    catch: (cause) => new Offline({ cause }),
  })

const ErrorBody = Schema.Struct({ error: Schema.String })
const StaleBody = Schema.Struct({ code: Schema.Literal("stale"), changeSet: Schema.NullOr(ChangeSet) })
const ConflictedBody = Schema.Struct({
  code: Schema.Literal("conflicted"),
  changeSet: Schema.optionalKey(Schema.NullOr(ChangeSet)),
  revert: Schema.optionalKey(Revert),
})
const InvalidBody = Schema.Struct({
  problems: Schema.Array(
    Schema.Struct({ field: Schema.String, lang: Schema.optionalKey(Schema.String), code: Schema.optionalKey(Schema.String), message: Schema.String }),
  ),
})
// What the server's codes mean, in the panel's words, for refusals whose own message would say less.
const refusalTexts: Readonly<Record<string, string>> = {
  formatMismatch: "Leporello wurde inzwischen aktualisiert. Lade das Panel neu und versuch es dann noch einmal.",
  alreadyReverted: "Diese Änderung ist schon rückgängig gemacht.",
}
const CodeBody = Schema.Struct({ code: Schema.String })

const refused = (answer: Answer) =>
  new Refused({
    status: answer.status,
    message:
      (Schema.is(CodeBody)(answer.body) ? refusalTexts[answer.body.code] : undefined) ??
      (Schema.is(ErrorBody)(answer.body) ? answer.body.error : `Der Server hat mit ${answer.status} geantwortet.`),
  })

const decode =
  <S extends Schema.Decoder<unknown>>(schema: S) =>
  (answer: Answer): Effect.Effect<S["Type"], Unauthorized | Stale | Conflicted | Invalid | Refused> => {
    if (answer.status === 401) return Effect.fail(new Unauthorized({ message: refused(answer).message }))
    if (answer.status === 409 && Schema.is(StaleBody)(answer.body)) return Effect.fail(new Stale({ changeSet: answer.body.changeSet }))
    if (answer.status === 409 && Schema.is(ConflictedBody)(answer.body))
      return Effect.fail(new Conflicted({ changeSet: answer.body.changeSet ?? null, revert: answer.body.revert ?? null }))
    if (answer.status === 422 && Schema.is(InvalidBody)(answer.body)) return Effect.fail(new Invalid({ problems: answer.body.problems }))
    if (answer.status < 200 || answer.status > 299) return Effect.fail(refused(answer))
    return Schema.decodeUnknownEffect(schema)(answer.body).pipe(
      Effect.mapError(() => new Refused({ status: answer.status, message: "Die Antwort des Servers passt nicht zum Panel." })),
    )
  }

export const session = send("GET", "session").pipe(Effect.flatMap(decode(Session)))

export const logIn = (credentials: { readonly email: string; readonly password: string }) =>
  send("POST", "login", { body: credentials }).pipe(Effect.flatMap(decode(Session)))

export const logOut = (csrf: string) => send("POST", "logout", { csrf }).pipe(Effect.asVoid)

export const schema = send("GET", "schema").pipe(Effect.flatMap(decode(Dump.Shape)))

export const pages = send("GET", "pages").pipe(Effect.flatMap(decode(Pages)))

export const page = (id: string) => send("GET", `pages/${id}`).pipe(Effect.flatMap(decode(Page)))

const ChangeSetBody = Schema.Struct({ changeSet: Schema.NullOr(ChangeSet) })

/** The editor's editing Change set alone, to see which of its Fields moved on the live Site. */
export const changeSet = (page: string) =>
  send("GET", `pages/${page}/change-set`).pipe(
    Effect.flatMap(decode(ChangeSetBody)),
    Effect.map((answer) => answer.changeSet),
  )

/**
 * Saves the whole editing Change set. An empty one deletes it, and the answer's changeSet is null.
 * A save sent as the tab closes names the changes of the autosave still in flight, if any.
 */
export const save = (options: {
  readonly csrf: string
  readonly page: string
  readonly request: Draft.Request
  readonly inFlight?: Draft.Request["changes"]
  readonly keepalive?: boolean
}) =>
  send("PUT", `pages/${options.page}/change-set`, {
    csrf: options.csrf,
    body: options.inFlight === undefined ? options.request : { ...options.request, inFlight: options.inFlight },
    keepalive: options.keepalive ?? false,
  }).pipe(
    Effect.flatMap(decode(ChangeSetBody)),
    Effect.map((answer) => answer.changeSet),
  )

const Published = Schema.Struct({ result: Schema.Literals(["live", "already"]), id: Schema.String })

/** Publishes the editing Change set, and answers the ID it went live with. */
export const publish = (options: { readonly csrf: string; readonly page: string; readonly rev: number }) =>
  send("POST", `pages/${options.page}/change-set/publish`, { csrf: options.csrf, body: { rev: options.rev } }).pipe(
    Effect.flatMap(decode(Published)),
    Effect.map((answer) => answer.id),
  )

export interface Resolution {
  readonly field: string
  readonly lang?: string | undefined
  readonly keep: "theirs" | "mine"
}

/** Resolves each Field of the editing set that moved on the live Site. */
export const resolve = (options: { readonly csrf: string; readonly page: string; readonly rev: number; readonly resolutions: ReadonlyArray<Resolution> }) =>
  send("POST", `pages/${options.page}/change-set/resolve`, { csrf: options.csrf, body: { rev: options.rev, resolutions: options.resolutions } }).pipe(
    Effect.flatMap(decode(ChangeSetBody)),
    Effect.map((answer) => answer.changeSet),
  )

/**
 * "Rückgängig": reverts the published Change set `id`, or resolves and publishes the revert of it
 * that conflicted. It fails with Conflicted while a Field still conflicts.
 */
export const revert = (options: { readonly csrf: string; readonly page: string; readonly id: string; readonly resolutions?: ReadonlyArray<Resolution> }) =>
  send("POST", `pages/${options.page}/revert`, {
    csrf: options.csrf,
    body: options.resolutions === undefined ? { id: options.id } : { id: options.id, resolutions: options.resolutions },
  }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literals(["live", "already", "nothing"]) }))),
    Effect.asVoid,
  )

/** Drops the revert of `id` that conflicted. The live Site stays as it is. */
export const cancelRevert = (options: { readonly csrf: string; readonly page: string; readonly id: string }) =>
  send("POST", `pages/${options.page}/revert/cancel`, { csrf: options.csrf, body: { id: options.id } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literal("cancelled") }))),
    Effect.asVoid,
  )

export * as Api from "./Api.ts"
