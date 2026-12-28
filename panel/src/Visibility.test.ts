import { describe, expect, it } from "vitest"
import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Visibility } from "./Visibility.ts"

const template = (more: Partial<Dump.Template>): Dump.Template => ({ label: "Seite", fields: [], ...more })
const said = (more: Partial<Dump.Template>) => Visibility.choices(template(more)).map(({ label, says }) => `${label}: ${says}`)
const END = "Den Link gibst du weiter. Geheim ist sie nicht."

describe("where visitors find a Page", () => {
  it("says it as it is on a Site with a switch for its menu", () => {
    expect(said({ menuField: { field: "imMenue" } })).toEqual([
      "Im Menü: Übersichten und die Suche zeigen sie auch.",
      "Nicht im Menü: Übersichten und die Suche zeigen sie weiter.",
      `Nur mit Link: Menü, Übersichten und die Suche lassen sie weg. ${END}`,
    ])
  })
  it("promises nothing about the menu without one, and speaks of the search only where that finds the Page", () => {
    expect(said({})[0]).toBe("Auf der Website: Übersichten und die Suche zeigen sie.")
    expect(said({ search: false })).toEqual(["Auf der Website: Übersichten zeigen sie.", `Nur mit Link: Menü und Übersichten lassen sie weg. ${END}`])
    expect(said({ search: "unlisted" })[1]).toBe(`Nur mit Link: Menü und Übersichten lassen sie weg, die Suche findet sie. ${END}`)
  })
  it("marks in the list whatever the menu lacks, and the Page for wrong addresses not at all", () => {
    const page = (more: Partial<Api.PageSummary>): Api.PageSummary => ({ id: "a", path: "a", template: "seite", status: "listed", title: "A", sections: [], urls: {}, translations: {}, ...more })
    expect([page({}), page({ inMenu: true }), page({ inMenu: false }), page({ status: "unlisted" }), page({ status: "draft", inMenu: false }), page({ path: "404", status: "unlisted" })].map(Visibility.mark)).toEqual([undefined, undefined, "Nicht im Menü", "Nur mit Link", "Nicht online", undefined])
  })
})
