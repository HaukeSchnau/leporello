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

const ChangeSet = Schema.Struct({ id: Schema.String, status: Schema.String, rev: Schema.Number, changes: Schema.Array(Change) })
export interface ChangeSet extends Schema.Schema.Type<typeof ChangeSet> {}

const Session = Schema.Struct({
  account: Schema.Struct({ id: Schema.String, email: Schema.String, role: Schema.String }),
  csrf: Schema.String,
})
export interface Session extends Schema.Schema.Type<typeof Session> {}

const AccountEntry = Schema.Struct({
  id: Schema.String,
  email: Schema.String,
  role: Schema.Literals(["admin", "editor"]),
  status: Schema.Literals(["invited", "active", "disabled"]),
  createdAt: Schema.NullOr(Schema.String),
})
/** An account as the admin's Konten screen shows it. */
export interface AccountEntry extends Schema.Schema.Type<typeof AccountEntry> {}

const Link = Schema.Struct({ token: Schema.String, expiresAt: Schema.String })
const AccountWithLink = Schema.Struct({ account: AccountEntry, link: Link })
/** A new account or a new link: the link's token appears in this answer and nowhere else. */
export interface AccountWithLink extends Schema.Schema.Type<typeof AccountWithLink> {}

const PageSummary = Schema.Struct({
  id: Schema.String,
  path: Schema.String,
  template: Schema.String,
  status: Schema.String,
  title: Schema.NullOr(Schema.String),
  /** A Page the editor creates, which is not live yet. */
  created: Schema.optionalKey(Schema.Boolean),
})
export interface PageSummary extends Schema.Schema.Type<typeof PageSummary> {}

const Page = Schema.Struct({
  path: Schema.String,
  page: Schema.Struct({
    id: Schema.String,
    template: Schema.String,
    status: Schema.String,
    fields: Schema.Record(Schema.String, Schema.Unknown),
    translations: Schema.optionalKey(Schema.Record(Schema.String, Schema.Record(Schema.String, Schema.Unknown))),
  }),
  changeSet: Schema.NullOr(ChangeSet),
  /** The editor's set creates the Page, and `page` is how it would go live. */
  created: Schema.optionalKey(Schema.Boolean),
})
export interface Page extends Schema.Schema.Type<typeof Page> {}

/** No session, or it ended: the panel shows the login. */
export class Unauthorized extends Data.TaggedError("Api.Unauthorized")<{ readonly message: string }> {}

/** Another tab saved the editing Change set since this one last saw it. */
export class Stale extends Data.TaggedError("Api.Stale")<{ readonly changeSet: ChangeSet | null }> {}

/** The server refused, with its own message for the person. */
export class Refused extends Data.TaggedError("Api.Refused")<{ readonly status: number; readonly message: string }> {}

/** One rule the server found broken, at its Field path. A `code` marks a message the server worded for the person. */
export interface Problem {
  readonly field: string
  readonly lang?: string | undefined
  readonly code?: string | undefined
  readonly message: string
}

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
const StaleBody = Schema.Struct({ changeSet: Schema.NullOr(ChangeSet) })
// A conflicted set also answers 409 with its changeSet, but reloading would not resolve it.
const ConflictedBody = Schema.Struct({ result: Schema.Literal("conflicted") })
const InvalidBody = Schema.Struct({
  problems: Schema.Array(Schema.Struct({ field: Schema.String, lang: Schema.optionalKey(Schema.String), code: Schema.optionalKey(Schema.String), message: Schema.String })),
})

const refused = (answer: Answer) =>
  new Refused({
    status: answer.status,
    message: Schema.is(ErrorBody)(answer.body) ? answer.body.error : `Der Server hat mit ${answer.status} geantwortet.`,
  })

const decode =
  <S extends Schema.Decoder<unknown>>(schema: S) =>
  (answer: Answer): Effect.Effect<S["Type"], Unauthorized | Stale | Invalid | Refused> => {
    if (answer.status === 401) return Effect.fail(new Unauthorized({ message: refused(answer).message }))
    if (answer.status === 409 && Schema.is(StaleBody)(answer.body) && !Schema.is(ConflictedBody)(answer.body)) return Effect.fail(new Stale({ changeSet: answer.body.changeSet }))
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

/** Sets the password with a one-time link's token, which also logs its person in. */
export const setPassword = (body: { readonly token: string; readonly password: string }) =>
  send("POST", "password", { body }).pipe(Effect.flatMap(decode(Session)))

/** Asks for a reset mail. The answer is the same whether an account has the address or not. */
export const requestReset = (email: string) => send("POST", "password/reset", { body: { email } }).pipe(Effect.flatMap(decode(Schema.Null)), Effect.asVoid)

/** Ends every other session of the account; the answer is this device's fresh one. */
export const changePassword = (options: { readonly csrf: string; readonly current: string; readonly password: string }) =>
  send("POST", "password/change", { csrf: options.csrf, body: { current: options.current, password: options.password } }).pipe(Effect.flatMap(decode(Session)))

export const accounts = send("GET", "accounts").pipe(
  Effect.flatMap(decode(Schema.Struct({ accounts: Schema.Array(AccountEntry) }))),
  Effect.map((answer) => answer.accounts),
)

export const createAccount = (options: { readonly csrf: string; readonly email: string }) =>
  send("POST", "accounts", { csrf: options.csrf, body: { email: options.email } }).pipe(Effect.flatMap(decode(AccountWithLink)))

export const newLink = (options: { readonly csrf: string; readonly account: string }) =>
  send("POST", `accounts/${options.account}/link`, { csrf: options.csrf }).pipe(Effect.flatMap(decode(AccountWithLink)))

/** Disabling also ends every session of the account on the server. */
export const setDisabled = (options: { readonly csrf: string; readonly account: string; readonly disabled: boolean }) =>
  send("POST", `accounts/${options.account}/${options.disabled ? "disable" : "enable"}`, { csrf: options.csrf }).pipe(
    Effect.flatMap(decode(Schema.Struct({ account: AccountEntry }))),
    Effect.map((answer) => answer.account),
  )

export const schema = send("GET", "schema").pipe(Effect.flatMap(decode(Dump.Shape)))

export const pages = send("GET", "pages").pipe(
  Effect.flatMap(decode(Schema.Struct({ pages: Schema.Array(PageSummary) }))),
  Effect.map((answer) => answer.pages),
)

/** Starts the editor's editing Change set that creates a Page; the server mints its ID. */
export const createPage = (options: { readonly csrf: string; readonly template: string; readonly path: string; readonly fields: Readonly<Record<string, unknown>> }) =>
  send("POST", "pages", { csrf: options.csrf, body: { template: options.template, path: options.path, fields: options.fields } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ id: Schema.String }))),
    Effect.map((answer) => answer.id),
  )

const MediaFile = Schema.Struct({ id: Schema.String, type: Schema.String, url: Schema.NullOr(Schema.String), title: Schema.NullOr(Schema.String), alt: Schema.NullOr(Schema.String) })
/** A file in the media library, as an image Field offers it. */
export interface MediaFile extends Schema.Schema.Type<typeof MediaFile> {}

export const media = send("GET", "media").pipe(
  Effect.flatMap(decode(Schema.Struct({ media: Schema.Array(MediaFile) }))),
  Effect.map((answer) => answer.media),
)

export const page = (id: string) => send("GET", `pages/${id}`).pipe(Effect.flatMap(decode(Page)))

/** Saves the whole editing Change set. An empty one deletes it, and the answer's changeSet is null. */
export const save = (options: { readonly csrf: string; readonly page: string; readonly request: Draft.Request; readonly keepalive?: boolean }) =>
  send("PUT", `pages/${options.page}/change-set`, { csrf: options.csrf, body: options.request, keepalive: options.keepalive ?? false }).pipe(
    Effect.flatMap(decode(StaleBody)),
    Effect.map((answer) => answer.changeSet),
  )

export const publish = (options: { readonly csrf: string; readonly page: string; readonly rev: number }) =>
  send("POST", `pages/${options.page}/change-set/publish`, { csrf: options.csrf, body: { rev: options.rev } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literals(["live", "already"]) }))),
    Effect.asVoid,
  )

export * as Api from "./Api.ts"
