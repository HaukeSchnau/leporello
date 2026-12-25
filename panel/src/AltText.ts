import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Sections } from "./Sections.ts"

// The alt text of a media file in a Page's draft: the photo and what it shows go online together. The
// draft keys it by the file's ID, as the Page's Change set does.

const FIELD = "/alt"

/** The draft key of a file's alt text. */
export const key = (file: string): string => `${file}${FIELD}`

export const isKey = (key: string): boolean => key.startsWith("md_") && key.endsWith(FIELD)

/** The file whose alt text a draft key names. */
export const file = (key: string): string => key.slice(0, -FIELD.length)

interface Record {
  readonly fields: ReadonlyArray<Dump.Field>
  readonly embeds: Dump.Embeds
  readonly kit: Dump.Kit
  readonly draft: { readonly values: Readonly<{ [name: string]: unknown }> }
}

const requiringIn = (record: Record, fields: ReadonlyArray<Dump.Field>, values: Readonly<{ [name: string]: unknown }>, file: string, at: string): ReadonlyArray<string> =>
  Dump.shown(fields, values).flatMap((field) => {
    const value = values[field.name]
    const path = `${at}${field.name}`
    switch (field.type) {
      case "other":
        return field.requireAlt === true && value === file ? [path] : []
      case "list":
        return FieldPath.items(value).flatMap((item) => requiringIn(record, field.fields, item.fields, file, `${path}/${item.id}/`))
      case "sections":
        return Sections.of(value).flatMap((section) => requiringIn(record, record.kit[section.type]?.fields ?? [], section.fields, file, `${path}/${section.id}/`))
      case "richtext":
        return FieldPath.embeds(value).flatMap((node) => requiringIn(record, record.embeds[node.attrs.type]?.fields ?? [], node.attrs.fields, file, `${path}/${node.attrs.id}/`))
      default:
        return []
    }
  })

/** The first image Field that requires alt text and shows the file whose alt text `key` is, if the draft has one. */
export const requiring = (record: Record, key: string): string | undefined => (isKey(key) ? requiringIn(record, record.fields, record.draft.values, file(key), "")[0] : undefined)

export * as AltText from "./AltText.ts"
