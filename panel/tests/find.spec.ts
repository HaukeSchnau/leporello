import { mkdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { ABLAUF, ARTIKEL, EMAIL, expect, go, KURS, leave, openPage, openSettings, PASSWORD, places, type Site, test, tree, unfold } from "./site.ts"

// A person looks for something and has it: words in the text of a Page, where a new Page goes, an event by its month,
// and the kind of target a link takes. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const box = (page: Page) => page.getByRole("combobox", { name: "Suchen" })
const dialog = (page: Page) => page.getByRole("dialog", { name: "Suchen" })
const hits = (page: Page) => dialog(page).getByRole("option")
const inText = (page: Page) => hits(page).filter({ has: page.locator("mark") })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })
const under = (page: Page) => page.getByRole("combobox", { name: "Liegt unter" })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

/** Changes a Page's file, as a hand edit does. */
const setPage = async (site: Site, path: string, change: (page: { fields: Record<string, unknown>; translations?: Record<string, unknown>; status: string }) => void) => {
  const page = JSON.parse(await site.read(`content/${path}/page.json`))
  change(page)
  await site.write(`content/${path}/page.json`, `${JSON.stringify(page, null, 4)}\n`)
}

/** Holds the answers of a route back until the test lets them go. */
const hold = async (page: Page, url: RegExp) => {
  let release = () => {}
  const released = new Promise<void>((done) => (release = done))
  await page.route(url, async (route) => {
    await released
    await route.continue()
  })
  return release
}

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, ...(width === 390 ? { hasTouch: true, isMobile: true } : {}) })

    const search = async (page: Page, words: string) => {
      await places(page).getByRole("button", { name: "Suchen" }).click()
      await box(page).fill(words)
    }

    test("what I typed a minute ago is found in the text, and a press goes to that Field", async ({ page, site }) => {
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      await card(page).getByRole("textbox", { name: "Untertitel" }).fill("Mit Lernzeiten am Nachmittag")
      await expect(status(page)).toContainText("Gespeichert")
      await leave(page)

      await search(page, "lernzeit")
      await expect(inText(page)).toHaveText([/^Brotbackkurs.*Mit Lernzeiten am Nachmittag$/])
      await expect(inText(page).locator("mark")).toHaveText("Lernzeiten")
      await page.keyboard.press("Enter")
      await expect(page).toHaveURL(new RegExp(`#/seiten/${KURS}$`))
      await expect(card(page).getByRole("textbox", { name: "Untertitel" })).toBeFocused()
    })

    test("the hits by name are there at once, and those in the texts come below them and move nothing", async ({ page, site }) => {
      await setPage(site, "aktuelles", (article) => (article.fields.text = { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "Der Brotbackkurs beginnt." }] }] }))
      await logIn(page, site)
      const release = await hold(page, /\/panel\/api\/search\?/)
      await search(page, "brot")
      await expect(hits(page).filter({ hasText: /^Brotbackkurs/ })).toHaveCount(1)
      const before = await hits(page).evaluateAll((all) => all.map((hit) => [hit.textContent, hit.getBoundingClientRect().top]))
      await expect(dialog(page)).not.toContainText("Fotos")
      release()
      await expect(inText(page).filter({ hasText: /^Neu in der Backstube/ })).toHaveCount(1)
      expect((await hits(page).evaluateAll((all) => all.map((hit) => [hit.textContent, hit.getBoundingClientRect().top]))).slice(0, before.length)).toEqual(before)
      await expect(hits(page).last(), "A photo comes after the texts.").toContainText("Foto")

      await box(page).fill("beginnt")
      await expect(inText(page)).toHaveText([/^Neu in der Backstube/])
      await inText(page).click()
      await expect(page).toHaveURL(new RegExp(`#/seiten/${ARTIKEL}$`))
      await expect(card(page).locator('[contenteditable="true"]')).toBeFocused()
    })

    test("while the texts are searched nothing is said to be missing, and a failure says so", async ({ page, site }) => {
      await logIn(page, site)
      const release = await hold(page, /\/panel\/api\/search\?/)
      await search(page, "Kürbiskernöl")
      await expect(dialog(page).getByRole("status")).toHaveText("Sucht in Texten und Fotos …")
      release()
      await expect(dialog(page).getByRole("status")).toHaveText("Nichts passt dazu.")
      await page.unroute(/\/panel\/api\/search\?/)
      await page.route(/\/panel\/api\/search\?/, (route) => route.abort())
      await box(page).fill("Kürbis")
      await expect(dialog(page).getByRole("status")).toHaveText("In den Texten ließ sich gerade nicht suchen.")
    })

    test("a hit inside an entry of a list opens the entry, and one in English the English", async ({ page, site }) => {
      await setPage(site, "termine/brotbackkurs", (kurs) => (kurs.translations = { en: { untertitel: { value: "Kneading for beginners", source: "0000000000000000" } } }))
      await logIn(page, site)
      await search(page, "Brote formen")
      await inText(page).click()
      await expect(card(page).getByRole("group", { name: "Ablauf" }).getByRole("textbox", { name: "Schritt (Pflichtfeld)" }).nth(ABLAUF.length - 1)).toBeFocused()
      await leave(page)
      await search(page, "beginner")
      await inText(page).click()
      await expect(card(page).getByRole("textbox", { name: "Untertitel (Englisch)" })).toBeFocused()
    })

    test("a new Page starts in the section one opened last, and another place is one press away", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Seiten")
      await page.getByRole("main").getByRole("link", { name: "Neue Seite", exact: true }).click()
      await expect(under(page)).toHaveValue("Oberste Ebene")
      await page.getByRole("link", { name: "Abbrechen" }).click()
      await unfold(page)
      await page.getByRole("main").getByRole("link", { name: "Neue Seite", exact: true }).click()
      await expect(under(page)).toHaveValue("Termine")
      await page.getByRole("textbox", { name: "Titel" }).fill("Frankreich")
      await under(page).click()
      await page.getByRole("option", { name: /^Kontakt/ }).click()
      await expect(under(page)).toHaveValue("Kontakt")
      await expect(page.getByRole("textbox", { name: "Titel" })).toHaveValue("Frankreich")
      if (process.env.LEPORELLO_SHOTS !== undefined) await page.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/neue-seite-ort-${width}.png` })
      await page.getByRole("button", { name: "Weiter" }).click()
      await openSettings(page)
      await expect(under(page)).toHaveValue("Kontakt")
      await expect(card(page).locator(".addr-pre").first()).toHaveText("/kontakt/")

      // A look at a Page counts as well, by the section it lies in.
      await leave(page)
      await openPage(page, "Brotbackkurs")
      await leave(page)
      await page.getByRole("main").getByRole("link", { name: "Neue Seite", exact: true }).click()
      await expect(under(page)).toHaveValue("Termine")
    })

    test("each section has its own plus", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Seiten")
      const plus = tree(page).getByRole("link", { name: "Neue Seite unter „Termine“", exact: true })
      const at = await plus.boundingBox()
      expect(at?.height).toBeGreaterThanOrEqual(width === 390 ? 44 : 32)
      await plus.click()
      await expect(under(page)).toHaveValue("Termine")
    })

    test("the hint in the search for a target can be read to its end, also in an entry of a list", async ({ page, site }) => {
      const schema = "releases/test/site/schema.php"
      await site.write(schema, (await site.read(schema)).replace("Text::make('schritt', 'Schritt')->required()", "Link::make('mehr', 'Mehr dazu'), Text::make('schritt', 'Schritt')->required()"))
      await logIn(page, site)
      await openPage(page, "Brotbackkurs")
      // With three Fields an entry is folded until someone opens it.
      await card(page).getByRole("group", { name: "Ablauf" }).getByRole("button", { name: "Sauerteig ansetzen", exact: true }).click()
      for (const name of ["Anmeldung", "Mehr dazu"]) {
        const field = card(page).getByRole("group", { name, exact: true }).first()
        await field.getByRole("button", { name: /Ziel wählen$/ }).click()
        const fits = await field.getByRole("combobox").evaluate((input: HTMLInputElement) => {
          input.value = input.placeholder
          return input.scrollWidth <= input.clientWidth
        })
        expect(fits, name).toBe(true)
      }
    })
  })

  test.describe(`on the starter Site at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, fixture: "starter", ...(width === 390 ? { hasTouch: true, isMobile: true } : {}) })

    test("an event says when it ends and is found by its month", async ({ page, site }) => {
      const event = { format: 2, id: "pg_01JFQ9SPRECHTAG00000000000", template: "termin", status: "listed", fields: { title: "Elternsprechtag", start: "2031-02-11T14:00", ende: "2031-02-11T18:00" } }
      await mkdir(join(site.root, "content/termine/sprechtag"))
      await site.write("content/termine/sprechtag/page.json", JSON.stringify(event))
      await logIn(page, site)
      await go(page, "Termine")
      await page.getByRole("searchbox", { name: "Termine durchsuchen" }).fill("februar")
      await expect(page.getByRole("list", { name: "Kommen noch" }).getByRole("listitem")).toHaveText([/Elternsprechtag.*11\. Februar 2031, 14:00 bis 18:00 Uhr/])
    })

    test("a document is among the documents while it loads", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Dokumente")
      const release = await hold(page, /\/panel\/api\/media\/md_/)
      await page.getByRole("main").getByRole("link", { name: /\S/ }).first().click()
      await expect(page).toHaveURL(/#\/medien\/md_/)
      await expect(page.locator(".bar-back")).toHaveText("Dokumente")
      if (width === 1440) await expect(places(page).locator('[aria-current="page"]')).toHaveText("Dokumente")
      release()
      await expect(card(page)).toBeVisible()
      await expect(page.locator(".bar-back")).toHaveText("Dokumente")
    })
  })
}
