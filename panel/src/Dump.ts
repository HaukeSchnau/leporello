import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import * as SchemaIssue from "effect/SchemaIssue"

// The Schema dump from `GET /panel/api/schema`, as far as the panel reads it. Field types the panel
// cannot edit yet decode as OtherField, so a new type on the server never breaks the panel.

const TextField = Schema.Struct({
  name: Schema.String,
  type: Schema.Literal("text"),
  label: Schema.String,
  help: Schema.optionalKey(Schema.String),
  required: Schema.optionalKey(Schema.Boolean),
  maxLength: Schema.optionalKey(Schema.Number),
  multiline: Schema.optionalKey(Schema.Boolean),
})
export interface TextField extends Schema.Schema.Type<typeof TextField> {}

const OtherField = Schema.Struct({ name: Schema.String, type: Schema.String, label: Schema.String })
export interface OtherField extends Schema.Schema.Type<typeof OtherField> {}

export type Field = TextField | OtherField

const Template = Schema.Struct({
  label: Schema.String,
  fields: Schema.Array(Schema.Union([TextField, OtherField])),
})
export interface Template extends Schema.Schema.Type<typeof Template> {}

export const Shape = Schema.Struct({
  sourceLanguage: Schema.String,
  languages: Schema.Array(Schema.String),
  templates: Schema.Record(Schema.String, Template),
})
export interface Shape extends Schema.Schema.Type<typeof Shape> {}

export const isText = (field: Field): field is TextField => field.type === "text"

/** A Field's value schema, with the same rules the server checks on every autosave. */
export type ValueSchema = Schema.Codec<unknown>

const required = Schema.makeFilter((value: unknown) => value !== null || "Bitte füll dieses Feld aus.")

const textValue = (field: TextField): ValueSchema => {
  const max = field.maxLength
  const checks = [
    // The server stores an empty value as null; the Formular turns an emptied input into null.
    Schema.makeFilter((text: string) => text !== "" || "Ein leerer Wert wird als null gespeichert."),
    ...(max === undefined
      ? []
      : [
          Schema.makeFilter((text: string) => {
            // Code points, like the server's mb_strlen.
            const length = [...text].length
            return length <= max || `Höchstens ${max} Zeichen, jetzt ${length}.`
          }),
        ]),
    ...(field.multiline === true ? [] : [Schema.makeFilter((text: string) => !/[\r\n]/.test(text) || "Bitte nur eine Zeile.")]),
  ]
  const value: ValueSchema = Schema.NullOr(checks.reduce<Schema.Codec<string>>((text, check) => text.check(check), Schema.String))
  return field.required === true ? value.check(required) : value
}

/**
 * The Effect Schema of a Page's Fields under a Template, built from the dump at runtime. Each
 * Field the panel edits gets its rules; every other Field passes as it is.
 */
export const fieldsSchema = (template: Template) =>
  Schema.Struct(Object.fromEntries(template.fields.map((field) => [field.name, isText(field) ? textValue(field) : Schema.Unknown])))

const formatter = SchemaIssue.makeFormatterStandardSchemaV1()

/** What is wrong with a value, in German, or undefined when the schema accepts it. */
export const problem = (schema: ValueSchema, value: unknown): string | undefined => {
  const result = Schema.decodeUnknownResult(schema)(value)
  return Result.isSuccess(result) ? undefined : (formatter(result.failure.issue).issues[0]?.message ?? "Dieser Wert passt nicht.")
}

export * as Dump from "./Dump.ts"
