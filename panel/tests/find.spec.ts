import type { Page } from "@playwright/test"
import { ABLAUF, ARTIKEL, EMAIL, expect, KURS, leave, openPage, PASSWORD, places, type Site, test } from "./site.ts"

// A person looks for something and has it: words in the text of a Page. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const box = (page: Page) => page.getByRole("combobox", { name: "Suchen" })
const dialog = (page: Page) => page.getByRole("dialog", { name: "Suchen" })
const hits = (page: Page) => dialog(page).getByRole("option")
const inText = (page: Page) => hits(page).filter({ has: page.locator("mark") })
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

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
  })
}
