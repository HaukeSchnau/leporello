import * as Effect from "effect/Effect"
import * as Schema from "effect/Schema"
import { Api } from "./Api.ts"

// What visitors sent through the Site's forms (src/Http/SubmissionsApi.php). Every answer lists all
// forms with their submissions, so the screen shows what is left after a write.

const Answer = Schema.Struct({ name: Schema.String, label: Schema.String, type: Schema.String, value: Schema.NullOr(Schema.String) })
export interface Answer extends Schema.Schema.Type<typeof Answer> {}

const Submission = Schema.Struct({
  id: Schema.String,
  /** The URL path of the Page it was sent from. */
  path: Schema.String,
  receivedAt: Schema.String,
  /** Whether the mailbox took the notification. If not, the panel is the only place that has it. */
  notified: Schema.Boolean,
  answers: Schema.Array(Answer),
})
export interface Submission extends Schema.Schema.Type<typeof Submission> {}

const Form = Schema.Struct({ name: Schema.String, label: Schema.String, retentionDays: Schema.Number, submissions: Schema.Array(Submission) })
export interface Form extends Schema.Schema.Type<typeof Form> {}

const forms = Effect.flatMap(Api.decode(Schema.Struct({ forms: Schema.Array(Form) })))

export const all = Api.send("GET", "forms").pipe(
  forms,
  Effect.map((answer) => answer.forms),
)

export const remove = (options: { readonly csrf: string; readonly form: string; readonly id: string }) =>
  Api.send("DELETE", `forms/${options.form}/submissions/${options.id}`, { csrf: options.csrf }).pipe(
    forms,
    Effect.map((answer) => answer.forms),
  )

export const keepFor = (options: { readonly csrf: string; readonly form: string; readonly days: number }) =>
  Api.send("PUT", `forms/${options.form}/retention`, { csrf: options.csrf, body: { days: options.days } }).pipe(
    forms,
    Effect.map((answer) => answer.forms),
  )

export const exportUrl = (form: string) => `/panel/api/forms/${form}/export`

export const MAX_DAYS = 3650

/** How many submissions of `form` are already older than `days`, which a period that short deletes at once. */
export const olderThan = (form: Form, days: number) =>
  form.submissions.filter((submission) => Date.parse(submission.receivedAt) + days * 86_400_000 <= Date.now()).length

export * as Submissions from "./Submissions.ts"
