import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"

// The open Page: its Template's Fields, the draft, and what the server refused. One atom per Field
// path reads and writes its value, so typing re-renders only that Field, inside a list item too.

/** A value the server refused at a Field path. Its problem shows while the value stays the same. */
interface Refusal {
  readonly value: unknown
  readonly message: string
}

/** What the editor's last act on the live Site did: published the draft as `id`, or reverted that. */
export type Outcome = { readonly kind: "published"; readonly id: string } | { readonly kind: "reverted" }

export interface Editing {
  readonly kind: "editing"
  readonly page: string
  readonly path: string
  readonly fields: ReadonlyArray<Dump.Field>
  /** The Site's Embeds, which rich text Fields hold. */
  readonly embeds: Dump.Embeds
  /** The Page's Fields as loaded, for those the Formular shows but does not edit. */
  readonly content: Readonly<Record<string, unknown>>
  readonly draft: Draft
  readonly refused: Readonly<Record<string, Refusal>>
  /** The Fields of the draft a colleague changed on the live Site since they entered it. */
  readonly moved: ReadonlyArray<Api.Moved>
  /** Whole days since the draft was last saved, or null without a draft. */
  readonly days: number | null
  /** A "Rückgängig" that conflicted, which waits for the editor to resolve it. */
  readonly revert: Api.Revert | null
  readonly outcome: Outcome | null
}

export type Open =
  | { readonly kind: "none" }
  | { readonly kind: "loading"; readonly page: string }
  | { readonly kind: "failed"; readonly page: string; readonly message: string }
  | Editing

export type Saving = "saved" | "saving" | "failed"

export const openAtom = Atom.make<Open>({ kind: "none" }).pipe(Atom.keepAlive)
export const savingAtom = Atom.make<Saving>("saved").pipe(Atom.keepAlive)
/** A sentence for the person about what just happened, such as a reload after another tab saved. */
export const noticeAtom = Atom.make<string | null>(null).pipe(Atom.keepAlive)

const editing = (open: Open): Editing | undefined => (open.kind === "editing" ? open : undefined)

const updateDraft = (open: Open, f: (draft: Draft) => Draft): Open => {
  const current = editing(open)
  return current === undefined ? open : { ...current, draft: f(current.draft) }
}

const updateEditing = (open: Open, page: string, f: (editing: Editing) => Editing): Open => {
  const current = editing(open)
  return current?.page === page ? f(current) : open
}

const valueAt = (open: Editing, path: string) => {
  const field = FieldPath.field(path)
  return FieldPath.read(field in open.draft.values ? open.draft.values[field] : open.content[field], path)
}

/** Writes a Field's value at `path`: in a list item, the list's value changes. */
const writeAt = (draft: Draft, path: string, value: unknown) => {
  const field = FieldPath.field(path)
  return Draft.edit(draft, field, FieldPath.write(draft.values[field], path, value), path)
}

export const valueAtom = Atom.family((path: string) =>
  Atom.writable(
    (get) => {
      const open = editing(get(openAtom))
      return open === undefined ? null : valueAt(open, path)
    },
    (ctx, value: unknown) => ctx.set(openAtom, updateDraft(ctx.get(openAtom), (draft) => writeAt(draft, path, value))),
  ),
)

// A Field and the Embeds beside it come from one dump, so the Field alone keys its schema.
const memo = <A extends object>(make: (field: Dump.EditableField, embeds: Dump.Embeds) => A) => {
  const known = new WeakMap<Dump.EditableField, A>()
  return (open: Editing, field: Dump.EditableField): A => {
    const hit = known.get(field)
    if (hit !== undefined) return hit
    const made = make(field, open.embeds)
    known.set(field, made)
    return made
  }
}

const schemaOf = memo(Dump.valueSchema)
const ownSchemaOf = memo((field) => ({ schema: Dump.ownSchema(field) }))

const refusalAt = (open: Editing, path: string, value: unknown) => {
  const refusal = open.refused[path]
  return refusal !== undefined && Draft.equal(refusal.value, value) ? refusal : undefined
}

/** Whether autosave may send a Field's value: its schema accepts it, and the server refused none of it. */
const isValid = (open: Editing, field: string, value: unknown) => {
  const definition = Dump.fieldAt(open.fields, field)
  return (
    (definition === undefined || !Dump.isEditable(definition) || Dump.problem(schemaOf(open, definition), value) === undefined) &&
    Object.keys(open.refused).every((path) => FieldPath.field(path) !== field || refusalAt(open, path, FieldPath.read(value, path)) === undefined)
  )
}

/** What is wrong at a Field path. A list's or a rich text's own problem leaves out those of its items and Embeds, which show at their Fields. */
const problemOf = (open: Editing, path: string, value: unknown) => {
  const name = FieldPath.field(path)
  const field = Dump.fieldAt(open.fields, path, { value: valueAt(open, name), embeds: open.embeds })
  if (field === undefined || !Dump.isEditable(field)) return undefined
  const { schema } = ownSchemaOf(open, field)
  const own = schema === undefined ? undefined : Dump.problem(schema, value)
  return own ?? refusalAt(open, path, value)?.message
}

export const problemAtom = Atom.family((path: string) =>
  Atom.make((get) => {
    const open = editing(get(openAtom))
    return open === undefined ? undefined : problemOf(open, path, valueAt(open, path))
  }),
)

export const embedsAtom = Atom.make((get) => editing(get(openAtom))?.embeds ?? {})

export const countAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open === undefined ? 0 : Draft.count(open.draft)
})

export const canUndoAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open !== undefined && Draft.canUndo(open.draft)
})

export const canRedoAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open !== undefined && Draft.canRedo(open.draft)
})

export const movedAtom = Atom.make((get) => editing(get(openAtom))?.moved ?? [])

export const revertAtom = Atom.make((get) => editing(get(openAtom))?.revert ?? null)

export const outcomeAtom = Atom.make((get) => editing(get(openAtom))?.outcome ?? null)

export const daysAtom = Atom.make((get) => editing(get(openAtom))?.days ?? null)

export const hasProblemsAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open !== undefined && Object.entries(open.draft.values).some(([field, value]) => !isValid(open, field, value))
})

const run = <A, E>(effect: Effect.Effect<A, E>) => Effect.runPromise(Effect.result(effect))

/** Problems the Formular can't show at a Field, such as one in a Translation, as one sentence. */
const listed = (problems: ReadonlyArray<Api.Problem>) => problems.map((problem) => `${problem.field}: ${Api.problemText(problem)}`).join("; ")

/** The server's problems at the Fields the Formular edits, each with the value the autosave sent there. */
const refusals = (open: Editing, request: Draft.Request, problems: ReadonlyArray<Api.Problem>) =>
  Object.fromEntries(
    problems.flatMap((problem) => {
      const sent = problem.lang === undefined ? request.changes.find((change) => change.lang === undefined && change.field === FieldPath.field(problem.field)) : undefined
      return sent === undefined || !(sent.field in open.draft.before)
        ? []
        : [[problem.field, { value: FieldPath.read(sent.after, problem.field), message: Api.problemText(problem) }]]
    }),
  )

const Unsaved = Schema.Record(Schema.String, Schema.Unknown)

/** Every few seconds while a draft is open, the panel asks whether the live Site moved under it. */
const RECHECK_MS = 30_000

/**
 * Opens Pages, autosaves the open one, publishes it and takes a Publish back ("Rückgängig"). At most
 * one autosave is in flight; edits made meanwhile go out right after it, with the `rev` it returned.
 * What the server doesn't hold yet is kept in the browser too, so an expired session or a lost save
 * loses nothing: opening the Page again brings it back.
 */
export const make = (options: {
  readonly registry: AtomRegistry.AtomRegistry
  readonly csrf: string
  readonly account: string
  readonly dump: Dump.Shape
  readonly onUnauthorized: () => void
  readonly onPublished: () => void
}) => {
  const { registry, csrf } = options
  const embeds = options.dump.embeds
  let timer: ReturnType<typeof setTimeout> | undefined
  let running: Promise<void> | undefined
  let again = false
  let inFlight: Draft.Request | undefined
  // Saves are numbered as they are sent. An answer older than one already applied, or one a save
  // sent as the tab hid overtook, changes nothing.
  let sent = 0
  let applied = 0

  const current = () => editing(registry.get(openAtom))
  const requestOf = (open: Editing) => Draft.request(open.draft, (field, value) => isValid(open, field, value))

  // Local storage can be missing or full; the server copy is the one that counts.
  const backupKey = (page: string) => `leporello.unsaved.${options.account}.${page}`
  const readBackup = (page: string): Readonly<Record<string, unknown>> => {
    try {
      const stored = localStorage.getItem(backupKey(page))
      const value: unknown = stored === null ? null : JSON.parse(stored)
      return Schema.is(Unsaved)(value) ? value : {}
    } catch {
      return {}
    }
  }
  const writeBackup = (open: Editing) => {
    try {
      const unsaved = Draft.unsaved(open.draft)
      if (Object.keys(unsaved).length === 0) localStorage.removeItem(backupKey(open.page))
      else localStorage.setItem(backupKey(open.page), JSON.stringify(unsaved))
    } catch {
      // Without storage, an expired session still loses what it could not save.
    }
  }
  const dropBackup = (page: string) => {
    try {
      localStorage.removeItem(backupKey(page))
    } catch {
      // Nothing was stored.
    }
  }

  const open = async (page: string, notice: string | null = null) => {
    clearTimeout(timer)
    registry.set(openAtom, { kind: "loading", page })
    const result = await run(Api.page(page))
    if (Result.isFailure(result)) {
      switch (result.failure._tag) {
        case "Api.Unauthorized":
          return options.onUnauthorized()
        case "Api.Refused":
          return registry.set(openAtom, { kind: "failed", page, message: result.failure.message })
        case "Api.Invalid":
        case "Api.Stale":
        case "Api.Conflicted":
        case "Api.Offline":
          return registry.set(openAtom, { kind: "failed", page, message: "Die Seite ließ sich nicht laden. Lade das Panel neu, um es noch einmal zu versuchen." })
      }
    }
    const { path, page: content, changeSet, revert } = result.success
    const fields = options.dump.templates[content.template]?.fields ?? []
    const loaded = Draft.make({ fields: fields.filter(Dump.isEditable).map((field) => field.name), live: content.fields, changeSet })
    const lost = Object.fromEntries(Object.entries(readBackup(page)).filter(([field, value]) => field in loaded.before && !Draft.equal(loaded.values[field], value)))
    const restored = Object.keys(lost).length > 0
    registry.set(openAtom, {
      kind: "editing",
      page,
      path,
      fields,
      embeds,
      content: content.fields,
      draft: restored ? Draft.restored(loaded, lost) : loaded,
      refused: {},
      moved: changeSet?.moved ?? [],
      days: changeSet?.days ?? null,
      revert,
      outcome: null,
    })
    registry.set(savingAtom, "saved")
    registry.set(noticeAtom, restored ? "Was zuletzt nicht gespeichert werden konnte, ist wieder da und wird jetzt gespeichert." : notice)
    if (restored) schedule()
  }

  const reloadAfterStale = (page: string) => {
    // This tab's edits give way to what the other tab saved, so they must not come back.
    dropBackup(page)
    return open(page, "In einem anderen Tab wurde diese Seite inzwischen gespeichert. Du siehst jetzt den neuesten Stand.")
  }

  /** Applies a saved set the server answered, unless a newer answer was applied already. */
  const apply = (page: string, number: number, changeSet: Api.ChangeSet | null) => {
    if (number < applied) return
    applied = number
    registry.update(openAtom, (now) =>
      updateEditing(now, page, (editing) => ({
        ...editing,
        draft: Draft.saved(editing.draft, changeSet),
        moved: changeSet?.moved ?? [],
        days: changeSet?.days ?? null,
      })),
    )
  }

  const saveOnce = async () => {
    const before = current()
    const request = before === undefined ? null : requestOf(before)
    if (before === undefined) return
    if (request === null) return registry.set(savingAtom, "saved")
    registry.set(savingAtom, "saving")
    inFlight = request
    const number = ++sent
    const result = await run(Api.save({ csrf, page: before.page, request }))
    inFlight = undefined
    if (Result.isSuccess(result)) {
      apply(before.page, number, result.success)
      registry.set(savingAtom, "saved")
      return
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        // A save sent as the tab hid overtook this one: reload what it saved, without a word.
        if (number < applied) return
        return reloadAfterStale(before.page)
      case "Api.Unauthorized":
        return options.onUnauthorized()
      case "Api.Invalid": {
        const refused = refusals(before, request, result.failure.problems)
        if (Object.keys(refused).length > 0) {
          registry.update(openAtom, (open) => updateEditing(open, before.page, (now) => ({ ...now, refused: { ...now.refused, ...refused } })))
          // The next autosave leaves the refused values out.
          again = true
          return
        }
        registry.set(noticeAtom, `Speichern ging nicht: ${listed(result.failure.problems)}`)
        registry.set(savingAtom, "failed")
        return
      }
      case "Api.Conflicted":
      case "Api.Refused":
      case "Api.Offline":
        registry.set(savingAtom, "failed")
        clearTimeout(timer)
        timer = setTimeout(() => void flush(), 5000)
    }
  }

  const flush = (): Promise<void> => {
    clearTimeout(timer)
    if (running !== undefined) {
      again = true
      return running
    }
    running = (async () => {
      do {
        again = false
        await saveOnce()
      } while (again)
    })().finally(() => {
      running = undefined
    })
    return running
  }

  /** Saves the draft when typing pauses. */
  const schedule = () => {
    clearTimeout(timer)
    timer = setTimeout(() => void flush(), 600)
  }

  /**
   * Sends the draft as the tab goes away, in a request that outlives the tab. An autosave still in
   * flight is named, so the server takes this save on top of it whichever arrives first.
   */
  const flushOnExit = () => {
    const open = current()
    const request = open === undefined ? null : requestOf(open)
    if (open === undefined || request === null) return
    clearTimeout(timer)
    const number = ++sent
    void run(Api.save({ csrf, page: open.page, request, keepalive: true, ...(inFlight === undefined ? {} : { inFlight: inFlight.changes }) })).then((result) => {
      // A tab that only hid lives on, and its next autosave builds on this one.
      if (Result.isSuccess(result)) apply(open.page, number, result.success)
    })
  }

  /** Asks which Fields of the draft moved on the live Site, without touching the draft. */
  const recheck = async (): Promise<ReadonlyArray<Api.Moved>> => {
    const target = current()
    if (target === undefined || Draft.count(target.draft) === 0) return []
    const result = await run(Api.changeSet(target.page))
    if (Result.isFailure(result)) {
      if (result.failure._tag === "Api.Unauthorized") options.onUnauthorized()
      return target.moved
    }
    const moved = result.success?.moved ?? []
    registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, moved, days: result.success?.days ?? editing.days })))
    return moved
  }

  const publish = async () => {
    await flush()
    const target = current()
    if (target === undefined || Draft.count(target.draft) === 0) return
    // The live Site may have moved under the draft since the last look: then the editor decides first.
    if ((await recheck()).length > 0) return
    const result = await run(Api.publish({ csrf, page: target.page, rev: target.draft.rev }))
    if (Result.isSuccess(result)) {
      await open(target.page)
      registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, outcome: { kind: "published", id: result.success } })))
      return options.onPublished()
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        return reloadAfterStale(target.page)
      case "Api.Conflicted": {
        const moved = result.failure.changeSet?.moved ?? []
        return registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, moved })))
      }
      case "Api.Unauthorized":
        return options.onUnauthorized()
      case "Api.Refused":
        return registry.set(noticeAtom, result.failure.message)
      case "Api.Invalid":
        return registry.set(noticeAtom, `Veröffentlichen ging nicht: ${listed(result.failure.problems)}`)
      case "Api.Offline":
        return registry.set(noticeAtom, "Veröffentlichen hat nicht geklappt. Versuch es gleich noch einmal.")
    }
  }

  /** Resolves each Field of the draft that moved: keep the live value, or keep the editor's. */
  const resolveMoved = async (resolutions: ReadonlyArray<Api.Resolution>) => {
    await flush()
    const target = current()
    if (target === undefined) return
    const result = await run(Api.resolve({ csrf, page: target.page, rev: target.draft.rev, resolutions }))
    if (Result.isSuccess(result)) {
      const rebased = resolutions.flatMap((resolution) => {
        const moved = target.moved.find((entry) => entry.field === resolution.field && entry.lang === resolution.lang)
        return resolution.lang === undefined && moved !== undefined ? [{ field: resolution.field, keep: resolution.keep, now: moved.now }] : []
      })
      applied = ++sent
      return registry.update(openAtom, (now) =>
        updateEditing(now, target.page, (editing) => ({
          ...editing,
          draft: Draft.saved(Draft.resolved(editing.draft, rebased), result.success),
          moved: result.success?.moved ?? [],
          days: result.success?.days ?? null,
        })),
      )
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        return reloadAfterStale(target.page)
      case "Api.Unauthorized":
        return options.onUnauthorized()
      case "Api.Conflicted":
      case "Api.Invalid":
      case "Api.Refused":
      case "Api.Offline":
        return registry.set(noticeAtom, "Das ließ sich gerade nicht übernehmen. Versuch es gleich noch einmal.")
    }
  }

  /**
   * "Rückgängig": takes the last Publish back through a Change set that reverts it, or resolves and
   * publishes the revert that conflicted.
   */
  const revert = async (resolutions?: ReadonlyArray<Api.Resolution>) => {
    const target = current()
    const id = target?.revert?.reverts ?? (target?.outcome?.kind === "published" ? target.outcome.id : undefined)
    if (target === undefined || id === undefined) return
    const result = await run(Api.revert({ csrf, page: target.page, id, ...(resolutions === undefined ? {} : { resolutions }) }))
    if (Result.isSuccess(result)) {
      await open(target.page)
      registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, outcome: { kind: "reverted" } })))
      return options.onPublished()
    }
    switch (result.failure._tag) {
      case "Api.Conflicted": {
        const conflicted = result.failure.revert
        return registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, revert: conflicted })))
      }
      case "Api.Unauthorized":
        return options.onUnauthorized()
      case "Api.Refused":
        return registry.set(noticeAtom, result.failure.message)
      case "Api.Invalid":
        return registry.set(noticeAtom, `Rückgängig ging nicht: ${listed(result.failure.problems)}`)
      case "Api.Stale":
      case "Api.Offline":
        return registry.set(noticeAtom, "Rückgängig hat nicht geklappt. Versuch es gleich noch einmal.")
    }
  }

  /** Leaves the live Site as it is and drops the revert that conflicted. */
  const cancelRevert = async () => {
    const target = current()
    const id = target?.revert?.reverts
    if (target === undefined || id === undefined) return
    const result = await run(Api.cancelRevert({ csrf, page: target.page, id }))
    if (Result.isSuccess(result) || result.failure._tag === "Api.Refused") {
      registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, revert: null, outcome: null })))
    }
  }

  /** Adds, moves or removes a list's items, as one undo step. */
  const changeItems = (path: string, change: (items: ReadonlyArray<FieldPath.Item>) => ReadonlyArray<FieldPath.Item>) => {
    registry.update(openAtom, (open) =>
      updateDraft(open, (draft) => {
        const settled = Draft.settle(draft)
        const field = FieldPath.field(path)
        return Draft.settle(writeAt(settled, path, FieldPath.changeItems(FieldPath.read(settled.values[field], path), change)))
      }),
    )
    void flush()
  }

  const undo = () => {
    registry.update(openAtom, (open) => updateDraft(open, Draft.undo))
    schedule()
  }

  const redo = () => {
    registry.update(openAtom, (open) => updateDraft(open, Draft.redo))
    schedule()
  }

  const settle = () => {
    registry.update(openAtom, (open) => (editing(open)?.draft.typing === null ? open : updateDraft(open, Draft.settle)))
    void flush()
  }

  /**
   * Keeps what the server doesn't hold yet in the browser, and re-checks the draft against the live
   * Site now and then and whenever the window comes back. Returns what stops both.
   */
  const start = () => {
    const unsubscribe = registry.subscribe(openAtom, (now) => {
      const open = editing(now)
      if (open !== undefined) writeBackup(open)
    })
    const onFocus = () => void recheck()
    const interval = setInterval(onFocus, RECHECK_MS)
    window.addEventListener("focus", onFocus)
    return () => {
      unsubscribe()
      clearInterval(interval)
      window.removeEventListener("focus", onFocus)
    }
  }

  return { open, schedule, flush, flushOnExit, publish, recheck, resolveMoved, revert, cancelRevert, changeItems, undo, redo, settle, start }
}

export type Controller = ReturnType<typeof make>

export * as Editor from "./Editor.ts"
