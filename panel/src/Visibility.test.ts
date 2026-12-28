import { describe, expect, it } from "vitest"
import type { Api } from "./Api.ts"
import type { Dump } from "./Dump.ts"
import { Visibility } from "./Visibility.ts"

const template = (more: Partial<Dump.Template>): Dump.Template => ({ label: "Seite", fields: [], ...more })
const said = (more: Partial<Dump.Template>) => Visibility.choices(template(more)).map(({ label, says }) => `${label}: ${says}`)
const LINK = "Nur mit Link: Steht nirgends, auch nicht in der Suche. Wer den Link hat, kann sie öffnen und weitergeben."

describe("where visitors find a Page", () => {
  it("says it as it is on a Site with a switch for its menu", () => {
    expect(said({ menuField: { field: "imMenue" } })).toEqual([
      "Im Menü: Übersichten und die Suche zeigen sie auch.",
      "Nicht im Menü: Übersichten und die Suche zeigen sie weiter.",
      LINK,
    ])
    const own = said({ menuField: { field: "imMenue" }, fields: [{ type: "toggle", name: "imMenue", label: "Im Menü", help: "Am Rand der Seite selbst steht sie auch dann." }] })
    expect(own[1]).toBe("Nicht im Menü: Übersichten und die Suche zeigen sie weiter. Am Rand der Seite selbst steht sie auch dann.")
  })
  it("promises nothing about the menu without one, and speaks of the search only where that finds the Page", () => {
    expect(said({})[0]).toBe("Auf der Website: Übersichten und die Suche zeigen sie.")
    expect(said({ search: false })).toEqual(["Auf der Website: Übersichten zeigen sie.", LINK])
  })
  it("marks in the list whatever the menu lacks, and the Page for wrong addresses not at all", () => {
    const page = (more: Partial<Api.PageSummary>): Api.PageSummary => ({ id: "a", path: "a", template: "seite", status: "listed", title: "A", sections: [], urls: {}, translations: {}, ...more })
    expect([page({}), page({ inMenu: true }), page({ inMenu: false }), page({ status: "unlisted" }), page({ status: "draft", inMenu: false }), page({ path: "404", status: "unlisted" })].map(Visibility.mark)).toEqual([undefined, undefined, "Nicht im Menü", "Nur mit Link", "Nicht online", undefined])
  })
})
