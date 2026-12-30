import * as Effect from "effect/Effect"
import * as Predicate from "effect/Predicate"
import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import * as Atom from "effect/reactivity/Atom"
import type * as AtomRegistry from "effect/reactivity/AtomRegistry"
import { AltText } from "./AltText.ts"
import { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Files } from "./Files.ts"
import type { Kind } from "./Kind.ts"
import { Library } from "./Library.ts"
import { Link } from "./Link.ts"
import { Lists } from "./Lists.ts"
import { Lost } from "./Lost.ts"
import type { Names } from "./Names.ts"
import { Online } from "./Online.ts"
import { PageTree } from "./PageTree.ts"
import { Panel } from "./Panel.ts"
import { RichText } from "./RichText.ts"
import { Sections } from "./Sections.ts"
import { Uploads } from "./Uploads.ts"
import { ValueShape } from "./ValueShape.ts"
import { Versions } from "./Versions.ts"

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
export type Outcome =
  | {
      readonly kind: "published"
      readonly id: string
      /** When, in milliseconds. */
      readonly at: number
      /** The record with the draft that went live, so "Rückgängig" can say what it takes back. */
      readonly draft: Editing
    }
  /** Took the Page off the Website as `id`, which "Rückgängig" takes back. */
  | { readonly kind: "offline"; readonly id: string }
  /** `earlier`: an entry of the history, after which others may have changed more. */
  | { readonly kind: "reverted"; readonly earlier: boolean; readonly again: boolean }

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
  /** The Site's named colours. */
  readonly colours: Readonly<Record<string, string>>
  /** The Page's Fields as loaded, for those the Formular shows but does not edit. */
  readonly content: Readonly<Record<string, unknown>>
  /** The editor's set creates the Page, which is not live yet. */
  readonly created: boolean
  /** The files on the Page whose texts are somebody else's by now. */
  readonly closed: ReadonlyArray<string>
  /** The live Status as the server last said it, or null for a Page that is not live yet. A media file's is always `listed`. */
  readonly live: string | null
  /** What the Status of a Page that is offline was before, which it comes back as. */
  readonly cameFrom: string | null
  /** The languages the Site translates into, in each of which the Page has a slug. */
  readonly languages: ReadonlyArray<string>
  readonly draft: Draft
  readonly refused: Readonly<Record<string, Refusal>>
  /** The Fields of the draft a colleague changed on the live Site since they entered it. */
  readonly moved: ReadonlyArray<Api.Moved>
  /** Who did, by name, where the server knows. */
  readonly movedBy: string | null
  /** What colleagues have open on the record. */
  readonly others: ReadonlyArray<Api.TeamDraft>
  /** Names the live state that was loaded, so that a look tells whether someone published since. */
  readonly shows: string | null
  /** Whole days since the draft was last saved, or null without a draft. */
  readonly days: number | null
  /** A "Rückgängig" that conflicted, which waits for the editor to resolve it. */
  readonly revert: Api.Revert | null
  readonly outcome: Outcome | null
  /** What is translated on the Page and what is not, as the server last answered. Empty for a media file. */
  readonly translations: Api.TranslationStates
  /** The open media file as the library shows it, or null for a Page. */
  readonly media: Api.MediaDetail | null
  /** Unsaved edits the browser keeps that were made on another state of the set than the server's: the person decides on each. */
  readonly offered: ReadonlyArray<Copy>
  /** Unsaved edits the browser keeps for Fields the Schema no longer has: the person copies what they need. */
  readonly gone: ReadonlyArray<Gone>
  /** Whether `gone` still lies in the server's draft, since the browser could not keep it. The draft goes online once the person has dismissed it. */
  readonly holdsGone: boolean
}

/** Edits the server does not hold, as the browser keeps them. `key` is where, and the set is the one they were made on. */
export interface Copy extends Draft.Unsaved {
  readonly key: string
  readonly changeSet: string | null
  readonly rev: number
  /** Whether the person was asked about it already. Then only they put it back, also when the server is at that set again. */
  readonly offered: boolean
  /** What the Field at each path was called, for the day the Schema has it no more. */
  readonly labels: Readonly<Record<string, string>>
}

/** An unsaved edit whose Field is gone, in the copy at `key`. */
export interface Gone {
  readonly key: string
  readonly path: string
  readonly label: string
  readonly value: unknown
}

/** A record whose last edits the server does not have, by its ID, with its title where the panel knows it. */
export interface Unsaved {
  readonly page: string
  readonly title: string | null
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
/** The language the person works in on every Surface: one the Site translates into, or null for German. */
export const languageAtom = Atom.make<string | null>(null).pipe(Atom.keepAlive)
/** The path of the Field to put the cursor in once it shows, such as one picked from the list of what to translate. */
export const focusAtom = Atom.make<string | null>(null).pipe(Atom.keepAlive)
/**
 * What someone clicked on the page to get there: the words whose place in that Field the cursor goes to, or
 * `beside` for a word of the template, which shows the Field and leaves the keyboard alone.
 */
export type Clicked = { readonly shown: string; readonly offset: number } | "beside" | null
export const clickedAtom = Atom.make<Clicked>(null).pipe(Atom.keepAlive)

/** The path of the list item just added, or of the list of lines that is to begin one, until it has come into view and taken the cursor. */
export const addedAtom = Atom.make<string | null>(null).pipe(Atom.keepAlive)
/** The count of `savesAtom` that the page beside the form shows, or null while there is no such page. */
export const renderedAtom = Atom.make<number | null>(null).pipe(Atom.keepAlive)
/** Where an undo, a redo or a discarded draft last changed the open record, a new value each time. */
export const broughtBackAtom = Atom.make<{ readonly path: string } | null>(null).pipe(Atom.keepAlive)
/** Whether the open record is being read again, after a Publish for one: it stays on the screen meanwhile, and takes no edits. */
export const reopeningAtom = Atom.make(false).pipe(Atom.keepAlive)
/** What a press is doing to the open record until the server has answered, for the bar to say at once. */
export type Doing = "publish" | "plan" | "revert" | "again" | "offline" | "online" | "discard"
export const doingAtom = Atom.make<Doing | null>(null).pipe(Atom.keepAlive)
/**
 * The Field paths and draft keys the person has left once, or was led to: only there does the card say what is
 * wrong. What someone is about to write is no mistake yet.
 */
export const leftFieldsAtom = Atom.make<ReadonlySet<string>>(new Set<string>()).pipe(Atom.keepAlive)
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

const { translatedValue } = Draft

/** The value a draft holds at a path; in another language, the Translation's own value, without its source. */
const valueIn = (draft: Draft, path: string) => {
  const translation = FieldPath.translation(path)
  return translation === undefined ? FieldPath.read(draft.values[FieldPath.field(path)], path) : FieldPath.read(translatedValue(draft.values[translation.key]), translation.inner)
}

const valueAt = (open: Editing, path: string) => {
  if (path.startsWith("md_")) return open.draft.values[path] ?? null
  if (FieldPath.translation(path) !== undefined) return valueIn(open.draft, path)
  const field = FieldPath.field(path)
  return FieldPath.read(field in open.draft.values ? open.draft.values[field] : open.content[field], path)
}

/**
 * Writes a Translation's value. Without a source, the server takes it as made from the German it is
 * saved with. Back at the live value it is the live Translation again, with the German that was made from.
 */
const writeTranslation = (draft: Draft, path: string, { key, inner }: FieldPath.Translation, value: unknown) => {
  const held = Draft.withKeys(draft, { [key]: null })
  const before = held.before[key]
  const next = FieldPath.write(translatedValue(held.values[key]), inner, value)
  return Draft.edit(held, key, next === null ? null : Draft.equal(next, translatedValue(before)) ? before : { value: next }, path)
}

/** Writes a Field's value at `path`: in a list item, the list's value changes. */
const writeAt = (draft: Draft, path: string, value: unknown) => {
  const translation = FieldPath.translation(path)
  if (translation !== undefined) return writeTranslation(draft, path, translation, value)
  const field = FieldPath.field(path)
  return Draft.edit(draft, field, FieldPath.write(draft.values[field], path, value), path)
}

/** A new Page's title, and with it the address, which follows it until the person writes one of their own. */
const withAddress = (draft: Draft, page: string, title: unknown, pages: ReadonlyArray<Api.PageSummary>): Draft => {
  const path = draft.values["$path"]
  const slug = PageTree.slugFor(Predicate.isString(title) ? title : "")
  const before = Predicate.isString(draft.values["title"]) ? draft.values["title"] : ""
  if (!Predicate.isString(path) || slug === "" || !PageTree.isMadeFrom(PageTree.slug(path), before)) return Draft.edit(draft, "title", title)
  const under = PageTree.parent(path)
  const others = pages.filter((other) => other.id !== page)
  return Draft.editAlong(draft, { title, $path: PageTree.join(under, PageTree.freeSlug(others, under, slug)) }, "title")
}

export const valueAtom = Atom.family((path: string) =>
  Atom.writable(
    (get) => {
      const open = editing(get(openAtom))
      return open === undefined ? null : valueAt(open, path)
    },
    (ctx, value: unknown) => {
      const open = ctx.get(openAtom)
      const auth = ctx.get(Panel.authAtom)
      ctx.set(openAtom, updateDraft(open, (draft) => (open.kind === "editing" && open.created && path === "title" ? withAddress(draft, open.page, value, auth.kind === "in" ? auth.pages : []) : writeAt(draft, path, value))))
    },
  ),
)

/** The date that the one at a path is the end of, "" while that is empty, or null for a date that ends none. */
export const startAtom = Atom.family((path: string) =>
  Atom.make((get): string | null => {
    const open = editing(get(openAtom))
    const field = open === undefined || FieldPath.translation(path) !== undefined ? undefined : fieldOf(open, path)
    if (open === undefined || field?.type !== "date" || field.after === undefined || isHidden(open, siblingOf(path, field.after))) return null
    const start = valueAt(open, siblingOf(path, field.after))
    return Predicate.isString(start) ? start : ""
  }),
)

/** Whether the end at `path` changed only because its start moved by as many days. */
export const alongAtom = Atom.family((path: string) =>
  Atom.make((get): boolean => {
    const open = editing(get(openAtom))
    return open !== undefined && isAlong(open, path)
  }),
)

const isAlong = (open: Editing, path: string): boolean => {
  const field = FieldPath.translation(path) === undefined ? fieldOf(open, path) : undefined
  if (field?.type !== "date" || field.after === undefined || open.created) return false
  const was = { ...open, draft: { ...open.draft, values: open.draft.before } }
  const [start, end] = [siblingOf(path, field.after), path].map((at) => [valueAt(was, at), valueAt(open, at)] as const)
  const [from, to] = start ?? []
  return Predicate.isString(from) && Predicate.isString(to) && Predicate.isString(end?.[0]) && end[1] !== end[0] && movedBy(end[0], from, to) === end[1]
}

/** Whether the other entries of the list around a link Field all lead to other websites, so that this one most likely does. */
export const besideWebsitesAtom = Atom.family((path: string) =>
  Atom.make((get): boolean => {
    const [, list, item, name] = /^(.+)\/(it_[^/]+)\/([^/]+)$/.exec(path) ?? []
    const open = editing(get(openAtom))
    if (open === undefined || list === undefined || name === undefined) return false
    const others = FieldPath.items(valueAt(open, list)).flatMap((other) => (other.id === item || typeof other.fields[name] !== "string" ? [] : [other.fields[name]]))
    return others.length > 0 && others.every((href) => Link.kindOf(href) === "web")
  }),
)

/** The path of the Field `name` beside the one at `path`. */
const siblingOf = (path: string, name: string) => `${path.slice(0, path.lastIndexOf("/") + 1)}${name}`

/** The alt text of a media file a Page's draft shows: the draft's, or else the live one. */
export const altAtom = Atom.family((file: string) =>
  Atom.writable(
    (get): unknown => {
      const values = editing(get(openAtom))?.draft.values ?? {}
      const key = AltText.key(file)
      return key in values ? values[key] : Library.alt(get(Library.libraryAtom), file)
    },
    (ctx, value: string | null) => {
      const open = editing(ctx.get(openAtom))
      if (open === undefined) return
      const key = AltText.key(file)
      const held = Draft.withKeys(open.draft, { [key]: Library.alt(ctx.get(Library.libraryAtom), file) })
      // The server refused the image for want of alt text, so with new alt text it goes out again.
      const refused = Object.fromEntries(Object.entries(open.refused).filter(([, refusal]) => refusal.value !== file))
      ctx.set(openAtom, { ...open, refused, draft: Draft.edit(held, key, value) })
    },
  ),
)

/** The point that stays visible of a photo a Page's draft shows: the draft's, or else the live one. */
export const pointAtom = Atom.family((file: string) =>
  Atom.writable(
    (get): unknown => {
      const values = editing(get(openAtom))?.draft.values ?? {}
      const key = AltText.point(file)
      return key in values ? values[key] : Library.point(get(Library.libraryAtom), file)
    },
    (ctx, value: unknown) => {
      const key = AltText.point(file)
      const live = Library.point(ctx.get(Library.libraryAtom), file)
      ctx.set(openAtom, updateDraft(ctx.get(openAtom), (draft) => Draft.settle(Draft.edit(Draft.withKeys(draft, { [key]: live }), key, value))))
    },
  ),
)

/** The ID of the open record. */
export const recordAtom = Atom.make((get) => editing(get(openAtom))?.page ?? null)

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

/** Whether the server refused what a Field's `value` holds at `inner`. A refusal in a list entry or Section that is gone, or in a Field that hides, counts no more. */
const isRefusedIn = (open: Editing, path: string, value: unknown, inner: string) => FieldPath.has(value, inner) && refusalAt(open, path, FieldPath.read(value, inner)) !== undefined && !isHidden(open, path)

// The draft keys for the record itself rather than one of its Fields: `$path`, `$page`, `$media`, `$file`,
// a slug in another language, and a change on a media file a Page's set holds besides.
const isPageKey = (key: string) => key.startsWith("$") || key.endsWith(":$slug") || key.startsWith("md_")

/** What is wrong with a `$path` or a slug before the server sees it. */
const pageKeyProblem = (key: string, value: unknown) => {
  if (value === null) return undefined
  if (key === "$path") return Predicate.isString(value) && value.split("/").every(PageTree.isSlug) ? undefined : PageTree.NOT_A_SLUG
  if (key.endsWith(":$slug")) return Predicate.hasProperty(value, "value") && Predicate.isString(value.value) && PageTree.isSlug(value.value) ? undefined : PageTree.NOT_A_SLUG
  return undefined
}

/** The Page's own values, by Field. */
const within = (open: Editing): Dump.Within => ({ values: { ...open.content, ...open.draft.values }, embeds: open.embeds, kit: open.kit })

/** What a path inside a Translation is read against: the Translation's own value as its only Field. */
const withinTranslation = (open: Editing, key: string): Dump.Within => ({ values: { [FieldPath.VALUE]: valueAt(open, key) }, embeds: open.embeds })

/** Whether another Field's value hides the Field a path names, or what holds it. */
const isHidden = (open: Editing, path: string): boolean => {
  if (isPageKey(path)) return false
  const translation = FieldPath.translation(path)
  if (Dump.isHidden(open.fields, translation?.field ?? path, within(open))) return true
  const field = translation === undefined || translation.inner === FieldPath.VALUE ? undefined : fieldOf(open, translation.key)
  return translation !== undefined && field !== undefined && Dump.isHidden([{ ...field, name: FieldPath.VALUE }], translation.inner, withinTranslation(open, translation.key))
}

/** Whether a Field shows by what the draft changes: as the server has the record, another one hides it. */
const isRevealed = (open: Editing, path: string) =>
  !isHidden(open, path) && Dump.isHidden(open.fields, path, { ...within(open), values: { ...open.content, ...open.draft.before, ...open.draft.saved } })

/** Whether another Field's value hides the one at a path, so that nothing shows it, asks for it or checks it. */
export const hiddenAtom = Atom.family((path: string) =>
  Atom.make((get) => {
    const open = editing(get(openAtom))
    return open !== undefined && isHidden(open, path)
  }),
)

/** Whether autosave may send a Translation's value. No Translation is always fine, and one whose Section or list item is gone goes with it. */
const isValidTranslation = (open: Editing, { key, field }: FieldPath.Translation, value: unknown) => {
  if (value === null || !FieldPath.has(open.draft.values[FieldPath.field(field)], field)) return true
  const definition = fieldOf(open, key)
  return (
    (definition === undefined || !Dump.isEditable(definition) || Dump.problem(schemaOf(open, definition), value) === undefined) &&
    Object.keys(open.refused).every((path) => {
      const refused = FieldPath.translation(path)
      return refused?.key !== key || !isRefusedIn(open, path, value, refused.inner)
    })
  )
}

/** Whether autosave may send a Field's value: its schema accepts it, and the server refused none of it. */
const isValid = (open: Editing, field: string, value: unknown) => {
  if (isPageKey(field)) return pageKeyProblem(field, value) === undefined && !(value === null && AltText.requiring(open, field) !== undefined) && refusalAt(open, field, value) === undefined
  if (isHidden(open, field)) return true
  const translation = FieldPath.translation(field)
  if (translation !== undefined) return isValidTranslation(open, translation, translatedValue(value))
  const definition = Dump.fieldAt(open.fields, field)
  return (
    (definition === undefined || !Dump.isEditable(definition) || Dump.problem(schemaOf(open, definition), value) === undefined) &&
    (definition === undefined || Dump.endProblem(definition, open.fields, { ...within(open).values, [field]: value }) === undefined) &&
    Object.keys(open.refused).every((path) => FieldPath.field(path) !== field || !isRefusedIn(open, path, value, path))
  )
}

/** The Field a path names on the open record, or undefined when the draft holds none there. */
export const fieldOf = (open: Editing, path: string): Dump.Field | undefined => {
  const translation = FieldPath.translation(path)
  const at = translation?.field ?? path
  const field = Dump.fieldAt(open.fields, at, within(open))
  // An Embed inside a Translation is the Translation's own.
  return field === undefined || translation === undefined || translation.inner === FieldPath.VALUE
    ? field
    : Dump.fieldAt([{ ...field, name: FieldPath.VALUE }], translation.inner, withinTranslation(open, translation.key))
}

/** A server problem with a part of a custom value, which the server names at the start of its message. */
const refusedPart = (field: Dump.CustomField, refusal: Refusal | undefined): ValueShape.Problem | undefined => {
  if (refusal === undefined) return undefined
  const part = ValueShape.locate(field.shape, refusal.problem.message)
  return part === undefined ? undefined : { path: part.path, message: Api.problemText({ ...refusal.problem, message: part.message }, true) }
}

/**
 * What is wrong at a Field path, and before the person has left it (`isLeft`) only a value the server refused. A
 * list's or a rich text's own problem leaves out those of its items and Embeds, which show at their Fields.
 */
const problemOf = (open: Editing, path: string, value: unknown, isLeft: boolean) => {
  // The server words these refusals for the person.
  if (isPageKey(path)) return (isLeft ? pageKeyProblem(path, value) : undefined) ?? refusalAt(open, path, value)?.message
  const field = fieldOf(open, path)
  // That a Field is still empty is no news from the server either.
  const refusal = value === null && !isLeft && field !== undefined ? undefined : refusalAt(open, path, value)
  // A Section's Variant or Tone is no Field, but the server may refuse it.
  if (field === undefined) return refusal?.message
  const refused = field.type === "custom" && refusedPart(field, refusal) !== undefined ? undefined : refusal?.message
  // An image the Formular picks has no schema here; the server's word on it still shows.
  if (!Dump.isEditable(field)) return refused
  // Emptying a Translation removes it, also of a required Field.
  if (value === null && FieldPath.translation(path)?.inner === FieldPath.VALUE) return refused
  const { schema } = ownSchemaOf(open, field)
  if (schema === undefined || !(isLeft || isTooLong(field, value))) return refused
  const beside = FieldPath.translation(path) === undefined ? Dump.besideAt(open.fields, path, within(open)) : undefined
  return Dump.problem(schema, value) ?? (beside === undefined ? undefined : Dump.endProblem(field, beside.fields, beside.values)) ?? refused
}

/** Too long is wrong from the first character over, while the person can still stop. */
const isTooLong = (field: Dump.Field, value: unknown) =>
  (field.type === "text" && field.maxLength !== undefined && Predicate.isString(value) && [...value].length > field.maxLength) ||
  (field.type === "richtext" && field.maxLength !== undefined && RichText.length(value) > field.maxLength)

/** The Section a stack of a new Page started with, by its path, while nobody has written in it. */
const unwritten = (open: Pick<Editing, "draft">, stack: string): { readonly path: string; readonly section: Sections.Section } | undefined => {
  const first = Sections.of([open.draft.begun[stack]])[0]
  return first !== undefined && Sections.of(open.draft.values[stack]).some((section) => Draft.equal(section, first)) ? { path: `${stack}/${first.id}`, section: first } : undefined
}

/** The Section that the stack of a sections Field starts with on a new Page, where the Schema names one. */
const firstSection = (field: Dump.Field, kit: Dump.Kit): ReadonlyArray<readonly [string, Sections.Section]> => {
  const name = field.type === "sections" ? field.startsWith : undefined
  const type = name === undefined ? undefined : kit[name]
  return name === undefined || type === undefined ? [] : [[field.name, Sections.make(name, type)]]
}

/**
 * Where someone writes first in a Section: the text it can't be without, or else one it starts with. Any other Section is
 * its path alone, for there is something to choose first.
 */
const writingIn = (kit: Dump.Kit, path: string, type: string): string => {
  const fields = kit[type]?.fields ?? []
  const first = fields.find((field) => field.required === true) ?? fields[0]
  return first?.type === "text" || first?.type === "richtext" ? `${path}/${first.name}` : path
}

/** Where a new Page waits for its first words, or undefined once it has some. */
export const beginningOf = (open: Editing): string | undefined => {
  const [first] = Object.keys(open.draft.begun).flatMap((stack) => unwritten(open, stack) ?? [])
  return first === undefined ? undefined : writingIn(open.kit, first.path, first.section.type)
}

export const problemAtom = Atom.family((path: string) =>
  Atom.make((get) => {
    const open = editing(get(openAtom))
    if (open === undefined) return undefined
    const stack = FieldPath.field(path)
    const first = open.fields.find((field) => field.name === stack)?.required === true ? undefined : unwritten(open, stack)
    // A Page may stay without the Section it was offered.
    return problemOf(open, path, valueAt(open, path), get(leftFieldsAtom).has(path) && !(first !== undefined && path.startsWith(`${first.path}/`)))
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
    const own = value === null || !get(leftFieldsAtom).has(path) ? [] : ValueShape.problems(field.shape, value).filter((problem) => problem.path.length > 0)
    return refused === undefined ? own : [...own, refused]
  }),
)

export const embedsAtom = Atom.make((get) => editing(get(openAtom))?.embeds ?? {})

/** The Site's named colours. */
export const coloursAtom = Atom.make((get) => editing(get(openAtom))?.colours ?? {})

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

/** Whether a value inside a list item keeps the list from being saved: an empty required Field, or one the server refused. */
export const itemIncompleteAtom = Atom.family((path: string) =>
  Atom.make((get) => {
    const open = editing(get(openAtom))
    const id = path.slice(path.lastIndexOf("/") + 1)
    const translation = FieldPath.translation(path)
    // The item itself is no Field, so a language's own list is what its key names.
    const at = translation?.inner === `${FieldPath.VALUE}/${id}` ? translation.key : path.slice(0, path.lastIndexOf("/"))
    const list = open === undefined ? undefined : fieldOf(open, at)
    if (open === undefined || list?.type !== "list") return false
    const item = FieldPath.items(valueAt(open, at)).find((candidate) => candidate.id === id)
    return (
      (item !== undefined && Dump.problem(schemaOf(open, list), [item]) !== undefined) ||
      Object.keys(open.refused).some((refused) => refused.startsWith(`${path}/`) && refusalAt(open, refused, valueAt(open, refused)) !== undefined && !isHidden(open, refused))
    )
  }),
)

/** The path inside a list item of the entry just added, the Field about to take the cursor or the selected one, else null. */
export const pointedInAtom = Atom.family((path: string) => Atom.make((get) => [get(addedAtom), get(focusAtom), get(selectedFieldAtom)].find((at) => at?.startsWith(`${path}/`) === true) ?? null))

/** The lists an entry of the one at `path` may move to, that one included. A list in another language keeps to itself. */
export const placesFor = (open: Editing, path: string, titleOf: Names.TitleOf): ReadonlyArray<Lists.Place> => {
  if (FieldPath.translation(path) !== undefined) return []
  const at = path.split("/").slice(0, sectionOf(open, path) === null ? 1 : 3).join("/")
  const outer = fieldOf(open, at)
  return outer?.type === "list" ? Lists.places(outer, valueAt(open, at), at, path, titleOf) : []
}

/** The undo step a "Rückgängig" beside what just happened would take back, by identity. */
export const lastStepAtom = Atom.make((get) => editing(get(openAtom))?.draft.steps.at(-1) ?? null)

/** Whether an entry lacks at `path` what nearly all others of its list have, such as a photo. */
export const isMissedAtom = Atom.family((path: string) =>
  Atom.make((get) => {
    const open = editing(get(openAtom))
    const [name, id, ...list] = path.split("/").toReversed()
    if (open === undefined || name === undefined || id?.startsWith("it_") !== true || valueAt(open, path) !== null) return false
    const others = FieldPath.items(valueAt(open, list.toReversed().join("/"))).filter((item) => item.id !== id)
    return others.length >= 3 && others.filter((item) => (item.fields[name] ?? null) !== null).length >= others.length * 0.8
  }),
)

/** The state of the Translation at a path in another language, or undefined when its German is empty and so is it. */
export const translationStateAtom = Atom.family((path: string) =>
  Atom.make((get) => {
    const translation = FieldPath.translation(path)
    return translation === undefined ? undefined : editing(get(openAtom))?.translations[translation.lang]?.[translation.field]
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

/** The live Status of the open record, null for a Page that is not live yet. */
export const liveAtom = Atom.make((get) => editing(get(openAtom))?.live ?? null)

export const movedAtom = Atom.make((get) => editing(get(openAtom))?.moved ?? [])

export const revertAtom = Atom.make((get) => editing(get(openAtom))?.revert ?? null)

/** What the last act did, until the next edit: once the person has gone on, taking that back is for the history. */
export const outcomeAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  return open === undefined || Draft.canUndo(open.draft) || Draft.canRedo(open.draft) ? null : open.outcome
})

/** The photos on the open Page that have no description, each once: as the draft shows it, or as it is online when there is none. Nobody is told it is done before it is. */
const undescribedAtom = Atom.make((get): ReadonlyArray<AltText.Photo> => {
  const open = editing(get(openAtom))
  const library = get(Library.libraryAtom)
  if (open === undefined || open.media !== null || library.kind !== "loaded" || Draft.deletes(open.draft)) return []
  const says = (file: string) => {
    const key = AltText.key(file)
    return (key in open.draft.values ? open.draft.values[key] : Library.alt(library, file)) ?? ""
  }
  const seen = new Set<string>()
  return AltText.photos(open, open.draft.values).filter(({ file, isDescribed }) => !isDescribed && says(file) === "" && seen.size < seen.add(file).size)
})
/** The files of the photos the Page shows besides the image Field at `path`, each once, in the Page's order and apart by a space. */
export const otherPhotosAtom = Atom.family((path: string) =>
  Atom.make((get) => {
    const open = editing(get(openAtom))
    return open === undefined ? "" : [...new Set(AltText.photos(open, open.draft.values).flatMap((photo) => (photo.path === path ? [] : [photo.file])))].join(" ")
  }),
)
export const undescribedCountAtom = Atom.make((get) => get(undescribedAtom).length)
/** Where the first of them is. */
export const undescribedPathAtom = Atom.make((get) => get(undescribedAtom)[0]?.path ?? null)

export const daysAtom = Atom.make((get) => editing(get(openAtom))?.days ?? null)

/** Whether the server holds the editor's set for the open Page: an autosave took it, and it is not published or emptied since. */
export const heldAtom = Atom.make((get) => (editing(get(openAtom))?.draft.changeSet ?? null) !== null)

/** What keeps the draft from being saved whole, and with that from going online. */
export interface Obstacle {
  /** Where it is: a Field path, or a draft key such as `$path` or `en:$slug`. */
  readonly path: string
  /** Whether a value is missing there rather than wrong. */
  readonly missing: boolean
  /** Whether the card says so before the person has left the Field: what the server refused, and a text that is too long. */
  readonly isSaid: boolean
}

/** The obstacles as the card shows them: the Page's own settings, then its Fields in the Schema's order, then what is translated. */
export const obstaclesAtom = Atom.make((get): ReadonlyArray<Obstacle> => {
  const open = editing(get(openAtom))
  // A record that goes takes what is wrong with it along.
  if (open === undefined || Draft.deletes(open.draft)) return []
  const { values } = open.draft
  const order = [...Object.keys(values).filter((key) => key.startsWith("$") || key.endsWith(":$slug")), ...open.fields.map((field) => field.name).filter((name) => name in values)]
  return [...new Set([...order, ...Object.keys(values)])]
    .filter((key) => !isValid(open, key, Draft.meant(open.draft, key)))
    .flatMap((key) => obstaclesIn(open, key))
    // What waits for the person to dismiss it can't be put right in its Field.
    .filter((obstacle) => !open.holdsGone || !open.gone.some(({ path }) => path === obstacle.path))
})

/** The first obstacle the card says something about already, for the bar to name. */
export const obstacleAtom = Atom.make((get): Obstacle | null => {
  const open = editing(get(openAtom))
  const left = get(leftFieldsAtom)
  if (open === undefined) return null
  return get(obstaclesAtom).find(({ path, isSaid }) => isSaid || left.has(path)) ?? null
})

/** Where the value at a draft key that is not valid goes wrong. */
const obstaclesIn = (open: Editing, key: string): ReadonlyArray<Obstacle> => {
  const { values } = open.draft
  const alt = AltText.requiring(open, key)
  if (alt !== undefined) return [{ path: alt, missing: false, isSaid: true }]
  const field = open.fields.find((candidate) => candidate.name === key)
  const refused = Object.keys(open.refused).filter((path) => {
    const translation = FieldPath.translation(path)
    if (translation !== undefined) return translation.key === key && isRefusedIn(open, path, translatedValue(values[key]), translation.inner)
    return FieldPath.field(path) === key && isRefusedIn(open, path, values[key], path)
  })
  const translated = FieldPath.translation(key) === undefined ? undefined : fieldOf(open, key)
  const [shown, value] = translated?.type === "list" ? [translated, translatedValue(values[key])] : [field, values[key]]
  // A stack that must hold a Section lacks the words of the one it started with.
  const own = shown === undefined ? [] : Dump.problemPaths(shown, Draft.meant(open.draft, key, value) ?? value, key, open.embeds, open.kit)
  const paths = [...refused, ...own.filter((path) => !refused.includes(path))]
  return (paths.length === 0 ? [key] : paths).map((path) => {
    const missing = valueAt(open, path) === null
    const at = fieldOf(open, path)
    return { path, missing, isSaid: !missing && (refused.includes(path) || (at !== undefined && isTooLong(at, valueAt(open, path)))) }
  })
}

export const hasProblemsAtom = Atom.make((get) => get(obstaclesAtom).length > 0)

/** Whether the server refused a Translation of a Field, or of one inside it, that nobody has touched: what made it show waits until it is put right. */
const showsRefused = (open: Editing, field: string) =>
  Object.keys(open.refused).some((path) => {
    const translation = FieldPath.translation(path)
    if (translation === undefined || (translation.field !== field && !translation.field.startsWith(`${field}/`))) return false
    const value = open.draft.values[translation.key]
    return Draft.equal(value, Draft.onServer(open.draft, translation.key)) && isRefusedIn(open, path, translatedValue(value), translation.inner)
  })

/**
 * Whether a value may go to the server: it is valid, and so is every Field it makes show, since the server refuses
 * "Anderer Ort" while the place it asks for then is missing. A new Page is saved with what it has.
 */
const isSendable = (open: Editing, field: string, value: unknown): boolean =>
  isValid(open, field, value) &&
  (open.created || (!showsRefused(open, field) && open.fields.every((sub) => (sub.when?.field !== field && (sub.type !== "date" || sub.after !== field)) || isSendable(open, sub.name, open.draft.values[sub.name] ?? null))))

/** Whether a new Section has all its Fields need, so the page shows it after the next save. */
export const isComplete = (open: Editing, field: string, section: unknown): boolean => isValid(open, field, [section])

const requestOf = (open: Editing) => Draft.request(open.draft, (field, value) => isSendable(open, field, value))

/** Where the draft's last edits are. `saved` only while the server holds everything in it. */
export const statusAtom = Atom.make((get): Saving | "incomplete" => {
  const saving = get(savingAtom)
  if (saving !== "saved") return saving
  const open = editing(get(openAtom))
  if (open === undefined) return "saved"
  if (requestOf(open) !== null) return "saving"
  // A new Page that still lacks something is saved with what it has.
  return Object.keys(Draft.unsaved(open.draft).values).length > 0 ? "incomplete" : "saved"
})

/** Whether the open record is a media file rather than a Page. */
export const isMediaAtom = Atom.make((get) => (editing(get(openAtom))?.media ?? null) !== null)

/** What Publish does with the open record besides its Field changes: create it, delete it, or neither. */
export const pageChangeAtom = Atom.make((get): "create" | "delete" | null => {
  const open = editing(get(openAtom))
  return open === undefined ? null : open.created ? "create" : Draft.deletes(open.draft) ? "delete" : null
})

/** The Status of a Page that is offline is no change that waits: it says what the Page comes back as. */
export const waitingAtom = Atom.make((get) => {
  const open = editing(get(openAtom))
  if (open === undefined) return 0
  // An end that went along with its start is no change the person made.
  const isOwn = (change: Draft.Change) => change.page !== undefined || (!(open.live === "draft" && change.field === "$status") && (change.lang !== undefined || !isAlong(open, change.field)))
  return Draft.changesOf(open.draft).filter(isOwn).length
})

/** What of a set moved on the live Site and needs a decision. When a colleague made the Page just what the person wants, nothing does. */
const disputed = (moved: ReadonlyArray<Api.Moved>, changes: ReadonlyArray<Draft.Change>): ReadonlyArray<Api.Moved> => moved.filter((one) => !isAgreed(one, changes))

const isAgreed = (moved: Api.Moved, changes: ReadonlyArray<Draft.Change>) =>
  moved.page === undefined && moved.field === "$status" && changes.some((change) => change.page === undefined && change.field === "$status" && change.after === moved.now)

/** The record once the server said what is live: the set it holds, what moved under it and the Page's Status. */
const heard = (open: Editing, { changeSet, translations, status, others }: Api.Saved): Editing => ({
  ...open,
  others,
  moved: disputed(changeSet?.moved ?? [], changeSet?.changes ?? []),
  movedBy: changeSet?.movedBy ?? null,
  days: changeSet?.days ?? null,
  translations: translations ?? open.translations,
  ...(status === undefined ? {} : { live: status, draft: Draft.withLive(open.draft, "$status", status) }),
})

/** Records the person left whose last edits the server did not take. The browser keeps those until the record opens again. */
export const leftAtom = Atom.make<ReadonlyArray<{ readonly page: string; readonly title: string }>>([]).pipe(Atom.keepAlive)

/** A draft that is gone, as the way back needs it: the server's set, and what that never took. */
interface Dropped {
  readonly page: string
  readonly id: string | null
  /** The `rev` it had when it went, or null when the panel never saw it, as with a Page deleted from its list. */
  readonly rev: number | null
  readonly unsaved: Draft.Unsaved
}

/** The draft the person discarded last, which "Rückgängig" brings back while `notice` stands. */
export const discardedAtom = Atom.make<(Dropped & { readonly notice: string }) | null>(null).pipe(Atom.keepAlive)

const run = <A, E>(effect: Effect.Effect<A, E>) => Effect.runPromise(Effect.result(effect))

const wordsFor = (open: Editing | undefined, problem: Api.Problem) => Api.problemText(problem, open !== undefined && fieldOf(open, problem.field)?.type === "custom")

/** Problems the Formular can't show at a Field, such as one in a Translation, each once and with its Field's name. */
const listed = (open: Editing | undefined, problems: ReadonlyArray<Api.Problem>) => {
  const said = problems.map((problem) => {
    const label = open === undefined || problem.page !== undefined ? undefined : fieldOf(open, problem.field)?.label
    return `${label === undefined ? "" : `„${label}“: `}${wordsFor(open, problem)}`
  })
  return [...new Set(said)].join(" ")
}

/**
 * The server's problems at the keys the draft holds, each with the value the autosave sent there, or the one the
 * server has where a change only makes the Field show: it may lack something, or its Translation be wrong. A
 * refused delete is not one: the Page stays, so the Editor takes the delete back instead.
 */
const refusals = (open: Editing, request: Draft.Request, problems: ReadonlyArray<Api.Problem>) =>
  Object.fromEntries(
    problems.flatMap((problem) => {
      const key =
        problem.page !== undefined ? Draft.otherKey(problem.page, problem.field, problem.lang) : problem.lang === undefined ? FieldPath.field(problem.field) : Draft.key(problem.field, problem.lang)
      if (FieldPath.translation(key) !== undefined) {
        const holds = (one: { readonly lang?: string | undefined; readonly field: string }) => one.lang === problem.lang && (one.field === problem.field || problem.field.startsWith(`${one.field}/`))
        const sent = request.changes.find(holds)
        const untouched = Object.keys(open.draft.before).flatMap((held) => FieldPath.translation(held) ?? []).find((one) => holds(one) && Draft.onServer(open.draft, one.key) !== null && isRevealed(open, one.field))
        const translation = sent === undefined ? untouched : { key: Draft.keyOf(sent), field: sent.field }
        if (translation === undefined) return []
        const at = FieldPath.inside(translation.key, translation.field, problem.field)
        const value = FieldPath.read(translatedValue(sent === undefined ? Draft.onServer(open.draft, translation.key) : sent.after), FieldPath.translation(at)?.inner ?? FieldPath.VALUE)
        return [[at, { value, message: wordsFor(open, problem), problem }]]
      }
      const path = problem.lang === undefined && problem.page === undefined ? problem.field : key
      const sent = request.changes.find((change) => Draft.keyOf(change) === key)
      // A stack goes out path by path, so the value sent at a path inside it is the draft's there.
      const stack = key in open.draft.stacks
      if ((sent === undefined && !stack && !isRevealed(open, key)) || key === "$page" || !(key in open.draft.before)) return []
      return [[path, { value: FieldPath.read(stack ? open.draft.values[key] : sent === undefined ? Draft.onServer(open.draft, key) : sent.after, path), message: wordsFor(open, problem), problem }]]
    }),
  )

/** The file as it is once `draft` is online, before it is read again: the version that waited is the one online now. */
const exchangedIn = (media: Api.MediaDetail | null, draft: Draft): Api.MediaDetail | null => {
  const next = media?.next ?? null
  const file = draft.values["$file"]
  if (media === null || next === null || !Predicate.hasProperty(file, "name") || file.name !== next.version.name) return media
  return {
    ...media,
    media: { ...media.media, url: next.url, thumbnail: next.thumbnail },
    record: { ...media.record, file: next.version },
    versions: [{ ...next, current: true, at: new Date().toISOString(), who: null }, ...media.versions.filter(({ version }) => version.name !== next.version.name).map((entry) => ({ ...entry, current: false }))],
    next: null,
  }
}

/** Someone published over a conflict while the person decided it. */
const MOVED_AGAIN = "Online hat sich inzwischen noch einmal etwas geändert. Schau dir die neue Fassung an und entscheide noch einmal."

const Values = Schema.Record(Schema.String, Schema.Unknown)
const isUnsaved = Schema.is(
  Schema.Struct({
    before: Values,
    saved: Schema.optionalKey(Values),
    values: Values,
    changeSet: Schema.optionalKey(Schema.NullOr(Schema.String)),
    rev: Schema.optionalKey(Schema.Number),
    offered: Schema.optionalKey(Schema.Boolean),
    labels: Schema.optionalKey(Schema.Record(Schema.String, Schema.String)),
  }),
)
const isGone = Schema.is(Schema.Struct({ gone: Schema.Array(Schema.Struct({ key: Schema.String, path: Schema.String, label: Schema.String, value: Schema.Unknown })) }))
/** What ends the key of edits whose Fields are gone. */
const GONE = ".gone"
// A panel from before an update kept the values alone, or did not say on which set they were made.
const isValues = Schema.is(Values)

/** Why nothing goes online while the server lacks part of the draft. */
const UNSAVED = "Deine letzten Änderungen ließen sich gerade nicht speichern. Versuch es gleich noch einmal."
const HAS_PROBLEMS = "In einem Feld steht etwas, das sich nicht speichern lässt. Der Hinweis steht beim Feld."

const HOLDS_GONE = "Hier steht noch etwas aus einem Feld, das es so nicht mehr gibt. Kopier es dir, wenn du es noch brauchst, und schließ den Hinweis."

/** This often while a record is open and seen, the panel asks what colleagues did to it: published, or have open. */
export const RECHECK_MS = 30_000

/**
 * Opens Pages, autosaves the open one, publishes it and takes a Publish back ("Rückgängig"). At most
 * one autosave is in flight; edits made meanwhile go out right after it, on top of the set it returned.
 * What the server doesn't hold yet is kept in the browser too, so an expired session or a lost save
 * loses nothing: opening the Page again brings it back, or offers it when another tab saved since.
 */
export const make = (options: {
  readonly registry: AtomRegistry.AtomRegistry
  readonly csrf: string
  readonly account: string
  readonly dump: Dump.Shape
  readonly onUnauthorized: (failure: Api.Unauthorized) => void
  readonly onPublished: () => void
  /** The open record is gone, deleted or discarded; `notice` says so. */
  readonly onGone: (notice: string | null, record: string) => void
}) => {
  const { registry, csrf } = options
  const embeds = options.dump.embeds
  let timer: ReturnType<typeof setTimeout> | undefined
  // Where someone wants to be in the record they are on their way to. The one still open may have a Field of that name.
  let aim: { readonly record: string; readonly take: () => void } | null = null
  // Whether the preview of the record that opens may be older than the record.
  let rendersAgain = false
  // When the oldest edit that waits for a save has waited long enough.
  let due: number | undefined
  let running: Promise<string | null> | undefined
  let again = false
  // The autosave sent last, while the tab has not heard whether the server took it: on its way, or its
  // answer got lost. The next one names it, so the server takes that one on top of it either way.
  let unheard: { readonly page: string; readonly request: Draft.Request } | undefined
  // The changes of the last autosave that the server refused as somebody else's. The same again is no news.
  let refusedAll: ReadonlyArray<Draft.Sent> = []
  // Saves are numbered as they are sent. An answer older than one already applied, or one a save
  // sent as the tab hid overtook, changes nothing.
  let sent = 0
  let applied = 0
  // What to tell the person once the Page the panel is about to open has loaded.
  let arriving: string | null = null
  // Counts when what the person looks at is replaced: a record opens or closes, a refused delete is
  // taken back, or the session ends. What began before then must not act on what shows now.
  let looks = 0
  const look = () => {
    const at = looks
    return () => at === looks
  }
  // While a Publish is on its way, no autosave moves the draft under it.
  let publishing = false
  let forgotten = false

  // The last each record looked like while it was open, and the save on its way for it, by its ID.
  const seen = new Map<string, Editing>()
  const flying = new Map<string, Promise<unknown>>()

  const current = () => editing(registry.get(openAtom))

  // Local storage can be missing or full; the server copy is the one that counts. Every tab keeps its
  // edits under keys of its own, so none overwrites or drops what another keeps.
  const backups = `leporello.unsaved.${options.account}.`
  const ownKeys = new Map<string, string>()
  const newKey = (page: string) => `${backups}${page}.${FieldPath.ulid()}`
  const ownKey = (page: string) => {
    const key = ownKeys.get(page) ?? newKey(page)
    ownKeys.set(page, key)
    return key
  }
  // What the browser refuses to keep, this tab does for as long as it lives, so that reading a record again loses nothing.
  const inTab = new Map<string, string>()
  const store = (key: string, text: string): boolean => {
    try {
      localStorage.setItem(key, text)
      inTab.delete(key)
      return true
    } catch {
      inTab.set(key, text)
      return false
    }
  }
  const kept = (key: string): string => {
    try {
      return inTab.get(key) ?? localStorage.getItem(key) ?? "null"
    } catch {
      return "null"
    }
  }
  const drop = (key: string) => {
    inTab.delete(key)
    try {
      localStorage.removeItem(key)
    } catch {
      // Nothing was stored.
    }
  }
  const keptKeys = (): ReadonlyArray<string> => {
    try {
      return [...new Set([...inTab.keys(), ...Object.keys(localStorage)])].filter((key) => key.startsWith(backups))
    } catch {
      return [...inTab.keys()]
    }
  }

  const readCopy = (key: string): ReadonlyArray<Copy> => {
    try {
      const value: unknown = JSON.parse(kept(key))
      const unsaved = isUnsaved(value) ? value : isValues(value) ? { before: {}, values: value } : undefined
      return unsaved === undefined ? [] : [{ saved: {}, changeSet: null, rev: 0, offered: false, labels: {}, ...unsaved, key }]
    } catch {
      return []
    }
  }
  const readGone = (key: string): ReadonlyArray<Gone> => {
    try {
      const value: unknown = JSON.parse(kept(key))
      return isGone(value) ? value.gone : []
    } catch {
      return []
    }
  }
  /** Where the browser keeps something of a record, from every tab, oldest first. */
  const keysOf = (page: string): ReadonlyArray<string> => keptKeys().filter((key) => key === backups + page || key.startsWith(`${backups}${page}.`)).toSorted()
  const writeBackup = (open: Editing) => {
    if (forgotten) return
    const unsaved = Draft.unsaved(open.draft)
    if (Object.keys(unsaved.values).length === 0) return drop(ownKey(open.page))
    const labels = Object.fromEntries(
      Draft.unsavedPaths(open.draft).flatMap((path) => {
        const field = fieldOf(open, path)
        return field === undefined ? [] : [[path, field.label]]
      }),
    )
    // Without storage, an expired session still loses what it could not save.
    store(ownKey(open.page), JSON.stringify({ ...unsaved, changeSet: open.draft.changeSet, rev: open.draft.rev, labels }))
  }
  /** Stores a copy in place of what is under its key, or leaves that where the browser refuses. */
  const writeCopy = ({ key, ...copy }: Copy): boolean => store(key, JSON.stringify(copy))
  const dropCopy = (key: string) => {
    if (!unsorted.has(key)) drop(key)
  }

  /** Keeps what was typed in Fields that are gone until the person drops it, once for each place it was found in. */
  const keepGone = (key: string, lost: ReadonlyArray<Gone>): boolean => {
    const known = readGone(key)
    const more = lost.filter((entry) => !known.some((other) => other.path === entry.path && Draft.equal(other.value, entry.value)))
    return more.length === 0 ? !inTab.has(key) : store(key, JSON.stringify({ gone: [...known, ...more] }))
  }

  /** Takes out of a copy what the Schema has no place for any more. The rest stays under its key. */
  const sortOut = (known: Lost.Known, live: Readonly<Record<string, unknown>>, draft: Draft, copy: Copy): { readonly copy?: Copy; readonly gone: ReadonlyArray<Gone> } => {
    const entries = Draft.pathsOf(draft, copy)
    const { kept, lost } = Lost.sort(known, live, { ...draft.values, ...copy.values }, entries)
    if (lost.length === 0 && kept.length === entries.length) return { copy, gone: [] }
    const gone = lost.map(({ path, name, value }) => ({ key: `${copy.key}${GONE}`, path, label: copy.labels[path] ?? name, value }))
    const rest = kept.length === 0 ? {} : { copy: { ...copy, ...Draft.narrowed(draft, copy, kept) } }
    if (dismissed.has(copy.key)) return { ...rest, gone: [] }
    // Without room for it, the copy stays whole until the person has read it. The rest of it is offered all the same.
    if (!keepGone(`${copy.key}${GONE}`, gone)) unsorted.add(copy.key)
    else if (rest.copy === undefined) dropCopy(copy.key)
    else writeCopy(rest.copy)
    return { ...rest, gone }
  }

  // What the browser could not keep apart: the copies that still hold it, and the copies and sets where the person has dismissed it.
  const unsorted = new Set<string>()
  const dismissed = new Set<string>()

  /** Drops what was typed in Fields that are gone. */
  const dropGone = async () => {
    const shown = current()
    if (shown === undefined) return
    const copies = keysOf(shown.page)
    const sources = copies.filter((key) => unsorted.has(key))
    if (shown.holdsGone || sources.length > 0) {
      // What was typed beside it is on the server before its source goes: the browser keeps no other copy.
      const here = look()
      const why = await saveAll()
      const now = current()
      if (!here() || now === undefined) return
      if (why !== null || Object.keys(Draft.unsaved(now.draft).values).length > 0) return registry.set(noticeAtom, `Der Hinweis bleibt noch stehen. ${why ?? HAS_PROBLEMS}`)
    }
    for (const key of sources) {
      unsorted.delete(key)
      const offered = current()?.offered.find((copy) => copy.key === key)
      if (offered === undefined) dropCopy(key)
      else if (!writeCopy(offered)) dismissed.add(key)
    }
    for (const key of copies) if (key.endsWith(GONE)) dropCopy(key)
    if (shown.holdsGone && shown.draft.changeSet !== null) {
      dismissed.add(shown.draft.changeSet)
      return open(shown.page)
    }
    registry.update(openAtom, (now) => {
      const open = editing(now)
      return open === undefined ? now : { ...open, gone: [] }
    })
  }

  /** Drops the account's unsaved edits from the browser, of every record, and keeps none from here on. */
  const forget = () => {
    forgotten = true
    keptKeys().forEach(drop)
    uploads.forget(new Set([...seen.values()].flatMap(({ draft }) => [...Draft.unsavedFiles(draft)])))
  }

  /**
   * The session is gone. One that ran out keeps the unsaved edits for the next login; one that was
   * ended, by disabling the account, a new password or logging out, takes them with it. Only the first
   * answer that says so counts: a later one may come when the person has logged in again already.
   */
  let ended = false
  const unauthorized = (failure: Api.Unauthorized) => {
    if (ended) return
    ended = true
    looks++
    if (!failure.ranOut) forget()
    options.onUnauthorized(failure)
  }

  /** Before logging out: saves what the server still takes, for a few seconds at most. The answer is every record whose edits it lacks, from any tab. */
  const saveBeforeLeaving = async (): Promise<ReadonlyArray<Unsaved>> => {
    await Promise.race([Promise.all([flush(), uploads.publishWaiting()]), new Promise((resolve) => setTimeout(resolve, 5000))])
    const unsaved = new Map<string, string | null>(keptKeys().map((key) => [key.slice(backups.length).split(".")[0] ?? "", null]))
    for (const [page, open] of seen) if (unsaved.has(page) || Object.keys(Draft.unsaved(open.draft).values).length > 0) unsaved.set(page, titleOf(open))
    return [...unsaved].map(([page, title]) => ({ page, title }))
  }

  const failedToLoad = (page: string, failure: Api.Unauthorized | Api.Refused | Api.Invalid | Api.Stale | Api.Conflicted | Api.Offline) => {
    registry.set(reopeningAtom, false)
    if (failure._tag === "Api.Unauthorized") return unauthorized(failure)
    if (failure._tag === "Api.Refused" && failure.status === 404) lost(page)
    const message = failure._tag === "Api.Refused" ? failure.message : "Das ließ sich nicht laden. Lade die Seite neu, um es noch einmal zu versuchen."
    registry.set(openAtom, { kind: "failed", page, message })
  }

  /**
   * Shows the record as loaded. Unsaved edits made on the set the server holds come back. Those made on
   * another state of it, because another tab saved since, are offered instead: they would overwrite that. Once
   * offered, they stay so: a Page without a draft is at the same state again after each Publish.
   */
  const opened = (loaded: Omit<Editing, "draft" | "offered" | "gone" | "holdsGone">, record: Parameters<typeof Draft.make>[0], notice: string | null) => {
    const { changeSet } = record
    const whole = Draft.make(record)
    // A new Page has nothing online.
    const online = loaded.created ? {} : record.live
    const inSet = (changeSet?.changes ?? []).map((change) => ({ change, path: Draft.keyOf(change), value: change.after }))
    const { kept, lost } = Lost.sort(loaded, online, whole.values, inSet)
    const changes = inSet.flatMap(({ change, path }) => {
      const stays = kept.find((entry) => entry.path === path)
      return stays === undefined || Draft.equal(stays.value, change.before) ? [] : [{ ...change, after: stays.value }]
    })
    const behind =
      changes.length < inSet.length ||
      changes.some((change, index) => !Draft.equal(change.after, inSet[index]?.value)) ||
      (loaded.created && Object.keys(loaded.content).some((name) => !loaded.fields.some((field) => field.name === name)))
    const setKey = `${backups}${loaded.page}.${changeSet?.id}${GONE}`
    const isRead = changeSet !== null && dismissed.has(changeSet.id)
    const fromSet = isRead ? [] : lost.map(({ path, name, value }) => ({ key: setKey, path, label: name, value }))
    // Only what is safe in the browser is taken out of the server's set. Otherwise it stays there, and in the draft, until the person has read it.
    const isSafe = fromSet.length === 0 || keepGone(setKey, fromSet)
    const left = behind && isSafe && changeSet !== null ? Draft.make({ ...record, changeSet: { ...changeSet, changes }, behind }) : whole
    // What the server holds about a closed file goes back to what is online, which takes it out of the set there.
    const closed = Object.fromEntries(inSet.flatMap(({ change, path }) => (left !== whole && change.page !== undefined && loaded.closed.includes(change.page) ? [[path, change.after] as const] : [])))
    const live = { ...left, saved: { ...left.saved, ...closed } }
    const sorted = keysOf(loaded.page)
      .filter((key) => !key.endsWith(GONE))
      .flatMap(readCopy)
      .map((copy) => sortOut(loaded, online, live, copy))
    const copies = sorted.flatMap(({ copy }) => copy ?? [])
    const gone = [...fromSet, ...sorted.flatMap((one) => one.gone), ...keysOf(loaded.page).filter((key) => key.endsWith(GONE)).flatMap(readGone)]
    // It goes back unasked on the set it was made on, and only where each place still holds what stood there then: the person may have written about the same photo in another tab since.
    const own = copies.findLast((copy) => !copy.offered && copy.changeSet === live.changeSet && copy.rev === live.rev && Draft.standsAsTyped(live, copy))
    const held = own === undefined ? live : Draft.restored(live, own)
    const restored = held !== live
    const offered = copies.filter((copy) => copy !== own && Draft.differences(held, Draft.restored(held, copy)).length > 0)
    const draft = loaded.created ? Draft.begin(held, Object.fromEntries(loaded.fields.flatMap((field) => firstSection(field, loaded.kit)))) : held
    // What came back is kept under a new key before the old ones go.
    ownKeys.delete(loaded.page)
    const wanted = registry.get(focusAtom)
    // Whoever made the Page writes in the Section it starts with, which has its ID only now.
    const first = wanted === null ? undefined : unwritten({ ...loaded, draft }, wanted)
    if (first !== undefined) {
      const at = writingIn(loaded.kit, first.path, first.section.type)
      registry.set(selectionAtom, first.path)
      registry.set(fieldAtom, at === first.path ? null : at)
      registry.set(focusAtom, at === first.path ? null : at)
    }
    registry.set(openAtom, { ...loaded, draft, offered, gone: gone.filter((entry, at) => gone.findIndex((other) => other.path === entry.path && Draft.equal(other.value, entry.value)) === at), holdsGone: !isSafe })
    registry.update(leftAtom, (left) => left.filter(({ page }) => page !== loaded.page))
    for (const copy of copies) {
      if (!offered.includes(copy)) dropCopy(copy.key)
      else if (!copy.offered && !unsorted.has(copy.key)) writeCopy({ ...copy, offered: true })
    }
    registry.set(reopeningAtom, false)
    const library = registry.get(Library.libraryAtom)
    const onIt = Draft.filesIn(JSON.stringify(draft.values))
    if (library.kind === "loaded" && library.files.some((file) => onIt.has(file.id) && (file.readOnly === true) !== loaded.closed.includes(file.id))) void Library.refresh(registry)
    // The preview is asked for beside the record. One of a record that stayed on the screen, or that a save was still
    // on its way for, may show other values than it holds now, so it renders again.
    if (rendersAgain) registry.update(savesAtom, (saves) => saves + 1)
    registry.set(savingAtom, "saved")
    registry.set(noticeAtom, restored ? "Deine letzten Änderungen waren noch nicht gespeichert. Sie sind wieder da." : notice)
    if (restored || (behind && isSafe)) schedule()
    uploads.deliver()
  }

  /** Puts offered edits into the draft, as one undo step where the live Site did not move under them, or drops them. */
  const decide = (copy: Copy, keep: "theirs" | "mine") => {
    registry.update(openAtom, (now) => {
      const open = editing(now)
      if (open === undefined || !open.offered.includes(copy)) return now
      return { ...open, offered: open.offered.filter((other) => other !== copy), draft: keep === "mine" ? Draft.restored(open.draft, copy) : open.draft }
    })
    dropCopy(copy.key)
    void flush()
  }

  /** A media file opens with its metadata Fields, their Translations, its version and its record as a whole. */
  const openMedia = async (id: string, notice: string | null, here: () => boolean) => {
    const result = await run(Api.mediaFile(id))
    if (!here()) return
    if (Result.isFailure(result)) return failedToLoad(id, result.failure)
    const detail = result.success
    const { record, changeSet } = detail
    const languages = options.dump.languages.filter((lang) => lang !== options.dump.sourceLanguage)
    const translated = languages.flatMap((lang) => detail.fields.map((field) => [Draft.key(field.name, lang), record.translations?.[lang]?.[field.name] ?? null] as const))
    const live = { ...record.fields, focus: record.fields["focus"] ?? null, ...Object.fromEntries(translated), $file: record.file, $media: record }
    const keys = [...detail.fields.map((field) => field.name), "focus", ...translated.map(([key]) => key), "$file", "$media"]
    opened(
      {
        kind: "editing",
        page: id,
        path: "",
        fields: detail.fields,
        embeds,
        kit: options.dump.sectionTypes,
        tones: options.dump.tones,
        colours: options.dump.colours ?? {},
        content: record.fields,
        created: false,
        closed: [],
        live: "listed",
        cameFrom: null,
        languages,
        refused: {},
        moved: changeSet?.moved ?? [],
        movedBy: changeSet?.movedBy ?? null,
        others: detail.others,
        shows: detail.live,
        days: changeSet?.days ?? null,
        revert: detail.revert,
        outcome: null,
        translations: {},
        media: detail,
      },
      { keys, live, changeSet },
      notice,
    )
  }

  const open = async (page: string, said: string | null = null, closed: ReadonlySet<string> = new Set()) => {
    if (current()?.page !== page) leave()
    clearTimeout(timer)
    const notice = said ?? arriving
    arriving = null
    looks++
    // The person may open another record before the answer comes.
    const here = look()
    // Publishing reopens the same record, which keeps what the person worked on.
    if (current()?.page !== page) {
      registry.set(selectionAtom, null)
      registry.set(fieldAtom, null)
      registry.set(leftFieldsAtom, new Set())
    }
    // What this session has open stays on the screen; what an earlier login left may be another account's.
    const reopening = current()?.page === page && seen.has(page)
    registry.set(reopeningAtom, reopening)
    if (!reopening) registry.set(openAtom, { kind: "loading", page })
    if (aim?.record === page) aim.take()
    aim = null
    // What the person left a moment ago is on the server before it is read again.
    const left = flying.get(page)
    rendersAgain = reopening || left !== undefined
    await left
    if (!here()) return
    if (page.startsWith("md_")) return openMedia(page, notice, here)
    const result = await run(Api.page(page))
    if (!here()) return
    if (Result.isFailure(result)) return failedToLoad(page, result.failure)
    const { path, page: content, changeSet, translations, revert } = result.success
    const created = result.success.created === true
    const fields = Dump.fieldsOf(options.dump, content.template) ?? []
    const languages = options.dump.languages.filter((lang) => lang !== options.dump.sourceLanguage)
    const slugs = Object.fromEntries(languages.map((lang) => [Draft.key("$slug", lang), content.translations?.[lang]?.$slug ?? null]))
    // A new Page is not live: its place and its Fields all change from nothing, and it cannot be deleted, only discarded.
    // The files the set deletes with the Page are keys of their own, as the set holds them.
    const english = Object.entries(content.translations ?? {}).flatMap(([lang, byPath]) =>
      Object.entries(byPath).flatMap(([field, translation]) => (field === "$slug" ? [] : [[Draft.key(field, lang), translation] as const])),
    )
    // The set may hold Translations the live Page lacks.
    const held = (changeSet?.changes ?? []).filter((change) => change.lang !== undefined && change.page === undefined).map(Draft.keyOf)
    const others = (changeSet?.changes ?? []).filter((change) => change.page !== undefined)
    const live = {
      ...(created ? Object.fromEntries(Object.keys(content.fields).map((name) => [name, null])) : content.fields),
      ...slugs,
      ...(created ? {} : Object.fromEntries(english)),
      $path: created ? null : path,
      // A new Page counts as changed from this, as the server counts it.
      $status: created ? "listed" : content.status,
      ...(created ? {} : { $page: content }),
      ...Object.fromEntries(others.map((change) => [Draft.keyOf(change), change.before])),
    }
    const keys = [...fields.filter(isDrafted).map((field) => field.name), ...new Set([...Object.keys(slugs), ...english.map(([key]) => key), ...held]), "$path", "$status", ...(created ? [] : ["$page"]), ...others.map(Draft.keyOf)]
    const stacks = fields.filter((field) => field.type === "sections").map((field) => field.name)
    opened(
      {
        kind: "editing",
        page,
        path,
        fields,
        embeds,
        kit: options.dump.sectionTypes,
        tones: options.dump.tones,
        colours: options.dump.colours ?? {},
        content: content.fields,
        created,
        // The server knows the photos it saw on the Page, not one that is only in this tab's draft yet.
        closed: [...new Set([...(result.success.closed ?? []), ...closed])],
        live: created ? null : content.status,
        cameFrom: result.success.cameFrom ?? null,
        languages,
        refused: {},
        moved: disputed(changeSet?.moved ?? [], changeSet?.changes ?? []),
        movedBy: changeSet?.movedBy ?? null,
        others: result.success.others,
        shows: result.success.live,
        days: changeSet?.days ?? null,
        revert,
        outcome: null,
        translations,
        media: null,
      },
      { keys, live, changeSet, stacks },
      notice,
    )
  }

  const reloadAfterStale = async (page: string, takenBy: string | null = null, now?: Api.ChangeSet | null) => {
    // Someone who went on to another record stays there.
    const shown = current()
    if (shown?.page !== page) return
    if (takenBy !== null) {
      // The list of what became of the person's drafts says who has it now, on every screen.
      options.onPublished()
      return open(page)
    }
    // The record's own draft is as this tab saw it: what is new is what the person wrote elsewhere about a file the Page shows.
    const isAboutAFile = now !== undefined && now !== null && now.id === shown.draft.changeSet && now.rev === shown.draft.rev
    return open(
      page,
      isAboutAFile
        ? "In einem anderen Tab wurde inzwischen etwas zu einem Foto oder Dokument dieser Seite gespeichert. Du siehst jetzt den neuesten Stand."
        : "In einem anderen Tab wurde diese Seite inzwischen gespeichert. Du siehst jetzt den neuesten Stand.",
    )
  }

  /** Applies a saved set the server answered, unless a newer answer was applied already. */
  const apply = (page: string, number: number, answer: Api.Saved, sent?: Draft.Request) => {
    if (number < applied) return
    const { changeSet } = answer
    applied = number
    registry.update(savesAtom, (saves) => saves + 1)
    registry.update(openAtom, (now) =>
      updateEditing(now, page, (editing) => heard({ ...editing, draft: Draft.saved(editing.draft, changeSet, sent) }, answer)),
    )
    updateLeft(page, (draft) => Draft.saved(draft, changeSet, sent))
  }

  /** Brings the draft of a record the person left before an answer came up to it, and what the browser keeps of it. */
  const updateLeft = (page: string, f: (draft: Draft) => Draft) => {
    const left = seen.get(page)
    if (left === undefined || current()?.page === page) return
    const next = { ...left, draft: f(left.draft) }
    seen.set(page, next)
    writeBackup(next)
  }

  /** Sends an autosave, on top of the one before when the tab has not heard whether the server took that. */
  const send = async (page: string, request: Draft.Request, keepalive: boolean) => {
    const before = unheard?.page === page ? { inFlight: unheard.request.changes } : {}
    unheard = { page, request }
    const result = await run(Api.save({ csrf, page, request, keepalive, ...before }))
    const isHeard = Result.isSuccess(result) || result.failure._tag !== "Api.Offline"
    if (isHeard && unheard?.request === request) unheard = undefined
    return result
  }

  /** Remembers that a save for the record is on its way until `saving` is done. */
  const track = async <A>(page: string, saving: Promise<A>): Promise<A> => {
    flying.set(page, saving)
    const result = await saving
    if (flying.get(page) === saving) flying.delete(page)
    return result
  }

  /** Says that the server lacks the last edits on a record the person left, until they open it again. */
  const tellLeft = (page: string) => {
    const left = seen.get(page)
    if (ended || left === undefined || current()?.page === page || Object.keys(Draft.unsaved(left.draft).values).length === 0) return
    registry.update(leftAtom, (now) => [...now.filter((other) => other.page !== page), { page, title: titleOf(left) }])
  }

  /** Whether the person described the photo `value` after the autosave of `sent` left, so that a refusal of it says nothing any more. */
  const describedSince = (sent: Editing, value: unknown) => {
    if (!Predicate.isString(value)) return false
    const now = current()
    const alt = now?.page === sent.page ? now.draft.values[AltText.key(value)] : undefined
    return alt !== undefined && alt !== null && !Draft.equal(alt, sent.draft.values[AltText.key(value)])
  }

  /** Gives a new Page the next free address when a colleague's Page has its own, which nobody has to hear of. The answer is whether it did. */
  const tryNextAddress = (sent: Editing, problems: ReadonlyArray<Api.Problem>): boolean => {
    const path = sent.draft.values["$path"]
    const isTaken = problems.some((problem) => problem.field === "$path" && problem.page === undefined && ["taken", "urlClash", "reservedPath"].includes(problem.code ?? ""))
    if (!sent.created || !isTaken || !Predicate.isString(path) || current()?.page !== sent.page) return false
    registry.update(openAtom, (open) =>
      updateDraft(open, (draft) => (Draft.equal(draft.values["$path"], path) ? { ...draft, values: { ...draft.values, $path: PageTree.join(PageTree.parent(path), PageTree.nextSlug(PageTree.slug(path))) } } : draft)),
    )
    return true
  }

  /** One autosave. The answer is why it failed, in the person's words, or null. */
  const saveOnce = async (): Promise<string | null> => {
    const before = current()
    const request = before === undefined ? null : requestOf(before)
    if (before === undefined) return null
    // The status is the open record's, not that of one the person left.
    const say = (saving: Saving) => {
      if (current()?.page === before.page) registry.set(savingAtom, saving)
    }
    if (request === null) {
      say("saved")
      return null
    }
    say("saving")
    const number = ++sent
    const result = await track(before.page, send(before.page, request, false))
    if (Result.isSuccess(result)) {
      apply(before.page, number, result.success, request)
      // The Page shows a file now that the person has an unfinished word about from elsewhere: it goes on the form before anything else happens.
      if (current()?.page === before.page && Draft.heardOf(before.draft, result.success.changeSet, request)) {
        await open(before.page, "Zu einem Foto oder Dokument dieser Seite hast du schon etwas geschrieben, das noch nicht online ist. Du siehst es jetzt hier.")
        return null
      }
      say("saved")
      return null
    }
    if (result.failure._tag !== "Api.Unauthorized") {
      // A save sent as the tab hid or the person left may have overtaken this one. Only its answer says who saved.
      await flying.get(before.page)
      if (current()?.page !== before.page) {
        tellLeft(before.page)
        return null
      }
    }
    if (result.failure._tag === "Api.Refused" && result.failure.status === 403 && !Draft.sameChanges(request.changes, refusedAll) && Draft.unsavedOnFiles(before.draft).length > 0) {
      // Somebody else's Page may have a photo by now that the person writes on. Read again, the record says so, and the rest is saved.
      refusedAll = request.changes
      await Library.refresh(registry)
      if (current()?.page === before.page) await open(before.page, null, Library.closed(registry.get(Library.libraryAtom)))
      return null
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        if (number < applied) {
          again = true
          return null
        }
        await reloadAfterStale(before.page, result.failure.takenBy, result.failure.changeSet)
        return null
      case "Api.Unauthorized":
        unauthorized(result.failure)
        return null
      case "Api.Invalid": {
        const refusedDelete = result.failure.problems.find((problem) => problem.field === "$page")
        if (refusedDelete !== undefined && Draft.deletes(before.draft)) {
          again = true
          looks++
          registry.update(openAtom, (open) => updateDraft(open, keep))
          registry.set(noticeAtom, refusedDelete.message)
          return null
        }
        if (tryNextAddress(before, result.failure.problems)) {
          again = true
          return null
        }
        const all = refusals(before, request, result.failure.problems)
        const refused = Object.fromEntries(Object.entries(all).filter(([, refusal]) => !describedSince(before, refusal.value)))
        if (Object.keys(refused).length < Object.keys(all).length) again = true
        if (Object.keys(refused).length > 0) {
          registry.update(openAtom, (open) => updateEditing(open, before.page, (now) => ({ ...now, refused: { ...now.refused, ...refused } })))
          // The next autosave leaves the refused values out, unless they are what the server holds already.
          const now = current()
          const next = now === undefined ? null : requestOf(now)
          again = again || next === null || !Draft.sameChanges(next.changes, request.changes)
          if (!again) say("failed")
          return again ? null : HAS_PROBLEMS
        }
        if (again) return null
        registry.set(noticeAtom, `Speichern ging nicht: ${listed(current(), result.failure.problems)}`)
        say("failed")
        return `Speichern ging nicht: ${listed(current(), result.failure.problems)}`
      }
      case "Api.Conflicted":
      case "Api.Refused":
      case "Api.Offline":
        say("failed")
        clearTimeout(timer)
        timer = setTimeout(() => void flush(), 5000)
        return result.failure._tag === "Api.Refused" ? `Speichern ging nicht: ${result.failure.message}` : UNSAVED
    }
  }

  /** Saves the draft now. The answer is why the last autosave failed, or null. */
  const flush = (): Promise<string | null> => {
    clearTimeout(timer)
    due = undefined
    // A save now could land behind the answer that is about to show. The edits wait in the browser and come back with it.
    if (publishing || registry.get(reopeningAtom)) return Promise.resolve(null)
    if (running !== undefined) {
      again = true
      return running
    }
    running = (async () => {
      let failure: string | null
      do {
        again = false
        failure = await saveOnce()
      } while (again)
      return failure
    })().finally(() => {
      running = undefined
    })
    return running
  }

  /** Saves the draft when typing pauses, and once a second while it doesn't: the page beside the form shows what is saved. */
  const schedule = () => {
    clearTimeout(timer)
    const now = Date.now()
    due ??= now + 1000
    timer = setTimeout(() => void flush(), Math.max(0, Math.min(600, due - now)))
  }

  /**
   * Sends the draft at once, as the person or the tab goes away, without waiting for an autosave still
   * on its way: the server takes this one on top of that whichever arrives first.
   */
  const sendNow = (keepalive: boolean) => {
    const open = current()
    const request = open === undefined ? null : Draft.request(open.draft, (field, value) => isSendable(open, field, value), unheard?.page === open.page ? unheard.request.changes : [])
    // A tab that hides while its record is read again keeps its edits in the browser, as an autosave does.
    if (open === undefined || request === null || (keepalive && registry.get(reopeningAtom))) return
    const isOnItsWay = flying.has(open.page) && unheard?.page === open.page && Draft.sameChanges(unheard.request.changes, request.changes)
    if (isOnItsWay) return
    clearTimeout(timer)
    const number = ++sent
    const saving = send(open.page, request, keepalive).then((result) => {
      if (Result.isSuccess(result)) return apply(open.page, number, result.success, request)
      if (result.failure._tag === "Api.Unauthorized") return unauthorized(result.failure)
      // A tab that only hid lives on, and its next autosave builds on this one, or tries again.
      if (current()?.page === open.page) return schedule()
      return tellLeft(open.page)
    })
    void track(open.page, saving)
  }

  /** The tab goes away: the request outlives it. */
  const flushOnExit = () => sendNow(true)

  /** The person goes on to another record or screen. */
  const leave = () => sendNow(false)

  const close = () => {
    leave()
    looks++
    registry.set(openAtom, { kind: "none" })
  }

  /** The record is off the Site. Someone who went on to another one meanwhile stays there. */
  const gone = (here: boolean, notice: string | null, record: string) => {
    options.onPublished()
    lost(record)
    if (!here) return notice === null ? undefined : registry.set(noticeAtom, notice)
    looks++
    registry.set(openAtom, { kind: "none" })
    options.onGone(notice, record)
  }

  /**
   * Asks which Fields of the draft moved on the live Site, whether visitors see the Page, and what colleagues have open
   * on it. A Status both people want falls out of the draft; everything else in it stays as it is. A record without a
   * draft shows what a colleague published on it, and one whose draft a colleague took over shows what is left.
   */
  const recheck = async (): Promise<ReadonlyArray<Api.Moved>> => {
    const target = current()
    if (target === undefined) return []
    const [here, before] = [look(), applied]
    const result = await run(Api.changeSet(target.page, { live: target.shows, draft: target.draft.changeSet }))
    // An autosave or a resolution answered since, or another record is open: this answer is the older one.
    if (Result.isSuccess(result) && (!here() || before !== applied)) return current()?.moved ?? []
    if (Result.isFailure(result)) {
      if (result.failure._tag === "Api.Unauthorized") unauthorized(result.failure)
      return target.moved
    }
    const { published, takenBy } = result.success
    if (takenBy !== undefined) {
      await reloadAfterStale(target.page, takenBy)
      return []
    }
    if (published !== undefined && Draft.count(target.draft) === 0 && !isWriting()) {
      await open(target.page, `${published} hat hier gerade etwas veröffentlicht. Du siehst schon den neuen Stand.`)
      return []
    }
    registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...heard(editing, result.success), days: result.success.changeSet?.days ?? editing.days })))
    const { changeSet } = result.success
    const agreed = (changeSet?.moved ?? []).filter((moved) => isAgreed(moved, changeSet?.changes ?? []))
    if (agreed.length > 0) await resolveMoved(agreed.map(({ field }) => ({ field, keep: "theirs" })), agreed)
    return current()?.moved ?? []
  }

  /** Saves everything in the draft, also what is typed meanwhile. The answer is why the server does not hold it all, or null. */
  const saveAll = async (): Promise<string | null> => {
    const here = look()
    for (let tries = 0; tries < 5; tries++) {
      const failure = await flush()
      if (failure !== null || !here()) return failure
      // The server may have refused a value. Without it, the rest must not go online alone.
      if (registry.get(hasProblemsAtom)) return HAS_PROBLEMS
      const open = current()
      if (open === undefined || requestOf(open) === null) return null
    }
    return UNSAVED
  }

  /**
   * The draft to put online, once the server holds all of it and nothing in it moved: what goes live is
   * what the person sees. Otherwise why nothing may go online now, or undefined when the draft they
   * acted on is not the open one any more, which they were told.
   */
  const ready = async (): Promise<Editing | { readonly kind: "unsaved"; readonly why: string } | { readonly kind: "moved" } | undefined> => {
    const here = look()
    const saved = async () => {
      const why = await saveAll()
      return why === null ? undefined : ({ kind: "unsaved", why } as const)
    }
    const first = await saved()
    if (!here()) return undefined
    if (first !== undefined) return first
    if (current()?.holdsGone === true) return { kind: "unsaved", why: HOLDS_GONE }
    // The live Site may have moved under the draft since the last look: then the editor decides first.
    if ((await recheck()).length > 0) return here() ? { kind: "moved" } : undefined
    // What the person typed during that look goes along.
    const last = await saved()
    if (!here()) return undefined
    if (last !== undefined) return last
    const target = current()
    if (target === undefined || Draft.count(target.draft) === 0) return undefined
    return target.moved.length > 0 ? { kind: "moved" } : target
  }

  /** Sends what puts the draft online. What is typed until the answer comes waits in the browser. */
  const putOnline = async <A, E>(request: Effect.Effect<A, E>) => {
    publishing = true
    const result = await run(request)
    publishing = false
    // Edits made meanwhile go out now: on this draft when it stays one, or on the record opened since.
    schedule()
    return result
  }

  /** Says at every Field what keeps the draft from going online, and goes to the first. The answer is whether there is one. */
  const showObstacles = (): boolean => {
    const obstacles = registry.get(obstaclesAtom)
    const first = obstacles[0]
    if (first === undefined) return false
    registry.update(leftFieldsAtom, (left) => new Set([...left, ...obstacles.map(({ path }) => path)]))
    goTo(first.path)
    return true
  }

  /** Runs what a press asks for, and nothing while another one runs. The bar says what it is from the first moment. */
  const doing = async <A>(what: Doing, work: () => Promise<A>): Promise<A | undefined> => {
    if (registry.get(doingAtom) !== null) return undefined
    registry.set(doingAtom, what)
    try {
      return await work()
    } finally {
      registry.set(doingAtom, null)
    }
  }

  /** What the button in the bar does: puts the draft online, and with it a Page that is not. */
  const publish = async (): Promise<void> => {
    const open = current()
    if (open === undefined || showObstacles()) return
    const deletes = Draft.deletes(open.draft)
    await doing(!deletes && open.live !== null && open.live !== "draft" && open.draft.values["$status"] === "draft" ? "offline" : "publish", putDraftOnline)
  }

  const putDraftOnline = async (): Promise<void> => {
    const before = current()
    if (before === undefined) return
    const status = Online.published(before.live, before.draft.values["$status"], before.cameFrom)
    if (!Draft.deletes(before.draft) && !Draft.equal(status, before.draft.values["$status"] ?? null) && "$status" in before.draft.values)
      registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.settle(Draft.edit(Draft.settle(draft), "$status", status))))
    const target = await ready()
    // The person pressed the button on a Page that was online. That it is not any more is for them to know first.
    if (target?.kind === "editing" && target.live === "draft" && before.live !== "draft" && before.live !== null && !Draft.deletes(target.draft))
      return registry.set(noticeAtom, "Noch nicht veröffentlicht. Jemand hat die Seite inzwischen von der Website genommen. „Veröffentlichen“ stellt sie mit deinen Änderungen wieder online.")
    if (target?.kind === "unsaved") return registry.set(noticeAtom, `Noch nicht veröffentlicht. ${target.why} Online ist alles so, wie es war.`)
    if (target?.kind !== "editing") return
    const here = look()
    const result = await putOnline(Api.publish({ csrf, page: target.page, held: Draft.held(target.draft) }))
    if (Result.isSuccess(result) && Draft.deletes(target.draft)) {
      gone(here(), null, target.page)
      return deleted(target.page, titleOf(target), null)
    }
    if (Result.isSuccess(result)) {
      for (const [key, value] of Object.entries(target.draft.values)) {
        if (AltText.isKey(key)) Library.described(registry, AltText.file(key), value)
        if (AltText.isPoint(key)) Library.pointed(registry, key.slice(0, key.indexOf("/")), value)
      }
      const published = { kind: "published", id: result.success, at: Date.now(), draft: { ...target, outcome: null } } as const
      // What was typed since was typed on what just went online, so it is no conflict with it.
      const onLive = (draft: Draft) => Draft.published(draft, target.draft)
      // It is online now, so the bar says so, though what else changed by that is still to be read. A new Page is more than its draft.
      registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => {
        const draft = onLive(editing.draft)
        // Reading the record again forgets its steps too, unless the person has typed on.
        return { ...editing, draft: Draft.count(draft) === 0 ? Draft.withoutSteps(draft) : draft, media: exchangedIn(editing.media, target.draft), outcome: target.created ? null : published }
      }))
      if (!target.created) registry.set(doingAtom, null)
      updateLeft(target.page, onLive)
      if (here()) {
        await open(target.page)
        registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, outcome: published })))
      }
      return options.onPublished()
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        return reloadAfterStale(target.page, result.failure.takenBy, result.failure.changeSet)
      case "Api.Conflicted": {
        const { moved, movedBy } = result.failure.changeSet ?? { moved: [], movedBy: null }
        return registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, moved, movedBy })))
      }
      case "Api.Unauthorized":
        return unauthorized(result.failure)
      case "Api.Refused":
        // Read again, the record says what of it is somebody else's by now.
        if (result.failure.status === 403 && here()) await open(target.page)
        return (current()?.gone.length ?? 0) > 0 ? undefined : registry.set(noticeAtom, result.failure.message)
      case "Api.Invalid":
        if (here() && tryNextAddress(target, result.failure.problems)) return putDraftOnline()
        return registry.set(noticeAtom, `Veröffentlichen ging nicht: ${listed(current(), result.failure.problems)}`)
      case "Api.Offline":
        return registry.set(noticeAtom, "Veröffentlichen hat nicht geklappt. Versuch es gleich noch einmal.")
    }
  }

  /** Takes the open Page off the Website at once. What waits in the draft goes on waiting. */
  const takeOffline = () => doing("offline", async () => {
    clearTimeout(timer)
    const here = look()
    await flush()
    const target = current()
    if (target === undefined || !here()) return
    const result = await run(Api.takeOffline({ csrf, page: target.page }))
    if (Result.isFailure(result)) {
      if (result.failure._tag === "Api.Unauthorized") return unauthorized(result.failure)
      return registry.set(noticeAtom, result.failure._tag === "Api.Refused" ? result.failure.message : "Das hat nicht geklappt. Die Seite ist noch online. Versuch es gleich noch einmal.")
    }
    const id = result.success
    if (here()) {
      await open(target.page)
      if (id !== null) registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, outcome: { kind: "offline", id } })))
    }
    options.onPublished()
  })

  /** Has the draft take the Page off the Website, for a schedule to do it at its time, or no more. */
  const planOffline = (plans = true) => {
    const open = current()
    if (open !== undefined) setAll({ $status: plans ? "draft" : open.draft.before["$status"] })
  }

  /**
   * Schedules the draft to go live at `start` and back at `end`, on the Site's wall clock. The answer
   * is what to tell the person at the times they entered, or null when there is nothing to say there.
   */
  const publishLater = async (start: string | null, end: string | null): Promise<string | null> => (await doing("plan", () => plan(start, end))) ?? null

  /**
   * Has the Page go off the Website at `start`, as its Status alone. The draft said so only for the form to ask when;
   * what else the person has begun there goes on waiting, as the question promised.
   */
  const planOfflineAt = async (page: string, start: string | null, end: string | null): Promise<string | null> => {
    const here = look()
    const result = await putOnline(Api.takeOfflineLater({ csrf, page, start, end }))
    if (Result.isSuccess(result)) {
      planOffline(false)
      options.onPublished()
      const notice = "Geplant. Die Seite geht von selbst von der Website."
      if (here()) await open(page, notice)
      else registry.set(noticeAtom, notice)
      return null
    }
    switch (result.failure._tag) {
      case "Api.Unauthorized":
        unauthorized(result.failure)
        return null
      case "Api.Refused":
        return result.failure.message
      default:
        return "Das Planen hat nicht geklappt. Versuch es gleich noch einmal."
    }
  }

  const plan = async (start: string | null, end: string | null): Promise<string | null> => {
    const before = current()
    if (before !== undefined && !Draft.deletes(before.draft) && before.live !== null && before.live !== "draft" && before.draft.values["$status"] === "draft") return planOfflineAt(before.page, start, end)
    const status = before === undefined ? null : Online.published(before.live, before.draft.values["$status"], before.cameFrom)
    if (before !== undefined && !Draft.deletes(before.draft) && "$status" in before.draft.values && !Draft.equal(status, before.draft.values["$status"] ?? null))
      registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.settle(Draft.edit(Draft.settle(draft), "$status", status))))
    const target = await ready()
    if (target === undefined) return null
    if (target.kind === "unsaved") return `Noch nicht geplant. ${target.why}`
    const moved = "Jemand hat inzwischen Felder deines Entwurfs geändert. Entscheide zuerst, welche Fassung gilt."
    if (target.kind === "moved") return moved
    const here = look()
    const result = await putOnline(Api.schedulePublish({ csrf, page: target.page, held: Draft.held(target.draft), start, end }))
    if (Result.isSuccess(result)) {
      options.onPublished()
      const notice = "Geplant. Deine Änderungen gehen von selbst online."
      // What was typed since was typed on the set that is scheduled now, so it is a new draft.
      updateLeft(target.page, Draft.scheduled)
      if (!here()) {
        registry.set(noticeAtom, notice)
        return null
      }
      registry.update(openAtom, (now) => updateDraft(now, Draft.scheduled))
      if (!target.created) {
        await open(target.page, notice)
        return null
      }
      // A new Page has nothing to open until it is live.
      looks++
      registry.set(openAtom, { kind: "none" })
      registry.set(noticeAtom, notice)
      window.location.hash = "#/geplant"
      return null
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        await reloadAfterStale(target.page, result.failure.takenBy, result.failure.changeSet)
        return null
      case "Api.Conflicted":
        await recheck()
        return moved
      case "Api.Unauthorized":
        unauthorized(result.failure)
        return null
      case "Api.Refused":
        if (result.failure.status === 403 && here()) await open(target.page)
        return result.failure.message
      case "Api.Invalid":
        return `Das ließ sich nicht planen: ${listed(current(), result.failure.problems)}`
      case "Api.Offline":
        return "Das hat nicht geklappt. Versuch es gleich noch einmal."
    }
  }

  /** Resolves each Field of the draft that moved: keep the live value, or keep the editor's. */
  const resolveMoved = async (choices: ReadonlyArray<Api.Choice>, shown: ReadonlyArray<Api.Moved> = current()?.moved ?? []) => {
    // The live values the person chose against, before the flush brings newer ones.
    const resolutions = Api.resolutions(choices, shown)
    const here = look()
    await flush()
    const target = current()
    if (target === undefined || !here()) return
    const result = await run(Api.resolve({ csrf, page: target.page, seen: Draft.seen(target.draft), resolutions }))
    if (Result.isSuccess(result)) {
      const rebased = resolutions.flatMap((resolution) => {
        const key = Draft.keyOf(resolution)
        // A change the draft has no key for, such as a list item's Translation, comes back from the server as it is.
        return Draft.holds(target.draft, key) ? [{ key, keep: resolution.keep, now: resolution.now }] : []
      })
      applied = ++sent
      const { changeSet } = result.success
      // The server takes a deletion back whole once its author keeps the record.
      const kept = Draft.deletes(target.draft) && resolutions.some(({ page, field, keep }) => page === undefined && keep === "theirs" && ["$page", "$path", "$media"].includes(field))
      registry.update(openAtom, (now) =>
        updateEditing(now, target.page, (editing) => heard({ ...editing, draft: Draft.saved(Draft.resolved(kept ? keep(editing.draft) : editing.draft, rebased), changeSet) }, result.success)),
      )
      // The draft shows an older record than the one decided on, or lacks a Section of the order decided on.
      if (kept || resolutions.some((resolution) => !Draft.knowsOrder(target.draft, resolution))) await open(target.page)
      if (result.success.aside !== undefined) registry.set(noticeAtom, "Dein Foto ist nicht mehr auf der Seite. Was du dazu geschrieben hast, liegt als Entwurf bei dem Foto.")
      return
    }
    switch (result.failure._tag) {
      case "Api.Stale":
        return reloadAfterStale(target.page, result.failure.takenBy, result.failure.changeSet)
      case "Api.Unauthorized":
        return unauthorized(result.failure)
      case "Api.Conflicted": {
        const { moved, movedBy } = result.failure.changeSet ?? { moved: [], movedBy: null }
        registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, moved, movedBy })))
        return registry.set(noticeAtom, MOVED_AGAIN)
      }
      case "Api.Invalid":
      case "Api.Refused":
      case "Api.Offline":
        return registry.set(noticeAtom, "Das ließ sich gerade nicht übernehmen. Versuch es gleich noch einmal.")
    }
  }

  /**
   * Takes the last Publish back, or the one the history names as `earlier`, through a Change set that
   * reverts it, or resolves and publishes the revert that conflicted. What that one had undone is online `again` then.
   */
  const revert = (choices?: ReadonlyArray<Api.Choice>, earlier?: string, again = current()?.revert?.again === true) => doing(earlier === undefined && choices === undefined && current()?.outcome?.kind === "offline" ? "online" : again ? "again" : "revert", async () => {
    const target = current()
    const id = earlier ?? target?.revert?.reverts ?? (target?.outcome?.kind === "published" || target?.outcome?.kind === "offline" ? target.outcome.id : undefined)
    if (target === undefined || id === undefined) return
    const here = look()
    const result = await run(Api.revert({ csrf, page: target.page, id, alone: earlier !== undefined, ...(choices === undefined ? {} : { answer: { revert: target.revert?.id, resolutions: Api.resolutions(choices, target.revert?.conflicts ?? []) } }) }))
    if (Result.isSuccess(result)) {
      if (here()) {
        await open(target.page)
        registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, outcome: { kind: "reverted", earlier: earlier !== undefined || choices !== undefined, again } })))
      }
      return options.onPublished()
    }
    switch (result.failure._tag) {
      case "Api.Conflicted": {
        const conflicted = result.failure.revert
        if (choices !== undefined) registry.set(noticeAtom, MOVED_AGAIN)
        return registry.update(openAtom, (now) => updateEditing(now, target.page, (editing) => ({ ...editing, revert: conflicted })))
      }
      case "Api.Unauthorized":
        return unauthorized(result.failure)
      case "Api.Refused":
        // An answer to a question that is no longer open: the Page says what is there now.
        if (choices !== undefined && here()) return open(target.page, result.failure.message)
        return registry.set(noticeAtom, result.failure.message)
      case "Api.Invalid":
        return registry.set(noticeAtom, `${again ? "Veröffentlichen" : "Zurücknehmen"} ging nicht: ${listed(current(), result.failure.problems)}`)
      case "Api.Stale":
      case "Api.Offline":
        return registry.set(noticeAtom, `${again ? "Veröffentlichen" : "Zurücknehmen"} hat nicht geklappt. Versuch es gleich noch einmal.`)
    }
  })

  /** Says that a record is deleted, with "Rückgängig", which brings back what the person had begun on it too. */
  const deleted = (record: string, title: string, draft: Dropped | null) =>
    files.say(`„${title}“ ist gelöscht und liegt im Papierkorb.`, async () => {
      const back = await run(Api.bringBack({ csrf, record }))
      if (Result.isFailure(back) || back.success.result === "cannot") {
        const why = Result.isFailure(back) ? files.why(back.failure) : back.success.result === "cannot" ? back.success.error : null
        return why === null ? undefined : files.say(why)
      }
      noLonger.delete(record)
      const failure = draft === null ? null : await restored(draft)
      options.onPublished()
      const said = failure === null ? null : files.why(failure)
      files.say(`„${title}“ ist wieder da.${said === null ? "" : ` Deine Änderungen daran liegen noch im Papierkorb. ${said}`}`, null, record.startsWith("md_") ? `#/medien/${record}` : `#/seiten/${record}`)
    })

  /**
   * Deletes a Page at once, open or not, and goes on to `next`, the list it was in. The answer is why it is still
   * there, or null.
   */
  const deletePage = async (page: Pick<Api.PageSummary, "id" | "title">, along: ReadonlyArray<string>, next: string): Promise<string | null> => {
    clearTimeout(timer)
    // What the server can take is in the draft first, so the way back brings it too.
    if (current()?.page === page.id) await flush()
    const open = current()?.page === page.id ? current() : undefined
    const here = look()
    const result = await run(Api.deletePage({ csrf, page: page.id, files: along }))
    if (Result.isFailure(result)) return files.why(result.failure)
    const unsaved = open === undefined ? { values: {}, before: {}, saved: {} } : Draft.unsaved(open.draft)
    dropCopy(ownKey(page.id))
    seen.delete(page.id)
    options.onPublished()
    lost(page.id)
    if (open !== undefined && here()) {
      looks++
      registry.set(openAtom, { kind: "none" })
      window.location.hash = next
    }
    deleted(page.id, page.title ?? "Ohne Titel", result.success === null && Object.keys(unsaved.values).length === 0 ? null : { page: page.id, id: result.success, rev: open?.draft.rev ?? null, unsaved })
    return null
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

  /**
   * Writes a date. An end that hangs on it goes along by as many days, so an event that moves keeps its length:
   * `was` is the date before, which the box may have lost while someone types.
   */
  const writeDate = (path: string, value: string | null, was: unknown) => {
    registry.update(openAtom, (now) => {
      const open = editing(now)
      if (open === undefined) return now
      const written = writeAt(open.draft, path, value)
      const beside = FieldPath.translation(path) === undefined ? Dump.besideAt(open.fields, path, within(open)) : undefined
      const name = path.slice(path.lastIndexOf("/") + 1)
      const key = FieldPath.field(path)
      const ends = (beside?.fields ?? []).flatMap((field) => {
        const end = beside?.values[field.name]
        const moved = field.type === "date" && field.after === name && value !== null && Predicate.isString(end) ? endFor(end, was, value) : undefined
        return moved === undefined ? [] : [{ path: siblingOf(path, field.name), moved }]
      })
      const values = ends.reduce<Readonly<Record<string, unknown>>>((all, end) => {
        const at = FieldPath.field(end.path)
        return { ...all, [at]: FieldPath.write(at in all ? all[at] : open.draft.values[at], end.path, end.moved) }
      }, { [key]: written.values[key] })
      return { ...open, draft: ends.length === 0 ? written : Draft.editAlong(open.draft, values, path) }
    })
    schedule()
  }

  /** Adds an empty entry to the list at `path`, before the item `before` or at the end. Its card takes the cursor. A list of lines begins one, which is an entry once something stands in it. */
  const addItem = (path: string, list: Dump.ListField, before?: string) => {
    if (Lists.lineOf(list) !== undefined) return registry.set(addedAtom, path)
    const item = FieldPath.newItem(list)
    changeItems(path, (now) => {
      const at = now.findIndex(({ id }) => id === before)
      return at === -1 ? [...now, item] : now.toSpliced(at, 0, item)
    })
    registry.set(addedAtom, FieldPath.item(path, item.id))
  }

  /** Moves an entry to the end of another list of the same Field, such as a person to another group, with its Translations, as one undo step. */
  const moveItem = (from: string, id: string, to: string) => {
    registry.update(openAtom, (open) =>
      updateDraft(open, (draft) => {
        const settled = Draft.settle(draft)
        const item = FieldPath.items(valueIn(settled, from)).find((candidate) => candidate.id === id)
        if (item === undefined) return settled
        const field = FieldPath.field(from)
        const without = FieldPath.write(settled.values[field], from, FieldPath.changeItems(valueIn(settled, from), (now) => now.filter((other) => other.id !== id)))
        const value = FieldPath.write(without, to, FieldPath.changeItems(valueIn(settled, to), (now) => [...now, item]))
        const translated = Object.keys(settled.values).flatMap((key) => {
          const at = FieldPath.translation(key)
          return at?.field.startsWith(`${from}/${id}/`) === true ? [{ key, now: Draft.key(`${to}${at.field.slice(from.length)}`, at.lang) }] : []
        })
        const all = Draft.withKeys(settled, Object.fromEntries(translated.map(({ now }) => [now, null])))
        return Draft.editAll(all, { [field]: value, ...Object.fromEntries(translated.flatMap(({ key, now }) => [[key, null], [now, settled.values[key]]])) })
      }),
    )
    void flush()
  }

  /** Adds, moves or removes a list's items, as one undo step. */
  const changeItems = (path: string, change: (items: ReadonlyArray<FieldPath.Item>) => ReadonlyArray<FieldPath.Item>) => {
    registry.update(openAtom, (open) =>
      updateDraft(open, (draft) => {
        const settled = Draft.settle(draft)
        return Draft.settle(writeAt(settled, path, FieldPath.changeItems(valueIn(settled, path), change)))
      }),
    )
    void flush()
  }

  /**
   * Gives the language of `at` its own copy of the German list, as one undo step. Items keep their IDs, so the
   * two lists know which entries they share. A text inside that was translated already, from before each
   * language had its own list, comes along and gives up its own Translation.
   */
  const startList = (at: string) => {
    const translation = FieldPath.translation(at)
    if (translation === undefined) return
    registry.update(openAtom, (open) =>
      updateDraft(open, (draft) => {
        const settled = Draft.settle(Draft.withKeys(draft, { [at]: null }))
        const old = Object.keys(settled.values).filter((key) => key.startsWith(`${at}/`) && settled.values[key] !== null)
        const german = valueIn(settled, translation.field)
        const own = old.reduce((list, key) => FieldPath.write(list, `${FieldPath.VALUE}${key.slice(at.length)}`, translatedValue(settled.values[key])), german)
        return Draft.editAll(settled, { [at]: { value: own }, ...Object.fromEntries(old.map((key) => [key, null])) })
      }),
    )
    registry.set(focusAtom, at)
    void flush()
  }

  /** Drops the language's own list, so its page shows the German one again, as one undo step. */
  const dropList = (at: string) => {
    registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.editAll(Draft.settle(draft), { [at]: null })))
    void flush()
  }

  /** Adds, moves, duplicates or removes Sections of the sections Field `field`, as one undo step. */
  const changeSections = (field: string, change: (sections: ReadonlyArray<Sections.Section>) => ReadonlyArray<Sections.Section>) => {
    registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.settle(Draft.edit(Draft.settle(draft), field, Sections.change(draft.values[field], change)))))
    void flush()
  }

  /** Adds a new Section of a type at `position`, counted from 0, or at the end. Whoever adds a text writes it. */
  const addSection = (field: string, name: string, type: Dump.SectionType, position?: number) => {
    const section = Sections.make(name, type)
    const path = `${field}/${section.id}`
    changeSections(field, (now) => now.toSpliced(position ?? now.length, 0, section))
    const at = writingIn({ [name]: type }, path, name)
    if (at === path) select(path)
    else goTo(at)
  }

  const select = (path: string | null) => {
    registry.set(selectionAtom, path)
    registry.set(fieldAtom, null)
  }

  /** The person leaves a Field, so from now on the card says what is wrong there. */
  const leaveField = (path: string) => {
    if (!registry.get(leftFieldsAtom).has(path)) registry.update(leftFieldsAtom, (left) => new Set([...left, path]))
  }

  /** Sets several of the Page's own values, such as who sees it, as one undo step. */
  const setAll = (values: Readonly<Record<string, unknown>>) => {
    registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.editAll(Draft.settle(draft), values)))
    void flush()
  }

  /** Selects a Field, and with it its Section or the Page. */
  const selectField = (path: string) => {
    const open = current()
    if (open === undefined) return
    // A Translation lies where the Field it translates does, and that Field is what the page shows.
    const at = FieldPath.translation(path)?.field ?? path
    registry.set(selectionAtom, sectionOf(open, at))
    registry.set(fieldAtom, at)
  }

  /** Says a stale Translation still fits: it counts as made from the German it is saved with, as one undo step. */
  const confirmTranslation = (path: string) => {
    registry.update(openAtom, (open) => updateDraft(open, (draft) => Draft.settle(Draft.edit(Draft.settle(draft), path, { value: translatedValue(draft.values[path]) }))))
    void flush()
  }

  /** Shows the Field a path names, in German or another language, and puts the cursor in it. A list item around it opens. */
  const goTo = (path: string, clicked: Clicked = null) => {
    registry.set(languageAtom, FieldPath.translation(path)?.lang ?? null)
    selectField(path)
    registry.set(clickedAtom, clicked)
    registry.set(focusAtom, path)
  }

  /** Puts the cursor where the photo in the image Field at `path` is described. Its box takes it, wherever the photo shows its own (AltText.at()). */
  const describe = (path: string) => {
    const open = current()
    if (open === undefined) return
    registry.set(languageAtom, null)
    select(sectionOf(open, path))
    registry.set(focusAtom, AltText.at(path))
  }

  /** Opens another record, at the Field a Page shows of it or a search found, in the language `lang` or the one the person works in. */
  const openAt = (record: string, path: string | null, clicked: Clicked = null, lang: string | null = registry.get(languageAtom)) => {
    const take = () => {
      if (path === null) return
      // An Embed's Fields have no inputs in the card, but the rich text that holds it has.
      const field = path.split("/em_", 1)[0] ?? path
      const [stack, section] = field.split("/")
      registry.set(languageAtom, lang)
      registry.set(selectionAtom, section?.startsWith("se_") === true ? `${stack}/${section}` : null)
      registry.set(fieldAtom, field)
      registry.set(clickedAtom, clicked)
      registry.set(focusAtom, lang === null ? field : Draft.key(field, lang))
    }
    if (current()?.page === record) return take()
    aim = { record, take }
    window.location.hash = record.startsWith("md_") ? `#/medien/${record}` : `#/seiten/${record}`
  }
  const openSiteField = (path: string) => openAt(Api.SITE, path)

  /** Says where the open record changed since `before`, for the page to show it. */
  const tellBroughtBack = (before: Editing | undefined) => {
    const now = current()
    if (before === undefined || now?.page !== before.page) return
    const first = Draft.differences(before.draft, now.draft).find((difference) => difference.page === undefined && !difference.field.startsWith("$"))
    if (first !== undefined) registry.set(broughtBackAtom, { path: first.field })
  }

  const undo = () => {
    const open = current()
    const batch = open === undefined ? undefined : Draft.lastBatch(open.draft)
    registry.update(openAtom, (now) => updateDraft(now, Draft.undo))
    tellBroughtBack(open)
    // The step took the entries of files chosen at once, so none of those files adds another.
    const stopped = batch === undefined ? 0 : uploads.giveUp(batch)
    if (stopped > 0) registry.set(noticeAtom, `${stopped === 1 ? "1 Datei, die noch unterwegs war, kommt" : `${stopped} Dateien, die noch unterwegs waren, kommen`} nicht mehr in die Liste.`)
    schedule()
  }

  /** Takes back every step after `step`, which `lastStepAtom` gave, or all of them when it was null. */
  const undoTo = (step: unknown) => {
    const steps = current()?.draft.steps ?? []
    const at = steps.findIndex((candidate) => candidate === step)
    if (step !== null && at === -1) return
    for (let left = steps.length - 1 - at; left > 0; left--) undo()
  }

  const redo = () => {
    const open = current()
    registry.update(openAtom, (now) => updateDraft(now, Draft.redo))
    tellBroughtBack(open)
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

  /** Puts what a version of the open record held into the draft, as one undo step. The answer names what of it could not come. */
  const bringBack = (version: Api.RecordVersion): ReadonlyArray<string> => {
    const shown = current()
    if (shown === undefined) return []
    const { draft, lost } = Versions.broughtBack(shown, version)
    registry.set(openAtom, { ...shown, draft, refused: {}, outcome: null })
    registry.set(noticeAtom, null)
    void flush()
    return lost
  }

  /** Makes a colleague's draft the person's own, beside what they changed themselves, and opens it. */
  const takeOver = async (draft: Api.TeamDraft): Promise<void> => {
    const here = look()
    await flush()
    const result = await run(Api.takeDraft({ csrf, id: draft.id }))
    if (Result.isFailure(result)) {
      if (result.failure._tag === "Api.Unauthorized") return unauthorized(result.failure)
      registry.set(noticeAtom, result.failure._tag === "Api.Refused" ? result.failure.message : "Übernehmen hat nicht geklappt. Versuch es gleich noch einmal.")
      return void recheck()
    }
    const { record, by, left } = result.success
    const both = left.length === 0 ? "" : ` ${left.length === 1 ? "Eine Stelle habt" : `${left.length} Stellen habt`} ihr beide geändert: Hier steht deine Fassung, die von ${by} bleibt offen.`
    const notice = `Der Entwurf von ${by} gehört jetzt dir. Online ist davon noch nichts.${both}`
    options.onPublished()
    if (here()) await open(record, notice)
    else registry.set(noticeAtom, notice)
  }

  /** Takes a delete back, as one undo step. */
  const keepPage = () => {
    registry.update(openAtom, (open) => updateDraft(open, keep))
    void flush()
  }

  /** Waits until the page beside the form shows what is saved, for a moment at most. */
  const rendered = () =>
    new Promise<void>((done) => {
      const isDone = () => (registry.get(renderedAtom) ?? Infinity) >= registry.get(savesAtom)
      if (isDone()) return done()
      const end = () => {
        clearTimeout(limit)
        stop()
        done()
      }
      const limit = setTimeout(end, 2000)
      const stop = registry.subscribe(renderedAtom, () => isDone() && end())
    })

  /** Discards the draft, or a new Page before it ever went live, and says so with the way back. */
  const discard = () => doing("discard", async () => {
    const here = look()
    // What the server can take is on it first, so the way back brings it too.
    await flush()
    const target = current()
    if (target === undefined || !here()) return
    clearTimeout(timer)
    const { changeSet: id, rev } = target.draft
    const unsaved = Draft.unsaved(target.draft)
    if (id !== null) {
      const result = await run(Api.discardDraft({ csrf, page: target.page, held: Draft.held(target.draft) }))
      if (Result.isFailure(result)) {
        if (result.failure._tag === "Api.Unauthorized") return unauthorized(result.failure)
        if (result.failure._tag === "Api.Stale") return reloadAfterStale(target.page, result.failure.takenBy, result.failure.changeSet)
        return registry.set(noticeAtom, "Verwerfen hat nicht geklappt. Versuch es gleich noch einmal.")
      }
    }
    // A record that stays open is read again on the screen, and its page with it.
    if (target.created || !here()) seen.delete(target.page)
    dropCopy(ownKey(target.page))
    const notice = target.created ? "Der Entwurf ist verworfen." : "Deine Änderungen sind verworfen. Online ist alles so, wie es war."
    const tell = () => registry.set(discardedAtom, { page: target.page, id, rev, unsaved, notice })
    if (target.created) {
      tell()
      return gone(here(), notice, target.page)
    }
    options.onPublished()
    if (here()) {
      await open(target.page)
      const again = look()
      tellBroughtBack(target)
      // What the message says and what the page shows belong together.
      await rendered()
      if (!again()) return tell()
    }
    tell()
    registry.set(noticeAtom, notice)
  })

  /** Makes a draft that is gone the person's draft again. The answer is what kept it from that, or null. */
  const restored = async ({ page, id, rev, unsaved }: Dropped) => {
    if (id !== null) {
      const result = await run(Api.restoreDraft({ csrf, page, id, rev }))
      if (Result.isFailure(result)) return result.failure
    }
    // What the server never took comes back as what the browser kept of the set the server has again.
    if (Object.keys(unsaved.values).length > 0) writeCopy({ ...unsaved, key: newKey(page), changeSet: id, rev: id === null ? 0 : (rev ?? 0) + 1, offered: false, labels: {} })
    return null
  }

  /** Has the draft back that was discarded last, as it was. */
  const restoreDiscarded = async () => {
    const discarded = registry.get(discardedAtom)
    if (discarded === null) return
    const { page } = discarded
    const failure = await restored(discarded)
    if (failure !== null) {
      if (failure._tag === "Api.Unauthorized") return unauthorized(failure)
      return registry.set(noticeAtom, failure._tag === "Api.Refused" ? failure.message : "Das hat nicht geklappt. Versuch es gleich noch einmal.")
    }
    registry.set(discardedAtom, null)
    noLonger.delete(page)
    const notice = "Der Entwurf ist wieder da."
    options.onPublished()
    if (current()?.page === page) return open(page, notice)
    arriving = notice
    window.location.hash = page.startsWith("md_") ? `#/medien/${page}` : `#/seiten/${page}`
  }

  /**
   * Keeps what the server doesn't hold yet in the browser, and re-checks the draft against the live
   * Site now and then and whenever the window comes back. Returns what stops both and closes the
   * record, so the next login, maybe someone else's, never finds this one's draft open.
   */
  const start = () => {
    ended = false
    const unsubscribe = registry.subscribe(openAtom, (now) => {
      const open = editing(now)
      if (open === undefined) return
      seen.set(open.page, open)
      writeBackup(open)
    })
    const onFocus = () => void recheck()
    // A tab nobody looks at asks nothing.
    const interval = setInterval(() => document.visibilityState === "visible" && onFocus(), RECHECK_MS)
    window.addEventListener("focus", onFocus)
    uploads.start()
    files.start()
    return () => {
      ended = true
      unsubscribe()
      clearInterval(interval)
      clearTimeout(timer)
      window.removeEventListener("focus", onFocus)
      looks++
      uploads.stop()
      registry.set(openAtom, { kind: "none" })
      registry.set(leftAtom, [])
    }
  }

  /** What to tell the person once the record the panel is about to open has loaded. */
  const arrive = (notice: string | null) => {
    arriving = notice
  }

  const uploads = Uploads.make({ registry, csrf, account: options.account, onUnauthorized: unauthorized, save: () => flush() })
  const files = Files.make({
    registry,
    csrf,
    uploads,
    onUnauthorized: unauthorized,
    onChanged: async (file) => {
      registry.update(savesAtom, (saves) => saves + 1)
      const now = registry.get(openAtom)
      // One still being read was asked for before the change, and its answer would show the file as it was. The person
      // waits for this one, so the lists come after it.
      if ((now.kind === "editing" || now.kind === "loading") && now.page === file) await open(file)
      options.onPublished()
    },
  })

  /** Whether the record is open and still has what `path` goes through, so a file that arrives late finds its Field. */
  const holds = (record: string | null, path: string): boolean => {
    const open = current()
    if (open === undefined || open.page !== record) return false
    const translation = FieldPath.translation(path)
    const { values } = open.draft
    if (translation === undefined) return FieldPath.has(values[FieldPath.field(path)], path)
    return FieldPath.has(values[FieldPath.field(translation.field)], translation.field) && FieldPath.has(translatedValue(values[translation.key]), translation.inner)
  }

  // Records off the Site, whose lists no file has to wait for.
  const noLonger = new Set<string>()
  const lost = (record: string) => {
    noLonger.add(record)
    uploads.deliver()
  }

  /**
   * Uploads files for the open record's list at `path`, an entry each with the file in its Field `name`, in
   * the order given. A file that arrives while its Page is not open waits for it.
   */
  const addFiles = (path: string, list: Dump.ListField, name: string, kinds: ReadonlyArray<Kind.Kind>, files: ReadonlyArray<File>) => {
    const target = current()
    if (target === undefined || files.length === 0) return
    const [record, batch] = [target.page, FieldPath.ulid()]
    const made: Array<string | undefined> = files.map(() => undefined)
    const key = FieldPath.translation(path)?.key ?? FieldPath.field(path)
    uploads.toLibrary(files, {
      place: Uploads.at(record, path),
      kinds,
      list: { record, title: titleOf(target), batch },
      done: (file, _, index) => {
        const isOpen = current()?.page === record && !registry.get(reopeningAtom)
        if (!isOpen && !noLonger.has(record)) return false
        if (!holds(record, path)) {
          registry.set(noticeAtom, IN_LIBRARY)
          return true
        }
        const empty = FieldPath.newItem(list)
        const item = { ...empty, fields: { ...empty.fields, [name]: file.id } }
        // The first of them comes into view; the rest follow it.
        if (made.every((id) => id === undefined)) registry.set(addedAtom, FieldPath.item(path, item.id))
        made[index] = item.id
        registry.update(openAtom, (open) =>
          updateDraft(open, (now) => {
            // A Translation the Page lacks has no key yet.
            const draft = Draft.withKeys(now, { [key]: null })
            const items = (value: unknown, change: (items: ReadonlyArray<FieldPath.Item>) => ReadonlyArray<FieldPath.Item>) => {
              const from = { ...draft, values: { ...draft.values, [key]: value } }
              return writeAt(from, path, FieldPath.changeItems(valueIn(from, path), change)).values[key]
            }
            const live = new Set(FieldPath.items(valueIn({ ...draft, values: draft.before }, path)).map(({ id }) => id))
            return Draft.join(
              draft,
              batch,
              key,
              (value) =>
                items(value, (now) => {
                  // A file sent again after others still comes before those chosen after it.
                  const at = now.findIndex(({ id }) => made.indexOf(id) > index)
                  return at === -1 ? [...now, item] : now.toSpliced(at, 0, item)
                }),
              (value) => items(value, (now) => now.filter(({ id }) => live.has(id) || !made.includes(id))),
            )
          }),
        )
        void flush()
        return true
      },
    })
  }

  /** What the record is called: a Page's title as the draft has it, or its address. */
  const titleOf = (open: Editing): string => {
    if (open.page === Api.SITE) return options.dump.site?.label ?? "Website"
    const title = open.draft.values.title
    return Predicate.isString(title) && title !== "" ? title : open.media === null ? PageTree.url(open.path) : "Datei ohne Titel"
  }

  return {
    open,
    close,
    arrive,
    uploads,
    files,
    holds,
    addFiles,
    schedule,
    flush,
    flushOnExit,
    saveBeforeLeaving,
    forget,
    publish,
    publishLater,
    showObstacles,
    takeOffline,
    planOffline,
    writeDate,
    setAll,
    recheck,
    resolveMoved,
    revert,
    cancelRevert,
    decide,
    dropGone,
    changeItems,
    addItem,
    moveItem,
    changeSections,
    addSection,
    startList,
    dropList,
    select,
    selectField,
    confirmTranslation,
    goTo,
    describe,
    openAt,
    openSiteField,
    undo,
    undoTo,
    redo,
    onHistoryKey,
    settle,
    deletePage,
    bringBack,
    takeOver,
    keepPage,
    discard,
    restoreDiscarded,
    leaveField,
    start,
  }
}

/** Whether the person has the cursor in a text, in the panel or on the page in its frame. */
const isWriting = (): boolean => {
  const at = document.activeElement
  const within = at instanceof HTMLIFrameElement ? at.contentDocument?.activeElement : at
  return within?.matches("input, textarea, [contenteditable]:not([contenteditable=false])") === true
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
        .filter((key) => key === "$page" || key === "$path" || key === "$media" || (key.startsWith("md_") && !AltText.isKey(key) && !AltText.isPoint(key)))
        .map((key) => [key, draft.before[key]]),
    ),
  )

/** The end that goes with the start `now`, or undefined when it stays: a time typed before the start had a day is on that day. */
const endFor = (end: string, was: unknown, now: string): string | undefined => {
  if (now.startsWith("T")) return undefined
  if (end.startsWith("T")) return `${now.slice(0, 10)}${end}`
  return Predicate.isString(was) ? movedBy(end, was, now) : undefined
}

/** The date `end` as many days on as `now` is from `was`, or undefined when they are on one day. */
const movedBy = (end: string, was: string, now: string): string | undefined => {
  const day = (date: string) => Date.parse(`${date.slice(0, 10)}T00:00:00Z`)
  const by = day(now) - day(was)
  const moved = new Date(day(end) + by)
  return by === 0 || Number.isNaN(moved.getTime()) || moved.getUTCFullYear() > 9999 ? undefined : `${moved.toISOString().slice(0, 10)}${end.slice(10)}`
}

/** What the person is told when an upload ends after they went on. */
export const IN_LIBRARY = "Die Datei ist hochgeladen. Du findest sie bei den Fotos oder Dokumenten."

/** Whether the draft holds a Field's value: the Formular edits it, or picks it, as an image or a file. */
const isDrafted = (field: Dump.Field) => Dump.isEditable(field) || Dump.picks(field) !== undefined

export type Controller = ReturnType<typeof make>

export * as Editor from "./Editor.ts"
