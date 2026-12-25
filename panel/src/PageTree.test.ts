import { describe, expect, it } from "vitest"
import type { Api } from "./Api.ts"
import { PageTree } from "./PageTree.ts"

const page = (path: string, id = path): Api.PageSummary => ({ id, path, template: "seite", status: "listed", title: path, sections: [], urls: {}, translations: {} })

/** The tree as text, one line per folder: `-` for each level, and `(no Page)` where there is none. */
const drawn = (folders: ReadonlyArray<PageTree.Folder>, depth = 0): ReadonlyArray<string> =>
  folders.flatMap((folder) => [`${"-".repeat(depth)}${folder.page?.id ?? `${folder.path} (no Page)`}`, ...drawn(folder.children, depth + 1)])

describe("PageTree.folders", () => {
  it("keeps the server's order and puts each Page in its folder", () => {
    expect(drawn(PageTree.folders(["home", "termine", "termine/markt", "termine/fest", "kontakt"].map((path) => page(path))))).toEqual(["home", "termine", "-termine/markt", "-termine/fest", "kontakt"])
  })

  it("names a folder without a Page, at any depth", () => {
    expect(drawn(PageTree.folders([page("kontakt"), page("publications/anna"), page("publications/ben/2027")]))).toEqual([
      "kontakt",
      "publications (no Page)",
      "-publications/anna",
      "-publications/ben (no Page)",
      "--publications/ben/2027",
    ])
  })

  it("shows both Pages where the editor creates one at a path a colleague took meanwhile", () => {
    expect(drawn(PageTree.folders([page("fest", "live"), page("fest", "new"), page("fest/anfahrt")]))).toEqual(["live", "-fest/anfahrt", "new"])
  })
})

describe("PageTree.reordered", () => {
  it("moves each Page with its child Pages and leaves the rest where it is", () => {
    const pages = ["home", "backstube", "termine", "termine/markt", "kontakt", "publications/anna"].map((path) => page(path))

    expect(PageTree.reordered(pages, ["termine", "kontakt", "backstube"]).map(({ path }) => path)).toEqual(["home", "termine", "termine/markt", "kontakt", "backstube", "publications/anna"])
  })
})

const titled = (path: string, title: string, more: Partial<Api.PageSummary> = {}): Api.PageSummary => ({ ...page(path), title, ...more })
const SITE = [titled("home", "Start"), titled("aktuelles", "Aktuelles"), titled("aktuelles/fest", "Großes Fest", { date: "2027-02-10" }), titled("aktuelles/markt", "Markt", { date: null }), titled("aktuelles/markt/anfahrt", "Anfahrt"), titled("hefte/eins", "Heft 1"), titled("neu", "Neu", { created: true })]

describe("PageTree.places", () => {
  const paths = (...args: Parameters<typeof PageTree.places>) => PageTree.places(...args).map((place) => place.path)

  it("offers the top and every live folder, one without a Page too, but no news that holds nothing", () => {
    expect(paths(SITE, undefined)).toEqual([null, "aktuelles", "aktuelles/markt", "aktuelles/markt/anfahrt", "hefte", "hefte/eins"])
    expect(PageTree.places(SITE, undefined)[3]).toEqual({ path: "aktuelles/markt/anfahrt", name: "Anfahrt", trail: "Aktuelles › Markt" })
  })

  it("offers what the Template names while the Site has it, and where the Page lies now", () => {
    expect(paths(SITE, ["aktuelles", "weg"])).toEqual(["aktuelles"])
    expect(paths(SITE, ["aktuelles"], null)).toEqual([null, "aktuelles"])
    expect(paths(SITE, ["weg"])).toEqual(paths(SITE, undefined))
  })
})

describe("PageTree.search", () => {
  it("finds a Page by every word of its title or address, whatever the case, the accents or the ß", () => {
    const found = (query: string) => PageTree.search(SITE, query).map(({ path }) => path)
    expect(found("grosses")).toEqual(["aktuelles/fest"])
    expect(found("FEST große")).toEqual(["aktuelles/fest"])
    expect(found("/markt/")).toEqual(["aktuelles/markt", "aktuelles/markt/anfahrt"])
    expect(found("heft 2")).toEqual([])
  })

  it("finds a Page by the date it is listed by, typed as a year, a month or a day", () => {
    const pages = [...SITE, titled("aktuelles/altes-fest", "Altes Fest", { date: "2023-05-12T18:00" }), titled("aktuelles/rueckblick", "Rückblick 2023", { date: "2024-01-05" })]
    const found = (query: string) => PageTree.search(pages, query).map(({ path }) => path)
    expect(found("2023")).toEqual(["aktuelles/altes-fest", "aktuelles/rueckblick"])
    expect([found("05.2023"), found("5.2023"), found("12.05.2023"), found("12.5.2023")]).toEqual(Array.from({ length: 4 }, () => ["aktuelles/altes-fest"]))
    expect(found("fest 2027")).toEqual(["aktuelles/fest"])
    expect([found("06.2023"), found("2.05.2023"), found("202")]).toEqual([[], [], ["aktuelles/rueckblick"]])
  })
})
