import * as Predicate from "effect/Predicate"
import * as Atom from "effect/reactivity/Atom"
import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Editor } from "./Editor.ts"
import { Sections } from "./Sections.ts"

// The Sections of a Page as a link offers them. A link to one is stored as `pg_…#se_…`; the Site
// renders each Section's ID as its anchor (src/Render/Values.php).

/** A Section a link can lead to. */
export interface Target {
  readonly id: string
  /** Its Section type's label, which the link's words fall back to. */
  readonly name: string
  /** What the person picks it by. */
  readonly label: string
}

const MAX = 40
const short = (text: string) => ([...text].length > MAX ? `${[...text].slice(0, MAX - 1).join("").trimEnd()}…` : text)

/** Each Section by its type's label; two of one type also by the first text in them. */
const named = (sections: ReadonlyArray<Api.LinkableSection>, kit: Dump.Kit): ReadonlyArray<Target> =>
  sections.map(({ id, type, text }) => {
    const name = kit[type]?.label ?? type
    const twice = sections.filter((other) => other.type === type).length > 1
    return { id, name, label: twice && text !== null ? `${name} „${short(text)}“` : name }
  })

/** The Sections of a Page that is not open, as it is online. */
export const ofPage = (page: Api.PageSummary, kit: Dump.Kit): ReadonlyArray<Target> => named(page.sections, kit)

/** Sections of the open Page, each with the first text in it. */
export const ofSections = (sections: ReadonlyArray<Sections.Section>, kit: Dump.Kit): ReadonlyArray<Target> =>
  named(
    sections.map(({ id, type, fields }) => ({ id, type, text: kit[type]?.fields.filter((sub) => sub.type === "text").map((sub) => fields[sub.name]).find(Predicate.isString) ?? null })),
    kit,
  )

/** The open Page with the Sections its draft holds, numbered as the outline numbers them, or null when no Page is open. */
export const openAtom = Atom.make((get): { readonly page: string; readonly sections: ReadonlyArray<Target> } | null => {
  const open = get(Editor.openAtom)
  if (open.kind !== "editing" || open.media !== null) return null
  const sections = open.fields.flatMap((field) => {
    if (field.type !== "sections") return []
    const all = Sections.of(open.draft.values[field.name])
    const shown = all.filter((section) => section.hidden !== true)
    return ofSections(shown, open.kit).map((target) => ({ ...target, label: `Abschnitt ${all.findIndex(({ id }) => id === target.id) + 1}: ${target.label}` }))
  })
  return { page: open.page, sections }
})

export * as SectionLinks from "./SectionLinks.ts"
