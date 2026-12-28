import * as Predicate from "effect/Predicate"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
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

/** The first text in `values`, in the Schema's order. A Field that hides names nothing. */
export const words = (fields: ReadonlyArray<Dump.Field>, values: Readonly<Record<string, unknown>>): string | undefined => {
  for (const field of Dump.shown(fields, values)) {
    const value = values[field.name]
    const found = field.type === "text" && Predicate.isString(value) ? short(value) : field.type === "richtext" ? opening(value) : undefined
    if (found !== undefined) return found
  }
  return undefined
}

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

/** What a list's entry is about, or undefined while it says nothing. */
export const ofItem = (list: Dump.ListField, item: FieldPath.Item): string | undefined => words(list.fields, item.fields) ?? list.fields.map((field) => said(field, item.fields[field.name])).find((text) => text !== undefined)

export * as Names from "./Names.ts"
