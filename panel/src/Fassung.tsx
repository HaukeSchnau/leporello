import * as Predicate from "effect/Predicate"
import type { ReactNode } from "react"
import type { Api } from "./Api.ts"
import { Draft } from "./Draft.ts"
import { Editor } from "./Editor.ts"
import { Kind } from "./Kind.ts"
import { said } from "./PhotoPoint.tsx"
import { SectionLinks } from "./SectionLinks.ts"
import { Sections } from "./Sections.ts"
import { choiceAt } from "./VariantAndTone.tsx"
import { Visibility } from "./Visibility.ts"
import { Abschnitt, type Context, Felder, Wert } from "./Wert.tsx"

// One version of what conflicts, as a person tells it from the other: a list item by item, an order by
// the names of its Sections, a Section with its Fields, and a whole record by what a colleague changed.

const isVersion = (value: unknown): value is Api.Version => Predicate.hasProperty(value, "name") && Predicate.hasProperty(value, "size")

/** The Sections of the stack `field` that the draft knows, live or its own. */
const known = (editing: Editor.Editing, field: string): ReadonlyArray<Sections.Section> => {
  const all = [editing.draft.values[field], editing.draft.before[field], editing.draft.stacks[field]].flatMap(Sections.of)
  return all.filter((section, i) => all.findIndex(({ id }) => id === section.id) === i)
}

/** What conflicts about a sections Field as a whole: the order of its Sections, or one of them come, gone or changed whole. */
export const stackLabel = (editing: Editor.Editing, { field, lang, now }: { readonly field: string; readonly lang?: string | undefined; readonly now: unknown }): string | undefined => {
  const [stack = "", id, part] = field.split("/")
  if (lang !== undefined || !(stack in editing.draft.stacks) || id === undefined || part !== undefined) return undefined
  if (id === "$order") return "Reihenfolge der Abschnitte"
  const section = [...Sections.of([now]), ...known(editing, stack)].find((candidate) => candidate.id === id)
  return `Abschnitt „${editing.kit[section?.type ?? ""]?.label ?? "ohne Namen"}“`
}

/** Whether an order names a Section the draft lacks, because a colleague added it since. */
export const namesNew = (editing: Editor.Editing, { field, now }: Api.Moved): boolean => {
  const [stack = "", id] = field.split("/")
  const ids = new Set(known(editing, stack).map((section) => section.id))
  return id === "$order" && Array.isArray(now) && now.some((section) => !ids.has(section))
}

/** The Fields of a whole Page or file that are other than the person saw them, or all when none of them is. */
const changed = (fields: Readonly<Record<string, unknown>>, seen: unknown): Readonly<Record<string, unknown>> => {
  const was: unknown = Predicate.hasProperty(seen, "fields") ? seen.fields : undefined
  if (!Predicate.isObject(was)) return fields
  const entries = Object.entries(fields).flatMap(([name, value]) => {
    const before: unknown = Reflect.get(was, name)
    if (Draft.equal(value, before)) return []
    const sections = Sections.of(value)
    const old = Sections.of(before)
    const other = sections.filter((section) => !old.some((candidate) => Draft.equal(candidate, section)))
    return [[name, other.length > 0 ? other : value] as const]
  })
  return entries.length === 0 ? fields : Object.fromEntries(entries)
}

export function Fassung(props: { readonly editing: Editor.Editing; readonly at: { readonly page?: string | undefined; readonly field: string; readonly lang?: string | undefined }; readonly value: unknown; readonly context: Context }): ReactNode {
  const { editing, at, context } = props
  const [stack = "", id, part] = at.field.split("/")
  const translated = at.lang !== undefined && props.value !== null ? Draft.translatedValue(props.value) : props.value
  const value = choiceAt(editing, at.field)?.shown(translated) ?? translated
  const whole = at.field === "$page" || at.field === "$media"
  const inStack = at.lang === undefined && stack in editing.draft.stacks && id !== undefined && part === undefined

  if (value === null && (whole || at.field === "$path" || inStack)) return "Gelöscht"
  if (whole && Predicate.hasProperty(value, "fields") && Predicate.isObject(value.fields)) {
    const seen = at.page === undefined ? editing.draft.before[at.field] : undefined
    return <Felder fields={editing.fields} values={changed(Object.fromEntries(Object.entries(value.fields)), seen)} context={context} />
  }
  if (at.field === "$path") return `/${String(value)}`
  if (at.field === "$status") return Visibility.label(value)
  if (at.field === "$sort") return value === null ? "Kein fester Platz" : `Stelle ${String(value)}`
  if (at.field === "$file" && isVersion(value)) {
    const stored = editing.media?.versions.find((entry) => entry.version.name === value.name)
    return (
      <span className="wt-file">
        {stored !== undefined && value.type.startsWith("image/") && <img className="img-thumb" src={stored.thumbnail} alt="" />}
        <span>{Kind.measures(value)}</span>
      </span>
    )
  }
  if (inStack && id === "$order" && Array.isArray(value)) {
    const names = new Map(SectionLinks.ofSections(known(editing, stack), editing.kit).map((section) => [section.id, section.label]))
    return (
      <ol className="wt-list">
        {value.filter(Predicate.isString).map((section) => (
          <li key={section}>{names.get(section) ?? "Neuer Abschnitt"}</li>
        ))}
      </ol>
    )
  }
  if (inStack) {
    const section = Sections.of([value])[0]
    if (section !== undefined) return <Abschnitt section={section} context={context} />
  }
  if (at.page !== undefined && at.field === "focus") return said(value)
  return <Wert field={at.page === undefined ? Editor.fieldOf(editing, Draft.keyOf(at)) : undefined} value={value} context={context} />
}
