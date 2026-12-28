import { RegistryContext, useAtomValue } from "@effect/atom-react"
import * as Predicate from "effect/Predicate"
import * as Schema from "effect/Schema"
import { Fragment, type ReactNode, useContext, useEffect } from "react"
import type { Api } from "./Api.ts"
import { ColourSwatch } from "./ColourInput.tsx"
import { Dump } from "./Dump.ts"
import { FieldPath } from "./FieldPath.ts"
import { Library } from "./Library.ts"
import { RichText } from "./RichText.ts"
import { Sections } from "./Sections.ts"
import type { ValueShape } from "./ValueShape.ts"

// A stored value as a person reads it: rich text as text, a Section or a whole Page Field by Field
// with the Schema's labels, a file with its picture. Whoever accepts a Proposal accepts all of it,
// so nothing a value holds is left out: a link shows where it leads.

/** What a value needs to be read: the Schema, and the names of the Pages it links to. */
export interface Context {
  readonly dump: Dump.Shape
  readonly pages: ReadonlyArray<Api.PageSummary>
}

const isDoc = Schema.is(RichText.Doc)
const REFERENCE = /^((?:pg|md)_[0-9A-HJKMNP-TV-Z]{26})(#.*)?$/

const Leer = () => <span className="wt-none">(leer)</span>

export function Wert(props: { readonly field: Dump.Field | undefined; readonly value: unknown; readonly context: Context }): ReactNode {
  const { field, value, context } = props
  if (value === null || value === undefined || value === "") return <Leer />
  if (isDoc(value)) return <Text doc={value} context={context} />
  switch (field?.type) {
    case "pages":
      if (!Array.isArray(value)) return <Plain value={value} />
      return value.map((id) => {
        const page = context.pages.find((candidate) => candidate.id === id)
        return page?.title ?? page?.path ?? "Seite gelöscht"
      }).join(", ")
    case "list":
      return (
        <ol className="wt-list">
          {FieldPath.items(value).map((item) => (
            <li key={item.id}>
              <Felder fields={field.fields} values={item.fields} context={context} />
            </li>
          ))}
        </ol>
      )
    case "sections":
      return Sections.of(value).map((section) => <Abschnitt key={section.id} section={section} context={context} />)
    case "select":
      if (Array.isArray(value)) return value.map((one) => field.options.find((option) => option.value === one)?.label ?? String(one)).join(", ")
      return field.options.find((option) => option.value === value)?.label ?? <Plain value={value} />
    case "colour": {
      const name = field.options?.find((option) => option.value === value)?.label
      return (
        <span className="wt-colour">
          <ColourSwatch colour={context.dump.colours?.[String(value)] ?? value} /> {name ?? String(value)}
        </span>
      )
    }
    case "date":
      return Predicate.isString(value) ? <Datum value={value} /> : <Plain value={value} />
    case "time":
      return `${String(value)} Uhr`
    case "number":
      return `${typeof value === "number" ? value.toLocaleString("de-DE", { maximumFractionDigits: 20 }) : String(value)}${field.unit === undefined ? "" : ` ${field.unit}`}`
    case "link":
      return Predicate.isString(value) ? <Ziel href={value} context={context} /> : <Plain value={value} />
    case "custom":
      return <Plain value={value} shape={field.shape} />
    default:
      if (Predicate.isString(value) && REFERENCE.test(value)) return <Ziel href={value} context={context} />
      return <Plain value={value} />
  }
}

/** The Fields of a Section, a list item, an Embed or a new Page that hold something, each under its label. */
export function Felder(props: { readonly fields: ReadonlyArray<Dump.Field>; readonly values: Readonly<Record<string, unknown>>; readonly context: Context }) {
  const filled = Object.entries(props.values).filter(([, value]) => value !== null)
  if (filled.length === 0) return <Leer />
  return (
    <dl className="wt-fields">
      {filled.map(([name, value]) => {
        const field = props.fields.find((candidate) => candidate.name === name)
        return (
          <Fragment key={name}>
            <dt>{field?.label ?? name}</dt>
            <dd>
              <Wert field={field} value={value} context={props.context} />
            </dd>
          </Fragment>
        )
      })}
    </dl>
  )
}

/** A whole Section: its type, Variant and Tone, then its Fields. */
export function Abschnitt(props: { readonly section: Sections.Section; readonly context: Context }) {
  const { section, context } = props
  const type = context.dump.sectionTypes[section.type]
  const look = [section.variant === null ? null : (type?.variants[section.variant] ?? section.variant), section.tone === null || type?.tones.length === 0 ? null : (context.dump.tones[section.tone]?.label ?? section.tone)]
  return (
    <div className="wt-part">
      <p className="wt-part-h">
        {type?.label ?? section.type} <small>{look.filter(Predicate.isNotNull).join(", ")}</small>
      </p>
      <Felder fields={type?.fields ?? []} values={section.fields} context={context} />
    </div>
  )
}

function Text(props: { readonly doc: RichText.Doc; readonly context: Context }) {
  return <div className="wt-text">{props.doc.content.map((node, i) => <Block key={i} node={node} context={props.context} />)}</div>
}

function Block({ node, context }: { readonly node: RichText.Node; readonly context: Context }): ReactNode {
  const inner = (node.content ?? []).map((child, i) => <Block key={i} node={child} context={context} />)
  switch (node.type) {
    case "text":
      return <Inline node={node} context={context} />
    case "heading":
      // Not a heading of the panel's own outline; its size and weight say what it is.
      return (
        <p className="wt-h" data-level={String(node.attrs?.["level"] ?? "")}>
          {inner}
        </p>
      )
    case "bulletList":
      return <ul>{inner}</ul>
    case "orderedList":
      return <ol start={typeof node.attrs?.["start"] === "number" ? node.attrs["start"] : 1}>{inner}</ol>
    case "listItem":
      return <li>{inner}</li>
    case "embed": {
      if (!FieldPath.isEmbedNode(node)) return <Plain value={node.attrs} />
      const embed = context.dump.embeds[node.attrs.type]
      return (
        <div className="wt-part">
          <p className="wt-part-h">{embed?.label ?? node.attrs.type}</p>
          <Felder fields={embed?.fields ?? []} values={node.attrs.fields} context={context} />
        </div>
      )
    }
    default:
      return <p>{inner}</p>
  }
}

function Inline({ node, context }: { readonly node: RichText.Node; readonly context: Context }): ReactNode {
  return (node.marks ?? []).reduceRight<ReactNode>((text, mark) => {
    switch (mark.type) {
      case "bold":
        return <strong>{text}</strong>
      case "italic":
        return <em>{text}</em>
      case "link":
        return (
          <>
            <span className="wt-link">{text}</span> <small>(<Ziel href={String(mark.attrs?.["href"] ?? "")} context={context} />)</small>
          </>
        )
      default:
        return text
    }
  }, node.text ?? "")
}

/** Where a link leads or which file a Field shows: a Page or file by its name, anything else as its address. */
function Ziel({ href, context }: { readonly href: string; readonly context: Context }) {
  const registry = useContext(RegistryContext)
  const library = useAtomValue(Library.libraryAtom)
  const [, id, fragment = ""] = REFERENCE.exec(href) ?? []
  const isMedia = id?.startsWith("md_") === true
  useEffect(() => {
    if (isMedia) Library.load(registry)
  }, [registry, isMedia])
  if (id === undefined) return <span className="wt-href">{href}</span>
  if (!isMedia) {
    const page = context.pages.find((candidate) => candidate.id === id)
    return (
      <span>
        Seite „{page?.title ?? page?.path ?? id}“{fragment}
      </span>
    )
  }
  const file = library.kind === "loaded" ? library.files.find((candidate) => candidate.id === id) : undefined
  return (
    <span className="wt-file">
      {file?.thumbnail != null && file.type.startsWith("image/") && <img className="img-thumb" src={file.thumbnail} alt={file.alt ?? ""} />}
      <span>{file?.title ?? file?.alt ?? id}</span>
    </span>
  )
}

const day = new Intl.DateTimeFormat("de-DE", { dateStyle: "full", timeZone: "UTC" })

/** A date Field's value, which is a local time without a zone, so it is never converted. */
function Datum({ value }: { readonly value: string }) {
  const [date = "", time] = value.split("T")
  const at = new Date(`${date}T00:00:00Z`)
  if (Number.isNaN(at.getTime())) return value
  return `${day.format(at)}${time === undefined ? "" : `, ${time} Uhr`}`
}

/** A value of no Field type the panel knows better: text as it is, and a custom type's parts under their names. */
function Plain({ value, shape }: { readonly value: unknown; readonly shape?: ValueShape.Node | undefined }): ReactNode {
  if (value === null || value === "") return <Leer />
  if (typeof value === "boolean") return value ? "Ja" : "Nein"
  if (Array.isArray(value)) {
    return (
      <ul>
        {value.map((item, i) => (
          <li key={i}>
            <Plain value={item} shape={shape?.type === "array" ? shape.items : undefined} />
          </li>
        ))}
      </ul>
    )
  }
  if (!Predicate.isObject(value)) return <span className="wt-plain">{String(value)}</span>
  return (
    <dl className="wt-fields">
      {Object.entries(value).map(([name, inner]) => {
        const part = shape?.type === "object" ? shape.properties?.[name] : undefined
        return (
          <Fragment key={name}>
            <dt>{part?.title ?? name}</dt>
            <dd>
              <Plain value={inner} shape={part} />
            </dd>
          </Fragment>
        )
      })}
    </dl>
  )
}
