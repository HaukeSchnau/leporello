import { mkdir } from "node:fs/promises"
import { join } from "node:path"
import type { Site } from "./site.ts"

// The starter Site with about 300 Pages more: news by date, classes with numbers in their names, and a
// folder without a Page of its own.

const id = (kind: string, number: number) => `pg_01JFQ9${kind}${String(number).padStart(20 - kind.length, "0")}`

export const NEWS = 200
/** The day of the n-th article, one a week back from 27 December 2026. */
export const dayOf = (number: number) => new Date(Date.UTC(2026, 11, 27 - 7 * number)).toISOString().slice(0, 10)

export const CLASS_7B = id("KD", 72)

export const makeLarge = async (site: Site) => {
  const page = async (path: string, name: string, template: string, title: string, fields: Readonly<Record<string, unknown>> = {}) => {
    await mkdir(join(site.root, "content", path), { recursive: true })
    await site.write(`content/${path}/page.json`, JSON.stringify({ format: 2, id: name, template, status: "listed", fields: { title, ...fields } }))
  }
  await page("schule", id("SCHV", 0), "seite", "Schule")
  await page("schule/jahrgaenge", id("JAHR", 0), "seite", "Jahrgänge")
  for (let year = 5; year <= 13; year++) {
    await page(`schule/jahrgaenge/jahrgang-${year}`, id("JG", year), "seite", `Jahrgang ${year}`)
    for (let group = 1; group <= 6; group++) await page(`schule/jahrgaenge/jahrgang-${year}/klasse-${year}${"abcdef"[group - 1]}`, id("KD", year * 10 + group), "seite", `Klasse ${year}${"abcdef"[group - 1]}`)
  }
  for (let number = 0; number < NEWS; number++) await page(`aktuelles/meldung-${number}`, id("NEWS", number), "neuigkeit", `Meldung ${number}`, { datum: dayOf(number) })
  for (let number = 1; number <= 30; number++) await page(`publikationen/heft-${number}`, id("HEFT", number), "seite", `Heft ${number}`)
}
