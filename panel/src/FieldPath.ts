import * as Schema from "effect/Schema"
import type { Dump } from "./Dump.ts"

// A Field path names one value on the open Page: `title` is a Field, `ablauf/it_…/zeit` a Field
// inside the item of the list `ablauf` whose ID is `it_…`, and `text/em_…/text` a Field of the
// Embed `em_…` in the rich text `text`. Items and Embeds are named by ID, never by position.
// `inhalt/se_…/$variant` and `inhalt/se_…/$tone` name a Section's Variant and Tone, which sit beside its Fields.
// A Change set holds a list or a rich text as one value, so the Draft keys values by the path's
// first segment.

const Item = Schema.Struct({ id: Schema.String, fields: Schema.Record(Schema.String, Schema.Unknown) })
/** A list item as Content stores it. */
export interface Item extends Schema.Schema.Type<typeof Item> {}

const isItem = Schema.is(Item)

const EmbedNode = Schema.Struct({
  type: Schema.Literal("embed"),
  attrs: Schema.Struct({ id: Schema.String, type: Schema.String, fields: Schema.Record(Schema.String, Schema.Unknown) }),
})
/** An Embed as rich text stores it: a node between the document's blocks. */
export interface EmbedNode extends Schema.Schema.Type<typeof EmbedNode> {}

export const isEmbedNode = Schema.is(EmbedNode)
const isDoc = Schema.is(Schema.Struct({ type: Schema.Literal("doc"), content: Schema.Array(Schema.Unknown) }))

/** The Embeds of a rich text value, in document order. */
export const embeds = (value: unknown): ReadonlyArray<EmbedNode> => (isDoc(value) ? value.content.filter(isEmbedNode) : [])

/** The items of a list's value; an empty list is stored as null. */
export const items = (value: unknown): ReadonlyArray<Item> => (Array.isArray(value) ? value.filter(isItem) : [])

/** The Field a path's value belongs to in the Draft, which holds a list as one value. */
export const field = (path: string): string => path.split("/", 1)[0] ?? path

/** The path of the item or Embed `id` in what `path` names. */
export const item = (path: string, id: string): string => `${path}${id.startsWith("it_") && translation(path)?.inner === VALUE ? OWN : ""}/${id}`

export const join = (path: string, id: string, name: string): string => `${item(path, id)}/${name}`

/** Where a Section keeps what a path names beside its Fields. */
const BESIDE_FIELDS: Readonly<Record<string, string>> = { $variant: "variant", $tone: "tone" }

const descend = (path: string): { readonly id: string; readonly rest: string } | undefined => {
  const [, id, ...rest] = path.split("/")
  return id === undefined ? undefined : { id, rest: rest.join("/") }
}

/** The value at `path` inside the value of its Field, or null when nothing is there. */
export const read = (value: unknown, path: string): unknown => {
  const step = descend(path)
  if (step === undefined) return value ?? null
  const item = isDoc(value) ? embeds(value).find((node) => node.attrs.id === step.id)?.attrs : items(value).find((candidate) => candidate.id === step.id)
  const beside = BESIDE_FIELDS[step.rest]
  if (item !== undefined && beside !== undefined) return Reflect.get(item, beside) ?? null
  const fields = item?.fields
  return fields === undefined ? null : read(fields[field(step.rest)], step.rest)
}

/** Whether the value of `path`'s Field holds every Section, list item and Embed `path` goes through. */
export const has = (value: unknown, path: string): boolean => {
  const step = descend(path)
  if (step === undefined) return true
  const item = isDoc(value) ? embeds(value).find((node) => node.attrs.id === step.id)?.attrs : items(value).find((candidate) => candidate.id === step.id)
  return item !== undefined && has(item.fields[field(step.rest)], step.rest)
}

/** The value of `path`'s Field with `next` at `path`. */
export const write = (value: unknown, path: string, next: unknown): unknown => {
  const step = descend(path)
  if (step === undefined) return next
  const name = field(step.rest)
  const set = (fields: Readonly<Record<string, unknown>>) => ({ ...fields, [name]: write(fields[name], step.rest, next) })
  if (isDoc(value))
    return { ...value, content: value.content.map((node) => (isEmbedNode(node) && node.attrs.id === step.id ? { ...node, attrs: { ...node.attrs, fields: set(node.attrs.fields) } } : node)) }
  const beside = BESIDE_FIELDS[step.rest]
  return items(value).map((item) => (item.id !== step.id ? item : beside === undefined ? { ...item, fields: set(item.fields) } : { ...item, [beside]: next }))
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

/** A new Embed of the type `name`, with every Field empty. */
export const newEmbed = (name: string, embed: Dump.Embed): EmbedNode => ({
  type: "embed",
  attrs: { id: `em_${ulid()}`, type: name, fields: Object.fromEntries(embed.fields.map((sub) => [sub.name, null])) },
})

/** A list's value after `change`; a list left empty is stored as null. */
export const changeItems = (value: unknown, change: (items: ReadonlyArray<Item>) => ReadonlyArray<Item>): ReadonlyArray<Item> | null => {
  const next = change(items(value))
  return next.length === 0 ? null : next
}

/** A path in another language, such as `en:inhalt/se_…/titel`. */
export interface Translation {
  /** The Draft key of the whole Translation, which is the path itself but for one inside an Embed or a list of the language's own. */
  readonly key: string
  readonly lang: string
  /** The path of the Field it translates. */
  readonly field: string
  /** The path inside the Translation's own value: rich text is translated whole, so its Embeds are its own, and so are the items of a list that each language has of its own. */
  readonly inner: string
}

/** What the first segment of a path inside a Translation's value is called. */
export const VALUE = "value"

/**
 * Stands between a list of the language's own and its item, as in `en:logos/$own/it_…/titel`. Without it,
 * `en:zeiten/it_…/tage` is the Translation of a Field in an item that every language shares.
 */
const OWN = "/$own"

/** `path` as a path in another language, or undefined for any other. A slug in another language is none: it names the Page. */
export const translation = (path: string): Translation | undefined => {
  const colon = path.indexOf(":")
  if (colon === -1 || path.endsWith(":$slug") || path.startsWith("md_")) return undefined
  const own = path.indexOf(`${OWN}/`)
  const inside = own === -1 ? path.indexOf("/em_") : own
  const key = inside === -1 ? path : path.slice(0, inside)
  return { key, lang: path.slice(0, colon), field: key.slice(colon + 1), inner: inside === -1 ? VALUE : `${VALUE}${path.slice(own === -1 ? inside : own + OWN.length)}` }
}

/** The path of what the server and the page call `field`, inside the Translation `key` of `at` or something around it. */
export const inside = (key: string, at: string, field: string): string => (field === at ? key : `${key}${field.startsWith(`${at}/it_`) ? OWN : ""}${field.slice(at.length)}`)

export * as FieldPath from "./FieldPath.ts"
