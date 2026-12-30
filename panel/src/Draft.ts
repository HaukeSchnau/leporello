import * as Predicate from "effect/Predicate"
import { FieldPath } from "./FieldPath.ts"
import { Sections } from "./Sections.ts"

// The editor's draft of one record, a Page or a media file: the values in the Formular, what each was
// before, the undo steps, and what the server's editing Change set holds. Every function is pure; the
// atoms in Editor.ts hold the current Draft.
//
// The draft holds one value per key. A key is a top-level Field, `$path` for the Page's place in the
// URL tree, `$page` for the whole Page or `$media` for the whole file (null deletes it), `$file` for a
// file's version, `<lang>:<path>` for a Translation, such as `en:inhalt/se_…/titel`, or for a slug in
// another language (`en:$slug`), or `<md_ ID>/<field>` for a change on a media file: `md_…/alt` for what the person
// says on the Page about a file it shows, which the server keeps as their draft of that file, or `md_…/$media` for
// deleting a file only that Page used, which goes with the Page.
//
// A sections Field is a stack: the draft holds its Sections as one value, as it holds a list, while
// the Change set holds it path by path (Sections.ts). The draft composes those paths into the value
// when the server answers and takes them apart again for each autosave.
//
// Each change goes out with its `before`, the live value the draft showed when the person changed it, and
// what the browser keeps of unsaved edits holds it too. So the server finds what a colleague published
// since, however old the tab or the copy is.
//
// A Translation belongs to the Section and the list item its path goes through. While the draft holds
// them not, the Translation counts as removed, whatever its key says, so it goes and comes back with them.

/** A Field change as the API sends it: `before` is the live value the person saw when the Field entered the set. */
export interface Change {
  /** A media file the change is on, when it is not the record the set edits. */
  readonly page?: string | undefined
  readonly field: string
  readonly lang?: string | undefined
  readonly before: unknown
  readonly after: unknown
}

/** The editing Change set from the API, as far as the draft needs it. */
export interface ChangeSet {
  readonly id: string
  readonly rev: number
  /** The `rev` of each further draft it is shown together with, by ID. */
  readonly with?: Readonly<Record<string, number>>
  readonly changes: ReadonlyArray<Change>
}

/** One undo step: each key it changed, with the value the key had before the step. */
interface Step {
  readonly values: Values
  /** The files chosen at once whose entries this step adds, as they arrive. */
  readonly batch?: string
}

type Values = Readonly<Record<string, unknown>>

/** Edits the server does not hold, as the browser keeps them: each key's value, the `before` it was made on, and what the set held there. */
export interface Unsaved {
  readonly before: Values
  readonly saved: Values
  readonly values: Values
}

export interface Draft {
  /** Each key's `before`: the set's when it holds the key, else the live value. */
  readonly before: Values
  readonly values: Values
  readonly steps: ReadonlyArray<Step>
  /** The steps undo took back, newest last, which redo applies again until the next edit. */
  readonly undone: ReadonlyArray<Step>
  /** The Field path whose step is still open: typing on in it adds to that step. */
  readonly typing: string | null
  /** The server's set as the draft last saw it: its ID, null for none, and its `rev`. */
  readonly changeSet: string | null
  readonly rev: number
  /** The `rev` of each further draft the server showed together with it, by ID: what the person wrote about the files a Page shows. */
  readonly with: Readonly<Record<string, number>>
  /** The `after` of each key the server's set holds. */
  readonly saved: Values
  /** Changes in the set that the draft has no key for, such as Translations. Autosave sends them back as they are. */
  readonly kept: ReadonlyArray<Change>
  /** The keys that are sections Fields, each with its live value, which the set's paths compose onto. */
  readonly stacks: Values
  /** The Section each stack of a new Page starts with. While nobody has written in it, it counts for nothing and is saved nowhere. */
  readonly begun: Values
  /** The server's set holds something this draft left out, because its Field is gone. The next autosave takes it out there too. */
  readonly behind: boolean
}

/** An autosave. It names all the tab saw of the draft it builds on: the set, because each set counts its `rev` from 1, and each further one shown with it. */
export interface Request {
  readonly changeSet: string | null
  readonly rev: number
  readonly with: Readonly<Record<string, number>>
  readonly changes: ReadonlyArray<Sent>
}

export const key = (field: string, lang?: string): string => (lang === undefined ? field : `${lang}:${field}`)

/** The key of a change on another record: a media file's, which no Field name starts like. */
export const otherKey = (page: string, field: string): string => `${page}/${field}`

const isOther = (key: string) => key.startsWith("md_")

/** A change on a media file's Field, such as its alt text, rather than on the file as a whole. */
const isFileField = (key: string) => isOther(key) && !key.includes("/$")

/** Whether a value shows the media file `file`: an image Field's, or a Section, list or rich text around one. */
export const shows = (value: unknown, file: string): boolean =>
  value === file || (Array.isArray(value) ? value.some((inner) => shows(inner, file)) : Predicate.isObject(value) && Object.values(value).some((inner) => shows(inner, file)))

const target = (key: string): { readonly page?: string; readonly field: string; readonly lang?: string } => {
  if (isOther(key)) {
    const slash = key.indexOf("/")
    return { page: key.slice(0, slash), field: key.slice(slash + 1) }
  }
  const colon = key.indexOf(":")
  return colon === -1 ? { field: key } : { field: key.slice(colon + 1), lang: key.slice(0, colon) }
}

export const keyOf = (change: { readonly page?: string | undefined; readonly field: string; readonly lang?: string | undefined }) =>
  change.page === undefined ? key(change.field, change.lang) : otherKey(change.page, change.field)

/** The sections Field a source-language change reaches into, if any. */
const stackOf = (draft: Draft, change: { readonly field: string; readonly lang?: string | undefined }) =>
  change.lang === undefined ? Object.keys(draft.stacks).find((stack) => Sections.isInside(stack, change.field)) : undefined

export const make = (options: {
  /** The keys the panel edits. */
  readonly keys: ReadonlyArray<string>
  readonly live: Values
  readonly changeSet: ChangeSet | null
  /** The keys among `keys` that are sections Fields. */
  readonly stacks?: ReadonlyArray<string>
  /** Whether the server's set holds more than `changeSet` says. */
  readonly behind?: boolean
}): Draft => {
  const before = Object.fromEntries(options.keys.map((key) => [key, options.live[key] ?? null]))
  const stacks = Object.fromEntries((options.stacks ?? []).map((key) => [key, options.live[key] ?? null]))
  const draft = { before, values: before, steps: [], undone: [], typing: null, changeSet: null, rev: 0, with: {}, saved: {}, kept: [], stacks, begun: {}, behind: false }
  return { ...synced(draft, options.changeSet, true), behind: options.behind === true }
}

/**
 * The draft after the server saved `changeSet` for `sent`, or deleted the set (null). Edits made
 * meanwhile stay. A value the server normalised, such as a slug it gave a source, replaces the one
 * sent while the draft still holds what was sent.
 */
export const saved = (draft: Draft, changeSet: ChangeSet | null, sent?: Request): Draft => {
  const next = { ...synced(draft, changeSet, false), behind: false }
  const normalised = Object.entries(next.saved).filter(([key, after]) => {
    const was = sent?.changes.find((change) => keyOf(change) === key)
    return was !== undefined && !equal(was.after, after) && equal(draft.values[key], was.after)
  })
  return normalised.length === 0 ? next : { ...next, values: { ...next.values, ...Object.fromEntries(normalised) } }
}

/** The value at a key once each Translation goes along with the Section or list item around it, given what each key holds. */
const following =
  (value: (key: string) => unknown) =>
  (key: string): unknown => {
    const translation = FieldPath.translation(key)
    return translation !== undefined && !FieldPath.has(value(FieldPath.field(translation.field)), translation.field) ? null : value(key)
  }

const synced = (draft: Draft, changeSet: ChangeSet | null, adopt: boolean): Draft => {
  const changes = changeSet?.changes ?? []
  const held = changes.filter((change) => keyOf(change) in draft.before)
  // Each stack's before is its live value with the set's befores written in, and what the set holds is its afters on top.
  const stacks = Object.entries(draft.stacks).map(([stack, live]) => {
    const paths = changes.filter((change) => stackOf(draft, change) === stack)
    const before = Sections.applied(stack, live, paths.map((change) => ({ field: change.field, value: change.before })))
    return { stack, before, after: paths.length === 0 ? undefined : Sections.applied(stack, before, paths.map((change) => ({ field: change.field, value: change.after }))) }
  })
  const saved = {
    ...Object.fromEntries(held.map((change) => [keyOf(change), change.after])),
    ...Object.fromEntries(stacks.flatMap(({ stack, after }) => (after === undefined ? [] : [[stack, after]]))),
  }
  // A Translation the set removes only because its Section or list item goes keeps its live value here, so it is back when they are.
  const adopted: Values = { ...draft.values, ...saved }
  const along = held.filter((change) => change.after === null && FieldPath.translation(keyOf(change)) !== undefined && following((key) => (key === keyOf(change) ? change.before : adopted[key]))(keyOf(change)) === null)
  return {
    ...draft,
    before: {
      ...draft.before,
      ...Object.fromEntries(held.map((change) => [keyOf(change), change.before])),
      ...Object.fromEntries(stacks.map(({ stack, before }) => [stack, before])),
    },
    values: adopt ? { ...adopted, ...Object.fromEntries(along.map((change) => [keyOf(change), change.before])) } : draft.values,
    changeSet: changeSet?.id ?? null,
    rev: changeSet?.rev ?? 0,
    with: changeSet?.with ?? {},
    saved,
    kept: changes.filter((change) => !(keyOf(change) in draft.before) && stackOf(draft, change) === undefined),
  }
}

/**
 * Sets a key's value. Typing on at the same `path`, such as one Field inside a list item, adds to
 * the open step; `path` defaults to the key.
 */
export const edit = (draft: Draft, key: string, value: unknown, path: string = key): Draft => editAlong(draft, { [key]: value }, path)

/** Sets several keys in one undo step that typing on at `path` adds to, such as a date and the end that moves with it. */
export const editAlong = (draft: Draft, values: Values, path: string): Draft => {
  const before = Object.fromEntries(Object.keys(values).map((key) => [key, draft.values[key]]))
  const open = draft.typing === path ? draft.steps.at(-1) : undefined
  return {
    ...draft,
    values: { ...draft.values, ...values },
    steps: open === undefined ? [...draft.steps, { values: before }] : [...draft.steps.slice(0, -1), { ...open, values: { ...before, ...open.values } }],
    undone: [],
    typing: path,
  }
}

/**
 * The draft with keys it did not have yet, each with its live value: changes on media files a
 * Page's set takes on as the editor makes them.
 */
export const withKeys = (draft: Draft, live: Values): Draft => {
  const added = Object.fromEntries(Object.entries(live).filter(([key]) => !(key in draft.before)))
  return { ...draft, before: { ...draft.before, ...added }, values: { ...added, ...draft.values } }
}

/** The draft once the live value at a key is `now`. Where the person changed it, their value and its `before` stay, so it conflicts. */
export const withLive = (draft: Draft, key: string, now: unknown): Draft =>
  !(key in draft.before) || key in draft.saved || !equal(draft.values[key], draft.before[key]) || equal(draft.before[key], now)
    ? draft
    : { ...draft, before: { ...draft.before, [key]: now }, values: { ...draft.values, [key]: now } }

/** Sets several keys as one undo step, such as deleting the Page, which nulls `$page` and `$path`. */
export const editAll = (draft: Draft, values: Values): Draft => ({
  ...draft,
  values: { ...draft.values, ...values },
  steps: [...draft.steps, { values: Object.fromEntries(Object.keys(values).map((key) => [key, draft.values[key]])) }],
  undone: [],
  typing: null,
})

/**
 * Adds to a key what one more file of `batch` brings. All of a batch is one undo step, wherever later edits
 * put it in the history: `add` also goes into every value those edits step back or forward to. `without`
 * takes off what the batch added before the record was opened again, which forgot its steps.
 */
export const join = (draft: Draft, batch: string, key: string, add: (value: unknown) => unknown, without: (value: unknown) => unknown): Draft => {
  const values = { ...draft.values, [key]: add(draft.values[key]) }
  const at = draft.steps.findIndex((step) => step.batch === batch)
  if (at === -1) return { ...draft, values, steps: [...draft.steps, { values: { [key]: without(draft.values[key]) }, batch }], undone: [], typing: null }
  const joined = (step: Step): Step => (key in step.values ? { ...step, values: { ...step.values, [key]: add(step.values[key]) } } : step)
  return { ...draft, values, steps: draft.steps.map((step, index) => (index > at ? joined(step) : step)), undone: draft.undone.map(joined) }
}

/** The files whose entries the next step back takes away. */
export const lastBatch = (draft: Draft): string | undefined => draft.steps.at(-1)?.batch

/** The draft of a new Page with a first Section in each stack that is still empty, which is no edit of the person's. */
export const begin = (draft: Draft, sections: Readonly<Record<string, Sections.Section>>): Draft => {
  const begun = Object.fromEntries(Object.entries(sections).filter(([stack]) => stack in draft.stacks && draft.values[stack] === null))
  return { ...draft, begun, values: { ...draft.values, ...Object.fromEntries(Object.entries(begun).map(([stack, section]) => [stack, [section]])) } }
}

/** What a key's value says: a stack's without the Section it started with while that is as it began. */
export const meant = (draft: Draft, key: string, value: unknown = draft.values[key]): unknown => {
  const first = draft.begun[key]
  return first === undefined ? value : Sections.change(value, (sections) => sections.filter((section) => !equal(section, first)))
}

/** Closes the open step, so the next edit starts a new one. */
export const settle = (draft: Draft): Draft => (draft.typing === null ? draft : { ...draft, typing: null })

/** The step that takes `step` back: each of its keys with the value it has now. */
const inverse = (draft: Draft, step: Step): Step => ({ ...step, values: Object.fromEntries(Object.keys(step.values).map((key) => [key, draft.values[key]])) })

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

/** The draft with nothing to step back or forward to. */
export const withoutSteps = (draft: Draft): Draft => ({ ...draft, steps: [], undone: [], typing: null })

export const canUndo = (draft: Draft): boolean => draft.steps.length > 0

export const canRedo = (draft: Draft): boolean => draft.undone.length > 0

/** How the editor resolves a key that moved on the live Site: keep the live value, or keep their own. */
export interface Resolution {
  readonly key: string
  readonly keep: "theirs" | "mine"
  /** The live value now. */
  readonly now: unknown
}

/** `steps` with `rebase` applied to each value they hold, without what then changes nothing on the way back from `values`. */
const rebased = (steps: ReadonlyArray<Step>, values: Values, rebase: (key: string, value: unknown) => unknown): ReadonlyArray<Step> => {
  const kept: Array<Step> = []
  let after = values
  for (const step of steps.toReversed()) {
    const before = Object.fromEntries(Object.entries(step.values).map(([key, value]) => [key, rebase(key, value)]))
    const changed = Object.fromEntries(Object.entries(before).filter(([key, value]) => !equal(value, after[key])))
    if (Object.keys(changed).length > 0) kept.unshift({ ...step, values: changed })
    after = { ...after, ...before }
  }
  return kept
}

/**
 * The draft once each resolved key takes its live value `now` as its new `before`. Keeping theirs
 * also takes it as the value. What was decided holds in every undo and redo step too, so no step
 * brings back a value from before the decision.
 */
export const resolved = (draft: Draft, resolutions: ReadonlyArray<Resolution>): Draft => {
  const plain = resolutions.filter((resolution) => resolution.key in draft.before)
  // A stack holds each resolved path inside it, so its live value and every value of it in the draft take them one by one.
  const inStack = (stack: string) => resolutions.filter((resolution) => Sections.isInside(stack, resolution.key))
  const stacks = Object.fromEntries(
    Object.entries(draft.stacks).map(([stack, live]) => [stack, Sections.applied(stack, live, inStack(stack).map((resolution) => ({ field: resolution.key, value: resolution.now })))]),
  )
  const decided: Values = Object.fromEntries(plain.map((resolution) => [resolution.key, resolution.keep === "theirs" ? resolution.now : draft.values[resolution.key]]))
  const rebase = (key: string, value: unknown): unknown => {
    if (key in decided) return decided[key]
    if (!(key in stacks) || inStack(key).length === 0) return value
    const writes = inStack(key).map((resolution) => ({ field: resolution.key, value: resolution.keep === "theirs" ? resolution.now : Sections.read(key, draft.values[key], resolution.key) }))
    return Sections.placed(Sections.applied(key, value, writes), value, stacks[key])
  }
  const values = Object.fromEntries(Object.entries(draft.values).map(([key, value]) => [key, rebase(key, value)]))
  return {
    ...draft,
    before: { ...draft.before, ...Object.fromEntries(plain.map((resolution) => [resolution.key, resolution.now])) },
    values,
    stacks,
    steps: rebased(draft.steps, values, rebase),
    undone: rebased(draft.undone, values, rebase),
    typing: null,
  }
}

/** Whether a resolution of an order, if it is one, names just the Sections the draft was opened with. */
export const knowsOrder = (draft: Draft, resolution: { readonly field: string; readonly now: unknown }): boolean => {
  const stack = stackOf(draft, resolution)
  if (stack === undefined || resolution.field !== Sections.order(stack)) return true
  const known = Sections.of(draft.stacks[stack]).map((section) => section.id)
  return Array.isArray(resolution.now) && equal(resolution.now.toSorted(), known.toSorted())
}

/** Whether the draft holds the value at a key or a path inside a stack, rather than keeping it as the set has it. */
export const holds = (draft: Draft, key: string): boolean => key in draft.before || Object.keys(draft.stacks).some((stack) => Sections.isInside(stack, key))

/** The draft's value at a key, a path inside a stack, or a change the set holds as it is. */
export const valueAt = (draft: Draft, field: string, lang?: string, page?: string): unknown => {
  const at = keyOf({ page, field, lang })
  if (at in draft.before) return draft.values[at]
  const stack = stackOf(draft, { field, lang })
  if (stack !== undefined) return Sections.read(stack, draft.values[stack], field)
  return draft.kept.find((change) => keyOf(change) === at)?.after
}

/**
 * Whether the Page shows the media file a key is about, as `value` has its own keys. What is said about a photo the
 * Page shows no more is the draft of the photo and none of the Page's business: it is neither sent nor missed.
 */
const showsFileAt = (draft: Draft, key: string, value: (key: string) => unknown): boolean =>
  Object.keys(draft.before).some((own) => !own.startsWith("$") && !isOther(own) && shows(value(own), key.slice(0, key.indexOf("/"))))

/** What the server doesn't hold yet: each key whose value differs from what it last saved. */
export const unsaved = (draft: Draft): Unsaved => {
  const translated = following((key) => draft.values[key])
  const at = (key: string) => meant(draft, key, translated(key))
  const values = Object.fromEntries(
    Object.keys(draft.values)
      .filter((key) => !(isFileField(key) && !showsFileAt(draft, key, (own) => draft.values[own])) && !equal(at(key), key in draft.saved ? draft.saved[key] : draft.before[key]))
      .map((key) => [key, meant(draft, key)]),
  )
  const keys = Object.keys(values)
  return { before: Object.fromEntries(keys.map((key) => [key, draft.before[key]])), saved: Object.fromEntries(keys.filter((key) => key in draft.saved).map((key) => [key, draft.saved[key]])), values }
}

export const filesIn = (text: string): ReadonlySet<string> => new Set(text.match(/md_[0-9A-HJKMNP-TV-Z]{26}/g))

/** The files that only edits the server doesn't hold yet put into the draft. */
export const unsavedFiles = (draft: Draft): ReadonlySet<string> => {
  const { before, saved, values } = unsaved(draft)
  const held = filesIn(JSON.stringify({ ...before, ...saved }))
  return new Set([...filesIn(JSON.stringify(values))].filter((file) => !held.has(file)))
}

/** The keys at which the draft says something about a file that the server doesn't hold yet. */
export const unsavedOnFiles = (draft: Draft): ReadonlyArray<string> => Object.keys(unsaved(draft).values).filter(isFileField)

/** The draft with what the server holds at `keys`. */
export const withoutUnsaved = (draft: Draft, keys: ReadonlyArray<string>): Draft => ({ ...draft, values: { ...draft.values, ...Object.fromEntries(keys.map((key) => [key, onServer(draft, key)])) } })

/** The value of a Translation, stored as `{value, source}`, or null when there is none. */
export const translatedValue = (stored: unknown): unknown => (Predicate.hasProperty(stored, "value") ? stored.value : null)

/** Whether a key holds the same in two versions. Publish gives a Translation a new source, which is no other text. */
const same = (key: string, a: unknown, b: unknown) => equal(a, b) || (FieldPath.translation(key) !== undefined && equal(translatedValue(a), translatedValue(b)))

/**
 * The draft with edits an earlier session could not save, or the draft itself when it holds them all.
 * Each edit goes onto the live value as it is now, with the `before` it was made on, so one that a
 * colleague published over since conflicts. In a stack only the paths edited since the last save move, so
 * what another tab saved at the others stays. An edit that conflicts is no undo step: undoing it would show the
 * live value as if the person had chosen it. Edits kept without a `before` count as made on what is
 * live now.
 */
export const restored = (opened: Draft, unsaved: Unsaved): Draft => {
  // A Translation the live Page and the set lack has no key yet, nor has the alt text of a file the server doesn't know the draft shows.
  const added = Object.keys(unsaved.values).flatMap((key) => (FieldPath.translation(key) !== undefined ? [[key, null]] : isFileField(key) ? [[key, unsaved.before[key] ?? null]] : []))
  const draft = withKeys(opened, Object.fromEntries(added))
  let [before, values, stacks] = [draft.before, draft.values, draft.stacks]
  const step: Record<string, unknown> = {}
  for (const [key, value] of Object.entries(unsaved.values)) {
    // The browser keeps a Translation without the source the server gave it.
    if (!(key in draft.before) || (key in draft.saved ? same(key, draft.values[key], value) : equal(draft.values[key], value))) continue
    const now = draft.before[key]
    const seen = key in unsaved.before ? unsaved.before[key] : now
    if (key in draft.stacks) {
      const { base, writes } = Sections.rebase(key, key in unsaved.saved ? unsaved.saved[key] : seen, value, draft.values[key], equal)
      if (writes.length === 0) continue
      const live = Sections.rebase(key, seen, Sections.applied(key, seen, writes), now, equal)
      before = { ...before, [key]: live.base }
      values = { ...values, [key]: Sections.applied(key, base, writes) }
      stacks = { ...stacks, [key]: Sections.applied(key, stacks[key], live.seenWrites) }
    } else {
      if (!(key in draft.saved) && equal(seen, value)) continue
      if (!(key in draft.saved) && !same(key, seen, now)) before = { ...before, [key]: seen }
      values = { ...values, [key]: value }
    }
    if (equal(before[key], now)) step[key] = draft.values[key]
  }
  if (values === draft.values) return opened
  return { ...draft, before, values, stacks, steps: Object.keys(step).length === 0 ? draft.steps : [...draft.steps, { values: step }], undone: [], typing: null }
}

/** A place in kept edits, with what the person put there. */
interface Kept {
  /** A key, or a path inside a stack. */
  readonly path: string
  readonly value: unknown
}

/** The paths of `unsaved`: each key, and in a stack each path the edits changed. */
export const pathsOf = (draft: Draft, unsaved: Unsaved): ReadonlyArray<Kept> =>
  Object.entries(unsaved.values).flatMap(([key, value]) =>
    key in draft.stacks ? Sections.changes(key, baseOf(unsaved, key), value, equal).map(({ field, after }) => ({ path: field, value: after })) : [{ path: key, value }],
  )

const baseOf = (unsaved: Unsaved, key: string) => (key in unsaved.saved ? unsaved.saved[key] : (unsaved.before[key] ?? null))

/** What the server doesn't hold yet by path, as a person reads the draft. */
export const unsavedPaths = (draft: Draft): ReadonlyArray<string> => pathsOf(draft, unsaved(draft)).map(({ path }) => path)

/** `unsaved` with `kept` alone at its paths. */
export const narrowed = (draft: Draft, unsaved: Unsaved, kept: ReadonlyArray<Kept>): Unsaved => {
  const stackAt = (path: string) => Object.keys(draft.stacks).find((stack) => Sections.isInside(stack, path))
  const keys = [...new Set(kept.map(({ path }) => stackAt(path) ?? path))]
  const of = (held: Values) => Object.fromEntries(keys.filter((key) => key in held).map((key) => [key, held[key]]))
  const valueOf = (key: string) =>
    key in draft.stacks
      ? Sections.applied(key, baseOf(unsaved, key), kept.filter(({ path }) => stackAt(path) === key).map(({ path, value }) => ({ field: path, value })))
      : kept.find(({ path }) => path === key)?.value
  return { before: of(unsaved.before), saved: of(unsaved.saved), values: Object.fromEntries(keys.map((key) => [key, valueOf(key)])) }
}

/** A place where two drafts of one record differ, with the value each holds there. */
export interface Difference {
  readonly page?: string | undefined
  readonly field: string
  readonly lang?: string | undefined
  readonly now: unknown
  readonly mine: unknown
}

/** Where `mine` differs from `now`: Field by Field, and path by path inside a stack. */
export const differences = (now: Draft, mine: Draft): ReadonlyArray<Difference> =>
  Object.keys(mine.values)
    .filter((key) => !same(key, now.values[key] ?? null, mine.values[key]))
    .flatMap((key): ReadonlyArray<Difference> =>
      key in mine.stacks
        ? Sections.changes(key, now.values[key], mine.values[key], equal).map(({ field, after }) => ({ field, now: Sections.read(key, now.values[key], field), mine: after }))
        : [{ ...target(key), now: now.values[key] ?? null, mine: mine.values[key] }],
    )

/** The draft once `live`, the draft a Publish sent, went online: what was edited since is a new draft on those values. */
export const published = (draft: Draft, live: Draft): Draft => ({
  ...draft,
  before: { ...draft.before, ...live.before, ...live.saved },
  stacks: Object.fromEntries(Object.keys(draft.stacks).map((stack) => [stack, stack in live.saved ? live.saved[stack] : live.before[stack]])),
  changeSet: null,
  rev: 0,
  with: {},
  saved: {},
  kept: [],
  behind: false,
})

/** The draft once its set waits in the schedule: what was edited since is a new draft on the live values. */
export const scheduled = (draft: Draft): Draft =>
  restored({ ...draft, values: draft.before, steps: [], undone: [], typing: null, changeSet: null, rev: 0, with: {}, saved: {}, kept: [], behind: false }, unsaved(draft))

/** Values compare as decoded JSON, as the server compares them, so a list edited back drops out too. */
export const equal = (a: unknown, b: unknown): boolean => {
  if (a === b) return true
  if (Array.isArray(a)) return Array.isArray(b) && a.length === b.length && a.every((value, i) => equal(value, b[i]))
  if (!Predicate.isObject(a) || !Predicate.isObject(b) || Array.isArray(b)) return false
  const keys = Object.keys(a)
  return keys.length === Object.keys(b).length && keys.every((key) => key in b && equal(Reflect.get(a, key), Reflect.get(b, key)))
}

/** Whether the draft deletes its record, a Page or a file. It then changes no Field, so its edits wait until it is kept again. */
export const deletes = (draft: Draft): boolean =>
  ["$page", "$media"].some((whole) => whole in draft.values && draft.values[whole] === null && draft.before[whole] !== null)

/** One change as autosave sends it: `before` is the live value the person saw. */
export interface Sent {
  readonly page?: string | undefined
  readonly field: string
  readonly lang?: string | undefined
  readonly before: unknown
  readonly after: unknown
}

/**
 * The changes the set holds when each key has `value(key)`: a key back at its `before` drops out, a
 * stack is taken apart path by path, and a Section or list item that goes takes its Translations along.
 * A media file's Field goes along only while the Page shows the file: what it says about a photo that the
 * person let go of is nothing of the Page's.
 *
 * With `since`, what the server last held at each key, these are the changes to send: of a media file's Fields
 * only those the person changed since, one that is back at its `before` too, which takes it out of the draft there.
 * The server sets them in the person's draft of the file and leaves the rest of it, so a tab never sends back what
 * another one wrote there meanwhile.
 */
export const changesOf = (draft: Draft, value: (key: string) => unknown = (key) => draft.values[key], since?: (key: string) => unknown): ReadonlyArray<Sent> => {
  // A deleted record changes no Field: only its `$page` and `$path`, or `$media`, go out, and the files deleted with a Page.
  if (deletes(draft))
    return Object.keys(draft.before)
      .filter((key) => (key === "$page" || key === "$path" || key === "$media" || (isOther(key) && !isFileField(key))) && !equal(value(key), draft.before[key]))
      .map((key) => ({ ...target(key), before: draft.before[key], after: value(key) }))
  const at = following(value)
  const from = (key: string) => (since !== undefined && isFileField(key) ? since(key) : draft.before[key])
  const changed = Object.keys(draft.before)
    .filter((key) => !(key in draft.stacks) && !equal(at(key), from(key)))
    .map((key) => ({ ...target(key), before: draft.before[key], after: at(key) }))
  const paths = Object.keys(draft.stacks).flatMap((stack) =>
    Sections.changes(stack, draft.before[stack], meant(draft, stack, value(stack)), equal).map(({ field, after }) => ({ field, before: Sections.read(stack, draft.before[stack], field), after })),
  )
  const isPlain = (change: Sent) => change.lang === undefined
  const isOwn = (change: Sent) => change.page === undefined
  const goes = (change: Sent) => change.page === undefined || !isFileField(keyOf(change)) || showsFileAt(draft, keyOf(change), value)
  const onFiles = changed.filter((change) => !isOwn(change) && goes(change))
  // What the draft of a file holds besides, such as a caption written in the library, is not this tab's to send.
  const kept = since === undefined ? draft.kept : draft.kept.filter((change) => change.page === undefined)
  return [...changed.filter((change) => isPlain(change) && isOwn(change)), ...paths, ...onFiles, ...changed.filter((change) => !isPlain(change) && isOwn(change)), ...kept.map(({ page, field, lang, before, after }) => ({ page, field, lang, before, after }))]
}

/** Whether the draft brings the media file onto the Page: one of its own changes shows it. */
export const brings = (draft: Draft, file: string): boolean => changesOf(draft).some((change) => change.page === undefined && shows(change.after, file))

/** The number of Field changes. */
export const count = (draft: Draft): number => changesOf(draft).length

/** Whether two autosaves hold the same changes. */
export const sameChanges = (a: ReadonlyArray<Sent>, b: ReadonlyArray<Sent>) =>
  a.length === b.length && a.every((change) => b.some((other) => keyOf(other) === keyOf(change) && equal(other.after, change.after)))

/** All the draft last saw of the server's, as every request that builds on it names it. */
export const seen = ({ changeSet, rev, with: others }: Draft): Pick<Request, "changeSet" | "rev" | "with"> => ({ changeSet, rev, with: others })

/**
 * What the form holds, for a press that takes the draft out of the person's hands: publishing, planning, discarding.
 * The server puts nothing online that is not in this list, whatever the draft has heard of since it was read.
 */
export const held = (draft: Draft): Pick<Request, "changeSet" | "rev" | "changes"> => {
  const shown = changesOf(draft)
  // What the server's set says about a file stays in the list with the value the draft has for it, also where an update took away the Field that showed the file.
  const besides = Object.keys(draft.saved)
    .filter((key) => isFileField(key) && !equal(draft.values[key], draft.before[key]) && !shown.some((change) => keyOf(change) === key))
    .map((key) => ({ ...target(key), before: draft.before[key], after: draft.values[key] }))
  return { changeSet: draft.changeSet, rev: draft.rev, changes: [...shown, ...besides] }
}

/**
 * Whether the server's set says something about a file that the draft neither sent nor knew: the person wrote it
 * elsewhere, about a photo this Page has only now come to show. The form has to show it before anything goes on.
 */
export const heardOf = (draft: Draft, changeSet: ChangeSet | null, sent: Request): boolean =>
  (changeSet?.changes ?? []).some((change) => {
    const key = keyOf(change)
    const knew = key in draft.saved ? draft.saved[key] : draft.kept.find((kept) => keyOf(kept) === key)?.after
    return change.page !== undefined && !sent.changes.some((own) => keyOf(own) === key) && !equal(knew, change.after)
  })

/**
 * Whether the server's set says at each place of `unsaved` what it said there when the person typed. Then their words
 * go back without a question. Where it says something else by now, such as what they saved in another tab since, both
 * are offered. What is online at a place is another matter: that moved is a conflict, which the draft shows.
 */
export const standsAsTyped = (opened: Draft, unsaved: Unsaved): boolean =>
  Object.keys(unsaved.values).every((key) => {
    const kept = opened.kept.find((change) => keyOf(change) === key)
    const [says, said] = [key in opened.saved || kept !== undefined, key in unsaved.saved]
    return says === said && (!says || same(key, unsaved.saved[key], key in opened.saved ? opened.saved[key] : kept?.after))
  })

/** What the server holds at a key: its set's value, else the live one. */
export const onServer = (draft: Draft, key: string): unknown => (key in draft.saved ? draft.saved[key] : draft.before[key])

const NEVER = Symbol("never held")

/**
 * The autosave for the draft, or null when the server already holds it. A key whose value its
 * schema rejects sends what the server last saved for it, because the server refuses an invalid set.
 * `onTheirWay` are the changes of an autosave the server has not answered: what that says about a file goes out again
 * as it is now, since nobody knows whether the server took it.
 */
export const request = (draft: Draft, isValid: (key: string, value: unknown) => boolean, onTheirWay: ReadonlyArray<Sent> = []): Request | null => {
  const held = (key: string) => onServer(draft, key)
  const unheard = new Set(onTheirWay.map(keyOf))
  // A key that is back at its `before` asks for nothing, so it always goes out: that is how a change leaves the draft of a file.
  const sendable = (key: string) => isValid(key, meant(draft, key)) || equal(draft.values[key], draft.before[key])
  const changes = changesOf(draft, (key) => (sendable(key) ? draft.values[key] : held(key)), (key) => (unheard.has(key) ? NEVER : held(key)))
  // Deleting drops the changes the draft has no key for, so the server must hear of it.
  if (!draft.behind && sameChanges(changes, changesOf(draft, held, held)) && !(deletes(draft) && draft.kept.length > 0)) return null
  return { ...seen(draft), changes }
}

export * as Draft from "./Draft.ts"
