import { describe, expect, it } from "vitest"
import type { Api } from "./Api.ts"
import { Areas } from "./Areas.ts"
import { Days } from "./Days.ts"

const TODAY = "2026-12-28"
const EVENTS: Areas.Area = { name: "termin", label: "Termine", start: "Neuer Termin", icon: "calendar", looksAhead: true, options: new Map([["kurs", "Kurs"]]) }
const NOTHING: Areas.Waiting = { drafts: [], scheduled: [] }

const page = (id: string, date: string | null, more: Partial<Api.PageSummary> = {}): Api.PageSummary => ({ id, path: `termine/${id}`, template: "termin", status: "listed", title: id, date, sections: [], urls: {}, translations: {}, ...more })
const draft = (more: Partial<Api.TeamDraft>): Api.TeamDraft => ({ id: "cs_x", record: "x", title: "x", by: "Thomas", mine: false, changes: 1, what: ["Titel: „a“ statt „b“"], days: 0, since: null, at: null, writing: false, ...more })

describe("an Area's list", () => {
  it("has what is to come with the next one first, an event through its last day, and what is over with the last one first", () => {
    const pages = [page("mai", "2027-05-01", { entry: { until: "2027-05-01" } }), page("januar", "2027-01-05T14:00", { entry: { until: "2027-01-05" } }), page("markt", "2026-12-01", { entry: { until: TODAY } }), page("herbst", "2026-10-01", { entry: { until: "2026-10-02" } }), page("alt", "2020-01-01", { entry: { until: "2020-01-01" } }), page("neu", null, { created: true })]
    const { ahead, over } = Areas.split(Areas.rows(EVENTS, pages, NOTHING), TODAY)
    expect(ahead.map((row) => row.id)).toEqual(["neu", "markt", "januar", "mai"])
    expect(over.map((row) => row.id)).toEqual(["herbst", "alt"])
  })

  it("says of each Page what visitors see and what still waits", () => {
    const waiting: Areas.Waiting = {
      drafts: [draft({ record: "c" })],
      scheduled: [{ rev: 1, id: "cs", kind: "change", status: "approved", mine: false, by: "person", name: "Sabine", record: "d", title: null, note: null, start: "2027-01-04T08:00", end: null, changes: 1, moved: 0, what: [], lost: [] }],
    }
    const pages = [page("a", TODAY, { created: true, draft: { changes: 1, days: 0 } }), page("b", TODAY, { draft: { changes: 1, days: 0 } }), page("c", TODAY), page("d", TODAY), page("e", TODAY), page("f", TODAY, { status: "unlisted" }), page("g", TODAY, { status: "draft" })]
    expect(pages.map((entry) => Areas.stateOf(entry, waiting).text)).toEqual(["Entwurf", "Geändert, noch nicht online", "Geändert von Thomas, noch nicht online", "Geplant für 04.01.2027, 08:00 Uhr", "Online", "Nur mit Link", "Nicht online"])
  })

  it("lists a colleague's new Page, which opens as their draft", () => {
    const rows = Areas.rows(EVENTS, [page("a", TODAY)], { drafts: [draft({ record: "neu", title: "Hoffest", created: "termin" }), draft({ record: "andere", created: "seite" })], scheduled: [] })
    expect(rows.map(({ title, href, state }) => [title, href, state.text])).toEqual([["Hoffest", "#/seiten/neu", "Entwurf von Thomas"], ["a", "#/seiten/a", "Online"]])
    expect(Areas.narrowed(EVENTS, rows, { kind: "drafts" }, "", TODAY).map((row) => row.title)).toEqual(["Hoffest"])
  })
})

describe("a search in an Area's list", () => {
  const pages = [page("sprechtag", "2027-02-11T14:00", { title: "Elternsprechtag", entry: { until: "2027-02-11T18:00", chosen: ["kurs"] } }), page("maerz", "2027-03-02", { title: "Fahrt" }), page("alt", "2024-02-12", { title: "Theater", status: "unlisted" })]
  const found = (query: string) => Areas.narrowed(EVENTS, Areas.rows(EVENTS, pages, NOTHING), { kind: "all" }, query, TODAY).map((row) => row.id)
  it.each([
    ["Februar", ["sprechtag", "alt"]],
    ["feb 2027", ["sprechtag"]],
    ["märz", ["maerz"]],
    ["11. februar", ["sprechtag"]],
    ["18:00", ["sprechtag"]],
    ["donnerstag", []],
    ["do.", ["sprechtag"]],
    ["kurs", ["sprechtag"]],
    ["nur mit link", ["alt"]],
    ["theater februar", ["alt"]],
  ])("finds what a line shows: %s", (query, ids) => expect(found(query)).toEqual(ids))
})

describe("days as people say them", () => {
  it("names the days around today and dates any other", () => {
    expect(["2026-12-28T09:00", "2026-12-27", "2026-12-29", "2023-05-04"].map((date) => Days.day(date, TODAY))).toEqual(["heute", "gestern", "morgen", "04.05.2023"])
  })
  it("says when an event is, with its time only if it has one", () => {
    expect(Days.appointment("2027-02-11T14:00", "2027-02-11")).toBe("Do., 11. Februar 2027, 14:00 Uhr")
    expect(Days.appointment("2027-02-11T14:00", "2027-02-11T14:00")).toBe("Do., 11. Februar 2027, 14:00 Uhr")
    expect(Days.appointment("2027-02-11", "2027-02-13")).toBe("Do., 11. Februar 2027, bis 13.02.2027")
  })
  it("says when an event ends", () => {
    expect(Days.appointment("2027-02-11T14:00", "2027-02-11T18:00")).toBe("Do., 11. Februar 2027, 14:00 bis 18:00 Uhr")
    expect(Days.appointment("2027-02-11", "2027-02-11T18:00")).toBe("Do., 11. Februar 2027, bis 18:00 Uhr")
    expect(Days.appointment("2027-02-11T14:00", "2027-02-12T12:00")).toBe("Do., 11. Februar 2027, 14:00 Uhr, bis 12.02.2027, 12:00 Uhr")
  })
  it("says how long ago something changed", () => {
    const now = new Date(2026, 11, 28, 12)
    expect([new Date(2026, 11, 28, 10, 12), new Date(2026, 11, 27, 16, 2), new Date(2026, 11, 25, 9, 40), new Date(2026, 10, 2, 9)].map((at) => Days.ago(at.toISOString(), now))).toEqual(["heute, 10:12", "gestern, 16:02", "Freitag, 09:40", "02.11.2026"])
  })
})
