import { expect, test } from "vitest"
import * as RichText from "./RichText.ts"

const FIELD: RichText.Holds = { nodes: ["paragraph"], marks: ["bold"], levels: [], embeds: true }
const text = (value: string, ...marks: ReadonlyArray<string>) => ({ type: "text", text: value, ...(marks.length > 0 ? { marks: marks.map((type) => ({ type })) } : {}) })
const doc = (...content: ReadonlyArray<unknown>) => ({ type: "doc", content })

test("an editor holds what the text has besides what its Field takes", () => {
  const value = doc(
    { type: "heading", attrs: { level: 4 }, content: [text("Alt", "italic")] },
    { type: "bulletList", content: [{ type: "listItem", content: [{ type: "paragraph", content: [text("Brot")] }] }] },
    { type: "embed", attrs: { id: "em_01JFQA0H1NWE1S000000000000", type: "hinweis", fields: {} } },
  )

  expect(RichText.holdingAlso({ ...FIELD, embeds: false }, value)).toEqual({ nodes: ["paragraph", "heading", "bulletList"], marks: ["bold", "italic"], levels: [4], embeds: true })
})

test("writing what the Field takes changes nothing, so the editor and its open dialog stay", () => {
  const value = doc({ type: "paragraph", content: [text("Neu", "bold")] }, { type: "embed", attrs: { id: "em_01JFQA0H1NWE1S000000000000", type: "hinweis", fields: {} } })

  expect(RichText.holdingAlso(FIELD, value)).toEqual(FIELD)
})

test("a value that is no rich text asks for nothing more", () => {
  expect(RichText.holdingAlso(FIELD, "nur Text")).toEqual(FIELD)
  expect(RichText.holdingAlso(FIELD, null)).toEqual(FIELD)
})
