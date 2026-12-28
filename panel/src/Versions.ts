import * as Atom from "effect/reactivity/Atom"
import type { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import type { Editor } from "./Editor.ts"
import { FieldPath } from "./FieldPath.ts"
import { Lost } from "./Lost.ts"
import { Sections } from "./Sections.ts"

// Bringing a version of the open record back: what it held becomes the draft, as one undo step, on top of what is
// online as the panel shows it. So a colleague's Publish in between conflicts like with any edit, and "Schritt
// zurück" gives the draft from before back.

/** Whether the versions of the open record show in place of its form. */
export const shownAtom = Atom.make(false).pipe(Atom.keepAlive)

type Values = Readonly<Record<string, unknown>>
type Held = Pick<Api.Page["page"], "fields" | "translations">

const translationsOf = (record: Held): Values =>
  Object.fromEntries(
    Object.entries(record.translations ?? {}).flatMap(([lang, byPath]) => Object.entries(byPath).flatMap(([field, value]) => (field.startsWith("$") ? [] : [[Draft.key(field, lang), value] as const]))),
  )

/** What a version holds by Draft key, without what an update of the Site has no place for any more, and the names of that. */
const held = (editing: Editor.Editing, record: Held): { readonly values: Values; readonly lost: ReadonlyArray<string> } => {
  const { stacks, before } = editing.draft
  const all: Values = { ...record.fields, ...translationsOf(record) }
  const entries = Object.entries(all).flatMap(([path, value]) => (path in stacks ? Sections.of(value).map((section) => ({ path: `${path}/${section.id}`, value: section as unknown })) : [{ path, value }]))
  const { kept, lost } = Lost.sort(editing, before, all, entries)
  const byPath = new Map(kept.map((entry) => [entry.path, entry.value]))
  const values = Object.fromEntries(
    Object.keys(all).flatMap((path) => {
      if (!(path in stacks)) return byPath.has(path) ? [[path, byPath.get(path)]] : []
      return [[path, Sections.of(all[path]).flatMap((section) => Sections.of([byPath.get(`${path}/${section.id}`)]))]]
    }),
  )
  return { values, lost: [...new Set(lost.map(({ name }) => name))] }
}

/** The draft once the version is back, and what of it stays away because the Site has no place for it. */
export const broughtBack = (editing: Editor.Editing, version: Api.RecordVersion): { readonly draft: Draft; readonly lost: ReadonlyArray<string> } => {
  const record = version.kind === "page" ? version.page : version.record
  const { values, lost } = held(editing, record)
  const draft = Draft.withKeys(Draft.settle(editing.draft), Object.fromEntries(Object.keys(values).filter((key) => FieldPath.translation(key) !== undefined).map((key) => [key, null])))
  // A Field or a Translation the version lacks was empty. The address, the visibility and deleting stay as they are online.
  const empty = Object.keys(draft.before).filter((key) => !key.startsWith("$") && !key.startsWith("md_") && !key.endsWith(":$slug"))
  const file = version.kind === "media" && version.kept ? { $file: version.record.file } : {}
  return { draft: Draft.editAll(draft, { ...draft.before, ...Object.fromEntries(empty.map((key) => [key, values[key] ?? null])), ...file }), lost }
}

/** What bringing the version back would change online, whatever the draft holds now. */
export const differences = (editing: Editor.Editing, version: Api.RecordVersion): Editor.Editing => {
  const online = { ...editing, draft: { ...editing.draft, values: editing.draft.before, steps: [], kept: [] } }
  return { ...online, draft: broughtBack(online, version).draft }
}

export * as Versions from "./Versions.ts"
