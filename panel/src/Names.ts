import * as Predicate from "effect/Predicate"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Link } from "./Link.ts"
import { RichText } from "./RichText.ts"

// What a Section and a list's entry are called: by what stands in them, never by their number alone.

const MAX = 120
const short = (text: string): string | undefined => {
  const line = text.replace(/\s+/g, " ").trim()
  return line === "" ? undefined : [...line].length > MAX ? `${[...line].slice(0, MAX - 1).join("").trimEnd()}…` : line
}

/** The first heading of a rich text, or else its first words. */
const opening = (value: unknown): string | undefined => {
  const blocks = RichText.blocks(value)
  const heading = blocks.find((block) => block.isHeading && short(block.text) !== undefined)
  return short((heading ?? blocks.find((block) => short(block.text) !== undefined))?.text ?? "")
}

const textOf = (field: Dump.Field, value: unknown): string | undefined => (field.type === "text" && Predicate.isString(value) ? short(value) : field.type === "richtext" ? opening(value) : undefined)

/** The first text in `values`, in the Schema's order. A Field that hides names nothing. */
export const words = (fields: ReadonlyArray<Dump.Field>, values: Readonly<Record<string, unknown>>): string | undefined =>
  Dump.shown(fields, values)
    .map((field) => textOf(field, values[field.name]))
    .find((text) => text !== undefined)

const day = new Intl.DateTimeFormat("de-DE", { dateStyle: "medium", timeZone: "UTC" })

/** What another value than a text says in a few words. */
const said = (field: Dump.Field, value: unknown): string | undefined => {
  if (value === null || value === undefined) return undefined
  switch (field.type) {
    case "select": {
      const chosen = field.options.filter((option) => (Array.isArray(value) ? value.includes(option.value) : value === option.value)).map((option) => option.label)
      return chosen.length === 0 ? undefined : chosen.join(", ")
    }
    case "date":
      return Predicate.isString(value) ? day.format(new Date(`${value.slice(0, 10)}T00:00:00Z`)) : undefined
    case "time":
    case "tel":
    case "email":
      return Predicate.isString(value) ? value : undefined
    case "link":
      return Predicate.isString(value) && /^(?:https?|mailto|tel):/.test(value) ? short(value.replace(/^(?:https?:\/\/(?:www\.)?|mailto:|tel:)/, "")) : undefined
    default:
      return undefined
  }
}

/** The title of the Page or file with an ID, as far as the panel knows it. */
export type TitleOf = (id: string) => string | undefined

/** What the Pages or the file that a Field leads to are called. */
const leadsTo = (field: Dump.Field, value: unknown, titleOf: TitleOf): string | undefined => {
  if (field.type !== "link" && field.type !== "pages" && Dump.picks(field) === undefined) return undefined
  const titles = (Array.isArray(value) ? value : [value]).flatMap((one) => (Predicate.isString(one) ? (titleOf(Link.reference(one) ?? "") ?? []) : []))
  return titles.length === 0 ? undefined : short(titles.join(", "))
}

/**
 * What a list's entry is about, or undefined while it says nothing: its first text Field, which is there to name it,
 * else what it leads to, else any other text, and at last an option or a date.
 */
export const ofItem = (list: Dump.ListField, item: FieldPath.Item, titleOf: TitleOf = () => undefined): string | undefined => {
  const values = item.fields
  const fields = Dump.shown(list.fields, values)
  const name = fields.find((field) => field.type === "text" || field.type === "richtext")
  return (
    (name === undefined ? undefined : textOf(name, values[name.name])) ??
    fields.map((field) => leadsTo(field, values[field.name], titleOf)).find((text) => text !== undefined) ??
    words(list.fields, values) ??
    fields.map((field) => said(field, values[field.name])).find((text) => text !== undefined)
  )
}

/** What a Section is about: its first heading or words, else those of its first entry that has some, such as the first of several cards. */
export const ofSection = (fields: ReadonlyArray<Dump.Field>, values: Readonly<Record<string, unknown>>, titleOf: TitleOf = () => undefined): string | undefined => {
  const own = words(fields, values)
  if (own !== undefined) return own
  for (const field of Dump.shown(fields, values)) {
    if (field.type !== "list") continue
    for (const item of FieldPath.items(values[field.name])) {
      const name = ofItem(field, item, titleOf) ?? ofSection(field.fields, item.fields, titleOf)
      if (name !== undefined) return name
    }
  }
  return undefined
}

export * as Names from "./Names.ts"
