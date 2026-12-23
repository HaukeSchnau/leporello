import type { Dump } from "./Dump.ts"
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

const showsWhereRequired = (record: Record, fields: ReadonlyArray<Dump.Field>, values: Readonly<{ [name: string]: unknown }>, file: string): boolean =>
  fields.some((field) => {
    const value = values[field.name]
    switch (field.type) {
      case "other":
        return field.requireAlt === true && value === file
      case "list":
        return FieldPath.items(value).some((item) => showsWhereRequired(record, field.fields, item.fields, file))
      case "sections":
        return Sections.of(value).some((section) => showsWhereRequired(record, record.kit[section.type]?.fields ?? [], section.fields, file))
      case "richtext":
        return FieldPath.embeds(value).some((node) => showsWhereRequired(record, record.embeds[node.attrs.type]?.fields ?? [], node.attrs.fields, file))
      default:
        return false
    }
  })

/** Whether `key` is the alt text of a file the draft shows in an image Field that requires alt text. */
export const isRequired = (record: Record, key: string): boolean => isKey(key) && showsWhereRequired(record, record.fields, record.draft.values, file(key))

export * as AltText from "./AltText.ts"
