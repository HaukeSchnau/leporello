import * as Predicate from "effect/Predicate"
import * as Schema from "effect/Schema"
import { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { RichText } from "./RichText.ts"
import { Sections } from "./Sections.ts"

// An update of the Site can remove a Field, a Section type, an Embed, a list's sub-field or a language, or make a text a list, that
// drafts still hold a value for. The server takes nothing typed there, and would refuse everything around it
// too. So such values are taken out of a draft as it opens: the person reads them and copies what they need.
// What lies on the live Page anyway stays where it is, since the draft did not put it there.

/** What the Schema says of the record: its Fields, what they may hold, and the languages it is translated into. */
export interface Known {
  readonly fields: ReadonlyArray<Dump.Field>
  readonly embeds: Dump.Embeds
  readonly kit: Dump.Kit
  readonly languages: ReadonlyArray<string>
}

type Values = Readonly<Record<string, unknown>>

/** A value at its Draft key, or at its path inside a stack. */
export interface Entry {
  readonly path: string
  readonly value: unknown
}

/** An entry that is lost, with what the person knows it by when the Schema no longer says. */
export interface Lost extends Entry {
  readonly name: string
}

const isDoc = Schema.is(RichText.Doc)

const nameOf = (path: string) => path.slice(path.lastIndexOf("/") + 1)

/** Whether someone put the value there, rather than it being empty or what is online. */
const isTyped = (value: unknown, live: unknown) => value !== null && value !== undefined && !Draft.equal(value, live ?? null)

/** The values of one item, Section or Embed: a Field that is gone goes back to what is online. */
const inFields = (fields: ReadonlyArray<Dump.Field>, values: Values, live: Values, at: (name: string) => string, known: Known, lost: Array<Lost>): Values =>
  Object.fromEntries(
    Object.entries(values).flatMap(([name, value]) => {
      const field = fields.find((candidate) => candidate.name === name)
      if (field !== undefined) return [[name, inValue(field, value, live[name], at(name), known, lost)]]
      if (isTyped(value, live[name])) lost.push({ path: at(name), name, value })
      return name in live ? [[name, live[name]]] : []
    }),
  )

/** Whether the Field's editor can show the value. A text typed where a number or an address belongs is one it shows, with what is wrong. */
const isShown = (field: Dump.Field, value: unknown, known: Known): boolean => {
  switch (field.type) {
    case "list":
    case "sections":
      return Array.isArray(value)
    case "richtext":
      return isDoc(value)
    case "toggle":
    case "date":
    case "time":
      return Dump.problem(Dump.valueSchema(field, known.embeds, known.kit), value) === undefined
    case "select":
      return field.multiple === true ? Array.isArray(value) : !Predicate.isObjectOrArray(value)
    case "custom":
    case "other":
      return true
    default:
      return !Predicate.isObjectOrArray(value)
  }
}

/** The value of a Field that is still there, without what is gone inside it. All of it is when an update made it a Field of another kind. */
const inValue = (field: Dump.Field, value: unknown, live: unknown, path: string, known: Known, lost: Array<Lost>): unknown => {
  if (isTyped(value, live) && !isShown(field, value, known)) {
    lost.push({ path, name: field.label, value })
    return live ?? null
  }
  if (field.type === "list")
    return FieldPath.changeItems(value, (items) =>
      items.map((item) => {
        const now = FieldPath.items(live).find(({ id }) => id === item.id)
        return { ...item, fields: inFields(field.fields, item.fields, now?.fields ?? {}, (name) => FieldPath.join(path, item.id, name), known, lost) }
      }),
    )
  if (field.type !== "richtext" || !isDoc(value)) return value
  const online = FieldPath.embeds(live)
  const content = value.content.flatMap((node): ReadonlyArray<unknown> => {
    if (!FieldPath.isEmbedNode(node)) return [node]
    const { id, type, fields } = node.attrs
    const now = online.find(({ attrs }) => attrs.id === id)
    const embed = (field.embeds ?? []).includes(type) ? known.embeds[type] : undefined
    if (embed !== undefined) return [{ ...node, attrs: { ...node.attrs, fields: inFields(embed.fields, fields, now?.attrs.fields ?? {}, (name) => FieldPath.join(path, id, name), known, lost) } }]
    if (Draft.equal(node, now)) return [node]
    // Shown as a Section is: its type, and each of its values.
    lost.push({ path: FieldPath.item(path, id), name: type, value: { id, type, variant: null, tone: null, fields } })
    return now === undefined ? [] : [now]
  })
  return content.length === 0 ? null : { ...value, content }
}

/** A copy of a Section, which takes along only what the Schema still has a Field for. */
export const inCopy = (known: Known, section: Sections.Section): Sections.Section => ({
  ...section,
  fields: inFields(known.kit[section.type]?.fields ?? [], section.fields, {}, nameOf, known, []),
})

/** The sections Field a path reaches into, if any. */
const stackAt = (known: Known, path: string): Dump.SectionsField | undefined => {
  const stack = known.fields.find((field) => field.name === FieldPath.field(path))
  return stack?.type === "sections" && path.includes("/") ? stack : undefined
}

/** What stays of one entry, or undefined when all of it is gone. */
const stays = (known: Known, live: Values, values: Values, { path, value }: Entry, lost: Array<Lost>): Entry | undefined => {
  // A photo's point is no Field of the Schema's, and no update takes it away.
  if (path.startsWith("$") || path.startsWith("md_") || (path === "focus" && "$media" in live)) return { path, value }
  const colon = path.indexOf(":")
  if (colon !== -1) {
    const translation = FieldPath.translation(path)
    const lang = path.slice(0, colon)
    const field = translation === undefined ? undefined : Dump.fieldAt(known.fields, translation.field, { values, embeds: known.embeds, kit: known.kit })
    if (known.languages.includes(lang) && (translation === undefined || (Predicate.hasProperty(field, "translatable") && field.translatable === true))) {
      if (field === undefined || !Predicate.hasProperty(value, "value")) return { path, value }
      const online = Draft.translatedValue(live[path])
      const inner = inValue(field, value.value, online, path, known, lost)
      if (inner !== value.value && Draft.equal(inner, online ?? null)) return { path, value: live[path] ?? null }
      return { path, value: inner === null ? null : { ...value, value: inner } }
    }
    const text = Draft.translatedValue(value)
    if (isTyped(text, Draft.translatedValue(live[path]))) lost.push({ path, name: `${translation === undefined ? "Adresse" : nameOf(translation.field)} (${lang})`, value: text })
    return undefined
  }
  const stack = stackAt(known, path)
  if (stack === undefined) {
    const field = known.fields.find((candidate) => candidate.name === path)
    if (field !== undefined) return { path, value: inValue(field, value, live[path], path, known, lost) }
    if (isTyped(value, live[path])) lost.push({ path, name: path, value })
    return undefined
  }
  const [, id = "", part] = path.split("/")
  if (id.startsWith("$") || (part === undefined && value === null)) return { path, value }
  const now = Sections.of(live[stack.name]).find((section) => section.id === id)
  const [section] = part === undefined ? Sections.of([value]) : Sections.of(values[stack.name]).filter((candidate) => candidate.id === id)
  const type = section !== undefined && stack.allow.includes(section.type) ? known.kit[section.type] : undefined
  if (section !== undefined && type === undefined) {
    // Its Variant or Tone alone is nothing to copy.
    if (part === undefined) lost.push({ path, name: section.type, value })
    else if (!part.startsWith("$") && isTyped(value, now?.fields[part])) lost.push({ path, name: part, value })
    return undefined
  }
  if (section === undefined || type === undefined) return { path, value }
  if (part === undefined) return { path, value: { ...section, fields: inFields(type.fields, section.fields, now?.fields ?? {}, (name) => `${path}/${name}`, known, lost) } }
  if (part.startsWith("$")) return { path, value }
  const kept = inFields(type.fields, { [part]: value }, now?.fields ?? {}, () => path, known, lost)
  return type.fields.some(({ name }) => name === part) ? { path, value: kept[part] } : undefined
}

/** What is online in the Fields the Site still has. What an update left behind in the others shows nowhere. */
const shownOnline = (known: Known, live: Values): ReadonlyArray<unknown> => [
  ...known.fields.flatMap((field) =>
    field.type === "sections" ? Sections.of(live[field.name]).map((section) => inCopy(known, section)) : [inValue(field, live[field.name], null, field.name, known, [])],
  ),
  ...Object.entries(live).flatMap(([key, value]) => (key.includes(":") ? [value] : [])),
]

/**
 * Takes out of `entries` what the Schema has no place for any more. `live` holds the live values by Draft key,
 * and `values` the record with the entries in it, which says of what type each Section is. The description of
 * a photo goes with the Field that showed the photo.
 */
export const sort = (known: Known, live: Values, values: Values, entries: ReadonlyArray<Entry>): { readonly kept: ReadonlyArray<Entry>; readonly lost: ReadonlyArray<Lost> } => {
  const lost: Array<Lost> = []
  const kept = entries.flatMap((entry) => stays(known, live, values, entry, lost) ?? [])
  const shown = [...kept.filter(({ path }) => !path.startsWith("md_")).map(({ value }) => value), ...shownOnline(known, live)]
  const isIn = (all: ReadonlyArray<unknown>, { path }: Entry) => all.some((value) => Draft.shows(value, path.slice(0, path.indexOf("/"))))
  const isAlong = (entry: Entry) => !entry.path.startsWith("md_") || entry.path.includes("/$") || isIn(shown, entry)
  // A photo that the draft itself took off the Page is no work of an update.
  if (kept.length === entries.length && lost.length === 0 && !kept.some((entry) => !isAlong(entry) && isIn(Object.values(live), entry))) return { kept, lost }
  return { kept: kept.filter(isAlong), lost: [...lost, ...kept.filter((entry) => !isAlong(entry) && !entry.path.endsWith("/focus")).map((entry) => ({ ...entry, name: "Beschreibung des Bildes" }))] }
}

export * as Lost from "./Lost.ts"
