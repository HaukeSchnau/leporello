import * as Predicate from "effect/Predicate"
import * as Schema from "effect/Schema"
import type { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"

// A sections Field holds a stack of Sections from the Kit. The Draft holds the stack as one value,
// as it holds a list, so one undo step can add, move or remove a Section. A Change set addresses the
// stack by Section ID instead (src/Content/FieldPath.php):
//
//     inhalt/$order              the order of its Sections
//     inhalt/se_…                a whole Section: null before adds it, null after removes it
//     inhalt/se_…/$variant       a Section's Variant, and `$tone` its Tone
//     inhalt/se_…/titel          a Field inside a Section
//
// so that moving one Section never conflicts with an edit inside another. `changes` turns a stack
// into those paths and `applied` turns them back.

const Section = Schema.Struct({
  id: Schema.String,
  type: Schema.String,
  variant: Schema.NullOr(Schema.String),
  tone: Schema.NullOr(Schema.String),
  hidden: Schema.optionalKey(Schema.Boolean),
  fields: Schema.Record(Schema.String, Schema.Unknown),
})
/** A Section as Content stores it. */
export interface Section extends Schema.Schema.Type<typeof Section> {}

const isSection = Schema.is(Section)

/** The Sections of a sections Field's value; no Sections are stored as null. */
export const of = (value: unknown): ReadonlyArray<Section> => (Array.isArray(value) ? value.filter(isSection) : [])

const stack = (sections: ReadonlyArray<Section>): ReadonlyArray<Section> | null => (sections.length === 0 ? null : sections)

/** The value of a sections Field after `change`. */
export const change = (value: unknown, change: (sections: ReadonlyArray<Section>) => ReadonlyArray<Section>): ReadonlyArray<Section> | null => stack(change(of(value)))

/** A new Section of the type `name` in its first Variant and Tone, with every Field empty. */
export const make = (name: string, type: Dump.SectionType): Section => ({
  id: `se_${FieldPath.ulid()}`,
  type: name,
  variant: Object.keys(type.variants)[0] ?? null,
  tone: type.tones[0] ?? null,
  fields: Object.fromEntries(type.fields.map((field) => [field.name, null])),
})

// Every list item and Embed inside a Section carries an ID that must stay unique on the Page.
const ITEM_OR_EMBED = /^(it|em)_/

const remint = (value: unknown): unknown => {
  if (Array.isArray(value)) return value.map(remint)
  if (!Predicate.isObject(value)) return value
  return Object.fromEntries(
    Object.entries(value).map(([key, inner]) => [key, key === "id" && Predicate.isString(inner) && ITEM_OR_EMBED.test(inner) ? `${inner.slice(0, 3)}${FieldPath.ulid()}` : remint(inner)]),
  )
}

/** A copy of `section` under a new ID, its list items and Embeds under new IDs too. */
export const duplicate = (section: Section): Section => ({
  ...section,
  id: `se_${FieldPath.ulid()}`,
  fields: Object.fromEntries(Object.entries(section.fields).map(([name, value]) => [name, remint(value)])),
})

/** A change to one path of a sections Field, as autosave sends it. */
export interface Change {
  readonly field: string
  readonly after: unknown
}

const ORDER = "$order"

/** The path of the order of the sections Field `field`. */
export const order = (field: string): string => `${field}/${ORDER}`

const sameIds = (a: ReadonlyArray<string>, b: ReadonlyArray<string>) => a.length === b.length && a.every((id, i) => id === b[i])

/**
 * The changes that take the sections Field `field` from `before` to `after`. Adding or removing a
 * Section changes the whole Section. Publish puts a new Section last, so the order is a change of its
 * own only when the Sections end up in another order than that, as `propose_change` decides it
 * (src/Mcp/Proposal.php). A Section that stays changes its Variant, Tone and Fields one by one.
 */
export const changes = (field: string, before: unknown, after: unknown, equal: (a: unknown, b: unknown) => boolean): ReadonlyArray<Change> => {
  const was = new Map(of(before).map((section) => [section.id, section]))
  const now = of(after)
  const stays = new Set(now.map((section) => section.id))
  const removed = [...was.keys()].filter((id) => !stays.has(id)).map((id) => ({ field: `${field}/${id}`, after: null }))
  const added = now.filter((section) => !was.has(section.id))
  const edited = now.flatMap((section): ReadonlyArray<Change> => {
    const old = was.get(section.id)
    if (old === undefined || equal(old, section)) return []
    const at = `${field}/${section.id}`
    // Only the whole Section can say that more than its Variant, Tone or Fields changed, such as its type.
    if (old.type !== section.type || old.hidden !== section.hidden) return [{ field: at, after: section }]
    const names = [...new Set([...Object.keys(old.fields), ...Object.keys(section.fields)])]
    return [
      ...(old.variant === section.variant ? [] : [{ field: `${at}/$variant`, after: section.variant }]),
      ...(old.tone === section.tone ? [] : [{ field: `${at}/$tone`, after: section.tone }]),
      ...names.filter((name) => !equal(old.fields[name] ?? null, section.fields[name] ?? null)).map((name) => ({ field: `${at}/${name}`, after: section.fields[name] ?? null })),
    ]
  })
  const ids = now.map((section) => section.id)
  const natural = [...[...was.keys()].filter((id) => stays.has(id)), ...added.map((section) => section.id)]
  return [
    ...removed,
    ...added.map((section) => ({ field: `${field}/${section.id}`, after: section })),
    ...edited,
    ...(sameIds(ids, natural) ? [] : [{ field: order(field), after: ids }]),
  ]
}

/** Whether `path` names something inside the sections Field `field`, rather than the Field itself. */
export const isInside = (field: string, path: string): boolean => path.startsWith(`${field}/`)

// Publish's order (FieldPath::rank): whole Sections, then what is inside them, then the order.
const rank = (path: ReadonlyArray<string>) => (path[0] === ORDER ? 3 : path.length === 1 ? 1 : 2)

/**
 * The value of the sections Field `field` with each value written at its path, in the order Publish
 * applies them. A value that cannot go there is left out, as the server refuses it. An order leaves a
 * Section it doesn't name where it stands, such as one the draft added since.
 */
export const applied = (
  field: string,
  value: unknown,
  writes: ReadonlyArray<{ readonly field: string; readonly value: unknown }>,
): ReadonlyArray<Section> | null => {
  const sorted = writes.map((write) => ({ path: write.field.slice(field.length + 1).split("/"), value: write.value })).toSorted((a, b) => rank(a.path) - rank(b.path))
  let sections = [...of(value)]
  for (const { path, value: written } of sorted) {
    const [id, part] = path
    if (id === undefined) continue
    if (id === ORDER) {
      const ids = Array.isArray(written) ? written.filter(Predicate.isString) : []
      const byId = new Map(sections.map((section) => [section.id, section]))
      const named = new Set(ids)
      const ordered = [...named].flatMap((candidate) => byId.get(candidate) ?? []).values()
      sections = sections.map((section) => (named.has(section.id) ? (ordered.next().value ?? section) : section))
    } else if (part === undefined) {
      if (written === null) sections = sections.filter((section) => section.id !== id)
      else if (isSection(written) && written.id === id)
        sections = sections.some((section) => section.id === id) ? sections.map((section) => (section.id === id ? written : section)) : [...sections, written]
    } else {
      sections = sections.map((section) => {
        if (section.id !== id) return section
        if (part === "$variant") return Predicate.isString(written) ? { ...section, variant: written } : section
        if (part === "$tone") return Predicate.isString(written) ? { ...section, tone: written } : section
        return { ...section, fields: { ...section.fields, [part]: written } }
      })
    }
  }
  return stack(sections)
}

/**
 * An edit of the stack that took it from `seen` to `after`, moved onto the stack `now`: the writes that
 * make it, those that bring back what the person saw at each path it changes, and `base`, which is `now`
 * with the latter. A Section that is gone from `now` comes back to it as seen when the edit lies inside.
 */
export const rebase = (field: string, seen: unknown, after: unknown, now: unknown, equal: (a: unknown, b: unknown) => boolean) => {
  const there = new Set(of(now).map((section) => section.id))
  const changed = changes(field, seen, after, equal)
  const seenWrites = changed.flatMap((change) => {
    const [id = "", part] = change.field.slice(field.length + 1).split("/")
    const whole = `${field}/${id}`
    return [...(part === undefined || there.has(id) ? [] : [{ field: whole, value: read(field, seen, whole) }]), { field: change.field, value: read(field, seen, change.field) }]
  })
  return { base: applied(field, now, seenWrites), writes: changed.map((change) => ({ field: change.field, value: change.after })), seenWrites }
}

/** The stack `after`, with each Section that `before` lacks moved to where the live stack has it: right after the Section it follows there. */
export const placed = (after: unknown, before: unknown, live: unknown): ReadonlyArray<Section> | null => {
  const had = new Set(of(before).map((section) => section.id))
  const order = of(live).map((section) => section.id)
  const back = of(after).filter((section) => !had.has(section.id) && order.includes(section.id))
  let sections = of(after).filter((section) => !back.includes(section))
  for (const section of back.toSorted((a, b) => order.indexOf(a.id) - order.indexOf(b.id))) {
    const above = order.slice(0, order.indexOf(section.id))
    sections = sections.toSpliced(sections.findLastIndex((candidate) => above.includes(candidate.id)) + 1, 0, section)
  }
  return stack(sections)
}

/** The value at a path inside the sections Field `field`, or null when nothing is there. */
export const read = (field: string, value: unknown, path: string): unknown => {
  const [id, part] = path.slice(field.length + 1).split("/")
  const sections = of(value)
  if (id === ORDER) return sections.map((section) => section.id)
  const section = sections.find((candidate) => candidate.id === id)
  if (section === undefined || part === undefined) return section ?? null
  if (part === "$variant") return section.variant
  if (part === "$tone") return section.tone
  return section.fields[part] ?? null
}

export * as Sections from "./Sections.ts"
