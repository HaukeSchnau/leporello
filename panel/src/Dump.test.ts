import * as Schema from "effect/Schema"
import { describe, expect, it } from "vitest"
import { Dump } from "./Dump.ts"

// The Termin Template of the fixture Site's dump, trimmed to one Field of each kind the panel meets.
const dump = Schema.decodeUnknownSync(Dump.Shape)({
  format: 1,
  sourceLanguage: "de",
  languages: ["de", "en"],
  templates: {
    termin: {
      label: "Termin",
      fields: [
        { name: "title", type: "text", label: "Titel", required: true, translatable: true, maxLength: 70 },
        { name: "untertitel", type: "text", label: "Untertitel", help: "Steht unter dem Titel.", maxLength: 200, multiline: true },
        { name: "raum", type: "text", label: "Raum" },
        { name: "teaser", type: "richtext", label: "Kurztext", marks: ["bold"], nodes: ["paragraph"] },
      ],
    },
  },
})
const fields = Dump.fieldsSchema(dump.templates.termin!).fields
const problem = (path: string, value: unknown) => Dump.problem(fields[path]!, value)

describe("Dump.fieldsSchema", () => {
  it("accepts what the server accepts", () => {
    expect(problem("title", "Brotbackkurs")).toBeUndefined()
    expect(problem("title", "ä".repeat(70))).toBeUndefined()
    expect(problem("untertitel", "Zwei\nZeilen")).toBeUndefined()
    expect(problem("raum", null)).toBeUndefined()
  })

  it("refuses what the server refuses, in German", () => {
    expect(problem("title", "ä".repeat(71))).toBe("Höchstens 70 Zeichen, jetzt 71.")
    expect(problem("title", null)).toBe("Bitte füll dieses Feld aus.")
    expect(problem("raum", "Zwei\nZeilen")).toBe("Bitte nur eine Zeile.")
    expect(problem("raum", "")).toBeDefined()
    expect(problem("raum", 3)).toBeDefined()
  })

  it("lets Fields the panel doesn't edit yet pass as they are", () => {
    expect(problem("teaser", { type: "doc", content: [] })).toBeUndefined()
    expect(dump.templates.termin?.fields.filter(Dump.isText).map((field) => field.name)).toEqual(["title", "untertitel", "raum"])
  })
})
