// The editor's draft of one Page: the values in the Formular, what each Field was before, the undo
// steps, and what the server's editing Change set holds. Every function is pure; the atoms in
// Editor.ts hold the current Draft.

/** A Field change as the API sends it: `before` is the live value when the Field entered the set. */
export interface Change {
  readonly field: string
  readonly lang?: string | undefined
  readonly before: unknown
  readonly after: unknown
}

/** The editing Change set from the API, as far as the draft needs it. */
export interface ChangeSet {
  readonly rev: number
  readonly changes: ReadonlyArray<Change>
}

/** One undo step: a Field and the value it had before the step. */
interface Step {
  readonly path: string
  readonly value: unknown
}

type Values = Readonly<Record<string, unknown>>

export interface Draft {
  /** Each editable Field's `before`: the set's when it holds the Field, else the live value. */
  readonly before: Values
  readonly values: Values
  readonly steps: ReadonlyArray<Step>
  /** The Field whose step is still open: typing on in it adds to that step. */
  readonly typing: string | null
  readonly rev: number
  /** The `after` of each editable Field the server's set holds. */
  readonly saved: Values
  /** Changes in the set that the Formular doesn't edit, such as Translations. Autosave sends them back as they are. */
  readonly kept: ReadonlyArray<Change>
}

export interface Request {
  readonly rev: number
  readonly changes: ReadonlyArray<{ readonly field: string; readonly lang?: string | undefined; readonly after: unknown }>
}

const isEditable = (paths: ReadonlySet<string>, change: Change) => change.lang === undefined && paths.has(change.field)

export const make = (options: {
  readonly paths: ReadonlyArray<string>
  readonly live: Values
  readonly changeSet: ChangeSet | null
}): Draft => {
  const before = Object.fromEntries(options.paths.map((path) => [path, options.live[path] ?? null]))
  return synced({ before, values: before, steps: [], typing: null, rev: 0, saved: {}, kept: [] }, options.changeSet, new Set(options.paths), true)
}

/** The draft after the server saved `changeSet`, or deleted the set (null). Edits made meanwhile stay. */
export const saved = (draft: Draft, changeSet: ChangeSet | null): Draft => synced(draft, changeSet, new Set(Object.keys(draft.before)), false)

const synced = (draft: Draft, changeSet: ChangeSet | null, paths: ReadonlySet<string>, adopt: boolean): Draft => {
  const changes = changeSet?.changes ?? []
  const editable = changes.filter((change) => isEditable(paths, change))
  const saved = Object.fromEntries(editable.map((change) => [change.field, change.after]))
  return {
    ...draft,
    before: { ...draft.before, ...Object.fromEntries(editable.map((change) => [change.field, change.before])) },
    values: adopt ? { ...draft.values, ...saved } : draft.values,
    rev: changeSet?.rev ?? 0,
    saved,
    kept: changes.filter((change) => !isEditable(paths, change)),
  }
}

export const edit = (draft: Draft, path: string, value: unknown): Draft => ({
  ...draft,
  values: { ...draft.values, [path]: value },
  steps: draft.typing === path ? draft.steps : [...draft.steps, { path, value: draft.values[path] }],
  typing: path,
})

/** Closes the open step, so the next edit starts a new one. */
export const settle = (draft: Draft): Draft => (draft.typing === null ? draft : { ...draft, typing: null })

export const undo = (draft: Draft): Draft => {
  const step = draft.steps.at(-1)
  return step === undefined ? draft : { ...draft, values: { ...draft.values, [step.path]: step.value }, steps: draft.steps.slice(0, -1), typing: null }
}

export const canUndo = (draft: Draft): boolean => draft.steps.length > 0

const isChanged = (draft: Draft, path: string) => draft.values[path] !== draft.before[path]

/** The number of Field changes: a Field back at its `before` drops out. */
export const count = (draft: Draft): number => Object.keys(draft.values).filter((path) => isChanged(draft, path)).length + draft.kept.length

/**
 * The autosave for the draft, or null when the server already holds it. A Field whose value its
 * schema rejects sends what the server last saved for it, because the server refuses an invalid set.
 */
export const request = (draft: Draft, isValid: (path: string, value: unknown) => boolean): Request | null => {
  const after = (path: string) => {
    const value = draft.values[path]
    return isValid(path, value) ? value : path in draft.saved ? draft.saved[path] : draft.before[path]
  }
  const editable = Object.keys(draft.before)
    .map((path) => ({ field: path, after: after(path) }))
    .filter((change) => change.after !== draft.before[change.field])
  const same =
    editable.length === Object.keys(draft.saved).length && editable.every((change) => change.field in draft.saved && draft.saved[change.field] === change.after)
  return same ? null : { rev: draft.rev, changes: [...editable, ...draft.kept.map(({ field, lang, after }) => ({ field, lang, after }))] }
}

export * as Draft from "./Draft.ts"
