import * as Effect from "effect/Effect"
import * as Predicate from "effect/Predicate"
import * as Result from "effect/Result"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { PageTree } from "./PageTree.ts"

// The open Page: its Template's Fields, the draft, and what the server refused. One atom per Field
// path reads and writes its value, so typing re-renders only that Field, inside a list item too.

/** A value the server refused at a Field path. Its problem shows while the value stays the same. */
interface Refusal {
  readonly value: unknown
  readonly message: string
}

export interface Editing {
  readonly kind: "editing"
  readonly page: string
  readonly path: string
  readonly fields: ReadonlyArray<Dump.Field>
  /** The Site's Embeds, which rich text Fields hold. */
  readonly embeds: Dump.Embeds
  /** The Page's Fields as loaded, for those the Formular shows but does not edit. */
  readonly content: Readonly<Record<string, unknown>>
  /** The editor's set creates the Page, which is not live yet. */
  readonly created: boolean
  /** The languages the Site translates into, in each of which the Page has a slug. */
  readonly languages: ReadonlyArray<string>
  readonly draft: Draft
  readonly refused: Readonly<Record<string, Refusal>>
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

// The draft keys for the Page itself rather than one of its Fields: `$path`, `$page` and a slug in another language.
const isPageKey = (key: string) => key.startsWith("$") || key.includes(":")

/** What is wrong with a `$path` or a slug before the server sees it. */
const pageKeyProblem = (key: string, value: unknown) => {
  if (value === null) return undefined
  if (key === "$path") return Predicate.isString(value) && value.split("/").every(PageTree.isSlug) ? undefined : PageTree.NOT_A_SLUG
  if (key.endsWith(":$slug")) return Predicate.hasProperty(value, "value") && Predicate.isString(value.value) && PageTree.isSlug(value.value) ? undefined : PageTree.NOT_A_SLUG
  return undefined
}

/** Whether autosave may send a Field's value: its schema accepts it, and the server refused none of it. */
const isValid = (open: Editing, field: string, value: unknown) => {
  if (isPageKey(field)) return pageKeyProblem(field, value) === undefined && refusalAt(open, field, value) === undefined
  const definition = Dump.fieldAt(open.fields, field)
  return (
    (definition === undefined || !Dump.isEditable(definition) || Dump.problem(schemaOf(open, definition), value) === undefined) &&
    Object.keys(open.refused).every((path) => FieldPath.field(path) !== field || refusalAt(open, path, FieldPath.read(value, path)) === undefined)
  )
}

/** What is wrong at a Field path. A list's or a rich text's own problem leaves out those of its items and Embeds, which show at their Fields. */
const problemOf = (open: Editing, path: string, value: unknown) => {
  // The server words these refusals for the person.
  if (isPageKey(path)) return pageKeyProblem(path, value) ?? refusalAt(open, path, value)?.message
  const name = FieldPath.field(path)
  const field = Dump.fieldAt(open.fields, path, { value: valueAt(open, name), embeds: open.embeds })
  if (field === undefined) return undefined
  const refusal = refusalAt(open, path, value)
  const refused = refusal === undefined ? undefined : `Der Server nimmt das nicht an: ${refusal.message}`
  // An image the Formular picks has no schema here; the server's word on it still shows.
  if (!Dump.isEditable(field)) return refused
  const { schema } = ownSchemaOf(open, field)
  const own = schema === undefined ? undefined : Dump.problem(schema, value)
  return own ?? refused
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

export const hasProblemsAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open !== undefined && Object.entries(open.draft.values).some(([field, value]) => !isValid(open, field, value))
})

export const publishedAtom = Atom.make((get) => editing(get(openAtom))?.published ?? false)

/** What Publish does with the open Page besides its Field changes: create it, delete it, or neither. */
export const pageChangeAtom = Atom.make((get): "create" | "delete" | null => {
  const open = editing(get(openAtom))
  return open === undefined ? null : open.created ? "create" : Draft.deletes(open.draft) ? "delete" : null
})

const run = <A, E>(effect: Effect.Effect<A, E>) => Effect.runPromise(Effect.result(effect))

/** Problems the Formular can't show at a Field, such as one in a Translation, as one sentence. */
const listed = (problems: ReadonlyArray<Api.Problem>) => problems.map((problem) => (problem.code === undefined ? `${problem.field}: ${problem.message}` : problem.message)).join("; ")

/**
 * The server's problems at the keys the draft holds, each with the value the autosave sent there. A
 * refused delete is not one: the Page stays, so the Editor takes the delete back instead.
 */
const refusals = (open: Editing, request: Draft.Request, problems: ReadonlyArray<Api.Problem>) =>
  Object.fromEntries(
    problems.flatMap((problem) => {
      const key = problem.lang === undefined ? FieldPath.field(problem.field) : Draft.key(problem.field, problem.lang)
      const path = problem.lang === undefined ? problem.field : key
      const sent = request.changes.find((change) => Draft.key(change.field, change.lang) === key)
      return sent === undefined || key === "$page" || !(key in open.draft.before) ? [] : [[path, { value: FieldPath.read(sent.after, path), message: problem.message }]]
    }),
  )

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
  /** The open Page is gone, deleted or discarded; `notice` says so. */
  readonly onGone: (notice: string) => void
}) => {
  const { registry, csrf } = options
  const embeds = options.dump.embeds
  let timer: ReturnType<typeof setTimeout> | undefined
  let running: Promise<void> | undefined
  let again = false
  let inFlight: Draft.Request | undefined

  const current = () => editing(registry.get(openAtom))
  const requestOf = (open: Editing) => Draft.request(open.draft, (field, value) => isValid(open, field, value))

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
        case "Api.Offline":
          return registry.set(openAtom, { kind: "failed", page, message: "Die Seite ließ sich nicht laden. Lade das Panel neu, um es noch einmal zu versuchen." })
      }
    }
    const { path, page: content, changeSet } = result.success
    const created = result.success.created === true
    const fields = options.dump.templates[content.template]?.fields ?? []
    const languages = options.dump.languages.filter((lang) => lang !== options.dump.sourceLanguage)
    const slugs = Object.fromEntries(languages.map((lang) => [Draft.key("$slug", lang), content.translations?.[lang]?.$slug ?? null]))
    // A new Page is not live: its place and its Fields all change from nothing, and it cannot be deleted, only discarded.
    const live = { ...content.fields, ...slugs, $path: created ? null : path, ...(created ? {} : { $page: content }) }
    const keys = [...fields.filter(isDrafted).map((field) => field.name), ...Object.keys(slugs), "$path", ...(created ? [] : ["$page"])]
    registry.set(openAtom, {
      kind: "editing",
      page,
      path,
      fields,
      embeds,
      content: content.fields,
      created,
      languages,
      draft: Draft.make({ keys, live, changeSet }),
      refused: {},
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
      registry.update(openAtom, (open) => (editing(open)?.page === before.page ? updateDraft(open, (draft) => Draft.saved(draft, result.success, request)) : open))
      registry.set(savingAtom, "saved")
      return
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        return reloadAfterStale(before.page)
      case "Api.Unauthorized":
        return options.onUnauthorized()
      case "Api.Invalid": {
        const refusedDelete = result.failure.problems.find((problem) => problem.field === "$page")
        if (refusedDelete !== undefined && Draft.deletes(before.draft)) {
          registry.update(openAtom, (open) => (editing(open)?.page === before.page ? updateDraft(open, (draft) => keep(draft)) : open))
          registry.set(noticeAtom, refusedDelete.message)
          again = true
          return
        }
        const refused = refusals(before, request, result.failure.problems)
        if (Object.keys(refused).length > 0) {
          registry.update(openAtom, (open) => {
            const now = editing(open)
            return now?.page === before.page ? { ...now, refused: { ...now.refused, ...refused } } : open
          })
          // The next autosave leaves the refused values out.
          again = true
          return
        }
        registry.set(noticeAtom, `Der Server nimmt das nicht an: ${listed(result.failure.problems)}`)
        registry.set(savingAtom, "failed")
        return
      }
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
    if (Result.isSuccess(result) && Draft.deletes(target.draft)) {
      registry.set(openAtom, { kind: "none" })
      options.onPublished()
      return options.onGone("Die Seite ist gelöscht. Ihre alten Adressen antworten jetzt mit „Gibt es nicht mehr“.")
    }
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
      case "Api.Invalid":
        return registry.set(noticeAtom, `Veröffentlichen ging nicht: ${listed(result.failure.problems)}`)
      case "Api.Offline":
        return registry.set(noticeAtom, "Veröffentlichen hat nicht geklappt. Versuch es gleich noch einmal.")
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

  const settle = () => {
    registry.update(openAtom, (open) => (editing(open)?.draft.typing === null ? open : updateDraft(open, Draft.settle)))
    void flush()
  }

  /** Deletes the open Page at the next Publish, as one undo step. */
  const deletePage = () => {
    registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.editAll(Draft.settle(draft), { $page: null, $path: null })))
    void flush()
  }

  /** Takes a delete back, as one undo step. */
  const keepPage = () => {
    registry.update(openAtom, (open) => updateDraft(open, keep))
    void flush()
  }

  /** Throws away a new Page before it ever went live, with its editing Change set. */
  const discard = async () => {
    clearTimeout(timer)
    await running
    const target = current()
    if (target === undefined || !target.created) return
    const result = await run(Api.save({ csrf, page: target.page, request: { rev: target.draft.rev, changes: [] } }))
    if (Result.isFailure(result)) {
      if (result.failure._tag === "Api.Unauthorized") return options.onUnauthorized()
      return registry.set(noticeAtom, "Verwerfen hat nicht geklappt. Versuch es gleich noch einmal.")
    }
    registry.set(openAtom, { kind: "none" })
    options.onPublished()
    options.onGone("Die neue Seite ist verworfen.")
  }

  return { open, schedule, flush, flushOnExit, publish, changeItems, undo, settle, deletePage, keepPage, discard }
}

/** The Page's place and whole as before the delete, as one undo step. */
const keep = (draft: Draft) => Draft.editAll(Draft.settle(draft), { $page: draft.before.$page, $path: draft.before.$path })

/** Whether the draft holds a Field's value: the Formular edits it, or picks it, as an image. */
const isDrafted = (field: Dump.Field) => Dump.isEditable(field) || (field.type === "other" && field.of === "image")

export type Controller = ReturnType<typeof make>

export * as Editor from "./Editor.ts"
