import { expect, test } from "vitest"
import { Showing } from "./Showing.ts"

const NOW = Date.parse("2026-12-28T20:00:00Z")
const link = (id: string, expiresAt: string, url: string | null = `https://example.org/${id}`) => ({ id, createdAt: "2026-12-28T20:00:00Z", expiresAt, url })

test("the link someone was sent is handed out again, but not one that is about to end or whose address nobody kept", () => {
  const sent = link("sent", "2027-01-02T09:00:00Z")
  expect(Showing.reusable([sent, link("ends", "2026-12-30T09:00:00Z"), link("old", "2027-01-04T09:00:00Z", null)], NOW)).toBe(sent)
  expect(Showing.reusable([link("ends", "2026-12-30T09:00:00Z")], NOW)).toBeUndefined()
})

test("the day it says is one on which the link works all day", () => {
  expect(Showing.lastDay(link("a", "2027-01-04T07:30:00Z"))).toBe("3. Januar")
})
