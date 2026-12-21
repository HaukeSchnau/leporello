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

  it("redoes what undo took back, until the next edit", () => {
    let draft = Draft.settle(Draft.edit(fresh(), "title", "Brotbackkurs am Hafen"))
    draft = Draft.settle(Draft.edit(draft, "raum", "Hafenspeicher"))
    draft = Draft.undo(Draft.undo(draft))
    expect(draft.values).toEqual({ title: "Brotbackkurs", raum: null })

    draft = Draft.redo(draft)
    expect(draft.values).toEqual({ title: "Brotbackkurs am Hafen", raum: null })
    expect(Draft.canRedo(draft)).toBe(true)
    draft = Draft.redo(draft)
    expect(draft.values.raum).toBe("Hafenspeicher")
    expect(Draft.canRedo(draft)).toBe(false)

    const edited = Draft.edit(Draft.undo(draft), "raum", "Keller")
    expect(Draft.canRedo(edited)).toBe(false)
  })

  it("rebases a resolved Field onto the live value, and keeping theirs drops it out", () => {
    const draft = Draft.settle(Draft.edit(Draft.settle(Draft.edit(fresh(), "title", "Brotbackkurs am Hafen")), "raum", "Hafenspeicher"))

    const mine = Draft.resolved(draft, [{ field: "title", keep: "mine", now: "Brotbackkurs (ausgebucht)" }])
    expect(mine.before.title).toBe("Brotbackkurs (ausgebucht)")
    expect(mine.values.title).toBe("Brotbackkurs am Hafen")
    expect(mine.steps.map((step) => step.field)).toEqual(["raum"])

    const theirs = Draft.resolved(draft, [{ field: "title", keep: "theirs", now: "Brotbackkurs (ausgebucht)" }])
    expect(theirs.values.title).toBe("Brotbackkurs (ausgebucht)")
    expect(Draft.count(theirs)).toBe(1)
  })

  it("keeps what the server doesn't hold yet, and restores it as undo steps", () => {
    let draft = Draft.edit(fresh(), "title", "Brotbackkurs am Hafen")
    draft = Draft.saved(draft, { rev: 1, changes: [{ field: "title", before: "Brotbackkurs", after: "Brotbackkurs am Hafen" }] })
    expect(Draft.unsaved(draft)).toEqual({})
    draft = Draft.edit(draft, "raum", "Hafenspeicher")
    expect(Draft.unsaved(draft)).toEqual({ raum: "Hafenspeicher" })

    const reopened = Draft.restored(Draft.make({ fields: ["title", "raum"], live: { title: "Brotbackkurs", raum: null }, changeSet: null }), { raum: "Hafenspeicher", gone: 1 })
    expect(reopened.values).toEqual({ title: "Brotbackkurs", raum: "Hafenspeicher" })
    expect(Draft.undo(reopened).values.raum).toBeNull()
  })
})
