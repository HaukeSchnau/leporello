import { describe, expect, it } from "vitest"
import { Draft } from "./Draft.ts"

const fresh = () => Draft.make({ fields: ["title", "raum"], live: { title: "Brotbackkurs", raum: null }, changeSet: null })
const valid = () => true

describe("Draft", () => {
  it("counts Field changes, not edits, and steps back through them", () => {
    let draft = fresh()
    draft = Draft.settle(Draft.edit(draft, "title", "Brotbackkurs am"))
    draft = Draft.settle(Draft.edit(draft, "title", "Brotbackkurs am Hafen"))
    draft = Draft.settle(Draft.edit(draft, "raum", "Backstube"))
    expect(Draft.count(draft)).toBe(2)

    draft = Draft.undo(draft)
    expect(draft.values).toEqual({ title: "Brotbackkurs am Hafen", raum: null })
    expect(Draft.count(draft)).toBe(1)
    draft = Draft.undo(draft)
    expect(draft.values.title).toBe("Brotbackkurs am")
    draft = Draft.undo(draft)
    expect(draft.values.title).toBe("Brotbackkurs")
    expect(Draft.count(draft)).toBe(0)
    expect(Draft.canUndo(draft)).toBe(false)
  })

  it("keeps typing in one Field as one step until it settles", () => {
    let draft = fresh()
    for (const value of ["B", "Br", "Bro"]) draft = Draft.edit(draft, "raum", value)
    expect(draft.steps).toHaveLength(1)
    expect(Draft.undo(draft).values.raum).toBeNull()
  })

  it("drops a Field typed back to its before out of the count", () => {
    const draft = Draft.edit(Draft.edit(fresh(), "title", "Brot"), "title", "Brotbackkurs")
    expect(Draft.count(draft)).toBe(0)
    expect(Draft.request(draft, valid)).toBeNull()
  })

  it("sends every Field change with the rev it last saw, and nothing once saved", () => {
    const draft = Draft.edit(fresh(), "raum", "Backstube")
    expect(Draft.request(draft, valid)).toEqual({ rev: 0, changes: [{ field: "raum", after: "Backstube" }] })

    const saved = Draft.saved(draft, { rev: 1, changes: [{ field: "raum", before: null, after: "Backstube" }] })
    expect(Draft.request(saved, valid)).toBeNull()
    expect(Draft.request(Draft.undo(saved), valid)).toEqual({ rev: 1, changes: [] })
  })

  it("never sends a value its schema rejects, but keeps the last one the server saved", () => {
    let draft = Draft.edit(fresh(), "title", "Brotbackkurs am Hafen")
    draft = Draft.saved(draft, { rev: 1, changes: [{ field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" }] })
    draft = Draft.edit(Draft.edit(draft, "title", "x".repeat(71)), "raum", "Backstube")
    const isValid = (path: string, value: unknown) => !(path === "title" && value === "x".repeat(71))

    expect(Draft.request(draft, isValid)?.changes).toEqual([
      { field: "title", after: "Brotbackkurs am Hafen" },
      { field: "raum", after: "Backstube" },
    ])
  })

  it("opens a saved set with its values and sends back the changes it doesn't edit", () => {
    const changeSet = {
      rev: 3,
      changes: [
        { field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" },
        { field: "title", lang: "en", before: null, after: { value: "Bread course", source: "Brotbackkurs" } },
      ],
    }
    const draft = Draft.make({ fields: ["title", "raum"], live: { title: "Brotbackkurs", raum: null }, changeSet })

    expect(draft.values.title).toBe("Brotbackkurs am Hafen")
    expect(Draft.count(draft)).toBe(2)
    expect(Draft.request(Draft.undo(Draft.edit(draft, "raum", "x")), valid)).toBeNull()
    expect(Draft.request(Draft.edit(draft, "raum", "Backstube"), valid)).toEqual({
      rev: 3,
      changes: [
        { field: "title", after: "Brotbackkurs am Hafen" },
        { field: "raum", after: "Backstube" },
        { field: "title", lang: "en", after: { value: "Bread course", source: "Brotbackkurs" } },
      ],
    })
  })
})
