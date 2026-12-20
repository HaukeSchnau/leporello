import * as Effect from "effect/Effect"
import * as Result from "effect/Result"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"

// The open Page: its Formular Fields, their value schemas from the dump, and the draft. One atom per
// Field path reads and writes its value, so typing re-renders only that Field.

export interface Editing {
  readonly kind: "editing"
  readonly page: string
  readonly path: string
  readonly fields: ReadonlyArray<Dump.TextField>
  readonly schemas: Readonly<Record<string, Dump.ValueSchema>>
  readonly draft: Draft
  /** True from a Publish until the next edit. */
  readonly published: boolean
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
  return current === undefined ? open : { ...current, draft: f(current.draft), published: false }
}

export const valueAtom = Atom.family((path: string) =>
  Atom.writable(
    (get) => editing(get(openAtom))?.draft.values[path] ?? null,
    (ctx, value: unknown) => ctx.set(openAtom, updateDraft(ctx.get(openAtom), (draft) => Draft.edit(draft, path, value))),
  ),
)

const problemOf = (open: Editing, path: string, value: unknown) => {
  const schema = open.schemas[path]
  return schema === undefined ? undefined : Dump.problem(schema, value)
}

export const problemAtom = Atom.family((path: string) =>
  Atom.make((get) => {
    const open = editing(get(openAtom))
    return open === undefined ? undefined : problemOf(open, path, open.draft.values[path])
  }),
)

export const countAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open === undefined ? 0 : Draft.count(open.draft)
})

export const canUndoAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open !== undefined && Draft.canUndo(open.draft)
})

export const hasProblemsAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open !== undefined && Object.entries(open.draft.values).some(([path, value]) => problemOf(open, path, value) !== undefined)
})

export const publishedAtom = Atom.make((get) => editing(get(openAtom))?.published ?? false)

const run = <A, E>(effect: Effect.Effect<A, E>) => Effect.runPromise(Effect.result(effect))

/**
 * Opens Pages, autosaves the open one and publishes it. At most one autosave is in flight; edits
 * made meanwhile go out right after it, with the `rev` it returned.
 */
export const make = (options: {
  readonly registry: AtomRegistry.AtomRegistry
  readonly csrf: string
  readonly dump: Dump.Shape
  readonly onUnauthorized: () => void
  readonly onPublished: () => void
}) => {
  const { registry, csrf } = options
  let timer: ReturnType<typeof setTimeout> | undefined
  let running: Promise<void> | undefined
  let again = false
  let inFlight: Draft.Request | undefined

  const current = () => editing(registry.get(openAtom))
  const requestOf = (open: Editing) => Draft.request(open.draft, (path, value) => problemOf(open, path, value) === undefined)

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
        case "Api.Stale":
        case "Api.Offline":
          return registry.set(openAtom, { kind: "failed", page, message: "Die Seite ließ sich nicht laden. Lade das Panel neu, um es noch einmal zu versuchen." })
      }
    }
    const { path, page: content, changeSet } = result.success
    const template = options.dump.templates[content.template]
    const fields = (template?.fields ?? []).filter(Dump.isText)
    const schema = template === undefined ? undefined : Dump.fieldsSchema(template)
    registry.set(openAtom, {
      kind: "editing",
      page,
      path,
      fields,
      schemas: Object.fromEntries(fields.flatMap((field) => {
        const value = schema?.fields[field.name]
        return value === undefined ? [] : [[field.name, value]]
      })),
      draft: Draft.make({ paths: fields.map((field) => field.name), live: content.fields, changeSet }),
      published: false,
    })
    registry.set(savingAtom, "saved")
    registry.set(noticeAtom, notice)
  }

  const reloadAfterStale = (page: string) =>
    open(page, "In einem anderen Tab wurde diese Seite inzwischen gespeichert. Du siehst jetzt den neuesten Stand.")

  const saveOnce = async () => {
    const before = current()
    const request = before === undefined ? null : requestOf(before)
    if (before === undefined) return
    if (request === null) return registry.set(savingAtom, "saved")
    registry.set(savingAtom, "saving")
    inFlight = request
    const result = await run(Api.save({ csrf, page: before.page, request }))
    inFlight = undefined
    if (Result.isSuccess(result)) {
      registry.update(openAtom, (open) => (editing(open)?.page === before.page ? updateDraft(open, (draft) => Draft.saved(draft, result.success)) : open))
      registry.set(savingAtom, "saved")
      return
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        return reloadAfterStale(before.page)
      case "Api.Unauthorized":
        return options.onUnauthorized()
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

  /** Sends the draft as the tab goes away, in a request that outlives the tab. */
  const flushOnExit = () => {
    const open = current()
    const request = open === undefined ? null : requestOf(open)
    if (open === undefined || request === null) return
    clearTimeout(timer)
    // An autosave still in flight will move the rev on: by one, or back to 0 when it empties the set.
    const rev = inFlight === undefined ? request.rev : inFlight.changes.length === 0 ? 0 : inFlight.rev + 1
    Effect.runFork(Api.save({ csrf, page: open.page, request: { ...request, rev }, keepalive: true }))
  }

  const publish = async () => {
    await flush()
    const target = current()
    if (target === undefined || Draft.count(target.draft) === 0) return
    const result = await run(Api.publish({ csrf, page: target.page, rev: target.draft.rev }))
    if (Result.isSuccess(result)) {
      await open(target.page)
      registry.update(openAtom, (now) => {
        const reopened = editing(now)
        return reopened?.page === target.page ? { ...reopened, published: true } : now
      })
      return options.onPublished()
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        return reloadAfterStale(target.page)
      case "Api.Unauthorized":
        return options.onUnauthorized()
      case "Api.Refused":
        return registry.set(noticeAtom, result.failure.message)
      case "Api.Offline":
        return registry.set(noticeAtom, "Veröffentlichen hat nicht geklappt. Versuch es gleich noch einmal.")
    }
  }

  const undo = () => {
    registry.update(openAtom, (open) => updateDraft(open, Draft.undo))
    schedule()
  }

  const settle = () => {
    registry.update(openAtom, (open) => (editing(open)?.draft.typing === null ? open : updateDraft(open, Draft.settle)))
    void flush()
  }

  return { open, schedule, flush, flushOnExit, publish, undo, settle }
}

export type Controller = ReturnType<typeof make>

export * as Editor from "./Editor.ts"
