import { Draft } from "./Draft.ts"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Sections } from "./Sections.ts"

// The alt text of a media file in a Page's draft: the photo and what it shows go online together. The
// draft keys it by the file's ID, as the Page's Change set does.

const FIELD = "/alt"

/** The draft key of the point of a photo that stays visible, which goes online with the Page like the photo's alt text. */
export const point = (file: string): string => `${file}/focus`

export const isPoint = (key: string): boolean => key.startsWith("md_") && key.endsWith("/focus")

/** The draft key of a file's alt text. */
export const key = (file: string): string => `${file}${FIELD}`

export const isKey = (key: string): boolean => key.startsWith("md_") && key.endsWith(FIELD)

/** What the cursor goes to for the description of the photo in the image Field at `path`: the box for it stands with the photo. */
export const at = (path: string): string => `${path}/$alt`

const LABELS: Readonly<{ [field: string]: string }> = { alt: "Beschreibung des Bildes", focus: "Ausschnitt des Fotos" }

/** What a Field of a file is called beside those of a Page. */
export const label = (field: string): string => LABELS[field] ?? "Datei"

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

/** The same in the lists that another language has of its own. */
const requiringInOwn = (record: Record, file: string): ReadonlyArray<string> =>
  Object.entries(record.draft.values).flatMap(([key, value]) => {
    const translation = FieldPath.translation(key)
    const field = translation === undefined ? undefined : Dump.fieldAt(record.fields, translation.field, { values: record.draft.values, embeds: record.embeds, kit: record.kit })
    return field?.type === "list" ? FieldPath.items(Draft.translatedValue(value)).flatMap((item) => requiringIn(record, field.fields, item.fields, file, `${FieldPath.item(key, item.id)}/`)) : []
  })

/** A photo a Page shows, and the image Field that holds it. */
export interface Photo {
  readonly path: string
  readonly file: string
  /** Whether a Field beside it says what it shows. */
  readonly isDescribed: boolean
}

const photosIn = (record: Omit<Record, "draft">, fields: ReadonlyArray<Dump.Field>, values: Readonly<{ [name: string]: unknown }>, at: string): ReadonlyArray<Photo> =>
  Dump.shown(fields, values).flatMap((field) => {
    const value = values[field.name]
    const path = `${at}${field.name}`
    switch (field.type) {
      case "other":
        return field.of === "image" && typeof value === "string" ? [{ path, file: value, isDescribed: field.describedBy !== undefined }] : []
      case "list":
        return FieldPath.items(value).flatMap((item) => photosIn(record, field.fields, item.fields, `${path}/${item.id}/`))
      case "sections":
        return Sections.of(value).flatMap((section) => photosIn(record, record.kit[section.type]?.fields ?? [], section.fields, `${path}/${section.id}/`))
      case "richtext":
        return FieldPath.embeds(value).flatMap((node) => photosIn(record, record.embeds[node.attrs.type]?.fields ?? [], node.attrs.fields, `${path}/${node.attrs.id}/`))
      default:
        return []
    }
  })

/** Every photo the Page shows with these values, in the order of its Fields. */
export const photos = (record: Omit<Record, "draft">, values: Readonly<{ [name: string]: unknown }>): ReadonlyArray<Photo> => photosIn(record, record.fields, values, "")

/** The first image Field that requires alt text and shows the file whose alt text `key` is, if the draft has one. */
export const requiring = (record: Record, key: string): string | undefined =>
  isKey(key) ? (requiringIn(record, record.fields, record.draft.values, file(key), "")[0] ?? requiringInOwn(record, file(key))[0]) : undefined

export * as AltText from "./AltText.ts"
