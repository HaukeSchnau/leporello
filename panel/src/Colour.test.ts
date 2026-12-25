import { describe, expect, it } from "vitest"
import { parseColour } from "./Colour.ts"

describe("parseColour", () => {
  it("reads a colour as people paste it", () => {
    for (const text of ["#3a7bd5", "3A7BD5", "  #3A7bd5 "]) expect(parseColour(text)).toBe("#3a7bd5")
    expect(parseColour("#fa0")).toBe("#ffaa00")
  })

  it("keeps what is no colour, so its problem shows, and reads nothing as none", () => {
    for (const text of ["#12", "blau", "#12345678"]) expect(parseColour(text)).toBe(text)
    expect(parseColour(" ")).toBeNull()
  })
})
