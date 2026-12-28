import type { Page } from "@playwright/test"
import { expect, test } from "./site.ts"

// The starter Site's search box in a real browser, at a phone's and a desktop's width: Leporello's own
// client searches the index the last Publish wrote, as the visitor types. With LEPORELLO_SHOTS set to a
// folder, each run also saves a screenshot there.

test.use({ fixture: "starter" })

const WIDTHS = [1440, 390] as const

/** Types into the search box key by key, as a visitor does. */
const type = async (page: Page, text: string) => {
  await page.getByRole("searchbox", { name: "Suchen" }).pressSequentially(text)
}

const results = (page: Page) => page.locator("[data-search-results]")
const hits = (page: Page) => results(page).getByRole("listitem")

/** The results fit the window, and nothing on the page scrolls sideways. */
const fitsTheWindow = async (page: Page, width: number) => {
  const box = await results(page).boundingBox()
  expect(box).not.toBeNull()
  expect(box?.x).toBeGreaterThanOrEqual(0)
  expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual(width)
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0)
}

const shoot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots !== undefined) await page.screenshot({ path: `${shots}/${name}.png` })
}

for (const width of WIDTHS) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("typing shows hits with the text around the match marked, and Strasse finds Straße", async ({ page, site }) => {
      const fragments: string[] = []
      page.on("request", (request) => {
        if (/\/search\/de\/[0-9a-f]{16}\/f\//.test(request.url())) fragments.push(request.url())
      })
      await page.goto(`${site.url}/`)

      await type(page, "Strasse")

      await expect(hits(page)).toHaveCount(1)
      const hit = hits(page).first()
      await expect(hit.getByRole("link", { name: "Brotbackkurs für Einsteiger" })).toHaveAttribute("href", "/termine/brotbackkurs/")
      await expect(hit.locator("mark")).toHaveText(["Straße"])
      await expect(hit.locator("p")).toContainText("Parken kannst du in der Straße hinter dem Laden.")
      await expect(results(page).getByRole("status")).toHaveText("1 Treffer")
      expect(new Set(fragments).size, "only the fragment of the one hit shown").toBe(1)
      await fitsTheWindow(page, width)
      await shoot(page, `strasse-${width}`)
    })

    test("the last word matches as a prefix while typing, and every word must match", async ({ page, site }) => {
      await page.goto(`${site.url}/termine/`)

      await type(page, "Sauerteig")
      await expect(hits(page)).toHaveCount(3)

      await type(page, " Butterk")

      await expect(hits(page)).toHaveCount(1)
      const hit = hits(page).first()
      await expect(hit.getByRole("link")).toHaveText("Backstube Möwe")
      await expect(hit.locator("mark")).toContainText(["Butterkuchen"])
      await fitsTheWindow(page, width)
      await shoot(page, `prefix-${width}`)
    })

    test("a word that is nowhere shows no results with the query echoed", async ({ page, site }) => {
      await page.goto(`${site.url}/termine/brotbackkurs/`)

      await type(page, "Sauerteig Schuelerzeitung")

      await expect(results(page).getByRole("status")).toHaveText("Keine Treffer für „Sauerteig Schuelerzeitung“")
      await expect(hits(page)).toHaveCount(0)
      await expect(results(page)).toBeVisible()
      await fitsTheWindow(page, width)
      await shoot(page, `keine-treffer-${width}`)
    })

    test("a PDF hit shows its excerpt and downloads as an attachment", async ({ page, site }) => {
      await page.goto(`${site.url}/`)

      await type(page, "Gaerkoerbchen")

      await expect(hits(page)).toHaveCount(1)
      const link = hits(page).first().getByRole("link")
      await expect(link).toHaveText("PDF Kursprogramm Brotbackkurs")
      await expect(hits(page).first().locator("mark")).toHaveText(["Gärkörbchen"])
      await fitsTheWindow(page, width)
      await shoot(page, `pdf-${width}`)
      const download = page.waitForEvent("download")
      await link.click()
      expect((await download).suggestedFilename()).toBe("Kursprogramm-Brotbackkurs.pdf")
    })
  })
}

test("more results come from the new index when a redaction deleted the one the open page searched", async ({ page, site }) => {
  const titles = {
    pg_01MAC74CGMC8CQ4X2HYD3WR07T: "Backstube Möwe",
    pg_01MACDHR2TK6HD5G510KVG53DK: "Termine",
    pg_01MAEM9P07JX6ST0DNP5439SHF: "Aktuelles",
    pg_01MAEM9P07YGBKZN6527ZPZJY1: "Hoffest zum Frühlingsanfang",
    pg_01MAEM9P07GZATQWKGCVBK211R: "Wochenmarkt Westerland",
    pg_01MAEM9P0731Y5JQ29J7GNV9D4: "Neu: Möwenkruste",
  }
  for (const [id, title] of Object.entries(titles)) await site.publishAsColleague(id, { title: [title, `${title} am Leuchtturm`] })
  await page.goto(`${site.url}/`)
  await type(page, "Leuchtturm")
  await expect(hits(page)).toHaveCount(5)
  const [id = ""] = Object.keys(titles)

  await site.publishAsColleague(id, { title: ["Backstube Möwe am Leuchtturm", "Backstube Möwe, Leuchtturm"] })
  await site.redact(id, "title")
  const more = page.getByRole("button", { name: "Weitere Treffer" })
  const gone = page.waitForResponse((response) => response.status() === 404 && response.url().includes("/search/de/"))
  await more.click()
  await gone

  // The hits start over, with the title that is live now.
  await expect(hits(page).getByRole("link", { name: "Backstube Möwe, Leuchtturm" })).toBeVisible()
  await expect(hits(page)).toHaveCount(5)
  await more.click()
  await expect(hits(page)).toHaveCount(6)
  await expect(more).toBeHidden()
})
