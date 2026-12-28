import { expect, test } from "vitest"
import { When } from "./When.ts"

const now = new Date(2026, 11, 28, 15, 0)
const at = (...parts: [number, number, number, number, number]) => When.said(new Date(...parts).toISOString(), now)

test("a moment is said by how far away its day is", () => {
  expect(at(2026, 11, 28, 0, 5)).toBe("heute, 0:05")
  expect(at(2026, 11, 27, 23, 59)).toBe("gestern, 23:59")
  expect(at(2026, 4, 3, 14, 30)).toBe("3. Mai, 14:30")
  expect(at(2025, 11, 27, 9, 0)).toBe("27. Dezember 2025, 9:00")
})
