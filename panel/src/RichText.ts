import type { JSONContent } from "@tiptap/core"
import * as Schema from "effect/Schema"

// Rich text as the Change set stores it: a ProseMirror document in the canonical form that
// Mcp\Markdown reads and writes. Adjacent text nodes differ in their marks; `marks` is left out when
// empty and ordered bold, italic, link; an empty paragraph or heading has no `content`; an ordered
// list carries `attrs` only when it starts at a number other than 1. TipTap writes link first, its
// Link mark's own attributes and an ordered list's `type`, so the editor's JSON goes through
// `fromEditor` before it is stored. Anything else would show as a change nobody made when an
// Assistant reads the text as Markdown and writes it back.
// A line break inside a paragraph is a "\n" in its text, and a `hardBreak` node in the editor alone.

export const MARKS = ["bold", "italic", "link"] as const
export const NODES = ["paragraph", "heading", "bulletList", "orderedList"] as const

const Mark = Schema.Struct({ type: Schema.String, attrs: Schema.optionalKey(Schema.Record(Schema.String, Schema.Unknown)) })
export interface Mark extends Schema.Schema.Type<typeof Mark> {}

export interface Node {
  readonly type: string
  readonly attrs?: Readonly<Record<string, unknown>>
  readonly content?: ReadonlyArray<Node>
  readonly marks?: ReadonlyArray<Mark>
  readonly text?: string
}

const Node: Schema.Codec<Node> = Schema.Struct({
  type: Schema.String,
  attrs: Schema.optionalKey(Schema.Record(Schema.String, Schema.Unknown)),
  content: Schema.optionalKey(Schema.Array(Schema.suspend(() => Node))),
  marks: Schema.optionalKey(Schema.Array(Mark)),
  text: Schema.optionalKey(Schema.String),
})

export const Doc = Schema.Struct({ type: Schema.Literal("doc"), content: Schema.Array(Node) })
export interface Doc extends Schema.Schema.Type<typeof Doc> {}

const isDoc = Schema.is(Doc)
const decodeDoc = Schema.decodeUnknownSync(Doc)

/** The blocks of a rich text, each with its text and whether it is a heading. */
export const blocks = (value: unknown): ReadonlyArray<{ readonly text: string; readonly isHeading: boolean }> =>
  isDoc(value) ? value.content.map((node) => ({ text: textOf(node), isHeading: node.type === "heading" })) : []

/** What an editor can hold: the nodes, marks and heading levels it knows, and whether it knows Embeds. */
export interface Holds {
  readonly nodes: ReadonlyArray<string>
  readonly marks: ReadonlyArray<string>
  readonly levels: ReadonlyArray<number>
  readonly embeds: boolean
}

const and = <A,>(known: ReadonlyArray<A>, more: A): ReadonlyArray<A> => (known.includes(more) ? known : [...known, more])
/** Only what a Field names. An editor holds text, list items and line breaks anyway. */
const andOf = (all: ReadonlyArray<string>, known: ReadonlyArray<string>, more: string) => (all.includes(more) ? and(known, more) : known)

const holding = (holds: Holds, node: Node): Holds => {
  const level = node.attrs?.["level"]
  const own: Holds = {
    nodes: andOf(NODES, holds.nodes, node.type),
    marks: (node.marks ?? []).reduce((marks, mark) => andOf(MARKS, marks, mark.type), holds.marks),
    levels: node.type === "heading" && typeof level === "number" ? and(holds.levels, level) : holds.levels,
    embeds: holds.embeds || node.type === "embed",
  }
  return (node.content ?? []).reduce(holding, own)
}

/** `holds` with what `value` has besides: an update may have taken a heading or an Embed off the Field while the text still has one. */
export const holdingAlso = (holds: Holds, value: unknown): Holds => (isDoc(value) ? value.content.reduce(holding, holds) : holds)

const characters = (node: Node): number => (node.text === undefined ? (node.content ?? []).reduce((sum, child) => sum + characters(child), 0) : [...node.text].length)

/** The number of characters of a rich text value's text, in code points like the server's mb_strlen. */
export const length = (value: unknown): number => (isDoc(value) ? value.content.reduce((sum, node) => sum + characters(node), 0) : 0)

const textOf = (node: Node): string => node.text ?? (node.content ?? []).map(textOf).join(node.type === "paragraph" || node.type === "heading" ? "" : "\n")

/** A rich text value's text alone, each paragraph on its own line, for reading beside another. */
export const plain = (value: unknown): string => (isDoc(value) ? value.content.map(textOf).filter((line) => line !== "").join("\n") : "")

const rank = (mark: Mark): number => MARKS.findIndex((name) => name === mark.type)

const canonicalMark = (mark: Mark): Mark => (mark.type === "link" ? { type: "link", attrs: { href: mark.attrs?.["href"] } } : { type: mark.type })

const canonicalAttrs = (node: Node): Readonly<Record<string, unknown>> | undefined => {
  switch (node.type) {
    case "heading":
      return { level: node.attrs?.["level"] }
    case "orderedList": {
      const start = node.attrs?.["start"] ?? 1
      return start === 1 ? undefined : { start }
    }
    case "embed":
      return { id: node.attrs?.["id"], type: node.attrs?.["type"], fields: node.attrs?.["fields"] }
    default:
      return undefined
  }
}

const BREAK = "hardBreak"

const canonical = (node: Node): Node => {
  const attrs = canonicalAttrs(node)
  const marks = [...(node.marks ?? [])].sort((a, b) => rank(a) - rank(b)).map(canonicalMark)
  const text = node.type === BREAK ? "\n" : node.text
  return {
    type: node.type === BREAK ? "text" : node.type,
    ...(attrs === undefined ? {} : { attrs }),
    ...(node.content === undefined || node.content.length === 0 ? {} : { content: node.content.map(canonical).reduce(joined, []) }),
    ...(marks.length === 0 ? {} : { marks }),
    ...(text === undefined ? {} : { text }),
  }
}

/** Adds a node, or its text to the text before it when both have the same marks. */
const joined = (nodes: ReadonlyArray<Node>, node: Node): ReadonlyArray<Node> => {
  const last = nodes.at(-1)
  return last?.text !== undefined && node.text !== undefined && JSON.stringify(last.marks) === JSON.stringify(node.marks) ? [...nodes.slice(0, -1), { ...last, text: last.text + node.text }] : [...nodes, node]
}

/** The value to store for what the editor holds: an editor with nothing in it stores null, as every emptied input does. */
export const fromEditor = (json: JSONContent): Doc | null => {
  const content = decodeDoc(json).content.map(canonical)
  return content.length === 1 && content[0]?.type === "paragraph" && content[0].content === undefined ? null : { type: "doc", content }
}

/** A text with line breaks as the editor holds it: each line a text, with a break between two. */
const lines = (node: Node): ReadonlyArray<Node> => {
  if (node.text?.includes("\n") !== true) return [node]
  const { text, ...rest } = node
  return text.split(/(\n)/).filter((part) => part !== "").map((part) => (part === "\n" ? { ...rest, type: BREAK } : { ...rest, text: part }))
}

// TipTap's JSON is mutable, so the stored value is copied into it.
const toJSON = (node: Node): JSONContent => ({
  type: node.type,
  ...(node.attrs === undefined ? {} : { attrs: { ...node.attrs } }),
  ...(node.content === undefined ? {} : { content: node.content.flatMap(lines).map(toJSON) }),
  ...(node.marks === undefined ? {} : { marks: node.marks.map((mark) => ({ type: mark.type, ...(mark.attrs === undefined ? {} : { attrs: { ...mark.attrs } }) })) }),
  ...(node.text === undefined ? {} : { text: node.text }),
})

/** What the editor shows for a stored value; null shows as one empty paragraph. */
export const toEditor = (value: unknown): JSONContent =>
  isDoc(value) && value.content.length > 0 ? { type: "doc", content: value.content.map(toJSON) } : { type: "doc", content: [{ type: "paragraph" }] }

/** The allowed heading level nearest to `level`, preferring the larger heading, so a pasted h1 stays a heading. */
export const nearestLevel = (level: number, levels: ReadonlyArray<number>): number | undefined =>
  [...levels].sort((a, b) => Math.abs(a - level) - Math.abs(b - level) || a - b)[0]

/**
 * Pasted HTML with each table row as one paragraph, its cells apart by " · ". Rich text has no
 * tables, and without this ProseMirror runs every cell of a table into one paragraph. A tab would
 * collapse into a space when ProseMirror parses the HTML, and again on the published page.
 */
export const rowsFromTables = (html: string): string => {
  if (!/<table[\s>]/i.test(html)) return html
  const dom = new DOMParser().parseFromString(html, "text/html")
  for (const table of dom.querySelectorAll("table")) {
    const rows = [...table.querySelectorAll("tr")].map((row) => {
      const paragraph = dom.createElement("p")
      paragraph.textContent = [...row.querySelectorAll("td, th")]
        .map((cell) => cell.textContent?.trim() ?? "")
        .filter((text) => text !== "")
        .join(" · ")
      return paragraph
    })
    table.replaceWith(...rows)
  }
  return dom.body.innerHTML
}

export * as RichText from "./RichText.ts"
