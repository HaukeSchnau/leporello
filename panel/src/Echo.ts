import * as Schema from "effect/Schema"
import { Canvas } from "./Canvas.ts"

// What someone types in the form, shown on the page at once, ahead of the render that follows the save. Only an
// element that shows the value and nothing else can take it; what a template makes of it waits for the render.

const Attrs = Schema.optionalKey(Schema.Record(Schema.String, Schema.Unknown))
const Mark = Schema.Struct({ type: Schema.String, attrs: Attrs })
interface Node {
  readonly type: string
  readonly text?: string
  readonly attrs?: Readonly<Record<string, unknown>>
  readonly marks?: ReadonlyArray<typeof Mark.Type>
  readonly content?: ReadonlyArray<Node>
}
const Node = Schema.Struct({
  type: Schema.String,
  text: Schema.optionalKey(Schema.String),
  attrs: Attrs,
  marks: Schema.optionalKey(Schema.Array(Mark)),
  content: Schema.optionalKey(Schema.Array(Schema.suspend((): Schema.Codec<Node> => Node))),
})
const isNode = Schema.is(Node)

const BLOCKS: Readonly<Record<string, string>> = { paragraph: "p", bulletList: "ul", orderedList: "ol", listItem: "li" }
const MARKS: Readonly<Record<string, string>> = { bold: "strong", italic: "em", link: "a" }

/** The node as src/Render/RichText.php prints it, but for a heading's anchor and a link's address. */
const drawn = (page: Document, node: Node, embeds: ReadonlyMap<string, ReadonlyArray<globalThis.Node>>): ReadonlyArray<globalThis.Node> => {
  if (node.type === "text") {
    const lines = (node.text ?? "").split("\n").flatMap((line, at) => (at === 0 ? [line] : [page.createElement("br"), line]))
    const names = ["link", "italic", "bold"].filter((name) => node.marks?.some((mark) => mark.type === name) === true)
    return names.reduceRight<ReadonlyArray<globalThis.Node | string>>((inner, name) => {
      const element = page.createElement(MARKS[name] ?? "span")
      if (name === "link") element.setAttribute("href", "")
      element.append(...inner)
      return [element]
    }, lines).map((part) => (typeof part === "string" ? page.createTextNode(part) : part))
  }
  if (node.type === "embed") {
    const id = String(node.attrs?.["id"])
    return [page.createComment(`leporello:${id}`), ...(embeds.get(id) ?? []), page.createComment(`/leporello:${id}`)]
  }
  const element = page.createElement(node.type === "heading" ? `h${Number(node.attrs?.["level"]) || 2}` : (BLOCKS[node.type] ?? "div"))
  element.append(...(node.content ?? []).flatMap((inner) => drawn(page, inner, embeds)))
  return [element]
}

/** Shows `value` in the elements that show the Field at `path`. */
export const echo = (page: Document, path: string, value: unknown) => {
  for (const element of Canvas.fieldElements(page, path)) {
    if (typeof value === "string") {
      if (element.childElementCount === 0 && element.textContent !== value) element.textContent = value
    } else if (isNode(value) && value.type === "doc") {
      const next = (value.content ?? []).flatMap((node) => drawn(page, node, Canvas.embedsIn(element)))
      const words = next.map((node) => node.textContent).join("\n")
      // The render has what this lacks, so it stays while it says the same.
      if (words !== [...element.childNodes].filter((node) => node.nodeType === 1 || node.nodeType === 8).map((node) => node.textContent).join("\n")) element.replaceChildren(...next)
    }
  }
}
