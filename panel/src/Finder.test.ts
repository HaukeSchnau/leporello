import { describe, expect, it } from "vitest"
import type { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { Finder } from "./Finder.ts"

const TODAY = "2026-12-28"
const NEWS: Areas.Area = { name: "nachricht", label: "Nachrichten", start: "Neue Nachricht", icon: "news", looksAhead: false, options: new Map([["sek1", "Sek I"]]) }
const EVENTS: Areas.Area = { name: "termin", label: "Termine", start: "Neuer Termin", icon: "calendar", looksAhead: true, options: new Map() }

const page = (id: string, path: string, template: string, title: string, more: Partial<Api.PageSummary> = {}): Api.PageSummary => ({ id, path, template, status: "listed", title, sections: [], urls: {}, translations: {}, ...more })

const PAGES = [
  page("home", "home", "home", "Schule am Deich"),
  page("lernen", "lernen", "seite", "Lernen"),
  page("oberstufe", "lernen/oberstufe", "seite", "Oberstufe"),
  page("alt", "aktuelles/alt", "nachricht", "Oberstufe besucht die Messe", { date: "2023-05-04" }),
  page("bericht", "aktuelles/bericht", "nachricht", "Schnuppertag war gut besucht", { date: "2025-03-12" }),
  page("schnuppertag", "termine/schnuppertag", "termin", "Schnuppertag und Führung", { date: "2027-03-12", entry: { until: "2027-03-12" } }),
  page("vorbei", "termine/vorbei", "termin", "Tag der offenen Tür", { date: "2023-10-24T10:00", entry: { until: "2023-10-24" } }),
]

const SITE = Finder.siteEntries(
  "Kontakt und Fußzeile",
  [
    { name: "slogan", label: "Slogan", type: "text" },
    { name: "kontakte", label: "Telefonnummern", type: "list", fields: [{ name: "ort", label: "Ort", type: "select", options: [{ value: "nord", label: "Standort Nord" }] }, { name: "name", label: "Name", type: "text" }, { name: "telefon", label: "Telefon", type: "tel" }] },
    { name: "impressum", label: "Impressum", type: "link" },
  ],
  { slogan: "Wir nehmen uns Zeit", kontakte: [{ id: "it_1", fields: { ort: "nord", name: "Sekretariat", telefon: "+49 4298 / 12 34-0" } }], impressum: "pg_01JFQ9BR0T0000000000000000" },
)

const all = Finder.prepare([...Finder.pageEntries([NEWS, EVENTS], PAGES, TODAY), ...SITE])
const find = (query: string) => Finder.find(all, query, new Set()).map(({ label, hits }) => [label, ...hits.map((hit) => hit.key)])

describe("the one search", () => {
  it("puts the Page with that very title before what only mentions it", () => {
    expect(find("oberstufe")).toEqual([["Seiten", "oberstufe"], ["Nachrichten", "alt"]])
  })
  it("puts an event to come before old news about the last one", () => {
    expect(find("Schnuppertag")).toEqual([["Termine", "schnuppertag"], ["Nachrichten", "bericht"]])
  })
  it("finds an entry by its year beside a word of its title", () => {
    expect(find("tür 2023")).toEqual([["Termine", "vorbei"]])
    expect(find("2023")).toEqual([["Nachrichten", "alt"], ["Termine", "vorbei"]])
  })
  it("takes a word as the start of one before it looks inside others", () => {
    const some = Finder.prepare(Finder.pageEntries([NEWS], [page("abitur", "a", "nachricht", "Unser Abitur 2024", { date: "2024-06-01" }), page("tuer", "b", "nachricht", "Tag der offenen Tür", { date: "2024-05-01" })], TODAY))
    expect(Finder.find(some, "tür 2024", new Set())[0]?.hits.map((hit) => hit.key)).toEqual(["tuer", "abitur"])
  })
  it("finds the home Page by what people call it", () => {
    expect(find("Startseite")).toEqual([["Seiten", "home"]])
  })
  it.each(["04298 1234", "4298/12340", "+49 4298 12 34", "0049429812"])("finds a phone number however it is typed: %s", (typed) => {
    expect(find(typed)).toEqual([["Kontakt und Fußzeile", "site kontakte/it_1/ort"]])
  })
  it("shows what a Site Field holds and where, and never an ID", () => {
    expect(SITE.map(({ title, where, field }) => [title, where, field])).toEqual([
      ["Wir nehmen uns Zeit", "Kontakt und Fußzeile › Slogan", "slogan"],
      ["Standort Nord · Sekretariat · +49 4298 / 12 34-0", "Kontakt und Fußzeile › Telefonnummern", "kontakte/it_1/ort"],
    ])
  })
  it("shows the first few of a group and all of one the person opened", () => {
    const many = Finder.prepare(Finder.pageEntries([NEWS], Array.from({ length: 12 }, (_, i) => page(`n${i}`, `aktuelles/n${i}`, "nachricht", `Meldung ${i}`, { date: "2026-01-01" })), TODAY))
    expect(Finder.find(many, "meldung", new Set()).map(({ hits, more }) => [hits.length, more])).toEqual([[5, 7]])
    expect(Finder.find(many, "meldung", new Set(["Nachrichten"])).map(({ hits, more }) => [hits.length, more])).toEqual([[12, 0]])
  })
})
