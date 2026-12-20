import * as Schema from "effect/Schema"
import type { Dump } from "./Dump.ts"

// A Field path names one value on the open Page: `title` is a Field, and `ablauf/it_…/zeit` a Field
// inside the item of the list `ablauf` whose ID is `it_…`. Items are named by ID, never by position.
// A Change set holds a list as one value, so the Draft keys values by the path's first segment.

const Item = Schema.Struct({ id: Schema.String, fields: Schema.Record(Schema.String, Schema.Unknown) })
/** A list item as Content stores it. */
export interface Item extends Schema.Schema.Type<typeof Item> {}

const isItem = Schema.is(Item)

/** The items of a list's value; an empty list is stored as null. */
export const items = (value: unknown): ReadonlyArray<Item> => (Array.isArray(value) ? value.filter(isItem) : [])

/** The Field a path's value belongs to in the Draft, which holds a list as one value. */
export const field = (path: string): string => path.split("/", 1)[0] ?? path

export const join = (path: string, id: string, name: string): string => `${path}/${id}/${name}`

const descend = (path: string): { readonly id: string; readonly rest: string } | undefined => {
  const [, id, ...rest] = path.split("/")
  return id === undefined ? undefined : { id, rest: rest.join("/") }
}

/** The value at `path` inside the value of its Field, or null when nothing is there. */
export const read = (value: unknown, path: string): unknown => {
  const step = descend(path)
  if (step === undefined) return value ?? null
  const item = items(value).find((candidate) => candidate.id === step.id)
  return item === undefined ? null : read(item.fields[field(step.rest)], step.rest)
}

/** The value of `path`'s Field with `next` at `path`. */
export const write = (value: unknown, path: string, next: unknown): unknown => {
  const step = descend(path)
  if (step === undefined) return next
  const name = field(step.rest)
  return items(value).map((item) => (item.id === step.id ? { ...item, fields: { ...item.fields, [name]: write(item.fields[name], step.rest, next) } } : item))
}

const CROCKFORD = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"

/** A ULID: 48 bits of milliseconds, then 80 random bits from the browser's CSPRNG. */
export const ulid = (now: number = Date.now()): string => {
  const time = Array.from({ length: 10 }, (_, i) => CROCKFORD[Math.floor(now / 32 ** (9 - i)) % 32])
  // 256 is a multiple of 32, so each byte's low five bits are uniform.
  const random = Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => CROCKFORD[byte % 32])
  return [...time, ...random].join("")
}

/** A new item of `list`, with every Field empty. */
export const newItem = (list: Dump.ListField): Item => ({
  id: `it_${ulid()}`,
  fields: Object.fromEntries(list.fields.map((sub) => [sub.name, null])),
})

/** A list's value after `change`; a list left empty is stored as null. */
export const changeItems = (value: unknown, change: (items: ReadonlyArray<Item>) => ReadonlyArray<Item>): ReadonlyArray<Item> | null => {
  const next = change(items(value))
  return next.length === 0 ? null : next
}

export * as FieldPath from "./FieldPath.ts"
