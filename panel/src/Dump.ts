import * as Result from "effect/Result"
import * as Schema from "effect/Schema"
import * as SchemaIssue from "effect/SchemaIssue"
import * as SchemaTransformation from "effect/SchemaTransformation"
import { isHex } from "./Colour.ts"
import { FieldPath } from "./FieldPath.ts"
import { Kind } from "./Kind.ts"
import { Link } from "./Link.ts"
import { RichText } from "./RichText.ts"
import { Sections } from "./Sections.ts"
import { ValueShape } from "./ValueShape.ts"

// The Schema dump from `GET /panel/api/schema`, as far as the panel reads it. Field types the panel
// cannot edit yet decode as an OtherField, so a new type on the server never breaks the panel.

const When = Schema.Union([
  Schema.Struct({ field: Schema.String, is: Schema.Array(Schema.Union([Schema.String, Schema.Boolean])) }),
  Schema.Struct({ field: Schema.String, filled: Schema.Literal(true) }),
])
/** When a Field shows: while the select or toggle `field` beside it holds one of `is`, or while the link, pages, image or file `field` is filled. */
export type When = typeof When.Type

const common = {
  name: Schema.String,
  label: Schema.String,
  help: Schema.optionalKey(Schema.String),
  required: Schema.optionalKey(Schema.Boolean),
  when: Schema.optionalKey(When),
  /** The short heading it stands under, together with those beside it that name the same one. */
  group: Schema.optionalKey(Schema.String),
  /** Whether it stands under "Einstellungen" rather than with what is on the Page. */
  setting: Schema.optionalKey(Schema.Boolean),
  /** Whether its value differs per language, so it holds Translations. */
  translatable: Schema.optionalKey(Schema.Boolean),
  /** What a new Page starts with. */
  default: Schema.optionalKey(Schema.Unknown),
}

const TextField = Schema.Struct({
  ...common,
  type: Schema.Literal("text"),
  maxLength: Schema.optionalKey(Schema.Number),
  multiline: Schema.optionalKey(Schema.Boolean),
})
export interface TextField extends Schema.Schema.Type<typeof TextField> {}

/** The types whose rules are their type alone. */
const PlainField = Schema.Struct({ ...common, type: Schema.Literals(["time", "toggle", "tel", "email"]) })
export interface PlainField extends Schema.Schema.Type<typeof PlainField> {}

const LinkField = Schema.Struct({
  ...common,
  type: Schema.Literal("link"),
  /** Whether it takes the address of another website and nothing else. */
  website: Schema.optionalKey(Schema.Boolean),
})
export interface LinkField extends Schema.Schema.Type<typeof LinkField> {}

const PagesField = Schema.Struct({
  ...common,
  type: Schema.Literal("pages"),
  of: Schema.optionalKey(Schema.Array(Schema.String)),
  max: Schema.optionalKey(Schema.Number),
})
export interface PagesField extends Schema.Schema.Type<typeof PagesField> {}

const DateField = Schema.Struct({
  ...common,
  type: Schema.Literal("date"),
  /** Whether a value has a time of day: always, or as the person who fills it in decides. Without it, never. */
  withTime: Schema.optionalKey(Schema.Union([Schema.Literal("optional"), Schema.Boolean])),
  /** The date beside it that this one is the end of, and never lies before. */
  after: Schema.optionalKey(Schema.String),
})
export interface DateField extends Schema.Schema.Type<typeof DateField> {}

const NumberField = Schema.Struct({
  ...common,
  type: Schema.Literal("number"),
  decimals: Schema.optionalKey(Schema.Number),
  unit: Schema.optionalKey(Schema.String),
})
export interface NumberField extends Schema.Schema.Type<typeof NumberField> {}

const Options = Schema.Array(Schema.Struct({ value: Schema.String, label: Schema.String }))

const SelectField = Schema.Struct({
  ...common,
  type: Schema.Literal("select"),
  options: Options,
  /** Whether it takes several of the options, as a list in their order. */
  multiple: Schema.optionalKey(Schema.Boolean),
})
export interface SelectField extends Schema.Schema.Type<typeof SelectField> {}

const ColourField = Schema.Struct({
  ...common,
  type: Schema.Literal("colour"),
  /** The Site's colours it offers, each stored by its name in the dump's `colours`. */
  options: Schema.optionalKey(Options),
  /** Whether it takes any other colour, as `#rrggbb`. */
  free: Schema.optionalKey(Schema.Boolean),
})
export interface ColourField extends Schema.Schema.Type<typeof ColourField> {}

const RichTextField = Schema.Struct({
  ...common,
  type: Schema.Literal("richtext"),
  marks: Schema.optionalKey(Schema.Array(Schema.Literals(RichText.MARKS))),
  nodes: Schema.Array(Schema.Literals(RichText.NODES)),
  headingLevels: Schema.optionalKey(Schema.Array(Schema.Number)),
  /** The names of the Site's Embeds the Field may hold. */
  embeds: Schema.optionalKey(Schema.Array(Schema.String)),
  maxLength: Schema.optionalKey(Schema.Number),
})
export interface RichTextField extends Schema.Schema.Type<typeof RichTextField> {}

export interface ListField {
  readonly name: string
  readonly label: string
  readonly help?: string
  readonly required?: boolean
  readonly when?: When
  readonly group?: string
  readonly setting?: boolean
  /** Whether each language has a list of its own, which is then one Translation. */
  readonly translatable?: boolean
  readonly type: "list"
  /** What one entry is, such as "Person". */
  readonly entry?: string
  readonly default?: unknown
  readonly fields: ReadonlyArray<Field>
}

/** A stack of Sections from the Kit, of the types `allow` names. The outline rail edits it. */
export interface SectionsField {
  readonly name: string
  readonly label: string
  readonly help?: string
  readonly required?: boolean
  readonly when?: When
  readonly group?: string
  readonly setting?: boolean
  readonly type: "sections"
  readonly allow: ReadonlyArray<string>
  /** The type of the Section a new Page starts with. */
  readonly startsWith?: string
  readonly default?: unknown
}

/** A Field the panel shows but does not edit, such as an image, which it picks instead. */
export interface OtherField {
  readonly name: string
  readonly label: string
  readonly type: "other"
  /** The type as the dump names it. */
  readonly of: string
  readonly help?: string
  readonly required?: boolean
  readonly when?: When
  readonly group?: string
  readonly setting?: boolean
  /** An image Field whose file must have alt text. */
  readonly requireAlt?: boolean
  /** The text Field beside an image that says what it shows. */
  readonly describedBy?: string
  /** The shapes the Site cuts an image Field's photo to, by name. */
  readonly crops?: ReadonlyArray<string>
  /** The kinds of file a file Field takes, all of them when it names none. */
  readonly types?: ReadonlyArray<Kind.Kind>
  readonly translatable?: boolean
  /** Why the panel cannot edit a Field of a custom type the Site declares. */
  readonly refused?: string
  readonly default?: unknown
}

/**
 * A Field of a custom type the Site declares: the Formular edits it with a form built from the type's
 * value shape, or with the editor module the Site ships for the type.
 */
export interface CustomField {
  readonly name: string
  readonly label: string
  readonly help?: string
  readonly required?: boolean
  readonly when?: When
  readonly group?: string
  readonly setting?: boolean
  readonly translatable?: boolean
  readonly default?: unknown
  readonly type: "custom"
  /** The custom type's name. */
  readonly of: string
  readonly shape: ValueShape.Node
  /** Why the generated form cannot edit it, when only an editor module can. */
  readonly formRefusal?: string
  /** The URL of the Site's editor module for the type. */
  readonly editor?: string
}

export type Field = TextField | PlainField | LinkField | PagesField | DateField | NumberField | SelectField | ColourField | RichTextField | ListField | SectionsField | CustomField | OtherField
export type EditableField = Exclude<Field, OtherField>

const otherCommon = {
  name: Schema.String,
  label: Schema.String,
  help: Schema.optionalKey(Schema.String),
  required: Schema.optionalKey(Schema.Boolean),
  when: Schema.optionalKey(When),
  group: Schema.optionalKey(Schema.String),
  setting: Schema.optionalKey(Schema.Boolean),
  requireAlt: Schema.optionalKey(Schema.Boolean),
  describedBy: Schema.optionalKey(Schema.String),
  crops: Schema.optionalKey(Schema.Array(Schema.String)),
  types: Schema.optionalKey(Schema.Array(Schema.Literals(Kind.ALL))),
  translatable: Schema.optionalKey(Schema.Boolean),
  default: Schema.optionalKey(Schema.Unknown),
}

const OtherField = Schema.Struct({ ...otherCommon, type: Schema.String }).pipe(
  Schema.decodeTo(
    Schema.Struct({ ...otherCommon, type: Schema.Literal("other"), of: Schema.String }),
    SchemaTransformation.transform({
      decode: ({ type, ...rest }) => ({ ...rest, type: "other" as const, of: type }),
      encode: ({ of, type: _, ...rest }) => ({ ...rest, type: of }),
    }),
  ),
)

const Field: Schema.Codec<Field, unknown> = Schema.Union([
  TextField,
  PlainField,
  LinkField,
  PagesField,
  DateField,
  NumberField,
  SelectField,
  ColourField,
  RichTextField,
  Schema.Struct({ ...common, type: Schema.Literal("list"), entry: Schema.optionalKey(Schema.String), fields: Schema.Array(Schema.suspend(() => Field)) }),
  Schema.Struct({ ...common, type: Schema.Literal("sections"), allow: Schema.Array(Schema.String), startsWith: Schema.optionalKey(Schema.String) }),
  OtherField,
])

/** Fields as the dump lists them, such as a media file's metadata. */
export const Fields = Schema.Array(Field)

/** The icons an Area may have, as src/Schema/Template.php names them. */
export const AREA_ICONS = ["news", "calendar", "people", "book", "star", "tag", "place", "list"] as const

const Template = Schema.Struct({
  label: Schema.String,
  /** What a Page of it is for, in a few words. */
  description: Schema.optionalKey(Schema.String),
  /** Its Pages are an Area: a list of their own in the panel. */
  area: Schema.optionalKey(
    Schema.Struct({
      label: Schema.String,
      /** What the button that starts one says. */
      new: Schema.String,
      icon: Schema.Literals(AREA_ICONS),
      /** Its Pages take place on their date, as events do. */
      looksAhead: Schema.optionalKey(Schema.Boolean),
    }),
  ),
  /** The Template and its select Field that a list on its Pages can be filtered by. */
  filteredBy: Schema.optionalKey(Schema.Tuple([Schema.String, Schema.String])),
  /** The paths of the folders its Pages lie in. */
  under: Schema.optionalKey(Schema.Array(Schema.String)),
  /** Whether a Site has one Page of it at most. */
  once: Schema.optionalKey(Schema.Boolean),
  /** Which of its Pages the Site's search finds: none, or the unlisted ones too. Without it, the listed ones. */
  search: Schema.optionalKey(Schema.Literal(false)),
  /** The toggle by which the Site's layout puts a Page in the menu, or with `hides` leaves it out. */
  menuField: Schema.optionalKey(Schema.Struct({ field: Schema.String, hides: Schema.optionalKey(Schema.Boolean) })),
  fields: Schema.Array(Field),
})
export interface Template extends Schema.Schema.Type<typeof Template> {}

const Embed = Schema.Struct({ label: Schema.String, fields: Schema.Array(Field) })
/** A rich text node declared in the Schema, such as a notice or a button. */
export interface Embed extends Schema.Schema.Type<typeof Embed> {}

/** The Site's Embeds by name. */
export type Embeds = Readonly<Record<string, Embed>>

const SectionType = Schema.Struct({
  label: Schema.String,
  description: Schema.optionalKey(Schema.String),
  /** Each Variant's label by its name, in the Schema's order. */
  variants: Schema.Record(Schema.String, Schema.String),
  /** The names of the Tones the type accepts, none when its Sections take the Page's. */
  tones: Schema.Array(Schema.String),
  fields: Schema.Array(Field),
})
/** A Section type of the Kit. */
export interface SectionType extends Schema.Schema.Type<typeof SectionType> {}

const Tone = Schema.Struct({
  label: Schema.String,
  /** The colour of each role a swatch shows, as `#rrggbb`. */
  tokens: Schema.Struct({ bg: Schema.String, fg: Schema.String, accent: Schema.String, line: Schema.String }),
})
export interface Tone extends Schema.Schema.Type<typeof Tone> {}

/** The Kit: the Site's Section types by name. */
export type Kit = Readonly<Record<string, SectionType>>

const Cut = { label: Schema.String, ratio: Schema.Tuple([Schema.Number, Schema.Number]) }
const Crop = Schema.Struct({ ...Cut, phone: Schema.optionalKey(Schema.Struct(Cut)) })

/** A shape a photo is cut to, as wide and high as `ratio` says. */
export interface Cut {
  readonly label: string
  readonly ratio: readonly [number, number]
}

/** The shapes `names` of the Site, each one for phones after the one it stands for. */
export const cuts = (dump: Shape, names: ReadonlyArray<string>): ReadonlyArray<Cut> =>
  Object.entries(dump.crops ?? {}).flatMap(([name, { phone, ...cut }]) => (!names.includes(name) ? [] : phone === undefined ? [cut] : [cut, phone]))

export const Shape = Schema.Struct({
  sourceLanguage: Schema.String,
  /** The Site's custom Field types by name, each with its value shape as JSON Schema. */
  fieldTypes: Schema.Record(Schema.String, Schema.Struct({ label: Schema.String, shape: Schema.Unknown })),
  languages: Schema.Array(Schema.String),
  embeds: Schema.Record(Schema.String, Embed),
  sectionTypes: Schema.Record(Schema.String, SectionType),
  tones: Schema.Record(Schema.String, Tone),
  /** The Site's named colours, each `#rrggbb` or a gradient. */
  colours: Schema.optionalKey(Schema.Record(Schema.String, Schema.String)),
  /** The shapes the Site's design cuts photos to, by name. */
  crops: Schema.optionalKey(Schema.Record(Schema.String, Crop)),
  templates: Schema.Record(Schema.String, Template),
  /** The Site's forms, whose submissions the panel shows. */
  forms: Schema.Record(Schema.String, Schema.Struct({ label: Schema.String })),
  /** The Site Fields, which belong to no Page, when the Site declares any. */
  site: Schema.optionalKey(Template),
})
export interface Shape extends Schema.Schema.Type<typeof Shape> {}

/** The Fields of a Page by the Template it names, which is `site` for the one that holds the Site Fields. */
export const fieldsOf = (dump: Shape, template: string): ReadonlyArray<Field> | undefined => (dump.templates[template] ?? (template === "site" ? dump.site : undefined))?.fields

export const isEditable = (field: Field): field is EditableField => field.type !== "other"

/** The kinds of file an image or a file Field takes, which the Formular uploads or picks from the library; undefined for any other Field. */
export const picks = (field: Field): ReadonlyArray<Kind.Kind> | undefined =>
  field.type !== "other" ? undefined : field.of === "image" ? ["image"] : field.of === "file" ? (field.types ?? Kind.ALL) : undefined

/** The Field types whose value is a few words at most. */
const SHORT: ReadonlySet<string> = new Set(["text", "link", "date", "time", "number", "select", "colour", "toggle", "tel", "email"])

/**
 * The image Field of a list that shows as a grid of pictures: one whose entries hold an image and at most two short
 * Fields beside it. Undefined for any other list, which shows its entries below each other.
 */
export const pictureOf = (list: ListField): OtherField | undefined => {
  const [picture, ...pictures] = list.fields.flatMap((sub) => (sub.type === "other" && sub.of === "image" ? [sub] : []))
  const rest = list.fields.filter((sub) => sub !== picture)
  return pictures.length === 0 && rest.length <= 2 && rest.every((sub) => SHORT.has(sub.type) && !(sub.type === "text" && sub.multiline === true)) ? picture : undefined
}

type Values = Readonly<{ [name: string]: unknown }>

/**
 * The names of the Fields that the `values` beside them hide, as src/Schema/When.php decides it. A hidden Field keeps
 * its value, and nothing asks for it or checks it until it shows again.
 */
export const hidden = (fields: ReadonlyArray<Field>, values: Values): ReadonlySet<string> => {
  const names = new Set<string>()
  for (const { name, when } of fields) {
    if (when === undefined) continue
    const value = values[when.field] ?? null
    // A toggle nobody touched is off, and a select with several options holds a list.
    const holds = "is" in when ? (Array.isArray(value) ? value : [value ?? false]).some((one) => when.is.includes(one)) : value !== null
    if (names.has(when.field) || !holds) names.add(name)
  }
  return names
}

/** The Fields that show at `values`. */
export const shown = (fields: ReadonlyArray<Field>, values: Values): ReadonlyArray<Field> => {
  const names = hidden(fields, values)
  return fields.filter((field) => !names.has(field.name))
}

/** The Site's editor modules: each one's URL by the custom Field type it edits. */
export type Editors = Readonly<Record<string, string>>

/**
 * The dump with each Field of a custom type the Site declares as a CustomField, and its editor
 * module's URL when the Site ships one. A shape the panel cannot read stays an OtherField, which says why.
 */
export const resolve = (dump: Shape, editors: Editors): Shape => {
  const field = (entry: Field): Field => {
    if (entry.type === "list") return { ...entry, fields: entry.fields.map(field) }
    const type = entry.type === "other" ? dump.fieldTypes[entry.of] : undefined
    if (entry.type !== "other" || type === undefined) return entry
    const parsed = ValueShape.parse(type.shape)
    if ("refused" in parsed) return { ...entry, refused: parsed.refused }
    const editor = editors[entry.of]
    const formRefusal = ValueShape.formRefusal(parsed.node)
    return {
      ...entry,
      type: "custom",
      shape: parsed.node,
      ...(formRefusal === undefined ? {} : { formRefusal }),
      ...(editor === undefined ? {} : { editor }),
    }
  }
  const fields = <A extends { readonly fields: ReadonlyArray<Field> }>(entries: Readonly<Record<string, A>>) =>
    Object.fromEntries(Object.entries(entries).map(([name, entry]) => [name, { ...entry, fields: entry.fields.map(field) }]))
  return {
    ...dump,
    templates: fields(dump.templates),
    sectionTypes: fields(dump.sectionTypes),
    embeds: fields(dump.embeds),
    ...(dump.site === undefined ? {} : { site: { ...dump.site, fields: dump.site.fields.map(field) } }),
  }
}

/** The Embeds a rich text Field may hold, with their names, in the Field's order. */
export const allowedEmbeds = (field: RichTextField, embeds: Embeds): ReadonlyArray<{ readonly name: string; readonly embed: Embed }> =>
  (field.embeds ?? []).flatMap((name) => {
    const embed = embeds[name]
    return embed === undefined ? [] : [{ name, embed }]
  })

/** A Field's value schema, with the same rules the server checks on every autosave. */
export type ValueSchema = Schema.Codec<unknown>

const ULID = "[0-9A-HJKMNP-TV-Z]{26}"
const ITEM_ID = new RegExp(`^it_${ULID}$`)
const SECTION_ID = new RegExp(`^se_${ULID}$`)

const check = (test: (value: string) => boolean, message: string) => Schema.makeFilter((value: string) => test(value) || message)
const string = (...checks: ReadonlyArray<ReturnType<typeof check>>) => checks.reduce<Schema.Codec<string>>((schema, filter) => schema.check(filter), Schema.String)

// The server stores an empty value as null; the Formular turns an emptied input into null.
const notEmpty = check((text) => text !== "", "Ein leerer Wert wird als null gespeichert.")

const isDate = (text: string, withTime: DateField["withTime"]) => {
  const match = /^(\d{4})-(\d\d)-(\d\d)(T([01]\d|2[0-3]):[0-5]\d)?$/.exec(text)
  if (match === null || (withTime !== "optional" && (match[4] !== undefined) !== (withTime === true))) return false
  const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])]
  const date = new Date(Date.UTC(year, month - 1, day))
  // The browser gives a year as it is typed, from its first digit on.
  return year > 999 && date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day
}

/** What is wrong with a date that is none: its time, its day, or both. */
const dateProblem = (text: string, field: DateField) => {
  const [day = "", time] = text.split(/T(.*)/s)
  if (time !== undefined && !/^([01]\d|2[0-3]):[0-5]\d$/.test(time)) return "Bitte gib die Uhrzeit wie 14:30 an."
  if (day !== "" && !isDate(day, false)) return "Bitte schreib das Datum mit Jahr, zum Beispiel 11.02.2027."
  if (field.withTime === true) return "Bitte gib Datum und Uhrzeit an."
  return time === undefined || day !== "" ? "Bitte gib ein Datum an." : field.after === undefined ? "Bitte gib auch den Tag an." : "Dazu fehlt noch der Tag, an dem es beginnt."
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

/** What is wrong with a date that is the end of another one beside it, or undefined. A day without a time lasts all day. */
export const endProblem = (field: Field, fields: ReadonlyArray<Field>, values: Values): string | undefined => {
  if (field.type !== "date" || field.after === undefined) return undefined
  const [end, start] = [values[field.name], values[field.after]]
  if (typeof end !== "string" || typeof start !== "string" || hidden(fields, values).has(field.after)) return undefined
  const length = end.length > 10 && start.length > 10 ? 16 : 10
  return end.slice(0, length) < start.slice(0, length) ? `Das liegt vor „${fields.find((other) => other.name === field.after)?.label ?? field.after}“.` : undefined
}

/** The first problem among the values of `fields`, of those that show. */
const firstOf = (fields: ReadonlyArray<Field>, embeds: Embeds, kit: Kit) => {
  const schemas = new Map(fields.flatMap((sub) => (isEditable(sub) ? [[sub.name, valueSchema(sub, embeds, kit)] as const] : [])))
  return (values: Values): { readonly field: Field; readonly message: string } | undefined => {
    for (const field of shown(fields, values)) {
      const schema = schemas.get(field.name)
      // Content written before the Schema gained a Field has no key for it, which is an empty value.
      const message = (schema === undefined ? undefined : problem(schema, values[field.name] ?? null)) ?? endProblem(field, fields, values)
      if (message !== undefined) return { field, message }
    }
    return undefined
  }
}

const fieldsValue = (fields: ReadonlyArray<Field>, embeds: Embeds, kit: Kit) => {
  const first = firstOf(fields, embeds, kit)
  return Schema.Record(Schema.String, Schema.Unknown).check(Schema.makeFilter((values: Values) => first(values)?.message ?? true))
}

const listValue = (field: ListField, embeds: Embeds, kit: Kit) =>
  Schema.Array(
    Schema.Struct({
      id: string(check((id) => ITEM_ID.test(id), "Ein Eintrag braucht eine ID aus it_ und einer ULID.")),
      fields: fieldsValue(field.fields, embeds, kit),
    }),
  ).check(Schema.makeFilter((items: ReadonlyArray<unknown>) => items.length > 0 || "Eine leere Liste wird als null gespeichert."))

const SectionShape = Schema.Struct({ id: Schema.String, type: Schema.String, variant: Schema.Unknown, tone: Schema.Unknown, fields: Schema.Record(Schema.String, Schema.Unknown) })

// A Section's own problem names its type, so the card's Field shows the same words on its own.
const sectionsValue = (field: SectionsField, embeds: Embeds, kit: Kit) => {
  const byType = new Map(
    field.allow.flatMap((name) => {
      const type = kit[name]
      return type === undefined ? [] : [[name, { type, first: firstOf(type.fields, embeds, kit) }] as const]
    }),
  )
  return Schema.Array(SectionShape).check(
    Schema.makeFilter((sections: ReadonlyArray<typeof SectionShape.Type>) => {
      if (sections.length === 0) return "Ohne Abschnitte wird null gespeichert."
      for (const section of sections) {
        if (!SECTION_ID.test(section.id)) return "Ein Abschnitt braucht eine ID aus se_ und einer ULID."
        const known = byType.get(section.type)
        // One whose type an update removed stays on the Page, and keeps nobody from editing the others.
        if (known === undefined) continue
        const found = known.first(section.fields)
        if (found !== undefined) return `${known.type.label}, ${found.field.label}: ${found.message}`
      }
      return true
    }),
  )
}

// The rich text a Field holds on its own, without its Embeds' Fields, which show in each Embed.
const richTextOwn = (field: RichTextField) => {
  const max = field.maxLength
  return RichText.Doc.check(
    Schema.makeFilter((doc: RichText.Doc) => {
      const length = RichText.length(doc)
      return max === undefined || length <= max || `Höchstens ${max} Zeichen, jetzt ${length}.`
    }),
  )
}

const richTextValue = (field: RichTextField, embeds: Embeds, kit: Kit) =>
  richTextOwn(field).check(
    Schema.makeFilter((doc: RichText.Doc) => {
      for (const node of FieldPath.embeds(doc)) {
        const embed = (field.embeds ?? []).includes(node.attrs.type) ? embeds[node.attrs.type] : undefined
        // Nor does an Embed an update removed, or that the Field takes no more. The server refuses one that is new here.
        if (embed === undefined) continue
        const found = firstOf(embed.fields, embeds, kit)(node.attrs.fields)
        if (found !== undefined) return `${embed.label}, ${found.field.label}: ${found.message}`
      }
      return true
    }),
  )

const required = Schema.makeFilter((value: unknown) => value !== null || "Bitte füll dieses Feld aus.")

// The first problem anywhere in a custom value, which keeps autosave from sending it; each shows at its part.
const customValue = (field: CustomField) =>
  Schema.Unknown.check(Schema.makeFilter((value: unknown) => ValueShape.problems(field.shape, value)[0]?.message ?? true))

// A custom value's problems with the whole of it; those with its parts show at the parts.
const customOwn = (field: CustomField) =>
  Schema.Unknown.check(Schema.makeFilter((value: unknown) => ValueShape.problems(field.shape, value).find((problem) => problem.path.length === 0)?.message ?? true))

const valueOf = (field: EditableField, embeds: Embeds, kit: Kit): Schema.Codec<unknown> => {
  switch (field.type) {
    case "text":
      return textValue(field)
    case "pages":
      return Schema.Array(Schema.String).check(
        Schema.makeFilter((ids) =>
          (ids.length > 0 && (field.max === undefined || ids.length <= field.max) && new Set(ids).size === ids.length &&
            ids.every((id) => id.startsWith("pg_") && Link.reference(id) === id)) || mismatch(field),
        ),
      )
    case "link":
      if (field.website === true) return string(check((text) => Link.isHref(text) && Link.kindOf(text) === "web", Link.NOT_A_TARGET.web))
      return string(check(Link.isHref, "Erlaubt sind Links mit https://, http://, mailto: oder tel:."))
    case "date":
      return string(Schema.makeFilter((text: string) => isDate(text, field.withTime) || dateProblem(text, field)))
    case "time":
      return string(check((text) => /^([01]\d|2[0-3]):[0-5]\d$/.test(text), "Bitte gib eine Uhrzeit wie 09:45 an."))
    case "number":
      return numberValue(field)
    case "select": {
      const isOption = (value: unknown) => field.options.some((option) => option.value === value)
      return Schema.Unknown.check(
        Schema.makeFilter((value: unknown) => (field.multiple === true ? Array.isArray(value) && value.length > 0 && new Set(value).size === value.length && value.every(isOption) : isOption(value)) || mismatch(field)),
      )
    }
    case "colour":
      return Schema.Unknown.check(
        Schema.makeFilter((value: unknown) => (field.free === true && isHex(value)) || field.options?.some((option) => option.value === value) === true || mismatch(field)),
      )
    case "toggle":
      return Schema.Boolean
    case "tel":
      return string(check((text) => /^\+?[0-9 ()/-]{3,30}$/.test(text), "Bitte nur Ziffern, Leerzeichen und + / - ( )."))
    case "email":
      // Only the shape: the server's check is the authority, and its problem shows at the Field.
      return string(check((text) => /^[^\s@]+@[^\s@]+$/.test(text), "Bitte gib eine E-Mail-Adresse wie name@beispiel.de an."))
    case "richtext":
      return richTextValue(field, embeds, kit)
    case "list":
      return listValue(field, embeds, kit)
    case "sections":
      return sectionsValue(field, embeds, kit)
    case "custom":
      return customValue(field)
  }
}

/** What a value of the wrong type gets told, such as a number typed as "zwölf". */
const mismatch = (field: EditableField) => {
  switch (field.type) {
    case "number":
      return "Bitte gib eine Zahl ein."
    case "select":
      return "Bitte wähl eine der Möglichkeiten."
    case "colour":
      return field.free === true ? "Bitte gib eine Farbe wie #3a7bd5 an." : "Bitte wähl eine der Farben."
    case "toggle":
      return "Bitte wähl an oder aus."
    case "richtext":
      return "Das ist kein formatierter Text."
    case "list":
      return "Das ist keine Liste von Einträgen."
    case "sections":
      return "Das sind keine Abschnitte."
    case "custom":
      return "Das passt nicht zu diesem Feld."
    default:
      return "Bitte gib einen Text ein."
  }
}

const nullable = (field: EditableField, value: Schema.Codec<unknown>): ValueSchema => {
  const schema: ValueSchema = Schema.NullOr(value).annotate({ message: mismatch(field) })
  return field.required === true ? schema.check(required) : schema
}

/** A Field's value schema, Embeds and Sections included; `embeds` and `kit` are the Site's. */
export const valueSchema = (field: EditableField, embeds: Embeds = {}, kit: Kit = {}): ValueSchema => nullable(field, valueOf(field, embeds, kit))

/**
 * The schema of what shows as a Field's own problem. A list's and a rich text's leave out the
 * Fields of their items and Embeds, which show at those Fields.
 */
export const ownSchema = (field: EditableField): ValueSchema | undefined => {
  switch (field.type) {
    case "list":
    case "sections":
      return undefined
    case "richtext":
      return nullable(field, richTextOwn(field))
    case "custom":
      return nullable(field, customOwn(field))
    default:
      return valueSchema(field)
  }
}

/** What a path is read against: the values beside the Fields it starts at, and the Site's Embeds and Kit. */
export interface Within {
  readonly values: Values
  readonly embeds: Embeds
  readonly kit?: Kit
}

const NOTHING: Within = { values: {}, embeds: {} }

interface Located {
  readonly field: Field
  readonly hidden: boolean
  /** The Fields it stands among, with their values. */
  readonly beside: { readonly fields: ReadonlyArray<Field>; readonly values: Values }
}

/**
 * The Field a path names in a Template's Fields, and whether a value hides it or what holds it: `ablauf` is a Field,
 * `ablauf/it_…/zeit` a Field of that list's item, `text/em_…/text` a Field of an Embed in that rich text, and
 * `inhalt/se_…/titel` a Field of that Section. An Embed's or a Section's type is in the value, so naming one
 * takes the values.
 */
const locate = (fields: ReadonlyArray<Field>, path: string, within: Within): Located | undefined => {
  const [name = "", id, ...rest] = path.split("/")
  const field = fields.find((candidate) => candidate.name === name)
  if (field === undefined) return undefined
  const isHidden = hidden(fields, within.values).has(name)
  if (id === undefined) return { field, hidden: isHidden, beside: { fields, values: within.values } }
  const value = within.values[name]
  const inside = (inner: ReadonlyArray<Field> | undefined, values: Values | undefined) => {
    const found = inner === undefined ? undefined : locate(inner, rest.join("/"), { ...within, values: values ?? {} })
    return found === undefined ? undefined : { ...found, hidden: found.hidden || isHidden }
  }
  switch (field.type) {
    case "list":
      return inside(field.fields, FieldPath.items(value).find((item) => item.id === id)?.fields)
    case "richtext": {
      const embed = FieldPath.embeds(value).find((node) => node.attrs.id === id)?.attrs
      return embed === undefined || !(field.embeds ?? []).includes(embed.type) ? undefined : inside(within.embeds[embed.type]?.fields, embed.fields)
    }
    case "sections": {
      const section = Sections.of(value).find((candidate) => candidate.id === id)
      return section === undefined || !field.allow.includes(section.type) ? undefined : inside(within.kit?.[section.type]?.fields, section.fields)
    }
    default:
      return undefined
  }
}

/** The Field a path names, hidden or not. */
export const fieldAt = (fields: ReadonlyArray<Field>, path: string, within: Within = NOTHING): Field | undefined => locate(fields, path, within)?.field

/** The Fields that the one a path names stands among, with their values. */
export const besideAt = (fields: ReadonlyArray<Field>, path: string, within: Within): Located["beside"] | undefined => locate(fields, path, within)?.beside

/** Whether the value of another Field hides the one a path names. */
export const isHidden = (fields: ReadonlyArray<Field>, path: string, within: Within): boolean => locate(fields, path, within)?.hidden === true

/**
 * Every place in a Field's value that its schema refuses, as the card shows them from top to bottom: the path
 * of a Field inside a Section or list item, or `path` itself when the value as a whole is what is wrong.
 */
export const problemPaths = (field: Field, value: unknown, path: string, embeds: Embeds, kit: Kit): ReadonlyArray<string> => {
  if (!isEditable(field) || problem(valueSchema(field, embeds, kit), value) === undefined) return []
  const parts =
    field.type === "list"
      ? FieldPath.items(value).map((item) => ({ item, fields: field.fields }))
      : field.type === "sections"
        ? Sections.of(value).map((item) => ({ item, fields: kit[item.type]?.fields ?? [] }))
        : field.type === "richtext"
          ? FieldPath.embeds(value).map((node) => ({ item: { id: node.attrs.id, fields: node.attrs.fields }, fields: embeds[node.attrs.type]?.fields ?? [] }))
          : []
  const inner = parts.flatMap(({ item, fields }) => shown(fields, item.fields).flatMap((sub) => endProblem(sub, fields, item.fields) !== undefined ? [FieldPath.join(path, item.id, sub.name)] : problemPaths(sub, item.fields[sub.name] ?? null, FieldPath.join(path, item.id, sub.name), embeds, kit)))
  return inner.length > 0 ? inner : [path]
}

const formatter = SchemaIssue.makeFormatterStandardSchemaV1()

/** What is wrong with a value, in German, or undefined when the schema accepts it. */
export const problem = (schema: ValueSchema, value: unknown): string | undefined => {
  const result = Schema.decodeUnknownResult(schema)(value)
  return Result.isSuccess(result) ? undefined : (formatter(result.failure.issue).issues[0]?.message ?? "Dieser Wert passt nicht.")
}

export * as Dump from "./Dump.ts"
