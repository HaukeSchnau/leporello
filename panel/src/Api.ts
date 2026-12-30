import * as Data from "effect/Data"
import * as Effect from "effect/Effect"
import * as Schema from "effect/Schema"
import type { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Kind } from "./Kind.ts"
import { Reasons } from "./Reasons.ts"

// The panel's JSON API under /panel/api/ (src/Http/PanelApi.php). The session cookie authenticates;
// every write carries the session's CSRF token in a header.

const Change = Schema.Struct({
  /** A media file the change is on, when it is not the record the set edits. */
  page: Schema.optionalKey(Schema.String),
  field: Schema.String,
  lang: Schema.optionalKey(Schema.String),
  before: Schema.Unknown,
  after: Schema.Unknown,
})

/** A Field whose live value is no longer the `before` a Change set holds: a colleague changed it since. */
const Moved = Schema.Struct({ page: Schema.optionalKey(Schema.String), field: Schema.String, lang: Schema.optionalKey(Schema.String), now: Schema.Unknown })
export interface Moved extends Schema.Schema.Type<typeof Moved> {}

const ChangeSet = Schema.Struct({
  id: Schema.String,
  status: Schema.String,
  rev: Schema.Number,
  /** The `rev` of each further draft it is shown together with, by that draft's ID: those of the files a Page shows. */
  with: Schema.Record(Schema.String, Schema.Number),
  /** Whole days since the editor last saved it. */
  days: Schema.NullOr(Schema.Number),
  changes: Schema.Array(Change),
  moved: Schema.Array(Moved),
  /** Who changed the record since, by name, where the server knows. */
  movedBy: Schema.NullOr(Schema.String),
})
export interface ChangeSet extends Schema.Schema.Type<typeof ChangeSet> {}

/** A revert ("Rückgängig") that conflicted: what it puts back, and the Fields a colleague changed since. */
const Revert = Schema.Struct({ id: Schema.String, reverts: Schema.String, /** Whether what it undoes was itself an undoing, so that it puts something online again. */ again: Schema.Boolean, changes: Schema.Array(Change), conflicts: Schema.Array(Moved) })
export interface Revert extends Schema.Schema.Type<typeof Revert> {}

const Method = Schema.Literals(["totp", "passkey"])

// `name` is what the person calls themselves, and `displayName` what to show for them, which is never empty.
const Named = { name: Schema.NullOr(Schema.String), displayName: Schema.String }

/** What an account may do: everything and the accounts, everything, or the Pages of the Site's Areas. */
const Role = Schema.Literals(["admin", "editor", "areas"])
export type Role = typeof Role.Type

const Session = Schema.Struct({
  account: Schema.Struct({ id: Schema.String, email: Schema.String, role: Role, ...Named }),
  csrf: Schema.String,
  /** Who may change the whole Site, by name, for someone who may change its Areas alone. Nobody else has the key. */
  ask: Schema.optionalKey(Schema.Array(Schema.String)),
  /** When the session runs out, unless something ends it first. */
  /** How far the login got. Only a full session reaches anything besides finishing it. */
  stage: Schema.Literals(["full", "secondFactor", "enrol"]),
  /** At the second factor: how the account can give it. */
  methods: Schema.optionalKey(Schema.Array(Method)),
})
export interface Session extends Schema.Schema.Type<typeof Session> {}

const PasskeyEntry = Schema.Struct({ id: Schema.String, host: Schema.String, createdAt: Schema.String, lastUsedAt: Schema.NullOr(Schema.String) })
const Security = Schema.Struct({ totp: Schema.Boolean, passkeys: Schema.Array(PasskeyEntry) })
/** The second factors of whoever is logged in. The TOTP secret is never among them. */
export interface Security extends Schema.Schema.Type<typeof Security> {}

/** Only the answer that starts enrolling TOTP carries its secret, and only once. */
const TotpStart = Schema.Struct({ secret: Schema.String, uri: Schema.String })
export interface TotpStart extends Schema.Schema.Type<typeof TotpStart> {}

const Credential = Schema.Struct({ type: Schema.Literal("public-key"), id: Schema.String })
const UserVerification = Schema.Literals(["required", "preferred", "discouraged"])

/** What `navigator.credentials.create()` takes, in WebAuthn's JSON form. */
const CreationOptions = Schema.Struct({
  rp: Schema.Struct({ name: Schema.String }),
  user: Schema.Struct({ id: Schema.String, name: Schema.String, displayName: Schema.String }),
  challenge: Schema.String,
  pubKeyCredParams: Schema.Array(Schema.Struct({ type: Schema.Literal("public-key"), alg: Schema.Number })),
  timeout: Schema.Number,
  attestation: Schema.Literal("none"),
  authenticatorSelection: Schema.Struct({ residentKey: Schema.Literal("required"), requireResidentKey: Schema.Boolean, userVerification: UserVerification }),
  excludeCredentials: Schema.Array(Credential),
})
export interface CreationOptions extends Schema.Schema.Type<typeof CreationOptions> {}

/** What `navigator.credentials.get()` takes. */
const RequestOptions = Schema.Struct({ challenge: Schema.String, timeout: Schema.Number, userVerification: UserVerification })
export interface RequestOptions extends Schema.Schema.Type<typeof RequestOptions> {}

const AccountEntry = Schema.Struct({
  id: Schema.String,
  email: Schema.String,
  role: Role,
  status: Schema.Literals(["invited", "active", "disabled"]),
  createdAt: Schema.NullOr(Schema.String),
  /** Until when the link an admin made is or was open. Null once it is used or ended. */
  linkExpiresAt: Schema.NullOr(Schema.String),
  /** Whether an admin has a password and still has to set up a second factor. */
  enrolling: Schema.Boolean,
  /** Whether the person ever set a password. */
  wasIn: Schema.Boolean,
  /** When an admin last let the person back in after a lost phone, and that admin's name. */
  recovered: Schema.optionalKey(Schema.Struct({ at: Schema.String, by: Schema.String })),
  ...Named,
})
/** An account as the admin's Team screen shows it. */
export interface AccountEntry extends Schema.Schema.Type<typeof AccountEntry> {}

const Link = Schema.Struct({ token: Schema.String, expiresAt: Schema.String })
const AccountWithLink = Schema.Struct({ account: AccountEntry, link: Link })
/** A new account or a new link: the link's token appears in this answer and nowhere else. */
export interface AccountWithLink extends Schema.Schema.Type<typeof AccountWithLink> {}

/** Whether a Translation was made from the German the Page has now, from an older one, or is not there. */
const TranslationState = Schema.Literals(["current", "stale", "missing"])
export type TranslationState = typeof TranslationState.Type

/** The state of each Translation a Page needs, by language and Field path, once the editor's draft is published. */
const TranslationStates = Schema.Record(Schema.String, Schema.Record(Schema.String, TranslationState))
export interface TranslationStates extends Schema.Schema.Type<typeof TranslationStates> {}

const LinkableSection = Schema.Struct({ id: Schema.String, type: Schema.String, text: Schema.NullOr(Schema.String) })
/** A Section a link can lead to, with the first text in it. */
export interface LinkableSection extends Schema.Schema.Type<typeof LinkableSection> {}

const PageSummary = Schema.Struct({
  id: Schema.String,
  path: Schema.String,
  template: Schema.String,
  status: Schema.String,
  title: Schema.NullOr(Schema.String),
  /** Whether the menu has it. Only a Page whose Template has a switch for that has the key. */
  inMenu: Schema.optionalKey(Schema.Boolean),
  /** Whether the overview above shows a card of it. Only a Page whose Template has a switch for that has the key. */
  hasCard: Schema.optionalKey(Schema.Boolean),
  /** The date its Template lists it by, null while it is empty. Only a Page of such a Template has the key. */
  date: Schema.optionalKey(Schema.NullOr(Schema.String)),
  /** What the list of its Area shows of it. Only a Page of an Area has the key. */
  entry: Schema.optionalKey(
    Schema.Struct({
      /** The options it chose in the Field its Area is filtered by. */
      chosen: Schema.optionalKey(Schema.Array(Schema.String)),
      /** The last day it takes place on. */
      until: Schema.optionalKey(Schema.String),
      thumbnail: Schema.optionalKey(Schema.String),
    }),
  ),
  /** The Sections a visitor sees on the Page, in order. */
  sections: Schema.Array(LinkableSection),
  /** Where visitors find the Page, by language, the source language first; empty while they can't. */
  urls: Schema.Record(Schema.String, Schema.String),
  /** How many of the Page's Translations are in each state, by language. */
  translations: Schema.Record(Schema.String, Schema.Record(TranslationState, Schema.Number)),
  /** The editor's draft of the Page, if there is one. */
  draft: Schema.optionalKey(Schema.Struct({ changes: Schema.Number, days: Schema.NullOr(Schema.Number) })),
  /** A Page the editor creates, which is not live yet. */
  created: Schema.optionalKey(Schema.Boolean),
  /** The person may not change it. It is there for a link to lead to it. */
  readOnly: Schema.optionalKey(Schema.Boolean),
})
export interface PageSummary extends Schema.Schema.Type<typeof PageSummary> {}

/** A draft of the editor's that ended without them: no one saved it for 90 days, or a colleague took it over. */
const Discarded = Schema.Struct({
  id: Schema.String,
  page: Schema.NullOr(Schema.String),
  title: Schema.NullOr(Schema.String),
  changes: Schema.Number,
  updatedAt: Schema.NullOr(Schema.String),
  discardedAt: Schema.NullOr(Schema.String),
  /** The colleague who took it over, or null when it lay too long. */
  by: Schema.NullOr(Schema.String),
})
export interface Discarded extends Schema.Schema.Type<typeof Discarded> {}

/** The one Page without an address, which holds the Site Fields. It opens, saves and publishes like any other. */
export const SITE = "pg_0000000000000000000000S1TE"

const TeamDraft = Schema.Struct({
  id: Schema.String,
  /** The Page, the media file or the Site Fields it changes. */
  record: Schema.String,
  title: Schema.NullOr(Schema.String),
  /** Whose it is. */
  by: Schema.String,
  mine: Schema.Boolean,
  changes: Schema.Number,
  /** What it would change, a line each, in the words of the history. */
  what: Schema.Array(Schema.String),
  days: Schema.NullOr(Schema.Number),
  /** When it was begun, and when it was saved last. */
  since: Schema.NullOr(Schema.String),
  at: Schema.NullOr(Schema.String),
  /** Whether it was saved a moment ago, so its author is at it now. */
  writing: Schema.Boolean,
  /** The Template of the Page it creates. */
  created: Schema.optionalKey(Schema.String),
  /** The version of its file that it puts in place of the one online, and where to look at it. */
  file: Schema.optionalKey(Schema.Struct({ url: Schema.String, type: Schema.String })),
})
/** A draft of anyone on the team, as everyone sees it. */
export interface TeamDraft extends Schema.Schema.Type<typeof TeamDraft> {}

/** What stands beside the editor's own draft of a record: which state of it is live, and what colleagues have open on it. */
const Beside = { live: Schema.NullOr(Schema.String), others: Schema.Array(TeamDraft) }

const Pages = Schema.Struct({
  pages: Schema.Array(PageSummary),
  /** The Page of the Site Fields, or null for a Site without any. */
  site: Schema.NullOr(PageSummary),
  discarded: Schema.Array(Discarded),
  drafts: Schema.Array(TeamDraft),
  /** Whether anyone else can log in. */
  team: Schema.Boolean,
  /** The day on the Site's clock. */
  today: Schema.String,
  /** Whether the library holds a PDF. */
  documents: Schema.Boolean,
})
export interface Pages extends Schema.Schema.Type<typeof Pages> {}

const Page = Schema.Struct({
  path: Schema.String,
  page: Schema.Struct({
    // Deleting the Page names all of it as the person saw it.
    format: Schema.Number,
    id: Schema.String,
    template: Schema.String,
    status: Schema.String,
    sort: Schema.optionalKey(Schema.Number),
    fields: Schema.Record(Schema.String, Schema.Unknown),
    translations: Schema.optionalKey(Schema.Record(Schema.String, Schema.Record(Schema.String, Schema.Unknown))),
  }),
  changeSet: Schema.NullOr(ChangeSet),
  translations: TranslationStates,
  revert: Schema.NullOr(Revert),
  /** The editor's set creates the Page, and `page` is how it would go live. */
  created: Schema.optionalKey(Schema.Boolean),
  /** What the Status of a Page that is offline was before. */
  cameFrom: Schema.optionalKey(Schema.String),
  /** The files on it whose texts are not the person's, since somebody else's Page has them too. */
  closed: Schema.optionalKey(Schema.Array(Schema.String)),
  ...Beside,
})
export interface Page extends Schema.Schema.Type<typeof Page> {}

/** No session, or it ended: the panel shows the login. */
export class Unauthorized extends Data.TaggedError("Api.Unauthorized")<{
  readonly message: string
  /** Whether the session ran out, rather than being ended or never there. */
  readonly ranOut: boolean
}> {}

/** Another tab saved the editing Change set since this one last saw it, or the colleague `takenBy` took it over. */
export class Stale extends Data.TaggedError("Api.Stale")<{ readonly changeSet: ChangeSet | null; readonly takenBy: string | null }> {}

/** A colleague changed the same Fields since: Publish found the editing set conflicted, or "Rückgängig" did. */
export class Conflicted extends Data.TaggedError("Api.Conflicted")<{ readonly changeSet: ChangeSet | null; readonly revert: Revert | null }> {}

/** The server refused, with its own message for the person. */
export class Refused extends Data.TaggedError("Api.Refused")<{ readonly status: number; readonly message: string }> {}

/** One rule the server found broken, at its Field path, with its stable code. Its message is German for the codes the server words for the person (PanelApi::GERMAN), and English otherwise. */
export interface Problem {
  /** The media file the problem is on, when it is not the record the set edits. */
  readonly page?: string | undefined
  readonly field: string
  readonly lang?: string | undefined
  readonly code?: string | undefined
  readonly message: string
}

// The server words these codes in German itself (PanelApi::GERMAN), so their message is the person's.
const worded = new Set(["slug", "reservedPath", "underHome", "taken", "insideItself", "noParent", "hasChildren", "displaced", "urlClash", "template", "wrongPlace", "once", "homeStatus", "altRequired", "stillUsed", "missingMedia", "wrongKind"])

// Codes whose English message says nothing more to a person than the panel's own words.
const problemTexts: Readonly<Record<string, string>> = {
  unknownField: "Dieses Feld gibt es auf der Seite nicht mehr.",
}

/** Stands before the server's own reason in problemText(). Worded.tsx shows it small. */
export const REASON = " Grund: "

/**
 * A problem in German: the server's own message for a code it words, and the panel's text for a code or a reason
 * it knows. Any other is nothing the person can put right, so they hear whom to tell, with the server's reason for them.
 *
 * @param isOwnRule whether the Field is a custom one, whose rule and its words are the Site's own
 */
export const problemText = (problem: Problem, isOwnRule = false): string =>
  problem.code !== undefined && worded.has(problem.code)
    ? problem.message
    : ((problem.code === undefined ? undefined : problemTexts[problem.code]) ??
      Reasons.inGerman(problem.message) ??
      (isOwnRule ? `Der Server nimmt das nicht an: ${problem.message}` : `Das lässt sich so nicht speichern. Sag bitte Bescheid, wer eure Website betreut.${REASON}${problem.message}`))

/** The server refused values that break the Schema, each at its Field path. */
export class Invalid extends Data.TaggedError("Api.Invalid")<{ readonly problems: ReadonlyArray<Problem> }> {}

/** The request never got an answer the panel could read. */
export class Offline extends Data.TaggedError("Api.Offline")<{ readonly cause: unknown }> {}

interface Answer {
  readonly status: number
  readonly body: unknown
}

/** How far the server's clock is ahead of this device's, by the `Date` of its last answer: a press names its time, which the server holds against its own. */
let ahead = 0

export const send = (
  method: "GET" | "POST" | "PUT" | "DELETE",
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
      const at = Date.parse(response.headers.get("Date") ?? "")
      if (!Number.isNaN(at)) ahead = at - Date.now()
      const text = await response.text()
      return { status: response.status, body: text === "" ? null : JSON.parse(text) }
    },
    catch: (cause) => new Offline({ cause }),
  })

interface FileToSend {
  readonly csrf: string
  readonly file: { readonly bytes: Blob; readonly name: string }
  /** Hears how much of the file is sent, from 0 to 1. */
  readonly onProgress: (sent: number) => void
  /** Whether other files belong to the same upload, with which it goes online. */
  readonly more?: boolean
  /** Names the upload, so that storedUploads() can say what became of it when its answer never came. */
  readonly key?: string
}

/** Sends a file as the raw body. By XMLHttpRequest, because fetch doesn't say how much of a body it sent. */
const sendFile = (route: string, options: FileToSend) =>
  Effect.callback<Answer, Offline>((resume) => {
    const request = new XMLHttpRequest()
    request.open("PUT", `/panel/api/${route}`)
    request.setRequestHeader("Accept", "application/json")
    request.setRequestHeader("Content-Type", "application/octet-stream")
    request.setRequestHeader("X-Leporello-File-Name", encodeURIComponent(options.file.name))
    request.setRequestHeader("X-Leporello-Csrf", options.csrf)
    if (options.more === true) request.setRequestHeader("X-Leporello-More", "1")
    if (options.key !== undefined) request.setRequestHeader("X-Leporello-Upload", options.key)
    request.upload.onprogress = (event) => options.onProgress(event.total === 0 ? 0 : event.loaded / event.total)
    request.onerror = (cause) => resume(Effect.fail(new Offline({ cause })))
    request.onload = () => {
      // A web server that refuses a large file answers itself, with a page of its own.
      const isOwn = request.status === 413 && request.getResponseHeader("Content-Type")?.startsWith("application/json") !== true
      resume(
        Effect.try({
          try: () => ({ status: request.status, body: request.responseText === "" || isOwn ? null : JSON.parse(request.responseText) }),
          catch: (cause) => new Offline({ cause }),
        }),
      )
    }
    request.send(options.file.bytes)
    return Effect.sync(() => request.abort())
  })

const ErrorBody = Schema.Struct({ error: Schema.String })
const StaleBody = Schema.Struct({ code: Schema.Literal("stale"), changeSet: Schema.NullOr(ChangeSet), takenBy: Schema.optionalKey(Schema.String) })
const ConflictedBody = Schema.Struct({
  code: Schema.Literal("conflicted"),
  changeSet: Schema.optionalKey(Schema.NullOr(ChangeSet)),
  revert: Schema.optionalKey(Revert),
})
const InvalidBody = Schema.Struct({
  problems: Schema.Array(
    Schema.Struct({
      page: Schema.optionalKey(Schema.String),
      field: Schema.String,
      lang: Schema.optionalKey(Schema.String),
      code: Schema.optionalKey(Schema.String),
      message: Schema.String,
    }),
  ),
})
// What the server's codes mean, in the panel's words, for refusals whose own message would say less.
const refusalTexts: Readonly<Record<string, string>> = {
  formatMismatch: "Leporello wurde inzwischen aktualisiert. Lade die Seite neu und versuch es dann noch einmal.",
  kind: "Eine Datei ersetzt du nur durch eine Datei derselben Art, zum Beispiel ein Bild durch ein Bild oder einen Film durch einen Film.",
  alreadyReverted: "Diese Änderung ist schon rückgängig gemacht.",
}
const RanOutBody = Schema.Struct({ code: Schema.Literal("sessionRanOut") })
const StageBody = Schema.Struct({ code: Schema.Literals(["enrol", "secondFactor"]) })
const CodeBody = Schema.Struct({ code: Schema.String })
const TooLargeBody = Schema.Struct({ code: Schema.Literal("imageTooLarge"), maxMp: Schema.Number })

const refused = (answer: Answer) =>
  new Refused({
    status: answer.status,
    message: Schema.is(TooLargeBody)(answer.body)
      ? `Das Bild ist zu groß für diesen Server. Er nimmt Bilder bis ${answer.body.maxMp} Megapixel.`
      : ((Schema.is(CodeBody)(answer.body) ? refusalTexts[answer.body.code] : undefined) ??
          (Schema.is(ErrorBody)(answer.body) ? answer.body.error : answer.status === 413 ? "Der Webserver nimmt keine so große Datei an." : `Der Server hat mit ${answer.status} geantwortet.`)),
  })

export const decode =
  <S extends Schema.Decoder<unknown>>(schema: S) =>
  (answer: Answer): Effect.Effect<S["Type"], Unauthorized | Stale | Conflicted | Invalid | Refused> => {
    if (answer.status === 401) return Effect.fail(new Unauthorized({ message: refused(answer).message, ranOut: Schema.is(RanOutBody)(answer.body) }))
    // What they may do changed while they were at work, and the login has another step for them now. Their edits wait for it.
    if (answer.status === 403 && Schema.is(StageBody)(answer.body)) return Effect.fail(new Unauthorized({ message: refused(answer).message, ranOut: true }))
    if (answer.status === 409 && Schema.is(StaleBody)(answer.body)) return Effect.fail(new Stale({ changeSet: answer.body.changeSet, takenBy: answer.body.takenBy ?? null }))
    if (answer.status === 409 && Schema.is(ConflictedBody)(answer.body))
      return Effect.fail(new Conflicted({ changeSet: answer.body.changeSet ?? null, revert: answer.body.revert ?? null }))
    if (answer.status === 422 && Schema.is(InvalidBody)(answer.body)) return Effect.fail(new Invalid({ problems: answer.body.problems }))
    if (answer.status < 200 || answer.status > 299) return Effect.fail(refused(answer))
    return Schema.decodeUnknownEffect(schema)(answer.body).pipe(
      Effect.mapError(() => new Refused({ status: answer.status, message: "Der Server hat etwas Unerwartetes geantwortet. Lade die Seite neu." })),
    )
  }

export const session = send("GET", "session").pipe(Effect.flatMap(decode(Session)))

export const logIn = (credentials: { readonly email: string; readonly password: string }) =>
  send("POST", "login", { body: credentials }).pipe(Effect.flatMap(decode(Session)))

/** Ends the session on the server. It succeeds only when the session is gone, also when it was before. */
export const logOut = (csrf: string) =>
  send("POST", "logout", { csrf }).pipe(
    Effect.flatMap(decode(Schema.Null)),
    Effect.catchTag("Api.Unauthorized", () => Effect.void),
    Effect.asVoid,
  )

/** Finishes a login that is at the second factor with the authenticator app's code. */
export const logInWithCode = (options: { readonly csrf: string; readonly code: string }) =>
  send("POST", "login/totp", { csrf: options.csrf, body: { code: options.code } }).pipe(Effect.flatMap(decode(Session)))

export const passkeyLoginOptions = send("POST", "login/passkey/options").pipe(
  Effect.flatMap(decode(Schema.Struct({ publicKey: RequestOptions }))),
  Effect.map((answer) => answer.publicKey),
)

/** Logs in with a passkey's answer to the login options: no password, no further factor. */
export const logInWithPasskey = (credential: unknown) => send("POST", "login/passkey", { body: { credential } }).pipe(Effect.flatMap(decode(Session)))

export const security = send("GET", "security").pipe(Effect.flatMap(decode(Security)))

export const startTotp = (csrf: string) => send("POST", "totp", { csrf }).pipe(Effect.flatMap(decode(TotpStart)))

/** Confirms the secret being enrolled. An admin who was enrolling gets a full session from it. */
export const confirmTotp = (options: { readonly csrf: string; readonly code: string }) =>
  send("POST", "totp/confirm", { csrf: options.csrf, body: { code: options.code } }).pipe(Effect.flatMap(decode(Session)))

export const removeTotp = (csrf: string) => send("DELETE", "totp", { csrf }).pipe(Effect.flatMap(decode(Security)))

export const passkeyRegistrationOptions = (csrf: string) =>
  send("POST", "passkeys/options", { csrf }).pipe(
    Effect.flatMap(decode(Schema.Struct({ publicKey: CreationOptions }))),
    Effect.map((answer) => answer.publicKey),
  )

/** Registers a passkey's answer to the registration options. An admin who was enrolling gets a full session from it. */
export const addPasskey = (options: { readonly csrf: string; readonly credential: unknown }) =>
  send("POST", "passkeys", { csrf: options.csrf, body: { credential: options.credential } }).pipe(Effect.flatMap(decode(Session)))

export const removePasskey = (options: { readonly csrf: string; readonly id: string }) =>
  send("DELETE", `passkeys/${options.id}`, { csrf: options.csrf }).pipe(Effect.flatMap(decode(Security)))

/** Sets the password with a one-time link's token, which also logs its person in. An empty name leaves the one they have. */
export const setPassword = (body: { readonly token: string; readonly password: string; readonly name?: string }) =>
  send("POST", "password", { body }).pipe(Effect.flatMap(decode(Session)))

/** Gives whoever is logged in another name, which colleagues see, or none when it is empty. */
export const rename = (options: { readonly csrf: string; readonly name: string }) =>
  send("PUT", "account/name", { csrf: options.csrf, body: { name: options.name } }).pipe(Effect.flatMap(decode(Session)))

/** Whose one-time link `token` is. Reading it uses nothing up. */
export const linkOwner = (token: string) =>
  send("POST", "password/link", { body: { token } }).pipe(Effect.flatMap(decode(Schema.Struct({ name: Schema.NullOr(Schema.String), email: Schema.String }))))

/** Whether the Site can mail a reset link at all. */
export const mailsResets = send("GET", "password/reset").pipe(
  Effect.flatMap(decode(Schema.Struct({ mail: Schema.Boolean }))),
  Effect.map((answer) => answer.mail),
)

/** Asks for a reset mail. The answer is the same whether an account has the address or not. */
export const requestReset = (email: string) => send("POST", "password/reset", { body: { email } }).pipe(Effect.flatMap(decode(Schema.Null)), Effect.asVoid)

/** Ends every other session of the account; the answer is this device's fresh one. */
export const changePassword = (options: { readonly csrf: string; readonly current: string; readonly password: string }) =>
  send("POST", "password/change", { csrf: options.csrf, body: { current: options.current, password: options.password } }).pipe(Effect.flatMap(decode(Session)))

export const accounts = send("GET", "accounts").pipe(
  Effect.flatMap(decode(Schema.Struct({ accounts: Schema.Array(AccountEntry) }))),
  Effect.map((answer) => answer.accounts),
)

export const createAccount = (options: { readonly csrf: string; readonly name: string; readonly email: string; readonly role: Role }) =>
  send("POST", "accounts", { csrf: options.csrf, body: { name: options.name, email: options.email, role: options.role } }).pipe(Effect.flatMap(decode(AccountWithLink)))

export const newLink = (options: { readonly csrf: string; readonly account: string }) =>
  send("POST", `accounts/${options.account}/link`, { csrf: options.csrf }).pipe(Effect.flatMap(decode(AccountWithLink)))

export const changeRole = (options: { readonly csrf: string; readonly account: string; readonly role: Role }) =>
  send("PUT", `accounts/${options.account}/role`, { csrf: options.csrf, body: { role: options.role } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ account: AccountEntry }))),
    Effect.map((answer) => answer.account),
  )

/** Ends the open link of an account, which stays as it is. */
export const endLink = (options: { readonly csrf: string; readonly account: string }) =>
  send("DELETE", `accounts/${options.account}/link`, { csrf: options.csrf }).pipe(
    Effect.flatMap(decode(Schema.Struct({ account: AccountEntry }))),
    Effect.map((answer) => answer.account),
  )

/** Who is logged in proves again who they are: with the password, and the code if the account has one, or with a passkey. */
export type Proof = { readonly password: string; readonly code?: string } | { readonly credential: unknown }

/** Lets someone back in who lost their phone: all they logged in with is gone at once, and the link is the only way in. */
export const recover = (options: { readonly csrf: string; readonly account: string; readonly proof: Proof }) =>
  send("POST", `accounts/${options.account}/recover`, { csrf: options.csrf, body: options.proof }).pipe(Effect.flatMap(decode(AccountWithLink)))

/** Disabling also ends every session of the account on the server. */
export const setDisabled = (options: { readonly csrf: string; readonly account: string; readonly disabled: boolean }) =>
  send("POST", `accounts/${options.account}/${options.disabled ? "disable" : "enable"}`, { csrf: options.csrf }).pipe(
    Effect.flatMap(decode(Schema.Struct({ account: AccountEntry }))),
    Effect.map((answer) => answer.account),
  )

const Editors = Schema.Struct({ editors: Schema.Record(Schema.String, Schema.String) })

/** The Schema dump, with the Site's editor modules for its custom Field types. */
export const schema = Effect.all(
  [send("GET", "schema").pipe(Effect.flatMap(decode(Dump.Shape))), send("GET", "editors").pipe(Effect.flatMap(decode(Editors)))],
  { concurrency: 2 },
).pipe(Effect.map(([dump, { editors }]) => Dump.resolve(dump, editors)))

export const pages = send("GET", "pages").pipe(Effect.flatMap(decode(Pages)))

/** Where the Site renders the Page with the editor's saved draft: in `lang`, or in German for null. */
export const previewUrl = (page: string, lang: string | null) => `/panel/api/pages/${page}/preview${lang === null ? "" : `?lang=${lang}`}`

/** The Page as the Site renders it with the editor's saved draft, or null while a template can't show the draft. */
export const preview = (page: string, lang: string | null) =>
  Effect.tryPromise({
    try: async (signal) => {
      const response = await fetch(previewUrl(page, lang), { signal, credentials: "same-origin" })
      return response.ok ? await response.text() : null
    },
    catch: (cause) => new Offline({ cause }),
  })

/** Starts the editor's editing Change set that creates a Page; the server mints its ID. */
export const createPage = (options: { readonly csrf: string; readonly template: string; readonly path: string; readonly fields: Readonly<Record<string, unknown>> }) =>
  send("POST", "pages", { csrf: options.csrf, body: { template: options.template, path: options.path, fields: options.fields } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ id: Schema.String }))),
    Effect.map((answer) => answer.id),
  )

/**
 * Gives the Pages of the folder `under`, null for the top, the order `pages`, live at once. The answer is
 * the Change set that did it, for "Rückgängig", or null when the Pages had that order already.
 */
export const orderPages = (options: { readonly csrf: string; readonly under: string | null; readonly pages: ReadonlyArray<string> }) =>
  send("POST", "pages/order", { csrf: options.csrf, body: { ...press(), under: options.under, pages: options.pages } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literals(["live", "unchanged"]), id: Schema.optionalKey(Schema.String) }))),
    Effect.map((answer) => answer.id ?? null),
  )

const UsedOn = Schema.Struct({ page: Schema.String, path: Schema.String, title: Schema.NullOr(Schema.String) })
/** A Page that uses a media file. */
export interface UsedOn extends Schema.Schema.Type<typeof UsedOn> {}

const FileUse = Schema.Struct({
  ...UsedOn.fields,
  /** What the Page says beside the file, each text with the Field it is edited in. */
  says: Schema.Array(Schema.Struct({ field: Schema.String, text: Schema.String })),
})
/** A Page that uses the open file. */
export interface FileUse extends Schema.Schema.Type<typeof FileUse> {}

const Version = Schema.Struct({
  name: Schema.String,
  type: Schema.String,
  size: Schema.Number,
  width: Schema.optionalKey(Schema.Number),
  height: Schema.optionalKey(Schema.Number),
})
/** A version of a file's bytes, as its record's `file` names it. */
export interface Version extends Schema.Schema.Type<typeof Version> {}

/** A file's whole `media.json`, which deleting it names as the person saw it. */
const MediaRecord = Schema.Struct({
  format: Schema.Number,
  id: Schema.String,
  file: Version,
  fields: Schema.Record(Schema.String, Schema.Unknown),
  translations: Schema.optionalKey(Schema.Record(Schema.String, Schema.Record(Schema.String, Schema.Unknown))),
})

const MediaFile = Schema.Struct({
  id: Schema.String,
  type: Schema.String,
  url: Schema.NullOr(Schema.String),
  /** The narrowest width written beside an image, or a GIF itself; null for any other file. */
  thumbnail: Schema.NullOr(Schema.String),
  title: Schema.NullOr(Schema.String),
  alt: Schema.NullOr(Schema.String),
  record: MediaRecord,
  /** The Pages that use it, which the library lists; an upload's answer leaves them out, since none do yet. */
  uses: Schema.optionalKey(Schema.Array(UsedOn)),
  /** Since when its version is online, on the Site's clock; null when nothing says. */
  since: Schema.optionalKey(Schema.NullOr(Schema.String)),
  /** The editor's draft of it, if there is one. */
  draft: Schema.optionalKey(Schema.Struct({ changes: Schema.Number, days: Schema.NullOr(Schema.Number) })),
  /** Whether a Field beside it says what it shows wherever it stands, so that it needs no description. */
  described: Schema.optionalKey(Schema.Boolean),
  /** The person may use it and not change it, since a Page they may not change shows it too. */
  readOnly: Schema.optionalKey(Schema.Boolean),
})
/** A file in the media library, as the library lists it and an image Field offers it. */
export interface MediaFile extends Schema.Schema.Type<typeof MediaFile> {}

/** The library's files, and the most bytes an upload of each kind may have on this host. */
export interface Media {
  readonly files: ReadonlyArray<MediaFile>
  readonly maxBytes: Readonly<Record<Kind.Kind, number>>
}

export const media = send("GET", "media").pipe(
  Effect.flatMap(decode(Schema.Struct({ media: Schema.Array(MediaFile), maxBytes: Schema.Record(Schema.Literals(Kind.ALL), Schema.Number) }))),
  Effect.map((answer): Media => ({ files: answer.media, maxBytes: answer.maxBytes })),
)

const Uploaded = Schema.Struct({
  media: MediaFile,
  /** For a PDF: whether its text was read, so search finds what it says. */
  text: Schema.optionalKey(Schema.Boolean),
  /** The library had these bytes already, and `media` is the file that has them. */
  known: Schema.optionalKey(Schema.Boolean),
  /** It goes online with the others of its upload, through publishFiles(). The person's drafts may use it already. */
  waits: Schema.optionalKey(Schema.Boolean),
})

/** Adds a file to the library, live at once or with those that belong to it. Its title is its name without the extension. */
export const upload = (options: FileToSend) => sendFile("media", options).pipe(Effect.flatMap(decode(Uploaded)))

/** Which of the uploads the server stored. It waits for one the server is still at. */
export const storedUploads = (options: { readonly csrf: string; readonly keys: ReadonlyArray<string> }) =>
  send("POST", "media/received", { csrf: options.csrf, body: { uploads: options.keys } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ stored: Schema.Array(Schema.String) }))),
    Effect.map(({ stored }) => stored),
  )

/**
 * Puts the files online that wait for the rest of their upload, in one Change set. It succeeds too when there are none.
 * One the server is still at follows by itself. The answer names those whose bytes are gone, each time until forgetLost().
 */
export const publishFiles = (options: { readonly csrf: string; readonly keepalive?: boolean }) =>
  send("POST", "media/publish", options).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.String, lost: Schema.Array(Schema.Struct({ id: Schema.String, title: Schema.String })) }))),
    Effect.map(({ lost }) => lost),
  )

/** Says that the person has read which files lost their bytes. */
export const forgetLost = (options: { readonly csrf: string; readonly files: ReadonlyArray<string> }) =>
  send("POST", "media/lost", { csrf: options.csrf, body: { files: options.files } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.String }))),
    Effect.asVoid,
  )

const StoredVersion = Schema.Struct({
  version: Version,
  /** What it was called on the device it came from; null when nobody knows. */
  called: Schema.NullOr(Schema.String),
  url: Schema.String,
  thumbnail: Schema.String,
})
const Who = Schema.Struct({ id: Schema.NullOr(Schema.String), name: Schema.String })
const StoredVersionOf = Schema.Struct({
  ...StoredVersion.fields,
  current: Schema.Boolean,
  /** When it went online last, and who did that; null for one an import brought. */
  at: Schema.NullOr(Schema.String),
  who: Schema.NullOr(Who),
})
/** A version whose bytes the library keeps, with where to see it. */
export interface StoredVersion extends Schema.Schema.Type<typeof StoredVersion> {}

/** A version that waits in the person's draft. */
export interface NextVersion extends Schema.Schema.Type<typeof StoredVersion> {}

const MediaDetail = Schema.Struct({
  media: MediaFile,
  /** The file's `media.json` as it is live. */
  record: MediaRecord,
  /** Its metadata Fields, alt text required when a Page shows the file where the Schema requires it. */
  fields: Dump.Fields,
  uses: Schema.Array(FileUse),
  /** Every version whose bytes are kept, newest first. */
  versions: Schema.Array(StoredVersionOf),
  /** The shapes the Site cuts the photo to on the Pages that use it. */
  shapes: Schema.Array(Schema.String),
  /** The version the person's draft exchanges the current one for, or null. */
  next: Schema.NullOr(StoredVersion),
  changeSet: Schema.NullOr(ChangeSet),
  revert: Schema.NullOr(Revert),
  ...Beside,
})
/** One file as the library edits it. */
export interface MediaDetail extends Schema.Schema.Type<typeof MediaDetail> {}

export const mediaFile = (id: string) => send("GET", `media/${id}`).pipe(Effect.flatMap(decode(MediaDetail)))

/** `draft`: the person's draft of the file exchanges its version for this one. `same`: that is the one online. */
const NewVersion = Schema.Struct({ result: Schema.Literals(["draft", "same"]), text: Schema.optionalKey(Schema.Boolean) })
export interface NewVersion extends Schema.Schema.Type<typeof NewVersion> {}

/** Stores a new version of a file and puts it into the person's draft of that. */
export const newVersion = (options: FileToSend & { readonly id: string }) => sendFile(`media/${options.id}/file`, options).pipe(Effect.flatMap(decode(NewVersion)))

/** Puts an earlier version of a file into the person's draft of that. */
export const useVersion = (options: { readonly csrf: string; readonly id: string; readonly name: string }) =>
  send("POST", `media/${options.id}/version`, { csrf: options.csrf, body: { name: options.name } }).pipe(Effect.flatMap(decode(NewVersion)))

const Plan = Schema.Struct({
  /** The files that go. */
  files: Schema.Array(Schema.String),
  /** The Pages that lose an entry with them. */
  pages: Schema.Array(UsedOn),
  /** The files that stay: a Page needs one otherwise, or somebody's draft holds it. */
  kept: Schema.Array(Schema.Struct({ file: Schema.String, why: Schema.Literals(["used", "draft", "planned"]), pages: Schema.Array(UsedOn), who: Schema.optionalKey(Who) })),
  hash: Schema.String,
})
/** What deleting files takes along, and what stays. */
export interface Plan extends Schema.Schema.Type<typeof Plan> {}

export const planDeletion = (options: { readonly csrf: string; readonly files: ReadonlyArray<string> }) =>
  send("POST", "media/deletion", { csrf: options.csrf, body: { files: options.files } }).pipe(Effect.flatMap(decode(Schema.Struct({ plan: Plan }))), Effect.map(({ plan }) => plan))

const PlanChanged = Schema.Struct({ code: Schema.Literal("planChanged"), plan: Plan })

/** Deletes the files of a plan. When it is no longer what the person saw, nothing goes and the answer is the new plan. */
export const deleteFiles = (options: { readonly csrf: string; readonly files: ReadonlyArray<string>; readonly agreed: string }) =>
  send("POST", "media/deletion", { csrf: options.csrf, body: { ...press(), files: options.files, agreed: options.agreed } }).pipe(
    Effect.flatMap((answer): Effect.Effect<{ readonly plan: Plan } | { readonly id: string }, Unauthorized | Stale | Conflicted | Invalid | Refused> =>
      answer.status === 409 && Schema.is(PlanChanged)(answer.body)
        ? Effect.succeed({ plan: answer.body.plan })
        : decode(Schema.Struct({ id: Schema.String }))(answer).pipe(Effect.map(({ id }) => ({ id }))),
    ),
  )

/** What a file says about itself, changed from `before`, the value the person saw. */
export interface Detail {
  readonly file: string
  readonly field: string
  readonly before: unknown
  readonly after: unknown
}

/** Puts what several files say about themselves online together. The answer is the ID of the Change set. */
export const describeFiles = (options: { readonly csrf: string; readonly changes: ReadonlyArray<Detail> }) =>
  send("POST", "media/details", { csrf: options.csrf, body: { ...press(), changes: options.changes } }).pipe(Effect.flatMap(decode(Schema.Struct({ id: Schema.String }))), Effect.map(({ id }) => id))

const Check = Schema.Struct({
  /** null when the check could not tell. */
  ok: Schema.NullOr(Schema.Boolean),
  message: Schema.optionalKey(Schema.String),
  /** The memory check's pixel budget: the largest image the host resizes. */
  pixelBudgetMp: Schema.optionalKey(Schema.NullOr(Schema.Number)),
  /** The upload check's limit: the largest file that reaches Leporello. */
  maxBytes: Schema.optionalKey(Schema.Number),
  /** What the Site does instead where the host can't, so that nobody has to do anything. A list only for the PDFs. */
  fallback: Schema.optionalKey(Schema.Unknown),
  version: Schema.optionalKey(Schema.String),
})
const Doctor = Schema.Struct({ checkedAt: Schema.String, checks: Schema.Record(Schema.String, Check), backupStoredAt: Schema.NullOr(Schema.String) })
/** The doctor check's last report on the host: what it can do, and what it can't. With it, when a complete backup was last stored, as of now. */
export interface Doctor extends Schema.Schema.Type<typeof Doctor> {}

/** The last report, or null before the doctor check first ran. */
export const doctor = send("GET", "doctor").pipe(Effect.flatMap((answer) => (answer.status === 404 ? Effect.succeed(null) : decode(Doctor)(answer))))

export const runDoctor = (csrf: string) => send("POST", "doctor", { csrf }).pipe(Effect.flatMap(decode(Doctor)))

const HistoryEntry = Schema.Struct({
  seq: Schema.Number,
  /** The Page or media file, or null for an entry about several. */
  record: Schema.NullOr(Schema.String),
  title: Schema.String,
  who: Who,
  at: Schema.String,
  /** A line for each change. */
  what: Schema.Array(Schema.String),
  /** Who wrote it, when somebody else put it online. */
  wrote: Schema.optionalKey(Who),
  /** An Assistant made it, and the person took it. */
  helped: Schema.optionalKey(Schema.Boolean),
  /** Nothing opens the record any more. */
  deleted: Schema.optionalKey(Schema.Boolean),
  /** Where several files are that came at once: among the photos or the documents. */
  library: Schema.optionalKey(Schema.Literals(["image", "document"])),
})
/** What someone changed on the live Site. */
export interface HistoryEntry extends Schema.Schema.Type<typeof HistoryEntry> {}

const History = Schema.Struct({
  history: Schema.Array(HistoryEntry),
  more: Schema.Boolean,
  /** Everyone the history names, by name. */
  people: Schema.Array(Schema.Struct({ id: Schema.String, name: Schema.String })),
})
export interface History extends Schema.Schema.Type<typeof History> {}

/** Who changed what last, across the Site or on one record, the newest first. `once` gives each record and person one entry. */
export const history = (options: { readonly limit: number; readonly once?: boolean; readonly before?: number | undefined; readonly who?: string | null; readonly record?: string | null }) =>
  send(
    "GET",
    `history?${new URLSearchParams({
      limit: String(options.limit),
      ...(options.once === true ? { once: "1" } : {}),
      ...(options.before === undefined ? {} : { before: String(options.before) }),
      ...(options.who == null ? {} : { who: options.who }),
      ...(options.record == null ? {} : { record: options.record }),
    })}`,
  ).pipe(Effect.flatMap(decode(History)))

const Warning = Schema.Struct({
  code: Schema.String,
  message: Schema.String,
  /** The Page it is about. */
  page: Schema.optionalKey(Schema.String),
})
/** What the host or the Site's scheduled changes need someone to look at, worded for a person. */
export interface Warning extends Schema.Schema.Type<typeof Warning> {}

export const warnings = send("GET", "warnings").pipe(
  Effect.flatMap(decode(Schema.Struct({ warnings: Schema.Array(Warning) }))),
  Effect.map((answer) => answer.warnings),
)

export const page = (id: string) => send("GET", `pages/${id}`).pipe(Effect.flatMap(decode(Page)))

const PreviewLink = Schema.Struct({ id: Schema.String, createdAt: Schema.String, expiresAt: Schema.String, url: Schema.NullOr(Schema.String) })
/** A living link that shows the whole Site with the editor's draft applied. One from a release that kept no address has none. */
export interface PreviewLink extends Schema.Schema.Type<typeof PreviewLink> {}
const Writing = Schema.Struct({ by: Schema.String, record: Schema.String, title: Schema.NullOr(Schema.String) })
/** Somebody else at work, and on what. */
export interface Writing extends Schema.Schema.Type<typeof Writing> {}

/** Who else is at work now, on what the person may change. */
export const writing = send("GET", "writing").pipe(Effect.flatMap(decode(Schema.Struct({ writing: Schema.Array(Writing) }))), Effect.map((answer) => answer.writing))

/** The links to a draft, and the names of everyone else who sees it without one. */
const PreviewLinks = Schema.Struct({ links: Schema.Array(PreviewLink), team: Schema.optionalKey(Schema.Array(Schema.String)) })
export interface PreviewLinks extends Schema.Schema.Type<typeof PreviewLinks> {}
const NewPreviewLink = Schema.Struct({ link: PreviewLink })

export const previewLinks = (page: string) =>
  send("GET", `${at(page)}/preview-links`).pipe(Effect.flatMap(decode(PreviewLinks)))

export const createPreviewLink = (options: { readonly csrf: string; readonly page: string }) =>
  send("POST", `${at(options.page)}/preview-links`, { csrf: options.csrf }).pipe(
    Effect.flatMap(decode(NewPreviewLink)),
    Effect.map((answer) => answer.link),
  )

/** The answer lists the links that remain. */
export const revokePreviewLink = (options: { readonly csrf: string; readonly page: string; readonly id: string }) =>
  send("DELETE", `${at(options.page)}/preview-links/${options.id}`, { csrf: options.csrf }).pipe(
    Effect.flatMap(decode(PreviewLinks)),
    Effect.map((answer) => answer.links),
  )

const ChangeSetBody = Schema.Struct({
  changeSet: Schema.NullOr(ChangeSet),
  translations: Schema.optionalKey(TranslationStates),
  status: Schema.optionalKey(Schema.String),
  ...Beside,
  /** Who published on the record since the state the panel shows. */
  published: Schema.optionalKey(Schema.String),
  /** The colleague who took over the draft the panel shows. */
  takenBy: Schema.optionalKey(Schema.String),
  /** The photos the person let go of whose description is their draft of the photo now. */
  aside: Schema.optionalKey(Schema.Array(Schema.String)),
})
/** The editing set as the server holds it, and for a Page what is left to translate and, once it is live, its Status there. */
export interface Saved extends Schema.Schema.Type<typeof ChangeSetBody> {}

/** Where a record's editing set lives: a Page's under pages/, a media file's under media/. A Proposal's own routes sit under proposals/. */
const at = (record: string) => (record.startsWith("md_") ? `media/${record}` : record.startsWith("cs_") ? `proposals/${record}` : `pages/${record}`)

/** The editor's editing Change set alone, to see what became of it, of the live record and of colleagues' drafts since the state `shown`. */
export const changeSet = (page: string, shown: { readonly live: string | null; readonly draft: string | null }) =>
  send("GET", `${at(page)}/change-set?${new URLSearchParams({ ...(shown.live === null ? {} : { live: shown.live }), ...(shown.draft === null ? {} : { seen: shown.draft }) })}`).pipe(Effect.flatMap(decode(ChangeSetBody)))

const Taken = Schema.Struct({
  record: Schema.String,
  by: Schema.String,
  /** What both had changed, a line each. That stays the colleague's draft. */
  left: Schema.Array(Schema.String),
})
/** What came of taking a colleague's draft over. */
export interface Taken extends Schema.Schema.Type<typeof Taken> {}

/** A draft of anyone's as the team sees it. */
export const teamDraft = (id: string) => send("GET", `drafts/${id}`).pipe(Effect.flatMap(decode(Schema.Struct({ draft: TeamDraft }))), Effect.map(({ draft }) => draft))

/** Makes the colleague's draft `id` the person's own. */
export const takeDraft = (options: { readonly csrf: string; readonly id: string }) => send("POST", `drafts/${options.id}/take`, { csrf: options.csrf }).pipe(Effect.flatMap(decode(Taken)))

/** Where the Site renders the Page of the draft `id`: with the draft applied, or as visitors see it. */
export const draftUrl = (id: string, as: "preview" | "online", lang: string | null) => `/panel/api/drafts/${id}/${as}${lang === null ? "" : `?lang=${lang}`}`

/**
 * Saves the whole editing Change set. An empty one deletes it, and the answer's changeSet is null.
 * It names the changes of the autosave before it while the panel has not heard whether the server took that.
 */
export const save = (options: {
  readonly csrf: string
  readonly page: string
  readonly request: Draft.Request
  readonly inFlight?: Draft.Request["changes"]
  readonly keepalive?: boolean
}) =>
  send("PUT", `${at(options.page)}/change-set`, {
    csrf: options.csrf,
    body: options.inFlight === undefined ? options.request : { ...options.request, inFlight: options.inFlight },
    keepalive: options.keepalive ?? false,
  }).pipe(Effect.flatMap(decode(ChangeSetBody)))

const Published = Schema.Struct({ result: Schema.Literals(["live", "already"]), id: Schema.String })

/** The editing Change set as the panel last saw it. The server takes any other for another tab's. */
type Seen = Pick<Draft.Request, "changeSet" | "rev" | "with">

/** What a press sends that takes the draft out of the person's hands: the set, and the changes the form holds (Draft.held()). */
type Held = Pick<Draft.Request, "changeSet" | "rev" | "changes">

/**
 * The ID of the Change set that a press makes at once, which the request names (`as`). The server makes the set under it,
 * so the same request is the same press however often and however late it arrives, and is told what became of it.
 */
const press = (): { readonly as: string } => ({ as: `cs_${FieldPath.ulid(Date.now() + ahead)}` })

/** Publishes the editing Change set, and answers the ID it went live with. */
export const publish = (options: { readonly csrf: string; readonly page: string; readonly held: Held }) =>
  send("POST", `${at(options.page)}/change-set/publish`, { csrf: options.csrf, body: options.held }).pipe(
    Effect.flatMap(decode(Published)),
    Effect.map((answer) => answer.id),
  )

/** Takes a Page off the Website at once. The answer is the ID that went live with, or null when it was offline already. */
export const takeOffline = (options: { readonly csrf: string; readonly page: string }) =>
  send("POST", `pages/${options.page}/offline`, { csrf: options.csrf, body: press() }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literals(["live", "unchanged"]), id: Schema.optionalKey(Schema.String) }))),
    Effect.map((answer) => answer.id ?? null),
  )

/** Deletes a Page at once, with the files named. The answer is the ID of the person's draft that went with it, or null when there was none. */
export const deletePage = (options: { readonly csrf: string; readonly page: string; readonly files: ReadonlyArray<string> }) =>
  send("POST", `pages/${options.page}/delete`, { csrf: options.csrf, body: { ...press(), files: options.files } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literal("live"), draft: Schema.optionalKey(Schema.String) }))),
    Effect.map((answer) => answer.draft ?? null),
  )

/** Has a Page go off the Website at `start`, and back at `end`, on the Site's wall clock. The person's draft of it stays as it is. */
export const takeOfflineLater = (options: { readonly csrf: string; readonly page: string; readonly start: string | null; readonly end: string | null }) =>
  send("POST", `pages/${options.page}/offline`, { csrf: options.csrf, body: { ...press(), start: options.start, end: options.end } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literals(["approved", "unchanged"]) }))),
    Effect.asVoid,
  )

/** Discards the editing Change set. Its ID brings it back. */
export const discardDraft = (options: { readonly csrf: string; readonly page: string; readonly held: Held }) =>
  send("POST", `${at(options.page)}/change-set/discard`, { csrf: options.csrf, body: options.held }).pipe(
    Effect.flatMap(decode(Schema.Struct({ id: Schema.String }))),
    Effect.asVoid,
  )

/** Brings the discarded Change set `id` back as the draft it was. */
export const restoreDraft = (options: { readonly csrf: string; readonly page: string; readonly id: string; /** The `rev` it was discarded at, so that only that one comes back. */ readonly rev: number | null }) =>
  send("POST", `${at(options.page)}/change-set/restore`, { csrf: options.csrf, body: { id: options.id, ...(options.rev === null ? {} : { rev: options.rev }) } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literal("restored") }))),
    Effect.asVoid,
  )

/** What the person picked for a Field that conflicts. */
export interface Choice {
  /** The media file the Field is on, when it is not the record the set edits. */
  readonly page?: string | undefined
  readonly field: string
  readonly lang?: string | undefined
  readonly keep: "theirs" | "mine"
}

/** A choice with the live value it was made against. The server resolves nothing once that moved again. */
export interface Resolution extends Choice {
  readonly now: unknown
}

/** Each choice with the live value `shown` beside it. */
export const resolutions = (choices: ReadonlyArray<Choice>, shown: ReadonlyArray<Moved>): ReadonlyArray<Resolution> =>
  choices.map((choice) => ({ ...choice, now: shown.find((moved) => moved.page === choice.page && moved.field === choice.field && moved.lang === choice.lang)?.now ?? null }))

/** Resolves each Field of the editing set that moved on the live Site. It fails with Conflicted when one moved again since the person chose. */
export const resolve = (options: { readonly csrf: string; readonly page: string; readonly seen: Seen; readonly resolutions: ReadonlyArray<Resolution> }) =>
  send("POST", `${at(options.page)}/change-set/resolve`, { csrf: options.csrf, body: { ...options.seen, resolutions: options.resolutions } }).pipe(
    Effect.flatMap(decode(ChangeSetBody)),
  )

/**
 * Takes a Publish back: reverts the published Change set `id`, or with `alone` only what it changed on this record,
 * or resolves and publishes the revert of it that conflicted. It fails with Conflicted while a Field still conflicts.
 */
export const revert = (options: {
  readonly csrf: string
  readonly page: string
  readonly id: string
  readonly alone?: boolean
  /** The choices, and the ID of the waiting revert they were made on: for another one they count for nothing. */
  readonly answer?: { readonly revert: string | undefined; readonly resolutions: ReadonlyArray<Resolution> }
}) =>
  send("POST", `${at(options.page)}/revert`, {
    csrf: options.csrf,
    body: { ...press(), id: options.id, ...(options.alone === true ? { alone: true } : {}), ...(options.answer === undefined ? {} : options.answer) },
  }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literals(["live", "already", "nothing"]) }))),
    Effect.asVoid,
  )

const Undoing = Schema.Struct({
  /** What is other online afterwards, a line each. */
  what: Schema.Array(Schema.String),
  /** Whether others changed the same since, so that the person decides on it first. */
  asks: Schema.Boolean,
  /** Why there is nothing to undo. */
  result: Schema.optionalKey(Schema.String),
})
/** What `revert` with the same options would do now. */
export interface Undoing extends Schema.Schema.Type<typeof Undoing> {}

export const undoing = (options: { readonly page: string; readonly id: string; readonly alone: boolean }) =>
  send("GET", `${at(options.page)}/revert?id=${options.id}${options.alone ? "&alone=1" : ""}`).pipe(Effect.flatMap(decode(Undoing)))

/** Drops the revert of `id` that conflicted. The live Site stays as it is. */
export const cancelRevert = (options: { readonly csrf: string; readonly page: string; readonly id: string }) =>
  send("POST", `${at(options.page)}/revert/cancel`, { csrf: options.csrf, body: { id: options.id } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literal("cancelled") }))),
    Effect.asVoid,
  )

const ProposalStatus = Schema.Literals(["proposed", "approved", "conflicted", "rejected", "live"])

const ProposalSummary = Schema.Struct({ id: Schema.String, status: ProposalStatus, note: Schema.NullOr(Schema.String), assistant: Schema.NullOr(Schema.String) })
/** An open Proposal as the rail lists it. */
export interface ProposalSummary extends Schema.Schema.Type<typeof ProposalSummary> {}

const ProposalChange = Schema.Struct({
  page: Schema.String,
  field: Schema.String,
  lang: Schema.optionalKey(Schema.String),
  label: Schema.String,
  /** The live value now, while the Proposal is open. */
  before: Schema.Unknown,
  after: Schema.Unknown,
  /** Someone changed the live value since the Assistant read it. */
  moved: Schema.optionalKey(Schema.Boolean),
})
export interface ProposalChange extends Schema.Schema.Type<typeof ProposalChange> {}

const ProposalPage = Schema.Struct({
  id: Schema.String,
  title: Schema.NullOr(Schema.String),
  path: Schema.NullOr(Schema.String),
  template: Schema.NullOr(Schema.String),
  created: Schema.Boolean,
})
export interface ProposalPage extends Schema.Schema.Type<typeof ProposalPage> {}

const Proposal = Schema.Struct({
  id: Schema.String,
  status: ProposalStatus,
  /** What accepting it sends back, so only what the person saw goes live. */
  hash: Schema.String,
  note: Schema.NullOr(Schema.String),
  /** The name of the Assistant's token. */
  assistant: Schema.NullOr(Schema.String),
  createdAt: Schema.NullOr(Schema.String),
  publishAt: Schema.NullOr(Schema.String),
  revertAt: Schema.NullOr(Schema.String),
  /** The Site's time zone, which its times are shown in. */
  zone: Schema.String,
  rejectedAt: Schema.NullOr(Schema.String),
  reason: Schema.NullOr(Schema.String),
  pages: Schema.Array(ProposalPage),
  /** The type of each Section the changes name, by its ID. */
  sections: Schema.Record(Schema.String, Schema.String),
  changes: Schema.Array(ProposalChange),
  /** Why it can't go live whatever the person chooses per Field, in German. */
  obstacles: Schema.Array(Schema.String),
})
/** An Assistant's Proposal as the panel reviews it, open or decided. */
export interface Proposal extends Schema.Schema.Type<typeof Proposal> {}

const ProposalBody = Schema.Struct({ proposal: Proposal })
const RefusedDecision = Schema.Struct({ code: Schema.String, error: Schema.String, proposal: Proposal })

export const proposals = send("GET", "proposals").pipe(
  Effect.flatMap(decode(Schema.Struct({ proposals: Schema.Array(ProposalSummary) }))),
  Effect.map((answer) => answer.proposals),
)

export const proposal = (id: string) =>
  send("GET", at(id)).pipe(
    Effect.flatMap(decode(ProposalBody)),
    Effect.map((answer) => answer.proposal),
  )

/** What became of a decision: the Proposal as it stands now, and why the server refused the decision if it did. */
export interface Decision {
  readonly proposal: Proposal
  readonly refusal: string | null
}

const decide = (csrf: string, id: string, decision: "accept" | "reject" | "resolve", body: unknown) =>
  send("POST", `${at(id)}/${decision}`, { csrf, body }).pipe(
    Effect.flatMap((answer) =>
      answer.status === 409 && Schema.is(RefusedDecision)(answer.body)
        ? Effect.succeed<Decision>({ proposal: answer.body.proposal, refusal: answer.body.error })
        : decode(ProposalBody)(answer).pipe(Effect.map(({ proposal }): Decision => ({ proposal, refusal: null }))),
    ),
  )

/** Accepts the Proposal as the person saw it: `hash` names what that was, and the server refuses anything else. */
export const acceptProposal = (options: { readonly csrf: string; readonly id: string; readonly hash: string }) => decide(options.csrf, options.id, "accept", { hash: options.hash })

export const rejectProposal = (options: { readonly csrf: string; readonly id: string; readonly reason: string }) => decide(options.csrf, options.id, "reject", { reason: options.reason })

/** Resolves each Field that moved on the live Site. The Proposal then waits to be accepted as it became. */
export const resolveProposal = (options: { readonly csrf: string; readonly id: string; readonly hash: string; readonly resolutions: ReadonlyArray<Resolution> }) =>
  decide(options.csrf, options.id, "resolve", { hash: options.hash, resolutions: options.resolutions })

const Scheduled = Schema.Struct({
  id: Schema.String,
  rev: Schema.NullOr(Schema.Number),
  /** A change waiting for its start, or the end of one that is live. */
  kind: Schema.Literals(["change", "revert"]),
  /** Overdue: its time has passed, but the server cannot publish it. Missed: its time passed during a rollback, and it waits for a new one. */
  status: Schema.Literals(["approved", "conflicted", "overdue", "missed"]),
  mine: Schema.Boolean,
  by: Schema.Literals(["person", "assistant"]),
  /** Whose it is, or for an Assistant's, whom it works for. */
  name: Schema.String,
  /** The Page or media file it changes. */
  record: Schema.String,
  title: Schema.NullOr(Schema.String),
  note: Schema.NullOr(Schema.String),
  /** On the Site's wall clock, as `2027-12-20T00:00`. */
  start: Schema.NullOr(Schema.String),
  end: Schema.NullOr(Schema.String),
  changes: Schema.Number,
  /** What it changes online when its time comes, a line each. */
  what: Schema.Array(Schema.String),
  /** How many of its Fields someone changed on the live Site since. */
  moved: Schema.Number,
  /** What it fills that an update of the Site removed, which keeps all of it from going live. */
  lost: Schema.Array(Schema.String),
  /** Whether it takes a Page off the Website, or for an end, puts one back that is off it. */
  offline: Schema.optionalKey(Schema.Boolean),
  /** Who planned it, when they may not change all of it any more: it is held back until someone who may lets it go on. */
  held: Schema.optionalKey(Schema.String),
})
/** A change that goes live, or back, by itself. */
export interface Scheduled extends Schema.Schema.Type<typeof Scheduled> {}

const Schedule = Schema.Struct({ zone: Schema.String, scheduled: Schema.Array(Scheduled) })
export interface Schedule extends Schema.Schema.Type<typeof Schedule> {}

export const scheduled = send("GET", "scheduled").pipe(Effect.flatMap(decode(Schedule)))

/** Schedules the draft on the Site's wall clock. It fails with Conflicted when a Field changed since. */
export const schedulePublish = (options: { readonly csrf: string; readonly page: string; readonly held: Held; readonly start: string | null; readonly end: string | null }) =>
  send("POST", `${at(options.page)}/change-set/schedule`, { csrf: options.csrf, body: { ...options.held, start: options.start, end: options.end } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literal("approved") }))),
    Effect.asVoid,
  )

/** Moves a scheduled change's times from those in `before`, which the person saw. Without an end, it stays online, and a scheduled end is deleted. */
export const moveScheduled = (options: { readonly csrf: string; readonly id: string; readonly before: Pick<Scheduled, "start" | "end">; readonly start: string | null; readonly end: string | null }) =>
  send("PUT", `scheduled/${options.id}`, { csrf: options.csrf, body: { before: options.before, start: options.start, end: options.end } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literals(["moved", "cancelled"]) }))),
    Effect.asVoid,
  )

/** Takes a scheduled change back into the editor's draft, whose record it answers, or an Assistant's to its review. */
export const takeBackScheduled = (options: { readonly csrf: string; readonly id: string; /** The `rev` it is listed with, so that only what the person saw comes back. */ readonly rev: number | null }) =>
  send("POST", `scheduled/${options.id}/draft`, { csrf: options.csrf, body: options.rev === null ? {} : { rev: options.rev } }).pipe(
    Effect.flatMap(decode(Schema.Struct({ result: Schema.Literals(["draft", "proposed"]), record: Schema.optionalKey(Schema.String) }))),
  )

const AssistantToken = Schema.Struct({
  id: Schema.String,
  name: Schema.String,
  /** A connection came through OAuth, from Claude or ChatGPT; a personal token was made in the panel. */
  kind: Schema.Literals(["connection", "personal"]),
  /** A blocked token's account is disabled; it works again once the account is enabled. */
  state: Schema.Literals(["active", "blocked", "expired", "revoked"]),
  publish: Schema.Boolean,
  createdAt: Schema.String,
  /** When a connection ends unless its client renews it first; null for a personal token. */
  expiresAt: Schema.NullOr(Schema.String),
  lastUsedAt: Schema.NullOr(Schema.String),
  revokedAt: Schema.NullOr(Schema.String),
})
/** An Assistant's credential, as the Assistenten screen lists it: never its secret. */
export interface AssistantToken extends Schema.Schema.Type<typeof AssistantToken> {}

const NewAssistantToken = Schema.Struct({ token: AssistantToken, secret: Schema.String })
/** A new Assistant token: its secret appears in this answer and nowhere else. */
export interface NewAssistantToken extends Schema.Schema.Type<typeof NewAssistantToken> {}

const tokenBody = decode(Schema.Struct({ token: AssistantToken }))

export const assistantTokens = (account: string) =>
  send("GET", `accounts/${account}/tokens`).pipe(
    Effect.flatMap(decode(Schema.Struct({ tokens: Schema.Array(AssistantToken) }))),
    Effect.map((answer) => answer.tokens),
  )

export const createAssistantToken = (options: { readonly csrf: string; readonly account: string; readonly name: string }) =>
  send("POST", `accounts/${options.account}/tokens`, { csrf: options.csrf, body: { name: options.name } }).pipe(Effect.flatMap(decode(NewAssistantToken)))

/** Switching publishing on takes proof of who asks. */
export type PublishSwitch = { readonly publish: false } | ({ readonly publish: true } & Proof)

export const switchPublish = (options: { readonly csrf: string; readonly account: string; readonly id: string; readonly change: PublishSwitch }) =>
  send("PUT", `accounts/${options.account}/tokens/${options.id}`, { csrf: options.csrf, body: options.change }).pipe(
    Effect.flatMap(tokenBody),
    Effect.map((answer) => answer.token),
  )

export const revokeAssistantToken = (options: { readonly csrf: string; readonly account: string; readonly id: string }) =>
  send("DELETE", `accounts/${options.account}/tokens/${options.id}`, { csrf: options.csrf }).pipe(
    Effect.flatMap(tokenBody),
    Effect.map((answer) => answer.token),
  )

const VersionEntry = Schema.Struct({
  seq: Schema.Number,
  /** The Change set, which undoing names. */
  id: Schema.NullOr(Schema.String),
  who: Schema.NullOr(Who),
  at: Schema.NullOr(Schema.String),
  /** A line for each change. */
  what: Schema.Array(Schema.String),
  /** Who wrote it, when somebody else put it online. */
  wrote: Schema.optionalKey(Who),
  helped: Schema.optionalKey(Schema.Boolean),
  /** Whether this change alone can be undone, or was. Without it, it can't. */
  undo: Schema.optionalKey(Schema.Literals(["can", "done"])),
  /** It undid an earlier change itself. */
  undoes: Schema.optionalKey(Schema.Boolean),
})
/** A version of a record: who made it, when, and what they changed. The oldest may have nobody and no time, when the record was there before its history. */
export interface VersionEntry extends Schema.Schema.Type<typeof VersionEntry> {}

const Versions = Schema.Struct({ versions: Schema.Array(VersionEntry), more: Schema.Boolean, newest: Schema.NullOr(Schema.Number) })

/** The versions of a Page or file, the newest first, 30 at a time: those before the entry `before`. */
export const versions = (record: string, before?: number) => send("GET", `${at(record)}/history${before === undefined ? "" : `?before=${before}`}`).pipe(Effect.flatMap(decode(Versions)))

/** What bringing it back would change online, a line each. */
const what = Schema.Array(Schema.String)
const PageVersion = Schema.Struct({
  what,
  page: Page.fields.page,
  /** What it mentions that is deleted by now, and whether that lies in the trash. */
  gone: Schema.Array(Schema.Struct({ record: Schema.String, title: Schema.NullOr(Schema.String), trash: Schema.Boolean })),
  /** Whether its address or its visibility was another one than now. */
  address: Schema.Boolean,
  status: Schema.Boolean,
  /** How many photos on it were described otherwise. */
  photos: Schema.Number,
})
const FileVersion = Schema.Struct({
  what,
  record: MediaRecord,
  /** Whether its bytes are still there. */
  kept: Schema.Boolean,
  url: Schema.optionalKey(Schema.String),
})
/** What a record held in one version. */
export type RecordVersion = ({ readonly kind: "page" } & typeof PageVersion.Type) | ({ readonly kind: "media" } & typeof FileVersion.Type)

export const version = (record: string, seq: number): Effect.Effect<RecordVersion, Unauthorized | Stale | Conflicted | Invalid | Refused | Offline> => {
  const answer = send("GET", `${at(record)}/history/${seq}`)
  return record.startsWith("md_")
    ? answer.pipe(Effect.flatMap(decode(FileVersion)), Effect.map((version) => ({ kind: "media", ...version }) as const))
    : answer.pipe(Effect.flatMap(decode(PageVersion)), Effect.map((version) => ({ kind: "page", ...version }) as const))
}

/** Where the Site renders the Page as it was in a version. */
export const versionUrl = (page: string, seq: number, lang: string | null) => `/panel/api/pages/${page}/history/${seq}/preview${lang === null ? "" : `?lang=${lang}`}`

const Deleted = Schema.Struct({
  record: Schema.String,
  kind: Schema.String,
  title: Schema.String,
  who: Who,
  at: Schema.String,
  path: Schema.optionalKey(Schema.String),
  /** How many deleted Pages lay below it. */
  below: Schema.optionalKey(Schema.Number),
  thumbnail: Schema.NullOr(Schema.String),
})
/** A deleted Page or file. */
export interface Deleted extends Schema.Schema.Type<typeof Deleted> {}

const Dropped = Schema.Struct({ id: Schema.String, rev: Schema.NullOr(Schema.Number), record: Schema.String, title: Schema.NullOr(Schema.String), what: Schema.Array(Schema.String), at: Schema.String, created: Schema.optionalKey(Schema.String) })
/** A draft the person discarded and can have back. `created` is the Template of a Page that was never online. */
export interface Dropped extends Schema.Schema.Type<typeof Dropped> {}

export const trash = send("GET", "trash").pipe(
  Effect.flatMap(decode(Schema.Struct({ trash: Schema.Array(Deleted), drafts: Schema.Array(Dropped) }))),
)

const Offer = Schema.Struct({ way: Schema.Literals(["above", "moved", "top", "address", "draft"]), name: Schema.optionalKey(Schema.String), path: Schema.optionalKey(Schema.String) })
export interface Offer extends Schema.Schema.Type<typeof Offer> {}

const Back = Schema.Struct({ result: Schema.Literals(["live", "draft"]), record: Schema.String, status: Schema.NullOr(Schema.String), gone: Schema.Number, count: Schema.Number, /** Pages that list a file again which came back. */ pages: Schema.optionalKey(Schema.Number) })
const Cannot = Schema.Struct({ error: Schema.String, code: Schema.String, offers: Schema.Array(Offer) })
/** What became of bringing something back: it is there, or why not and what works instead. */
export type BroughtBack = typeof Back.Type | ({ readonly result: "cannot" } & typeof Cannot.Type)

/** Erases a deleted Page or file for good, which only an admin may. */
export const erase = (options: { readonly csrf: string; readonly record: string }) => send("DELETE", `trash/${options.record}`, { csrf: options.csrf }).pipe(Effect.flatMap(decode(Schema.Struct({ result: Schema.Literal("erased") }))), Effect.asVoid)

/** Brings a deleted Page or file back: as it was, or in a way the server offered. `below` brings those below a Page too, or the files deleted together with one. */
export const bringBack = (options: { readonly csrf: string; readonly record: string; readonly way?: Offer["way"]; readonly below?: boolean }) =>
  send("POST", `trash/${options.record}`, { csrf: options.csrf, body: { ...press(), ...(options.way === undefined ? {} : { way: options.way }), below: options.below ?? false } }).pipe(
    Effect.flatMap((answer) =>
      answer.status === 409 && Schema.is(Cannot)(answer.body) ? Effect.succeed<BroughtBack>({ result: "cannot", ...answer.body }) : decode(Back)(answer).pipe(Effect.map((back): BroughtBack => back)),
    ),
  )

export * as Api from "./Api.ts"
