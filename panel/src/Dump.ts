import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import * as SchemaIssue from "effect/SchemaIssue"
import * as SchemaTransformation from "effect/SchemaTransformation"

// The Schema dump from `GET /panel/api/schema`, as far as the panel reads it. Field types the panel
// cannot edit yet decode as an OtherField, so a new type on the server never breaks the panel.

const common = {
  name: Schema.String,
  label: Schema.String,
  help: Schema.optionalKey(Schema.String),
  required: Schema.optionalKey(Schema.Boolean),
}

const TextField = Schema.Struct({
  ...common,
  type: Schema.Literal("text"),
  maxLength: Schema.optionalKey(Schema.Number),
  multiline: Schema.optionalKey(Schema.Boolean),
})
export interface TextField extends Schema.Schema.Type<typeof TextField> {}

/** The types whose rules are their type alone. */
const PlainField = Schema.Struct({ ...common, type: Schema.Literals(["link", "time", "toggle", "tel", "email"]) })
export interface PlainField extends Schema.Schema.Type<typeof PlainField> {}

const DateField = Schema.Struct({ ...common, type: Schema.Literal("date"), withTime: Schema.optionalKey(Schema.Boolean) })
export interface DateField extends Schema.Schema.Type<typeof DateField> {}

const NumberField = Schema.Struct({
  ...common,
  type: Schema.Literal("number"),
  decimals: Schema.optionalKey(Schema.Number),
  unit: Schema.optionalKey(Schema.String),
})
export interface NumberField extends Schema.Schema.Type<typeof NumberField> {}

const SelectField = Schema.Struct({
  ...common,
  type: Schema.Literal("select"),
  options: Schema.Array(Schema.Struct({ value: Schema.String, label: Schema.String })),
})
export interface SelectField extends Schema.Schema.Type<typeof SelectField> {}

export interface ListField {
  readonly name: string
  readonly label: string
  readonly help?: string
  readonly required?: boolean
  readonly type: "list"
  readonly fields: ReadonlyArray<Field>
}

/** A Field the panel shows but does not edit yet, such as rich text, an image or a custom type. */
export interface OtherField {
  readonly name: string
  readonly label: string
  readonly type: "other"
  /** The type as the dump names it. */
  readonly of: string
}

export type Field = TextField | PlainField | DateField | NumberField | SelectField | ListField | OtherField
export type EditableField = Exclude<Field, OtherField>

const OtherField = Schema.Struct({ name: Schema.String, type: Schema.String, label: Schema.String }).pipe(
  Schema.decodeTo(
    Schema.Struct({ name: Schema.String, type: Schema.Literal("other"), of: Schema.String, label: Schema.String }),
    SchemaTransformation.transform({
      decode: ({ name, type, label }) => ({ name, type: "other" as const, of: type, label }),
      encode: ({ name, of, label }) => ({ name, type: of, label }),
    }),
  ),
)

const Field: Schema.Codec<Field, unknown> = Schema.Union([
  TextField,
  PlainField,
  DateField,
  NumberField,
  SelectField,
  Schema.Struct({ ...common, type: Schema.Literal("list"), fields: Schema.Array(Schema.suspend(() => Field)) }),
  OtherField,
])

const Template = Schema.Struct({ label: Schema.String, fields: Schema.Array(Field) })
export interface Template extends Schema.Schema.Type<typeof Template> {}

export const Shape = Schema.Struct({
  sourceLanguage: Schema.String,
  languages: Schema.Array(Schema.String),
  templates: Schema.Record(Schema.String, Template),
})
export interface Shape extends Schema.Schema.Type<typeof Shape> {}

export const isEditable = (field: Field): field is EditableField => field.type !== "other"

/** A Field's value schema, with the same rules the server checks on every autosave. */
export type ValueSchema = Schema.Codec<unknown>

const ULID = "[0-9A-HJKMNP-TV-Z]{26}"
// Link.php's rules: external http, https, mailto and tel links, or a Page or media ID with an optional fragment.
const EXTERNAL = /^(?:(?:https?:\/\/[^\s/?#]+|mailto:[^\s@]+@)[^\s\x00-\x1f\x7f]*|tel:\+?[0-9][0-9().-]{2,29})$/i
const REFERENCE = new RegExp(`^(?:pg|md)_${ULID}(?:#[A-Za-z0-9._~=-]+)?$`)
const ITEM_ID = new RegExp(`^it_${ULID}$`)

const check = (test: (value: string) => boolean, message: string) => Schema.makeFilter((value: string) => test(value) || message)
const string = (...checks: ReadonlyArray<ReturnType<typeof check>>) => checks.reduce<Schema.Codec<string>>((schema, filter) => schema.check(filter), Schema.String)

// The server stores an empty value as null; the Formular turns an emptied input into null.
const notEmpty = check((text) => text !== "", "Ein leerer Wert wird als null gespeichert.")

const isDate = (text: string, withTime: boolean) => {
  const match = (withTime ? /^(\d{4})-(\d\d)-(\d\d)T([01]\d|2[0-3]):[0-5]\d$/ : /^(\d{4})-(\d\d)-(\d\d)$/).exec(text)
  if (match === null) return false
  const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])]
  const date = new Date(Date.UTC(year, month - 1, day))
  return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day
}

const textValue = (field: TextField) => {
  const max = field.maxLength
  return string(
    notEmpty,
    // Code points, like the server's mb_strlen.
    ...(max === undefined ? [] : [Schema.makeFilter((text: string) => [...text].length <= max || `Höchstens ${max} Zeichen, jetzt ${[...text].length}.`)]),
    ...(field.multiline === true ? [] : [check((text) => !/[\r\n]/.test(text), "Bitte nur eine Zeile.")]),
  )
}

const numberValue = (field: NumberField) => {
  const decimals = field.decimals
  return Schema.Finite.check(
    Schema.makeFilter((value: number) =>
      decimals === undefined
        ? Number.isInteger(value) || "Bitte gib eine ganze Zahl ein."
        : Number(value.toFixed(decimals)) === value || `Höchstens ${decimals} Nachkommastellen.`,
    ),
  )
}

const listValue = (field: ListField) =>
  Schema.Array(
    Schema.Struct({
      id: string(check((id) => ITEM_ID.test(id), "Ein Eintrag braucht eine ID aus it_ und einer ULID.")),
      fields: Schema.Struct(Object.fromEntries(field.fields.map((sub) => [sub.name, isEditable(sub) ? valueSchema(sub) : Schema.Unknown]))),
    }),
  ).check(Schema.makeFilter((items: ReadonlyArray<unknown>) => items.length > 0 || "Eine leere Liste wird als null gespeichert."))

const required = Schema.makeFilter((value: unknown) => value !== null || "Bitte füll dieses Feld aus.")

const valueOf = (field: EditableField): Schema.Codec<unknown> => {
  switch (field.type) {
    case "text":
      return textValue(field)
    case "link":
      return string(check((href) => EXTERNAL.test(href) || REFERENCE.test(href), "Erlaubt sind Links mit https://, http://, mailto: oder tel:."))
    case "date":
      return string(check((text) => isDate(text, field.withTime === true), field.withTime === true ? "Bitte gib Datum und Uhrzeit an." : "Bitte gib ein Datum an."))
    case "time":
      return string(check((text) => /^([01]\d|2[0-3]):[0-5]\d$/.test(text), "Bitte gib eine Uhrzeit wie 09:45 an."))
    case "number":
      return numberValue(field)
    case "select":
      return Schema.Literals(field.options.map((option) => option.value)).annotate({ message: mismatch(field) })
    case "toggle":
      return Schema.Boolean
    case "tel":
      return string(check((text) => /^\+?[0-9 ()/-]{3,30}$/.test(text), "Bitte nur Ziffern, Leerzeichen und + / - ( )."))
    case "email":
      // Only the shape: the server's check is the authority, and its problem shows at the Field.
      return string(check((text) => /^[^\s@]+@[^\s@]+$/.test(text), "Bitte gib eine E-Mail-Adresse wie name@beispiel.de an."))
    case "list":
      return listValue(field)
  }
}

/** What a value of the wrong type gets told, such as a number typed as "zwölf". */
const mismatch = (field: EditableField) => {
  switch (field.type) {
    case "number":
      return "Bitte gib eine Zahl ein."
    case "select":
      return "Bitte wähl eine der Möglichkeiten."
    case "toggle":
      return "Bitte wähl an oder aus."
    case "list":
      return "Das ist keine Liste von Einträgen."
    default:
      return "Bitte gib einen Text ein."
  }
}

export const valueSchema = (field: EditableField): ValueSchema => {
  const value: ValueSchema = Schema.NullOr(valueOf(field)).annotate({ message: mismatch(field) })
  return field.required === true ? value.check(required) : value
}

/**
 * The Field a path names in a Template's Fields: `ablauf` is a Field, and `ablauf/it_…/zeit` a Field
 * of that list's item.
 */
export const fieldAt = (fields: ReadonlyArray<Field>, path: string): Field | undefined => {
  const [name, item, ...rest] = path.split("/")
  const field = fields.find((candidate) => candidate.name === name)
  if (item === undefined) return field
  return field?.type === "list" ? fieldAt(field.fields, rest.join("/")) : undefined
}

const formatter = SchemaIssue.makeFormatterStandardSchemaV1()

/** What is wrong with a value, in German, or undefined when the schema accepts it. */
export const problem = (schema: ValueSchema, value: unknown): string | undefined => {
  const result = Schema.decodeUnknownResult(schema)(value)
  return Result.isSuccess(result) ? undefined : (formatter(result.failure.issue).issues[0]?.message ?? "Dieser Wert passt nicht.")
}

export * as Dump from "./Dump.ts"
