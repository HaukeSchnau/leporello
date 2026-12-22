import * as Effect from "effect/Effect"
import * as Predicate from "effect/Predicate"
import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { Api } from "./Api.ts"
import { Downscale } from "./Downscale.ts"
import { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Library } from "./Library.ts"
import { PageTree } from "./PageTree.ts"
import { Sections } from "./Sections.ts"
import { ValueShape } from "./ValueShape.ts"

// The open record, a Page or a media file: its Fields, the draft, and what the server refused. One
// atom per Field path reads and writes its value, so typing re-renders only that Field, inside a list
// item too. A media file opens the same way, with its metadata Fields, so autosave, Schritt zurück,
// Publish and Rückgängig treat it as they treat a Page.

/** A value the server refused at a Field path. Its problem shows while the value stays the same. */
interface Refusal {
  readonly value: unknown
  readonly message: string
  /** The problem as the server sent it. */
  readonly problem: Api.Problem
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
  /** The Site's Section types, which sections Fields hold. */
  readonly kit: Dump.Kit
  /** The Site's Tones by name. */
  readonly tones: Dump.Shape["tones"]
  /** The Page's Fields as loaded, for those the Formular shows but does not edit. */
  readonly content: Readonly<Record<string, unknown>>
  /** The editor's set creates the Page, which is not live yet. */
  readonly created: boolean
  /** The languages the Site translates into, in each of which the Page has a slug. */
  readonly languages: ReadonlyArray<string>
  readonly draft: Draft
  readonly refused: Readonly<Record<string, Refusal>>
  /** The Fields of the draft a colleague changed on the live Site since they entered it. */
  readonly moved: ReadonlyArray<Api.Moved>
  /** Whole days since the draft was last saved, or null without a draft. */
  readonly days: number | null
  /** A "Rückgängig" that conflicted, which waits for the editor to resolve it. */
  readonly revert: Api.Revert | null
  readonly outcome: Outcome | null
  /** The open media file as the library shows it, or null for a Page. */
  readonly media: Api.MediaDetail | null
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
/**
 * What the person works on: a Section by its path, such as `inhalt/se_…`, or the Page itself (null).
 * The page preview, the outline rail and the fields card share it.
 */
export const selectionAtom = Atom.make<string | null>(null).pipe(Atom.keepAlive)
/** The Field the person works on, by its path. The card and the page canvas share it. */
export const fieldAtom = Atom.make<string | null>(null).pipe(Atom.keepAlive)
/** Counts the autosaves the server took, so the page preview renders the set again after each. */
export const savesAtom = Atom.make(0).pipe(Atom.keepAlive)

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

// A Field and the Embeds and Kit beside it come from one dump, so the Field alone keys its schema.
const memo = <A extends object>(make: (field: Dump.EditableField, open: Editing) => A) => {
  const known = new WeakMap<Dump.EditableField, A>()
  return (open: Editing, field: Dump.EditableField): A => {
    const hit = known.get(field)
    if (hit !== undefined) return hit
    const made = make(field, open)
    known.set(field, made)
    return made
  }
}

const schemaOf = memo((field, open) => Dump.valueSchema(field, open.embeds, open.kit))
const ownSchemaOf = memo((field) => ({ schema: Dump.ownSchema(field) }))

const refusalAt = (open: Editing, path: string, value: unknown) => {
  const refusal = open.refused[path]
  return refusal !== undefined && Draft.equal(refusal.value, value) ? refusal : undefined
}

// The draft keys for the record itself rather than one of its Fields: `$path`, `$page`, `$media`, `$file`,
// a value in another language, and a change on a media file a Page's set holds besides.
const isPageKey = (key: string) => key.startsWith("$") || key.includes(":") || key.startsWith("md_")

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

/** The Field a path names on the open record, or undefined when the draft holds none there. */
export const fieldOf = (open: Editing, path: string) => Dump.fieldAt(open.fields, path, { value: valueAt(open, FieldPath.field(path)), embeds: open.embeds, kit: open.kit })

/** A server problem with a part of a custom value, which the server names at the start of its message. */
const refusedPart = (field: Dump.CustomField, refusal: Refusal | undefined): ValueShape.Problem | undefined => {
  if (refusal === undefined) return undefined
  const part = ValueShape.locate(field.shape, refusal.problem.message)
  return part === undefined ? undefined : { path: part.path, message: Api.problemText({ ...refusal.problem, message: part.message }) }
}

/** What is wrong at a Field path. A list's or a rich text's own problem leaves out those of its items and Embeds, which show at their Fields. */
const problemOf = (open: Editing, path: string, value: unknown) => {
  // The server words these refusals for the person.
  if (isPageKey(path)) return pageKeyProblem(path, value) ?? refusalAt(open, path, value)?.message
  const field = fieldOf(open, path)
  const refusal = refusalAt(open, path, value)
  // A Section's Variant or Tone is no Field, but the server may refuse it.
  if (field === undefined) return refusal?.message
  const refused = field.type === "custom" && refusedPart(field, refusal) !== undefined ? undefined : refusal?.message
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

/** The problems with the parts of a custom Field's value, each at its part; the Field's own problem is its problemAtom's. */
export const partProblemsAtom = Atom.family((path: string) =>
  Atom.make((get): ReadonlyArray<ValueShape.Problem> => {
    const open = editing(get(openAtom))
    const field = open === undefined ? undefined : fieldOf(open, path)
    if (open === undefined || field?.type !== "custom") return []
    const value = valueAt(open, path)
    const refused = refusedPart(field, refusalAt(open, path, value))
    const own = value === null ? [] : ValueShape.problems(field.shape, value).filter((problem) => problem.path.length > 0)
    return refused === undefined ? own : [...own, refused]
  }),
)

export const embedsAtom = Atom.make((get) => editing(get(openAtom))?.embeds ?? {})

/** The selected Section's path while the draft still holds that Section, else null for the Page. */
export const selectedAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  const path = get(selectionAtom)
  if (open === undefined || path === null) return null
  const field = FieldPath.field(path)
  return Sections.read(field, open.draft.values[field], path) === null ? null : path
})

/** The Section a Field path lies in, or null for a Field of the Page itself. */
const sectionOf = (open: Editing, path: string) => {
  const [field, section] = path.split("/")
  return section !== undefined && open.fields.some((candidate) => candidate.name === field && candidate.type === "sections") ? `${field}/${section}` : null
}

/** The selected Field's path while it belongs to what is selected, else null. */
export const selectedFieldAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  const path = get(fieldAtom)
  return open !== undefined && path !== null && sectionOf(open, path) === get(selectedAtom) && fieldOf(open, path) !== undefined ? path : null
})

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

/** Whether the server holds the editor's set for the open Page: an autosave took it, and it is not published or emptied since. */
export const heldAtom = Atom.make((get) => (editing(get(openAtom))?.draft.rev ?? 0) > 0)

export const hasProblemsAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open !== undefined && Object.entries(open.draft.values).some(([field, value]) => !isValid(open, field, value))
})

/** Whether the open record is a media file rather than a Page. */
export const isMediaAtom = Atom.make((get) => (editing(get(openAtom))?.media ?? null) !== null)

/** What Publish does with the open record besides its Field changes: create it, delete it, or neither. */
export const pageChangeAtom = Atom.make((get): "create" | "delete" | null => {
  const open = editing(get(openAtom))
  return open === undefined ? null : open.created ? "create" : Draft.deletes(open.draft) ? "delete" : null
})

/** A Page the editor deleted with their last Publish, which "Rückgängig" brings back. */
export const goneAtom = Atom.make<{ readonly page: string; readonly id: string } | null>(null).pipe(Atom.keepAlive)

const run = <A, E>(effect: Effect.Effect<A, E>) => Effect.runPromise(Effect.result(effect))

/** Problems the Formular can't show at a Field, such as one in a Translation, as one sentence. */
const listed = (problems: ReadonlyArray<Api.Problem>) => problems.map((problem) => `${problem.field}: ${Api.problemText(problem)}`).join("; ")

/**
 * The server's problems at the keys the draft holds, each with the value the autosave sent there. A
 * refused delete is not one: the Page stays, so the Editor takes the delete back instead.
 */
const refusals = (open: Editing, request: Draft.Request, problems: ReadonlyArray<Api.Problem>) =>
  Object.fromEntries(
    problems.flatMap((problem) => {
      const key =
        problem.page !== undefined ? Draft.otherKey(problem.page, problem.field) : problem.lang === undefined ? FieldPath.field(problem.field) : Draft.key(problem.field, problem.lang)
      const path = problem.lang === undefined && problem.page === undefined ? problem.field : key
      const sent = request.changes.find((change) => Draft.keyOf(change) === key)
      // A stack goes out path by path, so the value sent at a path inside it is the draft's there.
      const stack = key in open.draft.stacks
      if ((sent === undefined && !stack) || key === "$page" || !(key in open.draft.before)) return []
      return [[path, { value: FieldPath.read(stack ? open.draft.values[key] : sent?.after, path), message: Api.problemText(problem), problem }]]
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
  /** When the session runs out. */
  readonly expiresAt: string | undefined
  readonly dump: Dump.Shape
  readonly onUnauthorized: () => void
  readonly onPublished: () => void
  /** The open record is gone, deleted or discarded; `notice` says so. */
  readonly onGone: (notice: string, record: string) => void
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
  // What to tell the person once the Page the panel is about to open has loaded.
  let arriving: string | null = null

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

  /**
   * The session is gone. One that ran out keeps the open Page's unsaved edits for the next login; one
   * that was ended, by disabling the account, a new password or logging out, takes them with it.
   */
  const unauthorized = () => {
    const page = current()?.page
    const ranOut = options.expiresAt !== undefined && Date.now() >= Date.parse(options.expiresAt)
    if (page !== undefined && !ranOut) dropBackup(page)
    options.onUnauthorized()
  }

  const failedToLoad = (page: string, failure: Api.Unauthorized | Api.Refused | Api.Invalid | Api.Stale | Api.Conflicted | Api.Offline) => {
    if (failure._tag === "Api.Unauthorized") return unauthorized()
    const message = failure._tag === "Api.Refused" ? failure.message : "Das ließ sich nicht laden. Lade das Panel neu, um es noch einmal zu versuchen."
    registry.set(openAtom, { kind: "failed", page, message })
  }

  /** Shows the record as loaded, with what an earlier session could not save brought back. */
  const opened = (loaded: Omit<Editing, "draft">, draft: Draft, notice: string | null) => {
    const lost = Object.fromEntries(Object.entries(readBackup(loaded.page)).filter(([key, value]) => key in draft.before && !Draft.equal(draft.values[key], value)))
    const restored = Object.keys(lost).length > 0
    registry.set(openAtom, { ...loaded, draft: restored ? Draft.restored(draft, lost) : draft })
    registry.set(savingAtom, "saved")
    registry.set(noticeAtom, restored ? "Was zuletzt nicht gespeichert werden konnte, ist wieder da und wird jetzt gespeichert." : (notice ?? arriving))
    arriving = null
    if (restored) schedule()
  }

  /** A media file opens with its metadata Fields, their Translations, its version and its record as a whole. */
  const openMedia = async (id: string, notice: string | null) => {
    const result = await run(Api.mediaFile(id))
    if (Result.isFailure(result)) return failedToLoad(id, result.failure)
    const detail = result.success
    const { record, changeSet } = detail
    const languages = options.dump.languages.filter((lang) => lang !== options.dump.sourceLanguage)
    const translated = languages.flatMap((lang) => detail.fields.map((field) => [Draft.key(field.name, lang), record.translations?.[lang]?.[field.name] ?? null] as const))
    const live = { ...record.fields, ...Object.fromEntries(translated), $file: record.file, $media: record }
    const keys = [...detail.fields.map((field) => field.name), ...translated.map(([key]) => key), "$file", "$media"]
    opened(
      {
        kind: "editing",
        page: id,
        path: "",
        fields: detail.fields,
        embeds,
        kit: options.dump.sectionTypes,
        tones: options.dump.tones,
        content: record.fields,
        created: false,
        languages,
        refused: {},
        moved: changeSet?.moved ?? [],
        days: changeSet?.days ?? null,
        revert: detail.revert,
        outcome: null,
        media: detail,
      },
      Draft.make({ keys, live, changeSet }),
      notice,
    )
  }

  const open = async (page: string, notice: string | null = null) => {
    clearTimeout(timer)
    // Publishing reopens the same record, which keeps what the person worked on.
    if (current()?.page !== page) registry.set(selectionAtom, null)
    registry.set(openAtom, { kind: "loading", page })
    if (page.startsWith("md_")) return openMedia(page, notice)
    const result = await run(Api.page(page))
    if (Result.isFailure(result)) return failedToLoad(page, result.failure)
    const { path, page: content, changeSet, revert } = result.success
    const created = result.success.created === true
    const fields = options.dump.templates[content.template]?.fields ?? []
    const languages = options.dump.languages.filter((lang) => lang !== options.dump.sourceLanguage)
    const slugs = Object.fromEntries(languages.map((lang) => [Draft.key("$slug", lang), content.translations?.[lang]?.$slug ?? null]))
    // A new Page is not live: its place and its Fields all change from nothing, and it cannot be deleted, only discarded.
    // The files the set deletes with the Page are keys of their own, as the set holds them.
    const others = (changeSet?.changes ?? []).filter((change) => change.page !== undefined)
    const live = {
      ...content.fields,
      ...slugs,
      $path: created ? null : path,
      ...(created ? {} : { $page: content }),
      ...Object.fromEntries(others.map((change) => [Draft.keyOf(change), change.before])),
    }
    const keys = [...fields.filter(isDrafted).map((field) => field.name), ...Object.keys(slugs), "$path", ...(created ? [] : ["$page"]), ...others.map(Draft.keyOf)]
    const stacks = fields.filter((field) => field.type === "sections").map((field) => field.name)
    const translations = Object.entries(content.translations ?? {}).flatMap(([lang, byPath]) => Object.keys(byPath).map((field) => ({ field, lang })))
    opened(
      {
        kind: "editing",
        page,
        path,
        fields,
        embeds,
        kit: options.dump.sectionTypes,
        tones: options.dump.tones,
        content: content.fields,
        created,
        languages,
        refused: {},
        moved: changeSet?.moved ?? [],
        days: changeSet?.days ?? null,
        revert,
        outcome: null,
        media: null,
      },
      Draft.make({ keys, live, changeSet, stacks, translations }),
      notice,
    )
  }

  const reloadAfterStale = (page: string) => {
    // This tab's edits give way to what the other tab saved, so they must not come back.
    dropBackup(page)
    return open(page, "In einem anderen Tab wurde diese Seite inzwischen gespeichert. Du siehst jetzt den neuesten Stand.")
  }

  /** Applies a saved set the server answered, unless a newer answer was applied already. */
  const apply = (page: string, number: number, changeSet: Api.ChangeSet | null, sent?: Draft.Request) => {
    if (number < applied) return
    applied = number
    registry.update(savesAtom, (saves) => saves + 1)
    registry.update(openAtom, (now) =>
      updateEditing(now, page, (editing) => ({
        ...editing,
        draft: Draft.saved(editing.draft, changeSet, sent),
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
      apply(before.page, number, result.success, request)
      registry.set(savingAtom, "saved")
      return
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        // A save sent as the tab hid overtook this one: reload what it saved, without a word.
        if (number < applied) return
        return reloadAfterStale(before.page)
      case "Api.Unauthorized":
        return unauthorized()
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
      if (result.failure._tag === "Api.Unauthorized") unauthorized()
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
    if (Result.isSuccess(result) && Draft.deletes(target.draft)) {
      registry.set(openAtom, { kind: "none" })
      options.onPublished()
      options.onGone(
        target.media === null ? "Die Seite ist gelöscht. Ihre alten Adressen antworten jetzt mit „Gibt es nicht mehr“." : "Die Datei ist aus der Mediathek gelöscht.",
        target.page,
      )
      return registry.set(goneAtom, { page: target.page, id: result.success })
    }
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
        return unauthorized()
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
        const key = Draft.keyOf(resolution)
        const moved = target.moved.find((entry) => Draft.keyOf(entry) === key)
        // A change the draft has no key for, such as a list item's Translation, comes back from the server as it is.
        return Draft.holds(target.draft, key) && moved !== undefined ? [{ key, keep: resolution.keep, now: moved.now }] : []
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
        return unauthorized()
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
        return unauthorized()
      case "Api.Refused":
        return registry.set(noticeAtom, result.failure.message)
      case "Api.Invalid":
        return registry.set(noticeAtom, `Rückgängig ging nicht: ${listed(result.failure.problems)}`)
      case "Api.Stale":
      case "Api.Offline":
        return registry.set(noticeAtom, "Rückgängig hat nicht geklappt. Versuch es gleich noch einmal.")
    }
  }

  /** "Rückgängig" for a Page the last Publish deleted: the Page comes back, and the panel opens it. */
  const revertGone = async () => {
    const gone = registry.get(goneAtom)
    if (gone === null) return
    const result = await run(Api.revert({ csrf, page: gone.page, id: gone.id }))
    if (Result.isFailure(result)) {
      if (result.failure._tag === "Api.Unauthorized") return unauthorized()
      // A conflict means someone put a Page there since: the panel can't show it without a Page to open.
      return registry.set(noticeAtom, result.failure._tag === "Api.Refused" ? result.failure.message : "Rückgängig hat nicht geklappt. Versuch es gleich noch einmal.")
    }
    registry.set(goneAtom, null)
    options.onPublished()
    // The route opens the record; the notice waits for it.
    const media = gone.page.startsWith("md_")
    arriving = media ? "Rückgängig gemacht. Die Datei ist wieder da." : "Rückgängig gemacht. Die Seite ist wieder da."
    window.location.hash = media ? `#/medien/${gone.page}` : `#/seiten/${gone.page}`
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

  /** Adds, moves, duplicates or removes Sections of the sections Field `field`, as one undo step. */
  const changeSections = (field: string, change: (sections: ReadonlyArray<Sections.Section>) => ReadonlyArray<Sections.Section>) => {
    registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.settle(Draft.edit(Draft.settle(draft), field, Sections.change(draft.values[field], change)))))
    void flush()
  }

  const select = (path: string | null) => {
    registry.set(selectionAtom, path)
    registry.set(fieldAtom, null)
  }

  /** Selects a Field, and with it its Section or the Page. */
  const selectField = (path: string) => {
    const open = current()
    if (open === undefined) return
    registry.set(selectionAtom, sectionOf(open, path))
    registry.set(fieldAtom, path)
  }

  const undo = () => {
    registry.update(openAtom, (open) => updateDraft(open, Draft.undo))
    schedule()
  }

  const redo = () => {
    registry.update(openAtom, (open) => updateDraft(open, Draft.redo))
    schedule()
  }

  /**
   * Ctrl+Z, Ctrl+Shift+Z and Ctrl+Y act on the panel's one undo history wherever the focus is, inside
   * an input and on the page canvas too, so typing a whole session in one Field stays one step.
   */
  const onHistoryKey = (event: KeyboardEvent) => {
    const key = event.key.toLowerCase()
    if (!(event.ctrlKey || event.metaKey) || event.altKey || (key !== "z" && key !== "y") || current() === undefined) return
    event.preventDefault()
    if (key === "y" || event.shiftKey) redo()
    else undo()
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

  /** Deletes a file together with the Page being deleted, or keeps it again, as one undo step. */
  const deleteWithPage = (file: string, along: boolean) => {
    const key = Draft.otherKey(file, "$media")
    registry.update(openAtom, (open) =>
      updateDraft(open, (draft) => {
        // The server stamps the file's record as `before`; until then any value but null stands for it.
        const held = Draft.withKeys(Draft.settle(draft), { [key]: file })
        return Draft.settle(Draft.edit(held, key, along ? null : held.before[key]))
      }),
    )
    void flush()
  }

  /** Deletes the open media file at the next Publish, as one undo step. */
  const deleteMedia = () => {
    registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.editAll(Draft.settle(draft), { $media: null })))
    void flush()
  }

  /** Makes a version of the open file current at the next Publish, as one undo step. */
  const useVersion = (version: Api.Version) => {
    registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.editAll(Draft.settle(draft), { $file: version })))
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
      if (result.failure._tag === "Api.Unauthorized") return unauthorized()
      return registry.set(noticeAtom, "Verwerfen hat nicht geklappt. Versuch es gleich noch einmal.")
    }
    registry.set(openAtom, { kind: "none" })
    options.onPublished()
    options.onGone("Die neue Seite ist verworfen.", target.page)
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

  /** What the person is told when a file could not be sent. */
  const unsent = (failure: Downscale.Unreadable | Api.Unauthorized | Api.Refused | Api.Invalid | Api.Stale | Api.Conflicted | Api.Offline): string => {
    switch (failure._tag) {
      case "Downscale.Unreadable":
        return "Diese Datei kann dein Browser nicht als Bild öffnen."
      case "Api.Unauthorized":
        unauthorized()
        return "Deine Sitzung ist abgelaufen."
      case "Api.Refused":
        return failure.message
      case "Api.Invalid":
      case "Api.Stale":
      case "Api.Conflicted":
      case "Api.Offline":
        return "Der Server ist gerade nicht erreichbar. Versuch es gleich noch einmal."
    }
  }

  /** What to tell the person once the record the panel is about to open has loaded. */
  const arrive = (notice: string | null) => {
    arriving = notice
  }

  /** A photo shrunk in the browser; a PDF goes as it is. */
  const prepared = (file: File) => (file.type === "application/pdf" ? Effect.succeed({ bytes: file, name: file.name }) : Downscale.shrink(file))

  /** Adds a file to the library, live at once. The answer is the new file, or what to tell the person. */
  const upload = async (file: File): Promise<Api.Uploaded | string> => {
    const result = await run(prepared(file).pipe(Effect.flatMap((ready) => Api.upload({ csrf, file: ready }))))
    if (Result.isFailure(result)) return unsent(result.failure)
    Library.added(registry, result.success.media)
    return result.success
  }

  /**
   * Stores a new version of the open file and makes it current in the draft, as one undo step. The
   * answer is what to tell the person, if anything.
   */
  const replace = async (file: File): Promise<string | null> => {
    const target = current()
    if (target === undefined) return null
    const result = await run(prepared(file).pipe(Effect.flatMap((ready) => Api.newVersion({ csrf, id: target.page, file: ready }))))
    if (Result.isFailure(result)) return unsent(result.failure)
    const { version, url, thumbnail } = result.success
    registry.update(openAtom, (now) =>
      updateEditing(now, target.page, (editing) => ({
        ...editing,
        // The new version shows before it is published, as the kept versions show theirs.
        media: editing.media === null ? null : { ...editing.media, versions: [{ version, url, thumbnail, current: false }, ...editing.media.versions] },
      })),
    )
    useVersion(version)
    return result.success.text === false ? PDF_UNREAD : null
  }

  return {
    open,
    arrive,
    upload,
    replace,
    schedule,
    flush,
    flushOnExit,
    publish,
    recheck,
    resolveMoved,
    revert,
    revertGone,
    cancelRevert,
    changeItems,
    changeSections,
    select,
    selectField,
    undo,
    redo,
    onHistoryKey,
    settle,
    deletePage,
    deleteWithPage,
    deleteMedia,
    useVersion,
    keepPage,
    discard,
    start,
  }
}

/**
 * The record as before the delete, as one undo step: a Page's place and whole with the files that
 * were to go along, or a file's record.
 */
const keep = (draft: Draft) =>
  Draft.editAll(
    Draft.settle(draft),
    Object.fromEntries(
      Object.keys(draft.before)
        .filter((key) => key === "$page" || key === "$path" || key === "$media" || key.startsWith("md_"))
        .map((key) => [key, draft.before[key]]),
    ),
  )

/** What the person is told about a PDF whose text Leporello could not read. */
export const PDF_UNREAD = "Den Text dieser PDF konnte Leporello nicht lesen. Die Suche findet sie über ihren Titel und ihre Beschreibung."


/** Whether the draft holds a Field's value: the Formular edits it, or picks it, as an image. */
const isDrafted = (field: Dump.Field) => Dump.isEditable(field) || (field.type === "other" && field.of === "image")

export type Controller = ReturnType<typeof make>

export * as Editor from "./Editor.ts"
