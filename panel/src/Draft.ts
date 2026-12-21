import * as Predicate from "effect/Predicate"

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
  readonly field: string
  readonly value: unknown
}

type Values = Readonly<Record<string, unknown>>

export interface Draft {
  /** Each editable Field's `before`: the set's when it holds the Field, else the live value. */
  readonly before: Values
  readonly values: Values
  readonly steps: ReadonlyArray<Step>
  /** The steps undo took back, newest last, which redo applies again until the next edit. */
  readonly undone: ReadonlyArray<Step>
  /** The Field path whose step is still open: typing on in it adds to that step. */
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

const isEditable = (fields: ReadonlySet<string>, change: Change) => change.lang === undefined && fields.has(change.field)

export const make = (options: {
  /** The Fields the Formular edits. */
  readonly fields: ReadonlyArray<string>
  readonly live: Values
  readonly changeSet: ChangeSet | null
}): Draft => {
  const before = Object.fromEntries(options.fields.map((field) => [field, options.live[field] ?? null]))
  return synced({ before, values: before, steps: [], undone: [], typing: null, rev: 0, saved: {}, kept: [] }, options.changeSet, new Set(options.fields), true)
}

/** The draft after the server saved `changeSet`, or deleted the set (null). Edits made meanwhile stay. */
export const saved = (draft: Draft, changeSet: ChangeSet | null): Draft => synced(draft, changeSet, new Set(Object.keys(draft.before)), false)

const synced = (draft: Draft, changeSet: ChangeSet | null, fields: ReadonlySet<string>, adopt: boolean): Draft => {
  const changes = changeSet?.changes ?? []
  const editable = changes.filter((change) => isEditable(fields, change))
  const saved = Object.fromEntries(editable.map((change) => [change.field, change.after]))
  return {
    ...draft,
    before: { ...draft.before, ...Object.fromEntries(editable.map((change) => [change.field, change.before])) },
    values: adopt ? { ...draft.values, ...saved } : draft.values,
    rev: changeSet?.rev ?? 0,
    saved,
    kept: changes.filter((change) => !isEditable(fields, change)),
  }
}

/**
 * Sets a Field's value. Typing on at the same `path`, such as one Field inside a list item, adds to
 * the open step; `path` defaults to the Field.
 */
export const edit = (draft: Draft, field: string, value: unknown, path: string = field): Draft => ({
  ...draft,
  values: { ...draft.values, [field]: value },
  steps: draft.typing === path ? draft.steps : [...draft.steps, { field, value: draft.values[field] }],
  undone: [],
  typing: path,
})

/** Closes the open step, so the next edit starts a new one. */
export const settle = (draft: Draft): Draft => (draft.typing === null ? draft : { ...draft, typing: null })

export const undo = (draft: Draft): Draft => {
  const step = draft.steps.at(-1)
  return step === undefined
    ? draft
    : {
        ...draft,
        values: { ...draft.values, [step.field]: step.value },
        steps: draft.steps.slice(0, -1),
        undone: [...draft.undone, { field: step.field, value: draft.values[step.field] }],
        typing: null,
      }
}

/** Applies the step undo took back last again. */
export const redo = (draft: Draft): Draft => {
  const step = draft.undone.at(-1)
  return step === undefined
    ? draft
    : {
        ...draft,
        values: { ...draft.values, [step.field]: step.value },
        steps: [...draft.steps, { field: step.field, value: draft.values[step.field] }],
        undone: draft.undone.slice(0, -1),
        typing: null,
      }
}

export const canUndo = (draft: Draft): boolean => draft.steps.length > 0

export const canRedo = (draft: Draft): boolean => draft.undone.length > 0

/** How the editor resolves a Field that moved on the live Site: keep the live value, or keep their own. */
export interface Resolution {
  readonly field: string
  readonly keep: "theirs" | "mine"
}

/**
 * The draft once each resolved Field takes its live value `now` as its new `before`. Keeping theirs
 * also takes it as the value. Undo forgets the Field's steps, which led up to the old `before`.
 */
export const resolved = (draft: Draft, resolutions: ReadonlyArray<Resolution & { readonly now: unknown }>): Draft => {
  const fields = new Set(resolutions.map((resolution) => resolution.field))
  const theirs = resolutions.filter((resolution) => resolution.keep === "theirs")
  return {
    ...draft,
    before: { ...draft.before, ...Object.fromEntries(resolutions.map((resolution) => [resolution.field, resolution.now])) },
    values: { ...draft.values, ...Object.fromEntries(theirs.map((resolution) => [resolution.field, resolution.now])) },
    steps: draft.steps.filter((step) => !fields.has(step.field)),
    undone: draft.undone.filter((step) => !fields.has(step.field)),
    typing: null,
  }
}

/** The values the server doesn't hold yet: each Field whose value differs from what it last saved. */
export const unsaved = (draft: Draft): Values =>
  Object.fromEntries(
    Object.entries(draft.values).filter(([field, value]) => !equal(value, field in draft.saved ? draft.saved[field] : draft.before[field])),
  )

/** The draft with values an earlier session could not save, each as one undo step. */
export const restored = (draft: Draft, values: Values): Draft =>
  Object.entries(values).reduce((restoring, [field, value]) => (field in restoring.before ? settle(edit(restoring, field, value)) : restoring), settle(draft))

/** Values compare as decoded JSON, as the server compares them, so a list edited back drops out too. */
export const equal = (a: unknown, b: unknown): boolean => {
  if (a === b) return true
  if (Array.isArray(a)) return Array.isArray(b) && a.length === b.length && a.every((value, i) => equal(value, b[i]))
  if (!Predicate.isObject(a) || !Predicate.isObject(b) || Array.isArray(b)) return false
  const keys = Object.keys(a)
  return keys.length === Object.keys(b).length && keys.every((key) => key in b && equal(Reflect.get(a, key), Reflect.get(b, key)))
}

const isChanged = (draft: Draft, field: string) => !equal(draft.values[field], draft.before[field])

/** The number of Field changes: a Field back at its `before` drops out. */
export const count = (draft: Draft): number => Object.keys(draft.values).filter((field) => isChanged(draft, field)).length + draft.kept.length

/**
 * The autosave for the draft, or null when the server already holds it. A Field whose value its
 * schema rejects sends what the server last saved for it, because the server refuses an invalid set.
 */
export const request = (draft: Draft, isValid: (field: string, value: unknown) => boolean): Request | null => {
  const after = (field: string) => {
    const value = draft.values[field]
    return isValid(field, value) ? value : field in draft.saved ? draft.saved[field] : draft.before[field]
  }
  const editable = Object.keys(draft.before)
    .map((field) => ({ field, after: after(field) }))
    .filter((change) => !equal(change.after, draft.before[change.field]))
  const same =
    editable.length === Object.keys(draft.saved).length && editable.every((change) => change.field in draft.saved && equal(draft.saved[change.field], change.after))
  return same ? null : { rev: draft.rev, changes: [...editable, ...draft.kept.map(({ field, lang, after }) => ({ field, lang, after }))] }
}

export * as Draft from "./Draft.ts"
