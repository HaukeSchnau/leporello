import type { Page } from "@playwright/test"
import { EMAIL, expect, PASSWORD, type Site, test } from "./site.ts"

// A list whose items are tall: each item is one line until the person needs it.

const BACKSTUBE = "pg_01JFQ9ABSCHN1TTE0000000000"
const ZEITEN = "inhalt/se_01JFQA0ZTS0000000000000000"
const ERSTER = `${ZEITEN}/zeiten/it_01JFQA0Z1T0000000000000000`

const open = async (page: Page, site: Site) => {
  const schema = "releases/test/site/schema.php"
  await site.write(schema, (await site.read(schema)).replace("Text::make('zeit', 'Uhrzeit')->help('Leer heißt geschlossen.'),", "Text::make('zeit', 'Uhrzeit'),\n                    Text::make('notiz', 'Notiz'),"))
  await page.goto(`${site.url}/panel/`)
  await page.getByLabel("E-Mail-Adresse").fill(EMAIL)
  await page.getByLabel("Passwort").fill(PASSWORD)
  await page.getByRole("button", { name: "Anmelden" }).click()
  await site.secondFactor(page)
  await expect(page.getByRole("navigation", { name: "Seiten" })).toBeVisible()
  await page.goto(`${site.url}/panel/#/seiten/${BACKSTUBE}`)
  await page
    .getByRole("navigation", { name: "Abschnitte" })
    .getByRole("button", { name: /^Abschnitt 2:/ })
    .click()
  return page.getByRole("region", { name: "Formular" }).getByRole("group", { name: "Zeiten", exact: true })
}

// The Site reads the changed Schema at once.
test.use({ ini: { "opcache.revalidate_freq": "0" } })

const canvas = (page: Page) => page.frameLocator('iframe[title="Vorschau der Seite"]')
const status = (page: Page) => page.getByRole("status").filter({ has: page.locator(".dot") })

for (const width of [1440, 390]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: width === 390 ? 844 : 900 } })

    test("tall items show one line each, and a new one starts at the top with the focus in it", async ({ page, site }) => {
      const list = await open(page, site)
      const lines = list.locator("[aria-expanded]")
      await expect(lines).toHaveText(["Mo–Fr", "So"])
      await expect(list.getByRole("textbox")).toHaveCount(0)

      await list.getByRole("button", { name: "Oben hinzufügen" }).click()
      await expect(list.getByRole("group", { name: "Eintrag 1" }).getByLabel("Tage (Pflichtfeld)")).toBeFocused()
      const long = "Heiligabend und alle Tage davor, an denen wir schon um fünf Uhr öffnen und am Mittag schließen"
      await page.keyboard.type(long)
      await expect(lines).toHaveText([long, "Mo–Fr", "So"])
      expect(await list.evaluate((element) => element.scrollWidth <= element.clientWidth), "A long text ends in the line instead of widening the card.").toBe(true)
      await page.getByRole("region", { name: "Formular" }).evaluate((card) => card.scrollWidth <= card.clientWidth || Promise.reject(new Error("The card scrolls sideways")))
      await expect(list.getByRole("textbox"), "The other items stay closed.").toHaveCount(3)
      await expect(status(page)).toContainText("Gespeichert")
      await page.getByRole("button", { name: "Veröffentlichen" }).click()
      await expect(status(page)).toContainText("Veröffentlicht. Die Seite ist online.")
      const zeiten = JSON.parse(await site.read("content/backstube/page.json")).fields.inhalt[1].fields.zeiten
      expect(zeiten.map((item: { fields: { tage: string } }) => item.fields.tage)).toEqual([long, "Mo–Fr", "So"])
    })

    test("a closed item says that something in it is missing, and holds the Publish back", async ({ page, site }) => {
      const list = await open(page, site)
      const line = list.locator("[aria-expanded]").first()
      await line.click()
      await list.getByRole("group", { name: "Eintrag 1" }).getByLabel("Tage (Pflichtfeld)").fill("")
      await expect(page.getByRole("button", { name: "Veröffentlichen" })).toBeDisabled()
      await line.click()
      await expect(line).toHaveText("7–18 Uhr (unvollständig)")
      await page.getByRole("button", { name: "Schritt zurück" }).click()
      await expect(line).toHaveText("Mo–Fr")
    })

    test("a line opens and closes its item, and a click on the page opens the item it shows", async ({ page, site }) => {
      const list = await open(page, site)
      const line = list.getByRole("button", { name: "So", exact: true })
      await line.click()
      await expect(list.getByRole("group", { name: "Eintrag 2" }).getByLabel("Notiz")).toBeVisible()
      await line.click()
      await expect(list.getByRole("textbox")).toHaveCount(0)

      await canvas(page).locator(`[data-leporello-field="${ERSTER}/tage"]`).click()
      const opened = list.getByRole("group", { name: "Eintrag 1" }).getByLabel("Tage (Pflichtfeld)")
      // A phone keeps the page on screen, where the text itself is edited.
      await (width === 390 ? expect(opened).toBeVisible() : expect(opened).toBeInViewport())
      await expect(line).toHaveAttribute("aria-expanded", "false")
    })
  })
}
