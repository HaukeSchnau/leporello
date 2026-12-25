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
