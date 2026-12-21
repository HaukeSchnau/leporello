import * as Predicate from "effect/Predicate"

// The editor's draft of one Page: the values in the Formular, what each was before, the undo steps,
// and what the server's editing Change set holds. Every function is pure; the atoms in Editor.ts hold
// the current Draft.
//
// The draft holds one value per key. A key is a top-level Field, `$path` for the Page's place in the
// URL tree, `$page` for the whole Page (null deletes it), or `<lang>:<field>` for a value in another
// language, such as `en:$slug` for the English slug.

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

/** One undo step: each key it changed, with the value the key had before the step. */
interface Step {
  readonly values: Values
}

type Values = Readonly<Record<string, unknown>>

export interface Draft {
  /** Each key's `before`: the set's when it holds the key, else the live value. */
  readonly before: Values
  readonly values: Values
  readonly steps: ReadonlyArray<Step>
  /** The steps undo took back, newest last, which redo applies again until the next edit. */
  readonly undone: ReadonlyArray<Step>
  /** The Field path whose step is still open: typing on in it adds to that step. */
  readonly typing: string | null
  readonly rev: number
  /** The `after` of each key the server's set holds. */
  readonly saved: Values
  /** Changes in the set that the draft has no key for, such as Translations. Autosave sends them back as they are. */
  readonly kept: ReadonlyArray<Change>
}

export interface Request {
  readonly rev: number
  readonly changes: ReadonlyArray<{ readonly field: string; readonly lang?: string | undefined; readonly after: unknown }>
}

export const key = (field: string, lang?: string): string => (lang === undefined ? field : `${lang}:${field}`)

const target = (key: string): { readonly field: string; readonly lang?: string } => {
  const colon = key.indexOf(":")
  return colon === -1 ? { field: key } : { field: key.slice(colon + 1), lang: key.slice(0, colon) }
}

const keyOf = (change: Change) => key(change.field, change.lang)

export const make = (options: {
  /** The keys the panel edits. */
  readonly keys: ReadonlyArray<string>
  readonly live: Values
  readonly changeSet: ChangeSet | null
}): Draft => {
  const before = Object.fromEntries(options.keys.map((key) => [key, options.live[key] ?? null]))
  return synced({ before, values: before, steps: [], undone: [], typing: null, rev: 0, saved: {}, kept: [] }, options.changeSet, true)
}

/**
 * The draft after the server saved `changeSet` for `sent`, or deleted the set (null). Edits made
 * meanwhile stay. A value the server normalised, such as a slug it gave a source, replaces the one
 * sent while the draft still holds what was sent.
 */
export const saved = (draft: Draft, changeSet: ChangeSet | null, sent?: Request): Draft => {
  const next = synced(draft, changeSet, false)
  const normalised = Object.entries(next.saved).filter(([key, after]) => {
    const { field, lang } = target(key)
    const was = sent?.changes.find((change) => change.field === field && change.lang === lang)
    return was !== undefined && !equal(was.after, after) && equal(draft.values[key], was.after)
  })
  return normalised.length === 0 ? next : { ...next, values: { ...next.values, ...Object.fromEntries(normalised) } }
}

const synced = (draft: Draft, changeSet: ChangeSet | null, adopt: boolean): Draft => {
  const changes = changeSet?.changes ?? []
  const held = changes.filter((change) => keyOf(change) in draft.before)
  const saved = Object.fromEntries(held.map((change) => [keyOf(change), change.after]))
  return {
    ...draft,
    before: { ...draft.before, ...Object.fromEntries(held.map((change) => [keyOf(change), change.before])) },
    values: adopt ? { ...draft.values, ...saved } : draft.values,
    rev: changeSet?.rev ?? 0,
    saved,
    kept: changes.filter((change) => !(keyOf(change) in draft.before)),
  }
}

/**
 * Sets a key's value. Typing on at the same `path`, such as one Field inside a list item, adds to
 * the open step; `path` defaults to the key.
 */
export const edit = (draft: Draft, key: string, value: unknown, path: string = key): Draft => ({
  ...draft,
  values: { ...draft.values, [key]: value },
  steps: draft.typing === path ? draft.steps : [...draft.steps, { values: { [key]: draft.values[key] } }],
  undone: [],
  typing: path,
})

/** Sets several keys as one undo step, such as deleting the Page, which nulls `$page` and `$path`. */
export const editAll = (draft: Draft, values: Values): Draft => ({
  ...draft,
  values: { ...draft.values, ...values },
  steps: [...draft.steps, { values: Object.fromEntries(Object.keys(values).map((key) => [key, draft.values[key]])) }],
  undone: [],
  typing: null,
})

/** Closes the open step, so the next edit starts a new one. */
export const settle = (draft: Draft): Draft => (draft.typing === null ? draft : { ...draft, typing: null })

/** The step that takes `step` back: each of its keys with the value it has now. */
const inverse = (draft: Draft, step: Step): Step => ({ values: Object.fromEntries(Object.keys(step.values).map((key) => [key, draft.values[key]])) })

export const undo = (draft: Draft): Draft => {
  const step = draft.steps.at(-1)
  return step === undefined
    ? draft
    : { ...draft, values: { ...draft.values, ...step.values }, steps: draft.steps.slice(0, -1), undone: [...draft.undone, inverse(draft, step)], typing: null }
}

/** Applies the step undo took back last again. */
export const redo = (draft: Draft): Draft => {
  const step = draft.undone.at(-1)
  return step === undefined
    ? draft
    : { ...draft, values: { ...draft.values, ...step.values }, steps: [...draft.steps, inverse(draft, step)], undone: draft.undone.slice(0, -1), typing: null }
}

export const canUndo = (draft: Draft): boolean => draft.steps.length > 0

export const canRedo = (draft: Draft): boolean => draft.undone.length > 0

/** How the editor resolves a key that moved on the live Site: keep the live value, or keep their own. */
export interface Resolution {
  readonly key: string
  readonly keep: "theirs" | "mine"
  /** The live value now. */
  readonly now: unknown
}

/** `steps` without the keys in `keys`, and without the steps that leaves empty. */
const without = (steps: ReadonlyArray<Step>, keys: ReadonlySet<string>): ReadonlyArray<Step> =>
  steps.flatMap((step) => {
    const values = Object.fromEntries(Object.entries(step.values).filter(([key]) => !keys.has(key)))
    return Object.keys(values).length === 0 ? [] : [{ values }]
  })

/**
 * The draft once each resolved key takes its live value `now` as its new `before`. Keeping theirs
 * also takes it as the value. Undo forgets the key's steps, which led up to the old `before`.
 */
export const resolved = (draft: Draft, resolutions: ReadonlyArray<Resolution>): Draft => {
  const keys = new Set(resolutions.map((resolution) => resolution.key))
  const theirs = resolutions.filter((resolution) => resolution.keep === "theirs")
  return {
    ...draft,
    before: { ...draft.before, ...Object.fromEntries(resolutions.map((resolution) => [resolution.key, resolution.now])) },
    values: { ...draft.values, ...Object.fromEntries(theirs.map((resolution) => [resolution.key, resolution.now])) },
    steps: without(draft.steps, keys),
    undone: without(draft.undone, keys),
    typing: null,
  }
}

/** The values the server doesn't hold yet: each key whose value differs from what it last saved. */
export const unsaved = (draft: Draft): Values =>
  Object.fromEntries(Object.entries(draft.values).filter(([key, value]) => !equal(value, key in draft.saved ? draft.saved[key] : draft.before[key])))

/** The draft with values an earlier session could not save, as one undo step. */
export const restored = (draft: Draft, values: Values): Draft => {
  const known = Object.fromEntries(Object.entries(values).filter(([key]) => key in draft.before))
  return Object.keys(known).length === 0 ? draft : editAll(settle(draft), known)
}

/** Values compare as decoded JSON, as the server compares them, so a list edited back drops out too. */
export const equal = (a: unknown, b: unknown): boolean => {
  if (a === b) return true
  if (Array.isArray(a)) return Array.isArray(b) && a.length === b.length && a.every((value, i) => equal(value, b[i]))
  if (!Predicate.isObject(a) || !Predicate.isObject(b) || Array.isArray(b)) return false
  const keys = Object.keys(a)
  return keys.length === Object.keys(b).length && keys.every((key) => key in b && equal(Reflect.get(a, key), Reflect.get(b, key)))
}

/** Whether the draft deletes the Page. A deleted Page changes no Field, so its edits wait until it is kept again. */
export const deletes = (draft: Draft): boolean => "$page" in draft.values && draft.values.$page === null && draft.before.$page !== null

/** The keys the set holds: a key back at its `before` drops out. */
const changedKeys = (draft: Draft, value: (key: string) => unknown = (key) => draft.values[key]) =>
  Object.keys(draft.before).filter((key) => (!deletes(draft) || key === "$page" || key === "$path") && !equal(value(key), draft.before[key]))

/** The number of Field changes. */
export const count = (draft: Draft): number => changedKeys(draft).length + (deletes(draft) ? 0 : draft.kept.length)

/**
 * The autosave for the draft, or null when the server already holds it. A key whose value its
 * schema rejects sends what the server last saved for it, because the server refuses an invalid set.
 */
export const request = (draft: Draft, isValid: (key: string, value: unknown) => boolean): Request | null => {
  const after = (key: string) => {
    const value = draft.values[key]
    return isValid(key, value) ? value : key in draft.saved ? draft.saved[key] : draft.before[key]
  }
  const changed = changedKeys(draft, after).map((key) => ({ key, after: after(key) }))
  const same = changed.length === Object.keys(draft.saved).length && changed.every((change) => change.key in draft.saved && equal(draft.saved[change.key], change.after))
  // Deleting drops the changes the draft has no key for, so the server must hear of it.
  if (same && !(deletes(draft) && draft.kept.length > 0)) return null
  const kept = deletes(draft) ? [] : draft.kept.map(({ field, lang, after }) => ({ field, lang, after }))
  return { rev: draft.rev, changes: [...changed.map((change) => ({ ...target(change.key), after: change.after })), ...kept] }
}

export * as Draft from "./Draft.ts"
