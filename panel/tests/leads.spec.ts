import { mkdir } from "node:fs/promises"
import { join } from "node:path"
import type { Page } from "@playwright/test"
import { EMAIL, expect, go, PASSWORD, places, type Site, test } from "./site.ts"

// The panel leads people: from "Etwas auf der Website ändern" to the words they mean, and after a Publish to the other
// places that still give the old value. With LEPORELLO_SHOTS set to a folder, each run saves screenshots there.

const AKTUELLES = "pg_01MAEM9P07JX6ST0DNP5439SHF"
const KURS = "pg_01MAC74CGM9KQD1MBMR9VNNMZP"
const SCHLUSS = "pg_01JFQ9TERM00000000000000S0"
const TEXT = "se_01JFQA0TEXT000000000000000"

const card = (page: Page) => page.getByRole("region", { name: "Formular" })
const task = (page: Page) => page.getByRole("main").getByRole("button", { name: "Etwas auf der Website ändern" })
const asked = (page: Page) => page.getByRole("dialog", { name: "Was möchtest du ändern?" })
const words = (page: Page) => asked(page).getByRole("combobox", { name: "Suchen" })
const notice = (page: Page) => page.getByRole("region", { name: "Steht noch woanders" })
const publish = (page: Page) => page.getByRole("button", { name: "Veröffentlichen", exact: true })

const logIn = async (page: Page, site: Site) => {
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(places(page)).toBeVisible()
}

const shot = async (page: Page, name: string) => {
  const shots = process.env.LEPORELLO_SHOTS
  if (shots === undefined) return
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme })
    await page.screenshot({ path: `${shots}/${name}-${page.viewportSize()?.width}-${colorScheme}.png` })
  }
  await page.emulateMedia({ colorScheme: null })
}

const setPage = async (site: Site, path: string, fields: Readonly<Record<string, unknown>>) => {
  const page = JSON.parse(await site.read(`content/${path}/page.json`))
  await site.write(`content/${path}/page.json`, `${JSON.stringify({ ...page, fields: { ...page.fields, ...fields } }, null, 4)}\n`)
}
const paragraphs = (...texts: ReadonlyArray<string>) => ({ type: "doc", content: texts.map((text) => ({ type: "paragraph", content: [{ type: "text", text }] })) })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ fixture: "starter", viewport: { width, height: 900 }, ...(width === 390 ? { hasTouch: true, isMobile: true } : {}) })

    test("someone who wants to change something types a word that stands there, and the cursor is at it", async ({ page, site }) => {
      await setPage(site, "aktuelles", { inhalt: [{ id: TEXT, type: "text", variant: "normal", tone: "hell", fields: { text: paragraphs("Hier steht viel Neues.", "Wir suchen eine Aushilfe für den Verkauf.") } }] })
      await logIn(page, site)
      await task(page).click()
      await expect(words(page)).toBeFocused()
      await expect(asked(page).getByRole("option"), "The start page and what every Page shows come first, and nothing else that one could start.").toHaveText([/^Startseite/, /^Name und Kontakt/])
      await shot(page, "aendern")

      await page.keyboard.type("aushilfe")
      await asked(page).getByRole("option", { name: /^Aktuelles/ }).click()
      await expect(page).toHaveURL(new RegExp(`#/seiten/${AKTUELLES}$`))
      await expect(card(page).locator('[contenteditable="true"]')).toBeFocused()
      await page.keyboard.type("nette ")
      await expect(card(page).locator('[contenteditable="true"]')).toContainText("Wir suchen eine nette Aushilfe für den Verkauf.")

      // The Page opened last is there the next time, before a word is typed.
      await go(page, "Start")
      await task(page).click()
      await expect(asked(page).getByRole("option").nth(2)).toHaveText(/^Aktuelles/)
      await page.keyboard.press("Escape")
      await expect(asked(page)).toHaveCount(0)
    })

    test("whoever would rather click on the website is greeted there once by the button", async ({ page, site, context }) => {
      await logIn(page, site)
      const toWebsite = async () => {
        await task(page).click()
        return asked(page).getByRole("link", { name: "Auf der Website hinklicken" }).click()
      }
      const [website] = await Promise.all([context.waitForEvent("page"), toWebsite()])
      await expect(asked(page)).toHaveCount(0)
      const button = website.getByRole("link", { name: "Seite bearbeiten" })
      const hello = website.getByText("Geh auf die Seite, die du ändern willst.")
      await expect(hello).toBeVisible()
      expect((await button.boundingBox())?.height).toBeGreaterThanOrEqual(60)
      expect(await website.evaluate(() => window.scrollY)).toBe(0)
      await website.waitForLoadState()
      if (process.env.LEPORELLO_SHOTS !== undefined) await website.screenshot({ path: `${process.env.LEPORELLO_SHOTS}/begruesst-${width}.png`, animations: "disabled" })

      await website.goto(`${site.url}/aktuelles/`)
      await expect(button).toBeVisible()
      await expect(hello).toBeHidden()
      expect((await button.boundingBox())?.height).toBeLessThan(50)

      // Someone who put it away today and comes to click has it back.
      await website.getByRole("button", { name: "Für heute ausblenden" }).click()
      await expect(website.getByRole("heading", { level: 1 })).toBeVisible()
      await expect(button).toHaveCount(0)
      await Promise.all([website.waitForEvent("load"), toWebsite()])
      await expect(hello).toBeVisible()
      await website.goto(`${site.url}/aktuelles/`)
      await button.click()
      await expect(page).toHaveURL(new RegExp(`#/seiten/${AKTUELLES}$`))
    })

    test("a deadline that moved is still given as it was elsewhere, and each place is one press away", async ({ page, site }) => {
      await mkdir(join(site.root, "content/termine/schluss"), { recursive: true })
      await site.write("content/termine/schluss/page.json", JSON.stringify({ format: 2, id: SCHLUSS, template: "termin", status: "listed", fields: { title: "Anmeldeschluss", start: "2091-05-21T12:00", ende: null } }))
      await setPage(site, "aktuelles", { inhalt: [{ id: TEXT, type: "text", variant: "normal", tone: "hell", fields: { text: paragraphs("Hier steht viel Neues.", "Anmelden kann man sich bis zum 21. Mai 2091 im Laden.") } }] })
      await setPage(site, "termine/brotbackkurs", { kurztext: "Anmelden bis 21.05.2091." })
      await logIn(page, site)
      await page.goto(`${site.url}/panel/#/seiten/${SCHLUSS}`)
      await card(page).getByLabel(/^Beginn/).first().fill("2091-05-28T12:00")
      await publish(page).click()

      await expect(notice(page).getByRole("heading")).toHaveText("„21. Mai 2091“ steht noch an 2 Stellen")
      await expect(notice(page).getByRole("listitem")).toHaveText([/^Aktuelles.*bis zum 21\. Mai 2091 im Laden\./, /^Brotbackkurs für Einsteiger.*Anmelden bis 21\.05\.2091\./])
      await expect(notice(page)).toBeInViewport({ ratio: 1 })
      await shot(page, "steht-noch")

      await notice(page).getByRole("button", { name: /^Aktuelles/ }).click()
      await expect(page).toHaveURL(new RegExp(`#/seiten/${AKTUELLES}$`))
      await expect(notice(page)).toHaveCount(0)
      const text = card(page).locator('[contenteditable="true"]')
      await expect(text).toBeFocused()
      for (let i = 0; i < 2; i++) await page.keyboard.press("Delete")
      await page.keyboard.type("28")
      await expect(text).toContainText("bis zum 28. Mai 2091 im Laden.")
      await publish(page).click()

      // Putting one right says what is left.
      await expect(notice(page).getByRole("heading")).toHaveText("„21. Mai 2091“ steht noch an einer Stelle")
      await expect(notice(page).getByRole("listitem")).toHaveText([/^Brotbackkurs für Einsteiger/])
      await notice(page).getByRole("button", { name: "Hinweis schließen" }).click()
      await expect(notice(page)).toHaveCount(0)
      await page.goto(`${site.url}/panel/#/seiten/${KURS}`)
      await expect(card(page)).toBeVisible()
      await page.goto(`${site.url}/panel/#/seiten/${AKTUELLES}`)
      await expect(card(page)).toBeVisible()
      await expect(notice(page)).toHaveCount(0)
    })

    test("a list and the Page that shows it to visitors lead to each other", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Termine")
      const sides = page.getByRole("navigation", { name: "Termine" })
      await sides.getByRole("link", { name: "Seite für Besucher" }).click()
      await expect(page).toHaveURL(/#\/seiten\/pg_01MACDHR2TK6HD5G510KVG53DK$/)
      await expect(sides.getByRole("link", { name: "Seite für Besucher" })).toHaveAttribute("aria-current", "page")
      if (width > 390) await expect(places(page).getByRole("link", { name: "Termine" }), "It is one place with two sides.").toHaveAttribute("aria-current", "page")
      await expect(page.locator(".bar-back")).toHaveText("Termine")
      await sides.getByRole("link", { name: "Einträge" }).click()
      await expect(page.getByRole("main").getByRole("heading", { level: 1, name: "Termine" })).toBeVisible()
    })

    test("a list stays searched for whoever opens an entry, and is whole again for whoever comes from elsewhere", async ({ page, site }) => {
      await logIn(page, site)
      await go(page, "Termine")
      const search = page.getByRole("searchbox", { name: "Termine durchsuchen" })
      const entries = page.getByRole("main").locator(".row")
      // The start page has such rows too, so not before the list is there.
      await expect(search).toBeVisible()
      await expect(entries.first()).toBeVisible()
      const all = await entries.count()
      await search.fill("Hoffest")
      await expect(entries).toHaveCount(1)
      await expect(page.getByRole("main").getByRole("status").filter({ hasText: `1 von ${all}` })).toBeVisible()
      await entries.getByRole("link").click()
      await expect(card(page)).toBeVisible()
      await page.locator(".bar-back").click()
      await expect(search).toHaveValue("Hoffest")
      await entries.getByRole("link").click()
      await expect(card(page)).toBeVisible()
      await page.goBack()
      await expect(search, "The browser's way back is one too.").toHaveValue("Hoffest")

      await places(page).getByRole("link", { name: "Termine" }).click()
      await expect(entries, "Who presses its name wants the list, not yesterday's search.").toHaveCount(all)
      await search.fill("Hoffest")
      await page.getByRole("button", { name: "Alle zeigen" }).click()
      await expect(entries).toHaveCount(all)
      await expect(search).toHaveValue("")

      await search.fill("Hoffest")
      await go(page, "Start")
      await go(page, "Termine")
      await expect(search).toHaveValue("")
      await expect(entries).toHaveCount(all)
    })
  })
}
