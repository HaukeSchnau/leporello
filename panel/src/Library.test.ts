import { describe, expect, it } from "vitest"
import type { Api } from "./Api.ts"
import { Library } from "./Library.ts"

const file = (id: string, title: string | null, alt: string | null, pages: ReadonlyArray<string> = [], name = `${id.repeat(16)}.jpg`): Api.MediaFile => ({
  id,
  type: "image/jpeg",
  url: null,
  thumbnail: null,
  title,
  alt,
  record: { format: 2, id, file: { name, type: "image/jpeg", size: 1 }, fields: {} },
  uses: pages.map((page) => ({ page, path: page.toLowerCase(), title: page })),
})

describe("search", () => {
  // A Mac names a file with the accent as a character of its own.
  const find = Library.search([file("a", "Mo\u0308we am Hafen", null), file("b", "IMG_2041", "Brot auf dem Tisch", ["Über uns"]), file("c", null, null, ["Kontakt"], "06d0819da0373ed5.jpg")])
  const ids = (query: string) => find(query).map((found) => found.id)

  it("looks at the title, the description and the Pages, without case and accents", () => {
    expect(ids("möwe")).toEqual(["a"])
    expect(ids("img_20")).toEqual(["b"])
    expect(ids("tisch")).toEqual(["b"])
    expect(ids("über")).toEqual(["b"])
    expect(ids("KONTAKT")).toEqual(["c"])
  })

  it("wants every word, and gives everything for no word", () => {
    expect(ids("brot über")).toEqual(["b"])
    expect(ids("brot hafen")).toEqual([])
    expect(ids(" ")).toEqual(["a", "b", "c"])
  })

  it("finds a file by its name on the website, but no word by chance in one", () => {
    expect(ids("/media/md_1/06d0819da0373ed5-960.webp")).toEqual(["c"])
    expect(ids("06d0819da0373ed5.jpg")).toEqual(["c"])
    expect(ids("aaa")).toEqual([])
  })
})
