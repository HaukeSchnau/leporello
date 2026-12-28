import { expect, test } from "vitest"
import * as Words from "./Words.ts"

const SAETZE = "Zeit für jedes Kind\nRaum für kritische Fragen, auch im Unterricht\nLernen mit Kopf"
const texts = Words.make([
  { path: "saetze", text: SAETZE },
  { path: "titel", text: "Haus – Hof" },
  { path: "$site/ort", text: "12345 Musterstadt" },
  { path: "name", text: "Termine" },
  { path: "gruppen", text: "Eltern, Jahrgang 5" },
  { path: "pg_A/start", text: "28" },
  { path: "pg_B/start", text: "28" },
  { path: "pg_A/text", text: "Der sechste Jahrgang hat im Herbst einen Garten angelegt. Kontakt gibt es im Büro." },
])
const paths = (shown: string, offset = 0) => (texts.of(shown, offset)?.origins ?? []).map(({ path }) => path)

test("a line of a text leads to it, whatever the template puts around it", () => {
  expect(paths("… Raum für kritische Fragen, auch im Unterricht")).toEqual(["saetze"])
  expect(paths("Lernen mit Kopf →")).toEqual(["saetze"])
})

test("spaces that don't break and capitals change nothing", () => {
  expect(paths("HAUS\u00a0– HOF\n")).toEqual(["titel"])
})

test("of several texts in one line the clicked one counts", () => {
  const shown = "Haus – Hof, 12345 Musterstadt"
  expect(paths(shown, 3)).toEqual(["titel"])
  expect(paths(shown, 20)).toEqual(["$site/ort"])
})

test("a text cut short leads to the whole one, also before other words", () => {
  expect(paths("Der sechste Jahrgang hat im Herbst …")).toEqual(["pg_A/text"])
  expect(paths("Der sechste Jahrgang hat im Herbst weiterlesen", 5)).toEqual(["pg_A/text"])
})

test("texts that are the same all count", () => {
  expect(paths("28")).toEqual(["pg_A/start", "pg_B/start"])
})

test("a word of the template is no part of a sentence that holds it too", () => {
  expect(paths("Kontakt")).toEqual([])
  expect(paths("Alle Termine →")).toEqual([])
  expect(paths("Termine abonnieren")).toEqual([])
  expect(paths("→")).toEqual([])
})

test("a text between commas or behind a colon stands out from the template's words", () => {
  expect(paths("Mehr: Termine", 8)).toEqual(["name"])
})

test("one word out of an enumeration is only a guess", () => {
  expect(texts.of("Eltern", 0)?.fit).toBe("maybe")
  expect(texts.of("Termine", 0)?.fit).toBe("whole")
})

test("the cursor lands where the click was", () => {
  const shown = "… Raum für kritische Fragen, auch im Unterricht"
  expect(SAETZE.slice(Words.placeIn(SAETZE, shown, shown.indexOf("itische")))).toMatch(/^itische Fragen/)
  // "für" stands in the line before as well.
  expect(SAETZE.slice(Words.placeIn(SAETZE, shown, shown.indexOf("für")))).toMatch(/^für kritische/)
  expect(Words.placeIn("ganz anders", "Kontakt", 3)).toBe("ganz anders".length)
})
