import { describe, expect, it } from "vitest"
import type { Api } from "./Api.ts"
import { Newer } from "./Newer.ts"

const PDF = "application/pdf"
const file = (title: string, more: Partial<Api.MediaFile> = {}): Api.MediaFile => ({
  id: `md_${title}`,
  type: PDF,
  url: null,
  thumbnail: null,
  title,
  alt: null,
  record: { id: `md_${title}`, file: { name: "0123456789abcdef.pdf", type: PDF, size: 1 }, fields: {} } as unknown as Api.MediaFile["record"],
  uses: [{ page: "pg_1", path: "downloads", title: "Downloads" }],
  ...more,
})

const LIBRARY = [
  file("Preisliste der Backstube"),
  file("Anmeldeformular Brotverein / Freundeskreis"),
  file("Kursplan, Gruppe 5"),
  file("Kursplan, Gruppe 6"),
  file("Bücherliste 2026-27, Gruppe 5"),
  file("Rundbrief zu den Herbstferien"),
  file("Rundbrief zum Jahreswechsel"),
  file("Hausordnung der Backstube"),
]

const older = (name: string, files = LIBRARY, type = PDF) => Newer.olderOf({ name, type }, files)?.title ?? null

describe("Newer.olderOf", () => {
  it.each([
    ["Preisliste_Backstube_2027.pdf", "Preisliste der Backstube"],
    ["preisliste-backstube-final-v2.pdf", "Preisliste der Backstube"],
    ["PreislisteBackstube 01.02.2027 (1).pdf", "Preisliste der Backstube"],
    ["Anmeldung_Brotverein_2027.pdf", "Anmeldeformular Brotverein / Freundeskreis"],
    ["Hausordnung neu.pdf", "Hausordnung der Backstube"],
    ["Buecherliste_Gruppe5_2027-28.pdf", "Bücherliste 2026-27, Gruppe 5"],
    ["Kursplan Gruppe 6 2027.pdf", "Kursplan, Gruppe 6"],
  ])("knows %s by its name without its year, its version and how it is written", (name, title) => expect(older(name)).toBe(title))

  it.each(["Kursplan Gruppe 7.pdf", "Kursplan 2027.pdf", "Rundbrief zu den Osterferien.pdf", "Rundbrief.pdf", "Scan_0001.pdf", "2027.pdf", "Speiseplan.pdf"])("asks nothing about %s, which is new or may be several", (name) => expect(older(name)).toBeNull())

  it("asks only about a file of the same kind that stands on a Page and is the person's to change", () => {
    expect(older("Preisliste 2027.pdf", [file("Preisliste", { uses: [] })])).toBeNull()
    expect(older("Preisliste 2027.pdf", [file("Preisliste", { readOnly: true })])).toBeNull()
    expect(older("Preisliste 2027.mp3", [file("Preisliste")], "audio/mpeg")).toBeNull()
    expect(older("Preisliste 2027.jpg", [file("Preisliste")], "image/jpeg")).toBeNull()
  })
})
