import { describe, expect, it } from "vitest"
import type { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { Finder } from "./Finder.ts"
import type { Texts } from "./Texts.ts"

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

const SITE = Finder.siteHits(
  "Kontakt und Fußzeile",
  [
    { name: "slogan", label: "Slogan", type: "text" },
    { name: "kontakte", label: "Telefonnummern", type: "list", fields: [{ name: "ort", label: "Ort", type: "select", options: [{ value: "nord", label: "Standort Nord" }] }, { name: "name", label: "Name", type: "text" }, { name: "telefon", label: "Telefon", type: "tel" }] },
    { name: "impressum", label: "Impressum", type: "link" },
  ],
  { slogan: "Wir nehmen uns Zeit", kontakte: [{ id: "it_1", fields: { ort: "nord", name: "Sekretariat", telefon: "+49 4298 / 12 34-0" } }], impressum: "pg_01JFQ9BR0T0000000000000000" },
)

const NONE: Finder.Opened = { query: "", groups: [] }
const over = (sources: Partial<Finder.Sources>) => Finder.make({ areas: [NEWS, EVENTS], pages: [], today: TODAY, files: [], site: [], toDo: [], toGo: [], recent: [], ...sources })
/** The hits by group: each group's name, then the IDs in it. */
const grouped = (hits: ReadonlyArray<Finder.Hit>) => hits.reduce<ReadonlyArray<ReadonlyArray<string>>>((groups, hit) => (groups.at(-1)?.[0] === hit.group ? [...groups.slice(0, -1), [...(groups.at(-1) ?? []), hit.id]] : [...groups, [hit.group, hit.id]]), [])
const all = over({ pages: PAGES, site: SITE })
const find = (query: string) => grouped(all(query, NONE))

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
    const some = over({ pages: [page("abitur", "a", "nachricht", "Unser Abitur 2024", { date: "2024-06-01" }), page("tuer", "b", "nachricht", "Tag der offenen Tür", { date: "2024-05-01" })] })
    expect(grouped(some("tür 2024", NONE))).toEqual([["Nachrichten", "tuer", "abitur"]])
  })
  it("finds the home Page by what people call it", () => {
    expect(find("Startseite")).toEqual([["Seiten", "home"]])
  })
  it("finds an event by its month and its day", () => {
    expect(find("März")).toEqual([["Termine", "schnuppertag"], ["Nachrichten", "bericht"]])
    expect(find("12. märz 2027")).toEqual([["Termine", "schnuppertag"]])
  })
  it("puts what the texts hold after everything else, once for each Page that no name found", () => {
    const text = (id: string, more: Partial<Texts.TextHit> = {}): Texts.TextHit => ({ page: id, field: "text", text: ["Mit der ", "Oberstufe", " am Deich"], ...more })
    const texts: Texts.Found = { query: "oberstufe", total: 4, hits: [text("oberstufe"), text("lernen", { field: "inhalt/se_1/text" }), text("bericht", { lang: "en" }), text("gone")] }
    const hits = all("Oberstufe ", NONE, { ...texts, query: "Oberstufe" })
    expect(grouped(hits)).toEqual([["Seiten", "oberstufe"], ["Nachrichten", "alt"], ["Im Text", "text lernen", "text bericht"]])
    expect(hits.slice(-2).map(({ title, excerpt, at }) => [title, excerpt?.[1], at])).toEqual([
      ["Lernen", "Oberstufe", { page: "lernen", field: "inhalt/se_1/text", lang: null }],
      ["Schnuppertag war gut besucht", "Oberstufe", { page: "bericht", field: "text", lang: "en" }],
    ])
    expect(grouped(all("oberst", NONE, texts)), "An answer to another query says nothing about this one.").toEqual([["Seiten", "oberstufe"], ["Nachrichten", "alt"]])
  })
  it("lets photos wait for what the texts hold, and puts them below it", () => {
    const photo: Api.MediaFile = { id: "photo", type: "image/jpeg", title: "Oberstufe 1", alt: null, thumbnail: null, uses: [] } as unknown as Api.MediaFile
    const some = over({ pages: PAGES, files: [photo] })
    expect(grouped(some("oberstufe", NONE, null)).map(([group]) => group)).toEqual(["Seiten", "Nachrichten"])
    expect(grouped(some("oberstufe", NONE, { query: "oberstufe", total: 1, hits: [{ page: "lernen", field: "text", text: ["", "Oberstufe", ""] }] })).map(([group]) => group)).toEqual(["Seiten", "Nachrichten", "Im Text", "Fotos"])
    expect(grouped(some("oberstufe", NONE)).at(-1), "No answer comes.").toEqual(["Fotos", "photo"])
  })
  it.each(["04298 1234", "4298/12340", "+49 4298 12 34", "0049429812"])("finds a phone number however it is typed: %s", (typed) => {
    expect(find(typed)).toEqual([["Kontakt und Fußzeile", "site kontakte/it_1/ort"]])
  })
  it("shows what a Site Field holds and where, and never an ID", () => {
    expect(SITE.map(({ title, detail, field }) => [title, detail, field])).toEqual([
      ["Wir nehmen uns Zeit", "Kontakt und Fußzeile › Slogan", "slogan"],
      ["Standort Nord · Sekretariat · +49 4298 / 12 34-0", "Kontakt und Fußzeile › Telefonnummern", "kontakte/it_1/ort"],
    ])
  })
  it("aims at the Field of an entry that the person looked for, by what it holds or by its name", () => {
    const field = (query: string) => all(query, NONE).find(({ group }) => group === "Kontakt und Fußzeile")?.field
    expect(field("12340")).toBe("kontakte/it_1/telefon")
    expect(field("sekretariat")).toBe("kontakte/it_1/name")
    expect(field("telefon nord"), "Two words that no one Field holds.").toBe("kontakte/it_1/ort")
    expect(field("telefon")).toBe("kontakte/it_1/telefon")
  })
  it("shows the first few of a group and all of one the person opened", () => {
    const many = over({ pages: Array.from({ length: 12 }, (_, i) => page(`n${i}`, `aktuelles/n${i}`, "nachricht", `Meldung ${i}`, { date: `2026-01-${10 + i}` })) })
    expect(grouped(many("meldung", NONE))).toEqual([["Nachrichten", "n11", "n10", "n9", "n8", "n7", "rest Nachrichten"]])
    expect(many("meldung", { query: "meldung", groups: ["Nachrichten"] })).toHaveLength(12)
    expect(many("meld", { query: "meldung", groups: ["Nachrichten"] }), "Another query starts short again.").toHaveLength(6)
  })
  it("puts the next event first among those to come, before those that are over", () => {
    const events = over({ pages: [page("mai", "a", "termin", "Hoffest im Mai", { date: "2027-05-01", entry: { until: "2027-05-01" } }), page("januar", "b", "termin", "Hoffest im Januar", { date: "2027-01-05", entry: { until: "2027-01-05" } }), page("alt", "c", "termin", "Hoffest", { date: "2024-05-01", entry: { until: "2024-05-01" } })] })
    expect(grouped(events("hoffest im", NONE))).toEqual([["Termine", "januar", "mai"]])
    expect(grouped(events("hof", NONE))).toEqual([["Termine", "januar", "mai", "alt"]])
  })
})
